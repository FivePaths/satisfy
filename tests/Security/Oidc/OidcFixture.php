<?php

namespace Playbloom\Tests\Security\Oidc;

use Playbloom\Security\Oidc\OidcProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * An OpenID Connect issuer for tests: an RSA key, tokens it signs, and a
 * MockHttpClient that serves its discovery document, its key set and, through
 * $tokenEndpoint, its token endpoint.
 */
final class OidcFixture
{
    public const ISSUER = 'https://id.example.test';
    public const AUDIENCE = 'https://packages.acme.test';
    public const CLIENT_ID = 'satisfy';
    public const CLIENT_SECRET = 'not-a-real-secret';
    public const KID = 'test-key';

    /** @var array<string, array{0: string, 1: array<string, string>}> one key per name, made once a run */
    private static array $keys = [];

    /** @var (callable(array<string, string>): MockResponse)|null */
    public $tokenEndpoint;

    /** @var list<array<string, string>> the forms the token endpoint was sent */
    public array $tokenRequests = [];

    /**
     * @param array<string, mixed>  $claims
     * @param array<string, string> $header
     */
    public function sign(array $claims, array $header = ['typ' => 'at+jwt'], string $key = 'issuer'): string
    {
        $segments = [
            OidcProvider::base64url((string) json_encode(['alg' => 'RS256', 'kid' => self::KID] + $header)),
            OidcProvider::base64url((string) json_encode($claims)),
        ];
        openssl_sign(implode('.', $segments), $signature, self::key($key)[0], \OPENSSL_ALGO_SHA256);
        $segments[] = OidcProvider::base64url($signature);

        return implode('.', $segments);
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function accessToken(string $scope = 'satisfy:read', array $claims = []): string
    {
        return $this->sign($claims + [
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'sub' => '42',
            'email' => 'ada@example.test',
            'client_id' => 'agent',
            'scope' => $scope,
            'iat' => time() - 10,
            'exp' => time() + 300,
        ]);
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function idToken(string $nonce, array $claims = []): string
    {
        return $this->sign($claims + [
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => '42',
            'email' => 'ada@example.test',
            'nonce' => $nonce,
            'iat' => time() - 10,
            'exp' => time() + 300,
        ], ['typ' => 'JWT']);
    }

    public function client(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            return match ($url) {
                self::ISSUER . '/.well-known/openid-configuration' => new JsonMockResponse([
                    'issuer' => self::ISSUER,
                    'authorization_endpoint' => self::ISSUER . '/authorize',
                    'token_endpoint' => self::ISSUER . '/token',
                    'jwks_uri' => self::ISSUER . '/jwks.json',
                ]),
                self::ISSUER . '/jwks.json' => new JsonMockResponse(['keys' => [self::key('issuer')[1]]]),
                self::ISSUER . '/token' => $this->token($options),
                default => new MockResponse('', ['http_code' => 404]),
            };
        });
    }

    public function provider(?MockHttpClient $client = null, string $clientSecret = self::CLIENT_SECRET): OidcProvider
    {
        return new OidcProvider($client ?? $this->client(), new ArrayAdapter(), self::ISSUER, self::AUDIENCE, self::CLIENT_ID, $clientSecret, 'satisfy:read', 'satisfy:write', '');
    }

    /**
     * Sets the environment a kernel reads the provider from, or, with null,
     * clears it.
     */
    public static function environment(?bool $signIn): void
    {
        $values = [
            'SATISFY_OIDC_ISSUER' => self::ISSUER,
            'SATISFY_OIDC_AUDIENCE' => self::AUDIENCE,
            'SATISFY_OIDC_CLIENT_ID' => $signIn ? self::CLIENT_ID : '',
            'SATISFY_OIDC_CLIENT_SECRET' => $signIn ? self::CLIENT_SECRET : '',
        ];
        foreach ($values as $name => $value) {
            if (null === $signIn) {
                $value = '';
            }
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function token(array $options): MockResponse
    {
        parse_str(\is_string($options['body'] ?? null) ? $options['body'] : '', $form);
        /* @var array<string, string> $form */
        $this->tokenRequests[] = $form;

        return null !== $this->tokenEndpoint ? ($this->tokenEndpoint)($form) : new JsonMockResponse(['error' => 'invalid_grant'], ['http_code' => 400]);
    }

    /**
     * @return array{0: \OpenSSLAsymmetricKey, 1: array<string, string>} the private key and its public JWK
     */
    private static function key(string $name): array
    {
        if (!isset(self::$keys[$name])) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
            \assert($key instanceof \OpenSSLAsymmetricKey);
            openssl_pkey_export($key, $pem);
            $details = openssl_pkey_get_details($key);
            self::$keys[$name] = [$pem, [
                'kty' => 'RSA',
                'kid' => self::KID,
                'use' => 'sig',
                'alg' => 'RS256',
                'n' => OidcProvider::base64url($details['rsa']['n']),
                'e' => OidcProvider::base64url($details['rsa']['e']),
            ]];
        }

        return [openssl_pkey_get_private(self::$keys[$name][0]), self::$keys[$name][1]];
    }
}
