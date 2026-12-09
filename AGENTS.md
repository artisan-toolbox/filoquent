# Filoquent

This repository is a Laravel package. Keep the package focused, idiomatic, and easy for Laravel developers to install, test, and maintain.

## Package Conventions

- Use Laravel-native package APIs and the existing service provider shape before adding abstractions.
- Keep package names, namespaces, Composer metadata, publish tags, documentation, and examples aligned with `artisan-toolbox/filoquent`.
- Add only the files and dependencies needed for the package behavior being implemented.
- Prefer explicit Laravel package code over helper abstractions unless the extension point is real.
- Keep tests focused on observable package behavior through public APIs, service provider wiring, commands, routes, published resources, and documentation promises.

## Quick Commands

- Full validation: `composer test`
- Formatting check: `composer lint:check`
- Static analysis: `composer analyse`
- Maintainer static analysis: `php vendor/bin/maintainer quality:check --tool=phpstan --no-interaction`
- Pest tests: `composer test:unit`
- Workbench build: `composer build`
- Workbench server: `composer serve`

## Local Skills

- `package-scaffold`: use when adding package capabilities or wiring them through the service provider, including commands, migrations, routes, config, views, translations, assets, middleware, publish tags, workbench files, and console-only behavior.
- `package-testing`: use when adding or changing package tests with Pest 4/5 and Orchestra Testbench.
- `package-release`: use when preparing changelog, release notes, tags, or GitHub release workflow changes.
- `package-compatibility`: use when reviewing code, dependencies, or CI against the PHP and Laravel support matrix.
- `package-generate-skill`: use when updating the bundled Boost skill from the package implementation, README, and examples.

## Shared contributor standards

- Use `atb-package-development` for package implementation and `atb-documentation` for public guides, README content, and changelogs. The installed standards version is recorded in `.ai/standards.lock.json`.
- Run `node .ai/sync.mjs --check` before completing a change. Update generated `.ai` and `.agents` files only through the synchronizer documented in `https://atb.dev.br/docs/project/documentation-policy` and the workspace `docs/documentation/agent-standards.md` guide.
- Keep package consumer guidance in `resources/boost/skills/filoquent-development/SKILL.md`. It must describe implemented public APIs, not the intended future file-handling API.

## Identity and release status

- `ArtisanToolbox\Filoquent\Filoquent` owns `VERSION` and implements Maintainer's `Versionable` and `WithReadmeHead` contracts. After changing `readmeHead()`, run `php vendor/bin/maintainer readme:update --no-interaction`.
- The published beta identifier remains in `Filoquent::VERSION`. Label passive maintenance as development source until it is released. Do not add a fixed Composer `version` or fabricate a release tag.
- Preserve AsFile casts, the HasFiloquent lifecycle trait, immutable assets, middleware variants, and historical paths. Writes publish files before owner JSON and require no maintenance tables for ordinary uploads. Preserve historical owner JSON and file paths when preparing existing records for collection.
- Own the SVG artwork in `logo/` and keep the matching copies in the central documentation application synchronized.
- The declared compatibility is PHP ^8.5 and Laravel 13. Preserve Linux, Windows, lowest, and stable CI lanes within those constraints. Run the complete database behavior suite on SQLite, MySQL 8.4, and PostgreSQL 18 in both dependency lanes. Preserve SQLite on Ubuntu and Windows and isolated database services in the MySQL and PostgreSQL jobs. SQLite-specific fixtures must select SQLite explicitly rather than being reported as native engine coverage.
- Keep the shared PHPStan profile in `phpstan.neon.dist`; `phpstan.neon` includes that profile. Analyze source, configuration, and tests. The Composer extension installer registers Larastan, Carbon, and the Pest 5 PHPStan adapter, so do not include those extensions manually. Keep `configDirectories` pointed at this package's `config` directory when Larastan uses Testbench.
- Preserve the shared `phpstan-platform.php` include. Windows analysis uses one process because Larastan boots the same Testbench skeleton in each worker. Other systems keep PHPStan's default parallelism. Do not replace this with skipped analysis or reduced rules.

## Passive maintenance contracts

- Derive managed scope from discovered file declarations, physical writer routes, disk roots, and explicit historical aliases. On uncertainty, preserve data. Only an authenticated exact object can enter quarantine. Verify its absence on 30 consecutive UTC dates and require 30 full elapsed days, a guarded final writer lookup, and an identity-checked delete. Keep soft-deleted references live. Publish new immutable generations.
- Keep discovery, due verification, pruning, and reverse asset health bounded independently. Schedule native S3 listing by UUID range and save progress only after completing a page. Preserve logs without storage credentials, signatures, or signed URLs. Use signed local ownership evidence in exclusive roots. Use general-purpose S3 for large datasets.
- Keep quarantine and assetless reports separate. Acknowledging a missing asset affects diagnostics for that exact occurrence. Require the declared `viewFiloquent` gate outside `local` for every dashboard route. Send aggregate summaries only on opt-in runs with configured recipients.

## Native database test isolation

- `FILOQUENT_TEST_DATABASE_DRIVER` selects `sqlite`, `mysql`, or `pgsql`; SQLite remains the default. Native engines require explicit test-only connection settings and a `filoquent_` base database name. Do not silently fall back to SQLite after a requested native connection fails.
- Use disposable SQL endpoints whose credentials can create and drop databases. Each PHP worker owns a randomly named database. Reset only that owned database between tests and drop only that owned database at shutdown. Never accept an application database or shared service as a test fixture.
- Run the full native-engine Pest suites with two parallel processes, not only a lifecycle group. Preserve all quality checks and fail CI for a failed engine or dependency lane. Intrinsic SQLite fixtures remain explicit and documented.
