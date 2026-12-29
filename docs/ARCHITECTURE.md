# Architecture

One Symfony 8.2 monolith serves HTML through FrankenPHP in classic mode. PostgreSQL 18 stores the collection and owner credentials. A separate local volume stores sessions. Every browser reads the same queue on demand. A device can continue after another device submits an answer. Open tabs refresh on navigation or submission. No background sync is needed.

## Request path

1. Coolify terminates TLS and forwards to FrankenPHP on 8080. Its embedded Caddy server serves local static assets and sends other requests to public/index.php.
2. The Symfony firewall accepts a form password and requires Scheb TOTP or a one-use recovery code. Full authentication gates learning data. Only the password form uses Symfony's stateless same-origin CSRF check so a direct anonymous visit to /login needs no session. Other forms keep session tokens. RequestPolicy limits /2fa/check to eight requests per IP per minute. A second sliding window allows ten attempts per minute per owner across IPs and sessions, after the password and CSRF checks and before TOTP or recovery code verification. Local file locks serialize counter updates. Symfony's own login throttling can reject requests earlier.
3. Controllers validate request fields and CSRF tokens, delegate mutations and render Twig. Native details elements reveal answers without a round trip. Stimulus adds keyboard controls, local highlighting and theme selection. Turbo handles navigation. Form successes redirect with 303.
4. Decks and Cards manage the library. Selectors read deck IDs and paths. Only the deck overview aggregates card totals. ReviewQueue selects eligible cards, previews intervals and commits one rating at a time. The scheduler has no database, clock service or HTTP dependency. CollectionArchive validates imports and reads a repeatable snapshot for exports.
5. Doctrine ORM maps the owner for Symfony Security. Doctrine DBAL runs explicit parameterized SQL for the learning data, including tree traversal, locking, windows and aggregates. Doctrine migrations own the entire schema. Never apply ORM schema updates or accept generated drops of DBAL tables.

## State and failure boundaries

The database allows one owner. Doctrine attaches a loader to the owner. TotpVault decrypts the seed only when Scheb requests the TOTP configuration, so the owner command can replace inaccessible credentials. The session excludes the decrypted seed, recovery codes and password hash. Maintain one app replica because sessions, throttles and replay caches are local. Compose preserves session files across app recreation on the same host.

Only a completed second factor makes the rotated session cookie persistent. The cookie and the server-side session have the same fixed 30-day deadline. Symfony checks credentials on subsequent requests and invalidates the session on logout. The 300-second timeout for pending second factors still applies. Session file cleanup runs independently of the server-side deadline.

A rating takes the collection's transaction-level advisory lock, then locks the card and schedule. It rejects duplicates, obsolete revisions, future cards and ineligible cards. Review insertion and schedule replacement commit together. A lost HTTP response can be retried without advancing twice. The revision also advances on edits and suspension. A stale card cannot grade the newly edited text.

All data stays on the server except pages and downloads requested by the owner. Only the theme choice is kept in localStorage. Markdown strips raw HTML, disallows unsafe protocols and never fetches a source. The CSP restricts runtime resources to the application origin. The application stores questions as plaintext in PostgreSQL. Use host storage encryption and encrypted backups.

## Shared code and deployment boundaries

Keep one Symfony application and one release history. The current namespaces already group most behavior by feature. Keep those modules together as the hosted service takes shape.

| Responsibility | Location and constraints |
| --- | --- |
| Domain | `src/Scheduling` contains pure PHP scheduling. Both modes use the same rules and reference tests. |
| Application | `src/Library`, `src/Review` and `src/Portability` share collection operations. Controllers resolve resources inside the authenticated collection and run voters for direct access. |
| Infrastructure | Use Symfony configuration, Doctrine and migrations for persistence. Keep provider clients outside scheduling and review transactions. |
| Self-hosted | Keep CLI owner provisioning in `src/Command`. Restrict future owner-specific wiring to `src/SelfHosted`. |
| Hosted | `src/Hosted` contains account flows, email retries, retirement, plan quotas and Stripe adapters. Each public capability is controlled by hosted runtime configuration. |

The deployment mode is read from the application process. Hosted requests require a separate database, a restricted runtime role and an exact HTTPS origin. The health endpoint can serve a fresh installation before the [Post-deployment migration](DEPLOYMENT.md#coolify-post-deployment). Other requests require the collection tables, row security and runtime permissions. A transaction-local PostgreSQL setting carries the authenticated account into collection SQL and row security. Streamed exports establish their own read-only scope. Composite keys scope collection IDs to the account, so two accounts can restore the same archive independently. Subscription state controls new card allocation. Access to an existing collection follows account ownership. See [the rollout plan](ROADMAP.md#hosted-rollout).
