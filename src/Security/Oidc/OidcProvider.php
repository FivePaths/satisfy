<?php

namespace Playbloom\Security\Oidc;

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Signature\Algorithm\RS256;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\Oidc\OidcTokenHandler;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * An OpenID Connect provider Satisfy trusts: the access tokens it issues for
 * Satisfy (RFC 9068), which the mcp plugin accepts, and the authorization code
 * flow with PKCE that signs people in to the admin UI.
 *
 * Off until SATISFY_OIDC_ISSUER and SATISFY_OIDC_AUDIENCE are set. Signing in
 * to the admin UI also needs SATISFY_OIDC_CLIENT_ID and
 * SATISFY_OIDC_CLIENT_SECRET. Tokens are verified with Symfony's
 * OidcTokenHandler against the key set the issuer's discovery document names,
 * RS256 only; the key set is cached as long as its response allows.
 */
final class OidcProvider
{
    /** The media types RFC 9068 gives an access token's typ header. */
    private const ACCESS_TOKEN_TYPES = ['at+jwt', 'application/at+jwt'];

    public function __construct(
        #[Autowire(service: 'satisfy.oidc.http_client')]
        private readonly HttpClientInterface $httpClient,
        #[Autowire(service: 'cache.satisfy_oidc')]
        private readonly CacheInterface $cache,
        #[Autowire('%satisfy.oidc.issuer%')]
        private readonly string $issuer,
        #[Autowire('%satisfy.oidc.audience%')]
        private readonly string $audience,
        #[Autowire('%satisfy.oidc.client_id%')]
        private readonly string $clientId,
        #[Autowire('%satisfy.oidc.client_secret%')]
        #[\SensitiveParameter]
        private readonly string $clientSecret,
        #[Autowire('%satisfy.oidc.read_scope%')]
        private readonly string $readScope,
        #[Autowire('%satisfy.oidc.write_scope%')]
        private readonly string $writeScope,
        #[Autowire('%satisfy.oidc.label%')]
        private readonly string $label,
    ) {
    }

    /**
     * Whether access tokens from the issuer are accepted.
     */
    public function isEnabled(): bool
    {
        return '' !== $this->issuer && '' !== $this->audience;
    }

    /**
     * Whether the admin UI offers to sign in through the issuer.
     */
    public function canSignIn(): bool
    {
        return $this->isEnabled() && '' !== $this->clientId && '' !== $this->clientSecret;
    }

    public function issuer(): string
    {
        return $this->issuer;
    }

    /**
     * The issuer's name on the sign-in page: SATISFY_OIDC_LABEL, or its host.
     */
    public function label(): string
    {
        return '' !== $this->label ? $this->label : (string) (parse_url($this->issuer, \PHP_URL_HOST) ?: $this->issuer);
    }

    public function readScope(): string
    {
        return $this->readScope;
    }

    public function writeScope(): string
    {
        return $this->writeScope;
    }

    /**
     * Verifies an access token issued for Satisfy and returns its claims.
     *
     * @throws AuthenticationException when it is not one
     *
     * @return array<string, mixed>
     */
    public function verifyAccessToken(string $token): array
    {
        // An ID token is signed by the same keys; only its type tells them apart.
        $type = strtolower((string) ($this->header($token)['typ'] ?? ''));
        if (!\in_array($type, self::ACCESS_TOKEN_TYPES, true)) {
            throw new BadCredentialsException('Not an access token (RFC 9068).');
        }

        return $this->verify($token, $this->audience);
    }

