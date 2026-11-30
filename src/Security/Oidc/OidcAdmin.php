<?php

namespace Playbloom\Security\Oidc;

use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A person signed in to the admin UI through the OpenID Connect provider.
 *
 * It keeps when their access token expires and their refresh token, so that
 * OidcUserProvider can ask the provider again once it has: a person the
 * provider no longer lets write loses the admin UI within one token lifetime.
 */
final class OidcAdmin implements UserInterface, EquatableInterface
{
    public function __construct(
        private readonly string $subject,
        private readonly string $email,
        private readonly int $expiresAt,
        #[\SensitiveParameter]
        private readonly ?string $refreshToken,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return '' !== $this->email ? $this->email : $this->subject;
    }

    public function getRoles(): array
    {
        return ['ROLE_ADMIN'];
    }

    public function eraseCredentials(): void
    {
    }

    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self && $user->subject === $this->subject;
    }

    public function subject(): string
    {
        return $this->subject;
    }

    public function refreshToken(): ?string
    {
        return $this->refreshToken;
    }

    public function isExpired(int $now): bool
    {
        return $now >= $this->expiresAt;
    }

    public function renewed(int $expiresAt, #[\SensitiveParameter] ?string $refreshToken): self
    {
        return new self($this->subject, $this->email, $expiresAt, $refreshToken);
    }
}
