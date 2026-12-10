# OnWebs Mail internal API (v1)

This is the API for a hosting panel or other trusted local services. Every mail change made in the UI and through this API goes through one service, `app/src/MailApi.php`, so both enforce the same tenant scope, limits, audit log and side effects. Postfix and Dovecot read the same DB live.

## Transport and authentication
- **Base URL:** `http://127.0.0.1:8787/api/v1`. It listens on localhost only (nginx `/etc/nginx/sites-available/onwebs-mail-api`). The public vhost answers 404 for `/api`.
- **Token:** `Authorization: Bearer $(cat /etc/onwebs-mail/api/onwebs-panel.token)`. The file is root:onwebs-panel, mode 0640. The webmail user and site users cannot read it; the DB stores only the sha256 hash.
  - Rotate: `onwebs-mail-api-token onwebs-panel onwebs-panel super` (run as root; replaces the file atomically).
  - A token restricted to fixed domains: `onwebs-mail-api-token <name> <group> domains example.com,example.org`.
- **`X-OnWebs-Scope`** is required on every call. Scope is always explicit and never implied.
  - `super`: owner panel, acts on the whole server.
  - `domain:example.com,example.org`: client panel, acts as domain admin of exactly these domains. Any other domain returns 403, and an unknown one returns 404.
- **`X-OnWebs-Actor: panel:<linux-user-or-client-id>`** is optional. It is written to the audit log as `api:<token-name>/<value>`.
- **Body and replies:** request bodies are JSON. Success is `{"ok":true,...}` with status 200 or 201. Errors are `{"ok":false,"error":"<code>","message":"<Persian text, show it to the user>"}`.
  - 400 codes: `bad_input`, `bad_domain`, `bad_local`, `bad_email`, `weak_password`, `confirm`, `bad_scope`, `bad_json`
  - 401: `unauthorized`
  - 403: `forbidden`
  - 404: `not_found`
  - 409 codes: `exists`, `limit`, `quota`, `self`, `last_super`, `inactive`
- **Path parameters:** `{d}` is the domain name (or numeric id), `{email}` a full mailbox address, `{source}` a full alias address, `{username}` the admin's username. URL-encode them.

## Endpoints
| Method and path | Scope | Body | Returns |
|---|---|---|---|
| GET `/whoami` | any | | `scope`, `domains[]`, `actor` |
| GET `/domains` | any (domain scope sees only its own) | | `domains[]` (see the domain object below) |
| POST `/domains` | super | `name`, `max_mailboxes`, `max_quota_mb`, `max_aliases`, `default_quota_mb`, `note` (0 = unlimited) | 201 `id`, `name`, `dkim_ok` (also creates the DKIM key and maildir) |
| GET `/domains/{d}` | any | | `domain` |
| PATCH `/domains/{d}` | super | any of the limits, `note`, `active` (bool) | `domain` (409 `limit` if the new limit is below current use) |
| DELETE `/domains/{d}` | super | `{"confirm":"<domain name>"}` | `deleted_mailboxes` (mail is kept 30 days on disk) |
| GET `/domains/{d}/dns` | any | | `records[]`: `type`, `host`, `value`, `priority?`, `note` (MX, SPF, DMARC, DKIM, autoconfig, webmail) |
| POST `/domains/{d}/dkim` | super | | `dkim_ok` |
| POST `/domains/{d}/usage` | any | | refreshes disk usage now (a timer also runs every 10 min); returns `domain` |
| GET `/domains/{d}/log?limit=200` | any | | `log[]`: `created_at`, `actor`, `role`, `action`, `target`, `ip` |
| GET `/domains/{d}/mailboxes` | any | | `mailboxes[]` |
| POST `/domains/{d}/mailboxes` | any | `local`, `name?`, `quota_mb?` (default is the domain default), `password?` | 201 `email`, `password` (generated and returned **once** when you send none; otherwise null) |
| GET `/mailboxes/{email}` | any | | `mailbox` plus `forward`: {`to[]`, `keep_copy`, `active`} and `vacation`: {`active`, `subject`, `body`, `start`, `end`} |
| PATCH `/mailboxes/{email}` | any | `name?`, `quota_mb?`, `active?` | `mailbox` (disabling also logs the user out everywhere) |
| DELETE `/mailboxes/{email}` | any | | `deleted` |
| POST `/mailboxes/{email}/password` | any | `password?` | `password` (generated when empty, else null); open sessions are logged out |
| PUT `/mailboxes/{email}/forward` | any | `to[]`, `keep_copy` (default true); `to: []` turns forwarding off | `mailbox` |
| PUT `/mailboxes/{email}/vacation` | any | `active` (bool), `subject`, `body`, `start?`, `end?` (YYYY-MM-DD, Gregorian) | `mailbox` |
| GET `/domains/{d}/aliases` | any | | `aliases[]`: `id`, `source`, `to[]`, `active`, `mailbox_forward` |
| POST `/domains/{d}/aliases` | any | `local`, `to[]` (destinations may be external) | 201 `source` |
| PATCH `/aliases/{source}` | any | `to[]`, `active` | `updated` |
| DELETE `/aliases/{source}` | any | | `deleted` |
| GET `/domains/{d}/admins` | any | | `admins[]`: `id`, `username`, `role`, `name`, `active`, `last_login_at` |
| POST `/domains/{d}/admins` | any (own domain) | `username`, `name?`, `password?` | 201 `username`, `password` (once) |
| POST `/admins/{username}/password` | super | | `password` (new, generated) |
| PATCH `/admins/{username}` | super | `active` (bool) | `active` |
| DELETE `/admins/{username}` | super | | `deleted` |
| POST `/sso` | any (target must be in scope) | `username` (a **domain** admin) | `url` (one-time, 60 s), `expires_in` |

