<?php

namespace Playbloom\Tests\Security\Oidc;

use PHPUnit\Framework\TestCase;
use Playbloom\Security\Oidc\OidcAdmin;
use Playbloom\Security\Oidc\OidcUserProvider;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

class OidcUserProviderTest extends TestCase
{
    private OidcFixture $issuer;
    private OidcUserProvider $users;

    protected function setUp(): void
    {
        $this->issuer = new OidcFixture();
        $this->users = new OidcUserProvider($this->issuer->provider());
    }

    public function testASessionStandsUntilItsTokenExpires(): void
    {
        $admin = new OidcAdmin('42', 'ada@example.test', time() + 60, 'r-1');

        $this->assertSame($admin, $this->users->refreshUser($admin));
        $this->assertSame([], $this->issuer->tokenRequests);
    }

    public function testAnExpiredSessionIsRefreshed(): void
    {
        $this->issuer->tokenEndpoint = fn (): JsonMockResponse => new JsonMockResponse(['access_token' => $this->issuer->accessToken('satisfy:write'), 'refresh_token' => 'r-2']);
        $admin = new OidcAdmin('42', 'ada@example.test', time() - 1, 'r-1');

        $renewed = $this->users->refreshUser($admin);
        $this->assertFalse($renewed->isExpired(time()));
        $this->assertSame('r-2', $renewed->refreshToken());
        $this->assertTrue($admin->isEqualTo($renewed));
        $this->assertSame('r-1', $this->issuer->tokenRequests[0]['refresh_token']);
    }

    public function testARefusedRefreshEndsTheSession(): void
    {
        $this->expectException(UserNotFoundException::class);
        $this->users->refreshUser(new OidcAdmin('42', 'ada@example.test', time() - 1, 'r-1'));
    }

    public function testLosingTheWriteScopeEndsTheSession(): void
    {
        $this->issuer->tokenEndpoint = fn (): JsonMockResponse => new JsonMockResponse(['access_token' => $this->issuer->accessToken('satisfy:read'), 'refresh_token' => 'r-2']);

        $this->expectException(UserNotFoundException::class);
        $this->users->refreshUser(new OidcAdmin('42', 'ada@example.test', time() - 1, 'r-1'));
    }
}
