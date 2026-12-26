# Roadmap

Implemented in the repository

- M0–M2. MIT license, Symfony, FrankenPHP, PostgreSQL migrations, owner provisioning, private login, TOTP and recovery.
- M3–M5. Manual creation, FSRS-6 reference checks and atomic multi-device review.
- M6. Compose configuration, Coolify instructions, backup utility and recovery procedure.
- M7–M10. Hierarchy, editing, search, tags, Markdown and code highlighting, suspension, archival, reset, deletion, JSON v1 and statistics.
- M11. Responsive layouts, keyboard and touch interactions, local assets, themes, rate limits and integration tests.
- Card diagrams, private image attachments and JSON v2 with v1 restore support.

Before daily production use

- Build the production Dockerfile on the target architecture. Verify HTTPS, forwarded headers, the chosen access policy and private database connectivity in Coolify.
- Run the acceptance scenario on a real MacBook, iPhone and Android tablet. Check screen-reader behavior, focus, performance and a longer session.
- Schedule encrypted off-host backups and perform a restore on the actual host setup. Repeat quarterly. Check dependency advisories and apply supported patches.

Future evaluation only

PWA and offline study, Anki exchange, personalized FSRS optimization, audio cards, cloze deletion, advanced analytics, undo, content revisions, public API, multiple users, commercial distribution and public open-source releases. The source already has an MIT license. Publication is a separate decision.