**Objects:**
- **Domain:** `id`, `name`, `active`, `limits` {`max_mailboxes`, `max_quota_mb`, `max_aliases`, `default_quota_mb`}, `note`, `usage` {`mailboxes`, `allocated_mb`, `aliases`, `admins`, `used_bytes`, `unlimited`}.
- **Mailbox:** `id`, `email`, `local`, `name`, `quota_mb` (0 = unlimited), `used_bytes`, `active`, `vacation_active`, `last_login_at`, `created_at`.

## Accepted field-name variants (for the hosting panel)
- **Mailbox create:** `local` or `local_part`. A full address on the same domain is also accepted.
- **Forward:** `to` or `destinations`, as an array or a comma-separated string.
- **Alias create and update:** `local` or `source` (a full address is fine), plus `to`, `destinations` or `destination` (array or comma-separated string).
- **Domain object:** has flat `max_mailboxes`, `max_quota_mb`, `max_aliases` and `default_quota_mb` alongside `limits`.
- **DNS records:** carry both `host` and `name`.
- **Mailbox:** usage is `used_bytes`, and the forward is the object `forward` {`to`, `keep_copy`, `active`}.

## Rules the API enforces (same as the UI)
- **Quota is allocation-based:** the sum of the mailbox `quota_mb` values must stay at or below the domain's `max_quota_mb`. In a domain with a cap, a mailbox cannot be unlimited. Dovecot enforces each mailbox's quota, and Postfix rejects over-quota mail with 552.
- **`max_aliases`** counts only standalone forwarders. A mailbox's own forward does not count.
- **Domain scope** can manage mailboxes, aliases, forwards, auto-replies and DNS view, and can create domain admins and issue SSO links for its own domain. Only super can create or delete domains, change limits, or reset, disable or delete admins.
- **Passwords:** a generated password is returned once and is never stored in clear. Pass your own `password` only if it is strong (at least 10 characters with a mix).

## Account and role model for reuse
- MariaDB `onwebs_mail.admins` holds two roles: `super` (owner) and `domain` (one domain_id). Mailbox users live in `mailboxes`. The hosting panel can keep its own client accounts and map each client to its domain list.
  - Put that list in `X-OnWebs-Scope: domain:...` on every call.
  - Hand the client into the mail admin UI with `POST /sso` and redirect to the returned `url`.
- The panel does not need DB credentials or root.
- Mailbox users read mail at https://<WEBMAIL_HOST> with their own address and password. There is no SSO into webmail, because it needs the IMAP password.

## Mail client auto-setup
Thunderbird and Outlook set themselves up from `autoconfig.<domain>` and `autodiscover.<domain>`. Point those names (A, or CNAME to <MAIL_HOST>) at <SERVER_IP>. They are served by the webmail vhost on ports 80 and 443. At DNS cutover, get certificates for autoconfig.<domain> and autodiscover.<domain>.

## Example
```bash
T=$(cat /etc/onwebs-mail/api/onwebs-panel.token)
curl -s -H "Authorization: Bearer $T" -H "X-OnWebs-Scope: domain:client.example.com" -H "X-OnWebs-Actor: panel:client1" \
     -H 'Content-Type: application/json' -d '{"local":"info","quota_mb":1024}' \
     http://127.0.0.1:8787/api/v1/domains/client.example.com/mailboxes
```
Before this works, the owner must add client.example.com as a domain (super scope `POST /domains`, or the mail admin UI).

## Tests
- `python3 tests/api_test.py` (creates and deletes apitest-a/b.example.test)
- `python3 tests/e2e.py`
