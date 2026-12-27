# Contributing to Recall

Start with the [local setup](README.md#run-locally) and [test guide](docs/DEVELOPMENT.md). Use synthetic study data. Keep secrets, live infrastructure details, logs, exports and real cards out of commits, issues and pull requests.

Submit focused pull requests in English. Describe the affected deployment modes, the behavior you tested and any migration, export or rollback implications. Run `./bin/test` for unit, PostgreSQL and HTTP coverage. For template changes, check mobile layouts and keyboard navigation.

Keep the default installation usable without accounts at external providers. See the [architecture](docs/ARCHITECTURE.md#shared-code-and-deployment-boundaries) and [release plan](docs/ROADMAP.md) before adding hosted functionality.

Submit only work you have the right to contribute under the [MIT license](LICENSE). Identify third-party code and retain its license and attribution.
