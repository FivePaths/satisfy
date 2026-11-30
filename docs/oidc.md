# Signing in through an OpenID Connect provider

Satisfy can trust one OpenID Connect provider for two things:

- **The admin UI:** a "Sign in with …" button on `/login`. A person who comes back from the provider with Satisfy's write scope is an admin, under their own email address, so the audit logs name them. The password form stays beside it for the accounts in `admin.users`.
- **The `mcp` plugin:** access tokens the provider issues for Satisfy, besides the tokens issued at `/admin/mcp-tokens`. An MCP client finds the provider through the plugin's RFC 9728 document and asks it for a token, so nobody makes one by hand.

The Composer catalogue is unchanged: `authz` and its tokens still guard it.

## Configuration

| Variable | What it is |
|---|---|
| `SATISFY_OIDC_ISSUER` | The provider's issuer, exactly as its discovery document gives it, such as `https://id.example.com`. Empty turns all of this off |
| `SATISFY_OIDC_AUDIENCE` | The `aud` the provider's access tokens for Satisfy carry, such as `https://packages.example.com`. Signing in sends it as the RFC 8707 `resource` |
| `SATISFY_OIDC_CLIENT_ID`, `SATISFY_OIDC_CLIENT_SECRET` | Satisfy's client at the provider, for the admin UI. Without them only tokens are accepted |
| `SATISFY_OIDC_READ_SCOPE`, `SATISFY_OIDC_WRITE_SCOPE` | The scopes that let a token read and write. Default `satisfy:read` and `satisfy:write` |
| `SATISFY_OIDC_LABEL` | The provider's name on the button. Default its host |

Register the client at the provider as confidential, with the authorization code grant (and the refresh token grant), PKCE, and the redirect URI `https://<your host>/login/oidc/callback`. Satisfy sends its secret in the request body (`client_secret_post`).

## What the provider must do

- Publish an OpenID Connect discovery document at `<issuer>/.well-known/openid-configuration` whose `issuer` is `SATISFY_OIDC_ISSUER`, with `authorization_endpoint`, `token_endpoint` and `jwks_uri`.
- Sign with RS256, with a `kid` in its key set.
- Issue access tokens as JWTs under RFC 9068: `typ` `at+jwt`, `iss`, `aud` (`SATISFY_OIDC_AUDIENCE`), `sub`, `iat`, `exp`, and the granted scopes in `scope`. An email in `email` names the person; otherwise `sub` does.
- Return the `nonce` of the authorization request in the ID token.
- Grant the write scope only to people who may change Satisfy: it is what makes someone an admin.

Satisfy verifies tokens with Symfony's `OidcTokenHandler` and `web-token/jwt-library`, against the key set named by the discovery document. Both are cached in the `cache.satisfy_oidc` pool for as long as their responses allow, an hour for the discovery document; a key the provider adds is trusted once the cached key set expires.

## The admin session

A person stays signed in until their access token expires. After that, each request refreshes it with their refresh token: if the provider refuses, or the new token lacks the write scope, the session ends. Blocking someone at the provider therefore removes them from the admin UI within one access token lifetime. Requests in one PHP session are served one at a time, so a refresh token the provider rotates is saved before the next request uses it.

## The MCP server

With an issuer set, `/admin/mcp` also accepts the provider's access tokens. The read scope calls the read tools and the write scope every tool. A write is recorded in `audit.jsonl` under the token's email. A token for another audience, an ID token or a forged one is refused with `401` and `error="invalid_token"`; a valid token with neither scope gets `403` and `error="insufficient_scope"`.

Every `401` names the plugin's OAuth 2.0 Protected Resource Metadata (RFC 9728):

```
WWW-Authenticate: Bearer realm="Satisfy MCP", resource_metadata="https://packages.example.com/.well-known/oauth-protected-resource/admin/mcp", scope="satisfy:read satisfy:write"
```

The document, served at that path and at `/.well-known/oauth-protected-resource`, gives the resource (`https://<your host>/admin/mcp`), the issuer as its authorization server, and the two scopes. The provider has to issue a token with `SATISFY_OIDC_AUDIENCE` as its `aud` when a client asks for that resource.

## Web server

The image's nginx sends `/login/oidc` and `/.well-known/oauth-protected-resource` to Satisfy without the catalogue's check. Another web server in front of Satisfy has to do the same, and must not block `/.well-known/`.
