# 47 — M7 security review of the public surface (A5)

Reviewed 2026-12-14 on `main` f8438e6 with `laravel-security-checklist`: sign-in, session, CSRF, rate limits, uploads (Excel, logo), exports, HTTP headers, cookies, error answers, logs, dependencies, the server compose file and nginx. Findings marked *proven* were reproduced on a local copy of the server set-up (PHP-FPM and nginx with the configuration of `compose.server.yaml`) or a production web build, never on the office server. Fixes decided in D-159: PR-1 is #148, PR-2 `chore/hardening-2`. Limits are settings (`EORA_IMPORT_MAX_ROWS`, `EORA_EXPORT_MAX_OPEN`, `EORA_REQUESTS_PER_MINUTE`).

| # | Severity | Finding | Fix | PR |
|---|---|---|---|---|
| M1 | Medium | Open redirect after sign-in, *proven*: `next=/%09/evil.example` passed `safeNext()`, because browsers drop tabs and line breaks from an address | Read the address as the browser does and follow it only on this site | 1 |
| M2 | Medium | Forgot password waits 400 ms also for refused requests, *proven*: 40 senders kept all eight PHP workers busy and every request took about 2 s | Over the limit per IP: 429 at once; every limit per IP counts an IPv6 client by its /64 network | 1 |
| M3 | Medium | No security headers on pages or API, *proven*: EORA could be framed by another site | `frame-ancestors 'none'`, `X-Frame-Options`, `nosniff`, `Referrer-Policy`, `Permissions-Policy`, HSTS on the server | 1 |
| M4 | Medium | Signed-in users have no limit on heavy work, *proven* for imports: a 7.3 MB file with 1.5 million rows passed the upload check; imports and exports share one worker | 20,000 rows per import, 5 open exports per user in a tenant, 600 requests a minute per user | 2 |
| L1 | Low | A failed query logged its values (a reset token, a password hash), *proven* | Bound values are masked in every database exception (log, `failed_jobs`, consoles); the log also drops PostgreSQL's DETAIL. A failed job may still keep a DETAIL line in the database | 1 |
| L2 | Low | An e-mail sent as a list made the sign-in answer 500, *proven* | 422 | 1 |
| L3 | Low | Laravel's default CORS answered `Access-Control-Allow-Origin: *`, *proven*; without cookies, so little to read | No CORS headers at all | 1 |
| L4 | Low | Docker keeps container logs without a limit | Rotate: 5 files of 10 MB per container | 2 |
| L5 | Low | `zod` below 4.6.6 has an advisory (GHSA-mrhx-c7xc-m3w5; here it only checks what a user types in their own browser), and CI did not audit the web packages | `zod` 4.6.6, `pnpm audit --prod` in CI | 1 |
| L6 | Low | `/api/v1/health/ready` is public and asks the database and Redis on every call | Closed in nginx; monitoring uses `/api/v1/health` | 2 |

**Found in order:** session cookie (`__Host-`, Secure, HttpOnly, SameSite=Lax) and its lifetimes, CSRF on every write from the app's origin, sign-in limits and lockout, uniform answers for unknown accounts, tokens of e-mailed links in the fragment, error answers without details in production, no API documentation or debug route on the server, workbook checks (type, size, macros, external links), formula escaping in exports, logo decoding to plain pixels, signed export links bound to the session and to current permissions, client IP from Cloudflare only, no published port except `127.0.0.1`, encrypted backups, Composer audit.

**Not reviewed:** the Cloudflare and Hostinger accounts, Windows on the office PC, and tenant isolation (covered by the suite, not attacked again). This is no full penetration test.

**Deferred:** a content security policy for scripts. Next.js needs a nonce per request for it, which makes every page dynamic.
