<?php

namespace Playbloom\Plugin\Mcp\Security;

use Playbloom\Plugin\Mcp\Access;
use Playbloom\Plugin\Mcp\Controller\ProtectedResourceController;
use Playbloom\Plugin\Mcp\McpServerBundle;
use Playbloom\Plugin\Mcp\Token\TokenStore;
use Playbloom\Security\Oidc\OidcProvider;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Answers 401 to a request for the MCP endpoint unless its Authorization
 * header carries one of the tokens in TokenStore, or, with SATISFY_OIDC_ISSUER
 * set, an access token that issuer made for Satisfy with its read or write
 * scope. It records who the token names and its scope on the request, for the
 * tools that write. While no token has been issued and no issuer is set,
 * every request is refused.
 *
 * With an issuer, the 401 names the RFC 9728 document at
 * ProtectedResourceController, from which an MCP client finds the issuer and
 * asks it for a token.
 *
 * A listener rather than a firewall: Symfony takes firewalls from one
 * configuration file only, which is Satisfy's, and its firewall signs in by
 * form. It runs after routing and before that firewall.
 */
final class BearerTokenListener
{
    public function __construct(
        private readonly TokenStore $tokens,
        private readonly OidcProvider $oidc,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 9)]
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $path = $request->getPathInfo();
        if (!$event->isMainRequest() || (McpServerBundle::PATH !== $path && !str_starts_with($path, McpServerBundle::PATH . '/'))) {
            return;
        }

        $header = (string) $request->headers->get('Authorization');
        $bearer = 1 === preg_match('/^Bearer\s+(\S+)$/i', $header, $match) ? $match[1] : null;
        $token = null !== $bearer ? $this->tokens->find($bearer) : null;
        if (null !== $token) {
            $request->attributes->set(Access::ATTRIBUTE, $token);
            $this->tokens->touch($token['name']);

            return;
        }

        if (null !== $bearer && $this->oidc->isEnabled() && 2 === substr_count($bearer, '.')) {
            try {
                $claims = $this->oidc->verifyAccessToken($bearer);
            } catch (AuthenticationException) {
                $event->setResponse($this->refuse($request, 'invalid_token', 'The access token is not valid here.'));

                return;
            }
            if (!$this->oidc->canRead($claims)) {
                $event->setResponse($this->refuse($request, 'insufficient_scope', \sprintf('The access token carries neither %s nor %s.', $this->oidc->readScope(), $this->oidc->writeScope())));

                return;
            }
            $request->attributes->set(Access::ATTRIBUTE, [
                'name' => $this->oidc->identity($claims),
                'scope' => $this->oidc->canWrite($claims) ? TokenStore::WRITE : TokenStore::READ,
            ]);

            return;
        }

        $event->setResponse($this->refuse($request, null, $this->oidc->isEnabled()
            ? \sprintf('A bearer token is required: an access token from %s, or one issued by bin/console satisfy:mcp-token or at /admin/mcp-tokens.', $this->oidc->issuer())
            : 'A bearer token is required: one issued by bin/console satisfy:mcp-token or at /admin/mcp-tokens.'));
    }

    /**
     * A 401, or a 403 for a token without either scope (RFC 6750 section 3).
     */
    private function refuse(Request $request, ?string $error, string $message): JsonResponse
    {
        $challenge = 'Bearer realm="Satisfy MCP"';
        if ($this->oidc->isEnabled()) {
            $challenge .= \sprintf(', resource_metadata="%s", scope="%s %s"', ProtectedResourceController::url($request), $this->oidc->readScope(), $this->oidc->writeScope());
        }
        if (null !== $error) {
            $challenge .= \sprintf(', error="%s"', $error);
        }

        return new JsonResponse(
            ['error' => $message],
            'insufficient_scope' === $error ? Response::HTTP_FORBIDDEN : Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => $challenge],
        );
    }
}
