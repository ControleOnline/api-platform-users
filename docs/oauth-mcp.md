# OAuth for remote MCP clients

The users module provides OAuth Authorization Code with PKCE for public MCP clients. Each person signs in with their own ControleOnline account and approves the `mcp:read` scope in the manager application. The access token is bound to the tenant selected during authorization and expires after 15 minutes.

OAuth metadata is published at `/.well-known/oauth-authorization-server`. The server supports client registration at `POST /oauth/register`, authorization at `GET /oauth/authorize`, code exchange at `POST /oauth/token`, and token revocation at `POST /oauth/revoke`.

To revoke an access token, a public client sends its `token` and signed `client_id` to `/oauth/revoke`. The server invalidates the token immediately. Invalid or mismatched revocation requests return success without disclosing token state, following RFC 7009 behavior. Clients should discard the token after revocation.

The module authenticates the user for each MCP request. The MCP provider must still re-check accessible companies and invoke each domain's `securityFilter`; an OAuth scope does not grant access to additional companies or fields.

For multi-tenancy, MCP clients may address a tenant with `/mcp/{tenant-domain}`, for example `https://api.controleonline.com/mcp/app.controleonline.com`. The server advertises a path-specific protected-resource document; the OAuth client passes its `resource` value through authorization and consent. The server selects that tenant before login, then binds it into the signed token. Each MCP request checks the URL domain against the token before the database switch. A mismatch returns `403 tenant_mismatch`; it cannot move a token into another tenant. If the path is just `/mcp`, the server selects the API `mainDomain` and requires the token to be bound to that same domain. Client-supplied `app-domain`, `Origin`, and `Referer` values do not choose the tenant.

Authorization clients may omit `scope`; the server then requests the configured least-privilege default (`mcp:read`). Explicit scopes are still checked against the configured allowlist. Invalid authorization requests return a safe `error_description` so clients can identify which required OAuth parameter needs correction.

The Manager hosts the consent UI. For clients that resolve `/mcp/oauth/consent` against the MCP API origin, the users module exposes a compatibility redirect to the configured Manager app and preserves the OAuth query parameters.

## Refresh tokens and durable connections (api-platform-mcp#230, #224)

- The `authorization_code` grant also returns a `refresh_token`. `POST /oauth/token` accepts `grant_type=refresh_token` with the public `client_id` (and optional `scope`/`resource`).
- Access tokens stay short (15 minutes). Refresh tokens last **60 days, sliding**: every refresh rotates the token and the new one gets a fresh 60-day lifetime, so a connector used at least once every 60 days never needs a new login. The lifetime is the `$refreshTokenTtl` argument of `OAuthService` in `config/services/services.yaml`.
- Rotation on every use. Only the SHA-256 hash of each refresh token is stored, in the tenant table `oauth_refresh_tokens` (migration `Version20261219100000`, additive; `down` drops the table and only forces a new login). The filesystem cache is wiped on deploy, so refresh state never lives there.
- Reuse detection: presenting an already rotated refresh token is rejected with `invalid_grant`; after a 10-second grace window (parallel refresh race from the same client) it also revokes the whole family, including access tokens minted from it.
- Binding: a refresh token is signed with its tenant (the tenant database is selected from that signed claim, never from headers) and stored with the client hash and original scopes. Another client, another tenant `resource`, or a broader `scope` is rejected with `invalid_grant`/`invalid_scope`; a refresh can never switch tenant. A narrower `scope` is allowed for that access token only.
- `POST /oauth/revoke` accepts access or refresh tokens (`token_type_hint` optional). Revoking a refresh token revokes its family.
- Transient failures (database, cache) on `/oauth/token`, `/oauth/revoke` or MCP requests with a valid token answer `503 temporarily_unavailable` with `Retry-After`, never `401`/`invalid_grant`, so MCP clients keep their credentials.

## Write scope

- `mcp:write` is opt-in. Default remains `mcp:read` (least privilege). Requesting `mcp:write` implies `mcp:read`. The consent screen (ui-login) states clearly when write access is requested.
- Both metadata documents publish `scopes_supported: ["mcp:read", "mcp:write"]`; the authorization server also publishes `grant_types_supported: ["authorization_code", "refresh_token"]`.
- The granted scopes reach the MCP module in the request attribute `oauth_scopes`. Write tools in api-platform-mcp require `mcp:write` there.

## Organization selection on consent (ui-login#85, item 2 of api-platform-mcp#284)

- `GET /oauth/authorize/companies?resource=<resource>` (signed-in user) lists the organizations the consent screen may offer: `{companies: [{id, name, alias, document}]}`. The tenant database comes from `resource`, like the decision. The list mirrors the MCP operable scope: only companies the user is directly linked to, and only the tenant company for `/mcp/{tenant.domain}`.
- `POST /oauth/authorize` with `decision=approve` accepts `company_ids` (the ticked ids). Each id must be in that list, and the list must not be empty. Anything else answers `400 invalid_request`: the server never drops or widens a selection.
- The selection becomes the signed `companies` claim of the authorization code, the access token and every refresh token of the family, so it survives rotation without a schema change. On `/mcp` the listener exposes it as the request attribute `oauth_company_ids`, and api-platform-mcp intersects the company scope with it.
- A grant without `company_ids` (a consent screen older than this API) keeps the legacy scope, already locked to the tenant by api-platform-mcp#285.
