<?php

namespace Playbloom\Security\Oidc;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Finishes a sign-in through the OpenID Connect provider, at
 * /login/oidc/callback: checks the state SecurityController::oidcStart() kept,
 * exchanges the code with its PKCE verifier, checks the ID token's nonce, and
 * signs the person in as an admin only if their access token carries the
 * write scope.
 */
final class OidcAuthenticator extends AbstractAuthenticator
{
    use TargetPathTrait;

    /** Where the state, nonce and verifier of a sign-in in progress are kept. */
    public const SESSION_KEY = '_satisfy_oidc';
    public const CALLBACK_ROUTE = 'login_oidc_callback';

    public function __construct(
        private readonly OidcProvider $oidc,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function supports(Request $request): bool
    {
        return self::CALLBACK_ROUTE === $request->attributes->get('_route') && $this->oidc->canSignIn();
    }

    public function authenticate(Request $request): Passport
    {
        $session = $request->getSession();
        $pending = $session->get(self::SESSION_KEY);
        $session->remove(self::SESSION_KEY);
        $label = $this->oidc->label();

        if (\is_string($error = $request->query->get('error'))) {
            throw new CustomUserMessageAuthenticationException(\sprintf('%s did not sign you in (%s).', $label, $error));
        }
        $state = (string) $request->query->get('state', '');
        $code = (string) $request->query->get('code', '');
        if (!\is_array($pending) || !\is_string($pending['state'] ?? null) || '' === $state || !hash_equals($pending['state'], $state) || '' === $code) {
            throw new CustomUserMessageAuthenticationException('That sign-in has expired. Start it again.');
        }

        try {
            $tokens = $this->oidc->exchangeCode($code, (string) $pending['verifier'], $this->urls->generate(self::CALLBACK_ROUTE, [], UrlGeneratorInterface::ABSOLUTE_URL));
            $identity = $this->oidc->verifyIdToken(\is_string($tokens['id_token'] ?? null) ? $tokens['id_token'] : '', (string) $pending['nonce']);
            $access = $this->oidc->verifyAccessToken((string) $tokens['access_token']);
        } catch (AuthenticationException|HttpClientException|\RuntimeException $e) {
            throw new CustomUserMessageAuthenticationException(\sprintf('%s could not sign you in.', $label), [], 0, $e);
        }
        if (($identity['sub'] ?? null) !== ($access['sub'] ?? null)) {
            throw new CustomUserMessageAuthenticationException(\sprintf('%s returned tokens for two different people.', $label));
        }
        if (!$this->oidc->canWrite($access)) {
            throw new CustomUserMessageAuthenticationException(\sprintf('Your %s account may not manage this repository: it lacks the %s scope.', $label, $this->oidc->writeScope()));
        }

        $admin = new OidcAdmin(
            (string) $identity['sub'],
            $this->oidc->identity($identity + $access),
            (int) ($access['exp'] ?? 0),
            \is_string($tokens['refresh_token'] ?? null) ? $tokens['refresh_token'] : null,
        );

        return new SelfValidatingPassport(new UserBadge($admin->getUserIdentifier(), static fn () => $admin));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        return new RedirectResponse($this->getTargetPath($request->getSession(), $firewallName) ?? $this->urls->generate('repository'));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $request->getSession()->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, $exception);

        return new RedirectResponse($this->urls->generate('login'));
    }
}
