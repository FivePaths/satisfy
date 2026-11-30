<?php

namespace Playbloom\Tests\Security\Oidc;

use PHPUnit\Framework\TestCase;
use Playbloom\Security\Oidc\OidcProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

class OidcProviderTest extends TestCase
{
    private OidcFixture $issuer;

    protected function setUp(): void
    {
        $this->issuer = new OidcFixture();
    }

    public function testAnAccessTokenForSatisfyIsAccepted(): void
    {
        $oidc = $this->issuer->provider();
        $claims = $oidc->verifyAccessToken($this->issuer->accessToken('openid satisfy:read'));

        $this->assertSame('42', $claims['sub']);
        $this->assertSame(['openid', 'satisfy:read'], $oidc->scopes($claims));
        $this->assertTrue($oidc->canRead($claims));
        $this->assertFalse($oidc->canWrite($claims));
        $this->assertSame('ada@example.test', $oidc->identity($claims));

        $write = $oidc->verifyAccessToken($this->issuer->accessToken('satisfy:write'));
        $this->assertTrue($oidc->canRead($write));
        $this->assertTrue($oidc->canWrite($write));
    }

    /**
     * @return iterable<string, array{0: callable(OidcFixture): string}>
     */
    public static function tokensThatAreRefused(): iterable
    {
        yield 'an ID token' => [static fn (OidcFixture $f): string => $f->sign(['iss' => OidcFixture::ISSUER, 'aud' => OidcFixture::AUDIENCE, 'sub' => '42', 'iat' => time(), 'exp' => time() + 300], ['typ' => 'JWT'])];
        yield 'another system\'s token' => [static fn (OidcFixture $f): string => $f->accessToken('satisfy:write', ['aud' => 'https://share.example.test'])];
        yield 'another issuer' => [static fn (OidcFixture $f): string => $f->accessToken('satisfy:write', ['iss' => 'https://evil.example.test'])];
        yield 'an expired token' => [static fn (OidcFixture $f): string => $f->accessToken('satisfy:write', ['iat' => time() - 600, 'exp' => time() - 300])];
        yield 'another key' => [static fn (OidcFixture $f): string => $f->sign(['iss' => OidcFixture::ISSUER, 'aud' => OidcFixture::AUDIENCE, 'sub' => '42', 'iat' => time(), 'exp' => time() + 300, 'scope' => 'satisfy:write'], ['typ' => 'at+jwt'], 'attacker')];
        yield 'not a JWT' => [static fn (): string => 'satisfy_mcp_0000'];
    }

    /**
     * @dataProvider tokensThatAreRefused
     *
     * @param callable(OidcFixture): string $token
     */
    public function testATokenThatIsNotForSatisfyIsRefused(callable $token): void
    {
        $this->expectException(AuthenticationException::class);
        $this->issuer->provider()->verifyAccessToken($token($this->issuer));
    }

    public function testAnIdTokenNeedsTheNonceOfItsSignIn(): void
    {
        $oidc = $this->issuer->provider();
        $this->assertSame('42', $oidc->verifyIdToken($this->issuer->idToken('n-1'), 'n-1')['sub']);

        $this->expectException(AuthenticationException::class);
        $oidc->verifyIdToken($this->issuer->idToken('n-1'), 'n-2');
    }

    public function testTheAuthorizationRequestAsksForAnAccessTokenForSatisfyWithPkce(): void
    {
        $url = $this->issuer->provider()->authorizationUrl('https://packages.acme.test/login/oidc/callback', 'st', 'nn', 'the-verifier');

        $this->assertStringStartsWith(OidcFixture::ISSUER . '/authorize?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        $this->assertSame([
            'response_type' => 'code',
            'client_id' => OidcFixture::CLIENT_ID,
            'redirect_uri' => 'https://packages.acme.test/login/oidc/callback',
            'scope' => 'openid email satisfy:write',
            'resource' => OidcFixture::AUDIENCE,
            'state' => 'st',
            'nonce' => 'nn',
            'code_challenge' => OidcProvider::base64url(hash('sha256', 'the-verifier', true)),
            'code_challenge_method' => 'S256',
        ], $query);
    }

    public function testTheCodeIsExchangedWithTheClientSecretInTheBody(): void
    {
        $this->issuer->tokenEndpoint = static fn (): JsonMockResponse => new JsonMockResponse(['access_token' => 'a', 'id_token' => 'i', 'token_type' => 'Bearer']);
        $tokens = $this->issuer->provider()->exchangeCode('the-code', 'the-verifier', 'https://packages.acme.test/login/oidc/callback');

        $this->assertSame('a', $tokens['access_token']);
        $this->assertSame([[
            'grant_type' => 'authorization_code',
            'code' => 'the-code',
            'redirect_uri' => 'https://packages.acme.test/login/oidc/callback',
            'code_verifier' => 'the-verifier',
            'client_id' => OidcFixture::CLIENT_ID,
            'client_secret' => OidcFixture::CLIENT_SECRET,
        ]], $this->issuer->tokenRequests);
    }

    public function testARefusalAtTheTokenEndpointIsAnAuthenticationFailure(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('400 invalid_grant');
        $this->issuer->provider()->refresh('a-revoked-token');
    }

    public function testADiscoveryDocumentForAnotherIssuerIsRefused(): void
    {
        $client = new MockHttpClient(new JsonMockResponse(['issuer' => 'https://evil.example.test', 'authorization_endpoint' => 'https://evil.example.test/authorize']));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('names the issuer "https://evil.example.test"');
        $this->issuer->provider($client)->authorizationUrl('https://packages.acme.test/login/oidc/callback', 's', 'n', 'v');
    }

    public function testItIsOffWithoutAnIssuerAndSignInNeedsAClient(): void
    {
        $off = new OidcProvider(new MockHttpClient(), new ArrayAdapter(), '', '', '', '', 'r', 'w', '');
        $this->assertFalse($off->isEnabled());
        $this->assertFalse($off->canSignIn());

        $tokensOnly = $this->issuer->provider(null, '');
        $this->assertTrue($tokensOnly->isEnabled());
        $this->assertFalse($tokensOnly->canSignIn());
        $this->assertSame('id.example.test', $tokensOnly->label());
    }
}
