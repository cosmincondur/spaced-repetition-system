# Architecture

One Symfony 8.2 monolith serves HTML through FrankenPHP in classic mode. PostgreSQL 18 is the only persistent service. Every browser reads the same queue on demand. A device can continue after another device submits an answer. Open tabs refresh on navigation or submission. No background sync is needed.

## Request path

1. Coolify terminates TLS and forwards to Caddy on 8080. Caddy serves local static assets and sends other requests to public/index.php.
2. The Symfony firewall accepts a form password and requires Scheb TOTP or a one-use recovery code. Full authentication gates learning data. RequestPolicy adds a separate second-factor rate limit and response headers.
3. Controllers validate request fields and CSRF tokens, delegate mutations and render Twig. Native details elements reveal answers without a round trip. Stimulus adds keyboard controls, local highlighting and theme selection. Turbo handles navigation. Form successes redirect with 303.
4. Decks and Cards manage the library. ReviewQueue selects eligible cards, previews intervals and commits one rating at a time. The scheduler has no database, clock service or HTTP dependency. CollectionArchive validates imports and reads a repeatable snapshot for exports.
5. Doctrine ORM maps the owner for Symfony Security. Doctrine DBAL runs explicit parameterized SQL for the learning data, including tree traversal, locking, windows and aggregates. Doctrine migrations own the entire schema. Never apply ORM schema updates or accept generated drops of DBAL tables.

## State and failure boundaries

The database allows one owner. TotpVault decrypts the authenticator seed when Doctrine loads the owner. The session excludes the decrypted seed, recovery codes and password hash. Maintain one app replica because throttles and replay caches are local. A private volume persists sessions across container replacements. Long-lived browser cookies require HTTPS, completed 2FA and explicit consent. The server enforces the deadline stored at verification.

A rating locks the single owner's quota using a transaction-level PostgreSQL advisory lock, then locks the card and schedule. It rejects duplicates, obsolete revisions, future cards and ineligible cards. Review insertion and schedule replacement commit together. A lost HTTP response can be retried without advancing twice. The revision also advances on edits and suspension. A stale card cannot grade the newly edited text.

All data stays on the server except pages and downloads requested by the owner. Only the theme choice is kept in localStorage. Markdown strips raw HTML, disallows unsafe protocols and never fetches a source. The CSP restricts runtime resources to the application origin. The application stores questions as plaintext in PostgreSQL. Use host storage encryption and encrypted backups.
