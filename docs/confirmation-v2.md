# User confirmation v2 (1.3.0): standing grants + signed runtime

Spec: `CONFIRMATION-FLOW-SPEC.md` §10–§18 (same wire contract as AI Connect for XenForo 1.2.93).
Code: `includes/core/class-grant-policy.php`, `class-runtime-signature.php`, `class-confirmation.php`,
`includes/user/class-confirmation-page.php`, `includes/admin/class-grant-settings.php`.
Tests: `tests/confirmation-v2-regression.php` (WP-CLI), `tests/confirmation-flow.php` (v1).

## What a signed runtime (goldnat) must sign for a WordPress site

Headers `X-Servio-Runtime: goldnat`, `-Kid`, `-Ts`, `-Nonce`, `-Sig` = base64url(Ed25519 over)

```
servio-runtime-v1 \n METHOD \n host \n path?query \n ts \n nonce \n sha256_hex(body) \n sha256_hex(Authorization)
```

| Part | What this site compares with |
|---|---|
| METHOD | `REQUEST_METHOD`, upper case |
| host | the `Host` header it receives, **or** the host[:port] of *Site Address* / *WordPress Address* (Settings › General), lower case. `X-Forwarded-Host` is never read. A reverse proxy that changes `Host` is therefore fine as long as the public address is the configured site address. |
| path?query | `REQUEST_URI` exactly as received, with the site's folder and the query string, e.g. `/blog/api/aiconnect-tools?name=wordpress.deletePost`, `/blog/wp-json/goldt-webmcp-bridge/v1/grants`, or with plain permalinks `/blog/index.php?rest_route=/goldt-webmcp-bridge/v1/grants`. When a proxy strips the folder, folder + URI is accepted too. Sign the URL string you pass to the HTTP client — the URLs in the manifest (`usage.tools_endpoint`, `confirmation.grants.*`, `status_url`) are the ones to call. |
| body | the raw request bytes (`""` for GET). On `/api/aiconnect-tools` the raw POST body, not the parsed arguments. |
| Authorization | the header value as PHP receives it: `HTTP_AUTHORIZATION`, then `REDIRECT_HTTP_AUTHORIZATION`, then `apache_request_headers()` — the same order the Bearer check uses. |

Checks: runtime listed in *Trusted AI apps* and known · kid known (pinned key `d441e5ef4fe2046d`, refreshed from the
constant URL `https://goldnat.ai/api/servio/runtime-keys.json` with `wp_safe_remote_get`, no redirect, 10 s, 64 KiB,
cached 24 h, an unknown kid looks once per 10 min) · `|now − ts| ≤ 300` · nonce unseen for 10 min (table
`{prefix}goldtwmcp_runtime_nonces`, only a hash) · signature valid.

A missing signature = a generic call (link flow). An invalid one is handled as unsigned and leaves one line in the ring
log shown on *Goldnat AI Connect › AI permissions* (reason + the canonical parts the site used; never a token, secret,
signature or nonce).

**Hosts that strip the Authorization header.** Bearer calls fail there with or without a signature (401). The fix is the
rule WordPress itself writes to `.htaccess` since 5.6: `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]`
(or `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`; CGI/FastCGI: `CGIPassAuth On`). Nothing else is needed for
the signature: it is checked against whatever value the Bearer check itself reads.

**Verification is lazy:** only calls to a tool that needs confirmation and the grants API are verified (one nonce row
each); read tools cost nothing.

## Effects of a valid signature

- 202 carries `X-Servio-Confirm-Secret` (+ `inline_approval: true` in the body, `Cache-Control: no-store`).
- Re-send the same call + `confirmation_id` with `X-Servio-Confirm-Secret`, `X-Servio-Confirm-Decision: approve|reject`,
  optional `X-Servio-Remember: scope=tool|category; duration=1h|today|conversation|permanent` → 200 / 410 / 403 / 409 as
  in the spec; a new grant token only in `X-Servio-Grant` (+ `X-Servio-Grant-Expires`).
- `X-Servio-Grant` is honoured only on signed calls. `X-Servio-Grant-Status`: `invalid | unsigned | other_client |
  revoked | expired | not_covering | off | refused:<reason>`. **WordPress difference:** a permanent grant paused by the
  site owner ("until removed" switched off) answers `off` (keep the token — it works again when switched back on).
- `POST/GET {exchange_url}`, `POST {revoke_url}`: signed calls only (unsigned → 403 `client_not_trusted`).
- The user sees "goldnat (goldnat.ai)" on the pages and in the notice, whatever the token's client id.

## Site side

- Capability `goldtwmcp_standing_grant`, held by the roles chosen on the settings page (option
  `goldtwmcp_grants_roles`, default `administrator`); checked when a grant is created **and on every use**.
- Options: `goldtwmcp_grants_enabled` (1), `goldtwmcp_grants_kill_switch` (0), `goldtwmcp_grants_category` (1),
  `goldtwmcp_grants_permanent` (1), `goldtwmcp_grants_never` (list), `goldtwmcp_grants_email` (0),
  `goldtwmcp_trusted_runtimes` (`goldnat`).
- "Today" ends at 23:59:59 in the **site's** time zone (WordPress has no per-user time zone).
- Notification of a new grant: WordPress has no alert centre, so the user gets a notice on every dashboard screen and an
  admin-bar item until they open *My AI apps' permissions*; e-mail only when the site owner switches it on.
- User pages (any role): `wp-admin/admin.php?page=goldtwmcp-ai-actions` (waiting requests), `&view=permissions`,
  `&view=grant-request`. Decisions are POST + nonce in the user's own cookie session; a request with an Authorization
  header is refused.
- Grant request: `client_id` = the user's connection (any registered client); the one-time code only travels to a
  redirect URI registered for the runtime's own OAuth client (`goldnat-master`: `https://goldnat.ai/oauth/callback`),
  exact match, never a redirect on an invalid request.
- Test keys: filter `goldtwmcp_runtime_test_keys`, applied **only under WP-CLI** (`WP_CLI` + CLI SAPI), key ids
  `test-…`. A web request can never enable one.
