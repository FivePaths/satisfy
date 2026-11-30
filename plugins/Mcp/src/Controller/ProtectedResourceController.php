<?php

namespace Playbloom\Plugin\Mcp\Controller;

use Playbloom\Plugin\Mcp\McpServerBundle;
use Playbloom\Security\Oidc\OidcProvider;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The MCP endpoint's OAuth 2.0 Protected Resource Metadata (RFC 9728): the
 * resource an MCP client asks the issuer for a token to, the issuer, and the
 * scopes. Served while SATISFY_OIDC_ISSUER is set, at the path RFC 9728
 * derives from the endpoint's URL and at the bare well-known path.
 */
final class ProtectedResourceController
{
    public const PATH = '/.well-known/oauth-protected-resource';

    public function __construct(private readonly OidcProvider $oidc)
    {
    }

    public static function url(Request $request): string
    {
        return $request->getSchemeAndHttpHost() . $request->getBasePath() . self::PATH . McpServerBundle::PATH;
    }

    #[Route(self::PATH . McpServerBundle::PATH, name: 'satisfy_mcp_protected_resource', methods: ['GET'])]
    #[Route(self::PATH, name: 'satisfy_mcp_protected_resource_root', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        if (!$this->oidc->isEnabled()) {
            throw new NotFoundHttpException();
        }

        return new JsonResponse([
            'resource' => $request->getSchemeAndHttpHost() . $request->getBasePath() . McpServerBundle::PATH,
            'authorization_servers' => [$this->oidc->issuer()],
            'scopes_supported' => [$this->oidc->readScope(), $this->oidc->writeScope()],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Satisfy',
        ], JsonResponse::HTTP_OK, [
            'Cache-Control' => 'public, max-age=3600',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }
}
