<?php

namespace Playbloom\Tests\Plugin\Mcp;

use Playbloom\Tests\Security\Oidc\OidcFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;

/**
 * /admin/mcp with SATISFY_OIDC_ISSUER set: access tokens from the issuer, and
 * the RFC 9728 document that leads an MCP client to it.
 */
class OidcTokenTest extends McpTestCase
{
    private OidcFixture $issuer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->issuer = new OidcFixture();
        OidcFixture::environment(false);
    }

    protected function tearDown(): void
    {
        OidcFixture::environment(null);
        parent::tearDown();
    }

    protected function client(): KernelBrowser
    {
        $client = parent::client();
        static::getContainer()->set('satisfy.oidc.http_client', $this->issuer->client());

        return $client;
    }

    public function testTheChallengeLeadsToTheIssuer(): void
    {
        $client = $this->client();

        $this->post($client, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $this->assertResponseHeaderSame('WWW-Authenticate', 'Bearer realm="Satisfy MCP", resource_metadata="http://localhost/.well-known/oauth-protected-resource/admin/mcp", scope="satisfy:read satisfy:write"');

        $client->request('GET', '/.well-known/oauth-protected-resource/admin/mcp');
        $this->assertResponseIsSuccessful();
        $this->assertSame([
            'resource' => 'http://localhost/admin/mcp',
            'authorization_servers' => [OidcFixture::ISSUER],
            'scopes_supported' => ['satisfy:read', 'satisfy:write'],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Satisfy',
        ], json_decode((string) $client->getResponse()->getContent(), true));

        $client->request('GET', '/.well-known/oauth-protected-resource');
        $this->assertResponseIsSuccessful();
    }

    public function testAReadTokenFromTheIssuerReadsAndCannotWrite(): void
    {
        $client = $this->client();
        $token = $this->issuer->accessToken('openid satisfy:read');
        $session = $this->initialize($client, $token);
        $this->assertResponseIsSuccessful();

        $this->assertCount(2, $this->call($client, $token, $session, 'repositories')['repositories'] ?? []);
        $this->assertStringContainsString('This token may only read', $this->call($client, $token, $session, 'require_package', ['package' => 'psr/log', 'constraint' => '^3.0'])['error']);
    }

    public function testAWriteTokenFromTheIssuerWritesUnderThePersonsName(): void
    {
        // With only the issuer's tokens, no token has been issued to make the directory.
        (new Filesystem())->remove($this->dir . '/mcp');
        $client = $this->client();
        $token = $this->issuer->accessToken('satisfy:write');
        $session = $this->initialize($client, $token);

        $this->call($client, $token, $session, 'require_package', ['package' => 'psr/log', 'constraint' => '^3.0']);
        $this->assertSame(['acme/app' => '^1.0', 'psr/log' => '^3.0'], $this->satis()['require']);
        $audit = array_map(static fn (string $line): array => json_decode($line, true), file($this->dir . '/mcp/audit.jsonl', \FILE_IGNORE_NEW_LINES) ?: []);
        $this->assertSame(['ada@example.test'], array_column($audit, 'token'));
    }

    public function testATokenThatIsNotForSatisfyIsRefused(): void
    {
        $client = $this->client();

        $this->post($client, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->issuer->idToken('n'));
        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $this->assertStringEndsWith(', error="invalid_token"', (string) $client->getResponse()->headers->get('WWW-Authenticate'));

        $this->post($client, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->issuer->accessToken('satisfy:write', ['aud' => 'https://share.example.test']));
        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testATokenWithNeitherScopeIsForbidden(): void
    {
        $client = $this->client();

        $this->post($client, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->issuer->accessToken('openid email'));
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertStringEndsWith(', error="insufficient_scope"', (string) $client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testIssuedTokensStillWork(): void
    {
        $client = $this->client();
        $this->initialize($client, $this->readToken);
        $this->assertResponseIsSuccessful();
    }
}