    /**
     * Verifies the ID token a sign-in returned, including the nonce its
     * authorization request carried, and returns its claims.
     *
     * @throws AuthenticationException when it is not that sign-in's
     *
     * @return array<string, mixed>
     */
    public function verifyIdToken(string $token, string $nonce): array
    {
        $claims = $this->verify($token, $this->clientId);
        if (!\is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])) {
            throw new BadCredentialsException('The ID token does not answer this sign-in.');
        }

        return $claims;
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @return list<string>
     */
    public function scopes(array $claims): array
    {
        $scope = $claims['scope'] ?? $claims['scp'] ?? [];
        if (\is_string($scope)) {
            return preg_split('/\s+/', trim($scope), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        }

        return array_values(array_filter((array) $scope, 'is_string'));
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function canWrite(array $claims): bool
    {
        return \in_array($this->writeScope, $this->scopes($claims), true);
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function canRead(array $claims): bool
    {
        return $this->canWrite($claims) || \in_array($this->readScope, $this->scopes($claims), true);
    }

    /**
     * Who a token or ID token names: its email, or else its subject.
     *
     * @param array<string, mixed> $claims
     */
    public function identity(array $claims): string
    {
        $email = $claims['email'] ?? null;

        return \is_string($email) && '' !== $email ? $email : (string) ($claims['sub'] ?? '');
    }

    /**
     * Where to send a person to sign in: the issuer's authorization endpoint,
     * asking for an access token for Satisfy with the write scope, an ID token
     * with their email, and a code bound to $verifier (PKCE, S256).
     */
    public function authorizationUrl(string $redirectUri, string $state, string $nonce, string $verifier): string
    {
        $endpoint = $this->endpoint('authorization_endpoint');
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => 'openid email ' . $this->writeScope,
            // RFC 8707: the access token is for Satisfy.
            'resource' => $this->audience,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::base64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ], '', '&', \PHP_QUERY_RFC3986);

        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . $query;
    }

    /**
     * @return array<string, mixed> the token response
     */
    public function exchangeCode(string $code, string $verifier, string $redirectUri): array
    {
        return $this->token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $verifier,
        ]);
    }

    /**
     * @return array<string, mixed> the token response
     */
    public function refresh(#[\SensitiveParameter] string $refreshToken): array
    {
        return $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * @param array<string, string> $form
     *
     * @return array<string, mixed>
     */
    private function token(array $form): array
    {
        // client_secret_post: RFC 6749 asks for the Basic credentials to be
        // form-encoded first, which not every server undoes.
        $response = $this->httpClient->request('POST', $this->endpoint('token_endpoint'), [
            'body' => $form + ['client_id' => $this->clientId, 'client_secret' => $this->clientSecret],
            'headers' => ['Accept' => 'application/json'],
            'max_redirects' => 0,
        ]);
        $status = $response->getStatusCode();
        $body = $response->toArray(false);
        if (200 !== $status || !\is_string($body['access_token'] ?? null)) {
            throw new BadCredentialsException(\sprintf('The token endpoint answered %d %s.', $status, \is_string($body['error'] ?? null) ? $body['error'] : ''));
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function verify(string $token, string $audience): array
    {
        // No logger: it would log every refused token, an expired one included,
        // as an error with its stack trace.
        $handler = new OidcTokenHandler(new AlgorithmManager([new RS256()]), null, $audience, [$this->issuer]);
        $handler->enableDiscovery($this->cache, $this->client(), $this->cacheKey('keys'));

        return $handler->getUserBadgeFrom($token)->getAttributes() ?? [];
    }

    private function endpoint(string $name): string
    {
        $endpoint = $this->metadata()[$name] ?? null;
        // Discovery requires https, and an https issuer may not downgrade it.
        if (!\is_string($endpoint) || (!str_starts_with($endpoint, 'https://') && str_starts_with($this->issuer, 'https://'))) {
            throw new \RuntimeException(\sprintf('The issuer\'s discovery document has no usable "%s".', $name));
        }

        return $endpoint;
    }

    /**
     * The issuer's OpenID Connect discovery document, cached for an hour.
     *
     * @return array<string, mixed>
     */
    private function metadata(): array
    {
        return $this->cache->get($this->cacheKey('metadata'), function (ItemInterface $item): array {
            $item->expiresAfter(3600);
            $metadata = $this->client()->request('GET', '.well-known/openid-configuration', ['max_redirects' => 0])->toArray();
            if (($metadata['issuer'] ?? null) !== $this->issuer) {
                throw new \RuntimeException(\sprintf('The discovery document names the issuer "%s", not "%s".', \is_string($metadata['issuer'] ?? null) ? $metadata['issuer'] : '', $this->issuer));
            }

            return $metadata;
        });
    }

    private function client(): HttpClientInterface
    {
        return $this->httpClient->withOptions(['base_uri' => rtrim($this->issuer, '/') . '/']);
    }

    private function cacheKey(string $what): string
    {
        return 'oidc.' . $what . '.' . hash('xxh128', $this->issuer);
    }

    /**
     * @return array<string, mixed>
     */
    private function header(string $token): array
    {
        $header = json_decode((string) base64_decode(strtr(explode('.', $token, 2)[0], '-_', '+/'), true), true);

        return \is_array($header) ? $header : [];
    }
}
