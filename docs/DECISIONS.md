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

UUIDv7 IDs make exports stable. Current state supports indexed due queries. Immutable review rows and explicit resets allow validation without event sourcing. Permanent deletion is an intentional exception. JSON exports support portability. PostgreSQL dumps preserve identity as well. The project is MIT licensed and can stay in a private repository.
