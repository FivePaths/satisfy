<?php

namespace Playbloom\Tests\Controller;

use org\bovigo\vfs\vfsStream;
use Playbloom\Security\Oidc\OidcProvider;
use Playbloom\Tests\Security\Oidc\OidcFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signing in to the admin UI through an OpenID Connect provider.
 */
class OidcSignInTest extends WebTestCase
{
    private OidcFixture $issuer;

    protected function setUp(): void
    {
        parent::setUp();
        vfsStream::setup();
        $this->issuer = new OidcFixture();
        OidcFixture::environment(true);
    }

    protected function tearDown(): void
    {
        OidcFixture::environment(null);
        parent::tearDown();
    }

    public function testTheSignInPageOffersTheProviderBesideThePassword(): void
    {
        $client = $this->client();
        $crawler = $client->request('GET', '/login');

        $this->assertResponseIsSuccessful();
        $this->assertSame('/login/oidc', $crawler->selectLink('Sign in with id.example.test')->attr('href'));
        $this->assertCount(1, $crawler->filter('input[name="_password"]'));
    }

    public function testWithoutAClientThereIsNoSignInThroughTheProvider(): void
    {
        OidcFixture::environment(false);
        $client = $this->client();

        $crawler = $client->request('GET', '/login');
        $this->assertCount(0, $crawler->selectLink('Sign in with id.example.test'));
        $client->request('GET', '/login/oidc');
        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAPersonWhoMayWriteSignsInAsAnAdmin(): void
    {
        $client = $this->client();
        $client->request('GET', '/admin');
        $this->assertResponseRedirects('http://localhost/login');

        $query = $this->start($client, 'satisfy:write');
        $client->request('GET', '/login/oidc/callback', ['code' => 'the-code', 'state' => $query['state']]);

        $this->assertResponseRedirects('http://localhost/admin');
        $form = $this->issuer->tokenRequests[0];
        $this->assertSame('the-code', $form['code']);
        $this->assertSame('http://localhost/login/oidc/callback', $form['redirect_uri']);
        $this->assertSame($query['code_challenge'], OidcProvider::base64url(hash('sha256', $form['code_verifier'], true)));

        $client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $this->assertSame('ada@example.test', static::getContainer()->get('security.token_storage')->getToken()?->getUserIdentifier());
    }

    public function testAPersonWhoMayOnlyReadIsRefused(): void
    {
        $client = $this->client();
        $query = $this->start($client, 'satisfy:read');
        $client->request('GET', '/login/oidc/callback', ['code' => 'the-code', 'state' => $query['state']]);

        $this->assertResponseRedirects('http://localhost/login');
        $client->followRedirect();
        $this->assertSelectorTextContains('.form-errors', 'lacks the satisfy:write scope');
        $client->request('GET', '/admin');
        $this->assertResponseRedirects('http://localhost/login');
    }

    public function testAnotherSignInsStateIsRefused(): void
    {
        $client = $this->client();
        $this->start($client, 'satisfy:write');
        $client->request('GET', '/login/oidc/callback', ['code' => 'the-code', 'state' => 'forged']);

        $this->assertResponseRedirects('http://localhost/login');
        $client->followRedirect();
        $this->assertSelectorTextContains('.form-errors', 'That sign-in has expired');
        $this->assertSame([], $this->issuer->tokenRequests);
    }

    public function testAnIdTokenForAnotherSignInIsRefused(): void
    {
        $client = $this->client();
        $query = $this->start($client, 'satisfy:write', 'another-nonce');
        $client->request('GET', '/login/oidc/callback', ['code' => 'the-code', 'state' => $query['state']]);

        $client->followRedirect();
        $this->assertSelectorTextContains('.form-errors', 'id.example.test could not sign you in');
    }

    public function testTheProvidersRefusalIsShown(): void
    {
        $client = $this->client();
        $query = $this->start($client, 'satisfy:write');
        $client->request('GET', '/login/oidc/callback', ['error' => 'access_denied', 'state' => $query['state']]);

        $client->followRedirect();
        $this->assertSelectorTextContains('.form-errors', 'id.example.test did not sign you in (access_denied)');
    }

    private function client(): KernelBrowser
    {
        $client = self::createClient(['environment' => 'testsecure']);
        $client->disableReboot();
        static::getContainer()->set('satisfy.oidc.http_client', $this->issuer->client());

        return $client;
    }

    /**
     * Starts a sign-in, and has the token endpoint answer it with an access
     * token carrying $scope.
     *
     * @return array<string, string> the authorization request's query
     */
    private function start(KernelBrowser $client, string $scope, ?string $nonce = null): array
    {
        $client->request('GET', '/login/oidc');
        $location = (string) $client->getResponse()->headers->get('Location');
        $this->assertStringStartsWith(OidcFixture::ISSUER . '/authorize?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        /* @var array<string, string> $query */
        $this->issuer->tokenEndpoint = fn (): JsonMockResponse => new JsonMockResponse([
            'token_type' => 'Bearer',
            'access_token' => $this->issuer->accessToken('openid email ' . $scope),
            'id_token' => $this->issuer->idToken($nonce ?? $query['nonce']),
            'refresh_token' => 'r-1',
        ]);

        return $query;
    }
}
