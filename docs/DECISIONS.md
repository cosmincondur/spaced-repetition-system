# Decisions

## 001 · Symfony monolith on FrankenPHP

PHP 8.6 and Symfony 8.2 provide current language and framework features. Track Symfony support and upgrade before July 2027. Symfony 7.4 LTS would reduce update frequency. Classic execution gives each request a fresh lifecycle. Consider worker mode only after measuring bootstrap costs and checking state reset. PostgreSQL 18 provides transactions, recursive CTEs and JSONB with an established maintenance branch.

## 002 · HTML first

Twig, AssetMapper, UX Turbo and Stimulus provide a small browser layer without a separate API. npm supplies version-locked local assets and the Tailwind CLI during the build. The Node stage is discarded. This adds a build tool, avoids external imports at runtime and supports local highlighting. Online access is required.

## 003 · FSRS-6 behind SchedulerInterface

Leitner boxes lack a retention model. SM-2 requires adapting the original six ratings. FSRS matches the four buttons, uses elapsed time and supports future tuning. Both ChristianHoenes/php-fsrs v0.1.0 and phil/spaced-repetition 0.1.0-alpha have test suites. We chose the smaller [Hoenes adapter dependency](https://github.com/ChristianHoenes/php-fsrs/tree/v0.1.0) for its explicit py-fsrs reference fixtures, time injection and pure API.

The early-stage MIT port is pinned to commit edb5bebc2031b3fa47e8b4e69b60984c29f0ca04 using a Composer package repository. Composer checks the pinned archive against its recorded SHA-1 dist checksum. If GitHub regenerates the ZIP, verify its source against the pinned commit before updating the checksum and lock file. Its Git archive excludes upstream tests. The checked-out source suite passed 33 tests with a PHP 8.6 warning on formatting deliberately invalid NaN input. The alternative passed 215 tests. SchedulingTest protects a reference sequence locally. Recheck parity, licensing, history compatibility and the recorded configuration before upgrading. Keep copies of dependency artifacts for disaster recovery.

## 004 · Single owner and explicit SQL

One owner simplifies authorization. Credentials are mapped by Doctrine ORM. Explicit DBAL queries and constraints keep the schedule, quota and historical records atomic. This ties persistence to PostgreSQL. Adding users would require an ownership migration and authorization checks on every query. A single additional account is unsafe under the current model.

## 005 · History and portability

UUIDv7 IDs make exports stable. Current state supports indexed due queries. Immutable review rows and explicit resets allow validation without event sourcing. Permanent deletion is an intentional exception. JSON exports support portability. PostgreSQL dumps preserve identity as well. The initial release used MIT. Decision 007 records the subsequent licensing change.

## 006 · Shared source and separate deployments

Recall will use one repository and shared release artifacts for self-hosted and hosted use. Deployment configuration selects the mode before startup. Self-hosted remains the default. It keeps private owner provisioning, support for image attachments and no commercial card limit. It runs without a Stripe account, email service or account inactivity policy. Hosted deployments add public accounts and optional subscriptions. The deployment controls when registration and billing open, and new image uploads are disabled on the hosted service.

Each instance has its own hostname, database and database credentials, session storage, runtime secrets and backup set. Host-only session cookies protect the separation between hostnames. The instances can share a host and reverse proxy where capacity and access controls allow. Hosted accounts share the hosted database with application-level ownership checks, Symfony Security voters and PostgreSQL row-level security. The single-owner constraints and current safety model in decision 004 apply to the existing release until the hosted migration is implemented and tested.

Move the existing personal instance to its own hostname before routing the public hostname to the hosted service. Back up the personal database, preserve its two-factor configuration and verify the owner's sign-in, collection, images, review history and export. Start the hosted database empty and verify that its service credentials cannot read or modify the personal database. Document and rehearse the rollback for routing and database changes before opening registration.

## 007 · Public source and commercial hosting

Publish Recall in one public repository under [AGPL-3.0-only](../LICENSE). Earlier MIT grants remain valid. Keep the application code for both modes public, including hosted account management and billing integrations. Charge for operating the managed service. Use the same release artifacts for personal and managed deployments.

Keep live infrastructure inventories, provider configuration values, signing keys, credentials, personal data and backups outside the public tree and release images. Publish reusable deployment examples, build scripts and the [corresponding source](DEPLOYMENT.md#source-availability) for the deployed version.
