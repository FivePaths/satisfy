<?php

namespace Playbloom\Security\Oidc;

use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Keeps an OidcAdmin's session while the provider would still let them write.
 *
 * Until their access token expires the session stands as it is. After that
 * each request refreshes it with the refresh token; a refusal, or a new token
 * without the write scope, ends the session. Requests in one PHP session are
 * served one at a time, so a rotated refresh token is saved before the next
 * request reads it.
 *
 * @implements UserProviderInterface<OidcAdmin>
 */
final class OidcUserProvider implements UserProviderInterface
{
    public function __construct(
        private readonly OidcProvider $oidc,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof OidcAdmin) {
            throw new UnsupportedUserException(\sprintf('Instances of "%s" are not supported.', get_debug_type($user)));
        }
        if (!$user->isExpired(time())) {
            return $user;
        }

        $refreshToken = $user->refreshToken();
        try {
            if (null === $refreshToken) {
                throw new \RuntimeException('no refresh token');
            }
            $tokens = $this->oidc->refresh($refreshToken);
            $claims = $this->oidc->verifyAccessToken((string) $tokens['access_token']);
            if (($claims['sub'] ?? null) !== $user->subject()) {
                throw new \RuntimeException('the refreshed token names someone else');
            }
            if (!$this->oidc->canWrite($claims)) {
                throw new \RuntimeException('the refreshed token may not write');
            }
        } catch (\Throwable $e) {
            $this->logger?->info('The admin session of {user} ended: {reason}', ['user' => $user->getUserIdentifier(), 'reason' => $e->getMessage()]);
            $exception = new UserNotFoundException('The sign-in has ended.', 0, $e);
            $exception->setUserIdentifier($user->getUserIdentifier());
            throw $exception;
        }

        return $user->renewed((int) ($claims['exp'] ?? 0), \is_string($tokens['refresh_token'] ?? null) ? $tokens['refresh_token'] : $refreshToken);
    }

    public function supportsClass(string $class): bool
    {
        return OidcAdmin::class === $class;
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        // Only a sign-in through the provider makes one.
        $exception = new UserNotFoundException();
        $exception->setUserIdentifier($identifier);
        throw $exception;
    }
}
