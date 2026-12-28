# Changelog

## [1.0.0] - 2026-12-28

### Features

- **Localize the maintenance dashboard and add verified file links** (`56f9018`)
  The maintenance dashboard now follows Laravel’s locale and fallback settings, ships English, Spanish, and Brazilian Portuguese translations, and sets the HTML language tag. Both reports localize their controls, accessibility labels, empty states, counts, and acknowledgement messages. They show filtered totals alongside the current page counts and support page sizes of 10, 25, 50, or 100, with 25 as the default. Pagination retains the active filters and page size, keeps each report’s cursor independent, and rejects invalid page sizes with HTTP 400. Owner labels are scoped to the selected connection, quarantine rows show the resolved model or an unresolved-route label, and the layout better accommodates narrow screens and wrapping filters. Authorized, CSRF-protected actions open five-minute temporary URLs on supported disks for verified quarantine objects or restored files still referenced by the original owner and variant. URLs are generated on demand rather than embedded in the dashboard. Successful requests redirect with HTTP 303 and no-store and no-referrer headers; unknown findings return HTTP 404, and links that cannot be verified or generated return a localized HTTP 409. The change also makes the collector’s candidate assertion public without changing its validation, documents resolved-route details and translation overrides, and adds feature coverage for localization, acknowledgement, escaped file details, and offset-free pagination. Custom dashboard or report Blade overrides may need to pass the new `total` argument and provide `$activeConnection` for the file actions. Package translations can be overridden in `lang/vendor/filoquent/{locale}/management.php`.

## Unreleased

### Features

- Choose 10, 25, 50, or 100 items per page on the maintenance dashboard. Each report shows its filtered total and the model and column for each resolved route. Open a verified quarantine object or a restored file with a five-minute temporary URL on supported disks.
- Localize the storage maintenance dashboard in English (`en`), Spanish (`es`), and Brazilian Portuguese (`pt_BR`). The dashboard uses Laravel's locale and fallback for both reports, accessible labels, and acknowledgement messages.

## [1.0.0-beta.10] - 2026-12-09

### Features

- **Add per-field file storage options** (`cbaf0ea`)
  Configure `disk`, `visibility`, `cacheControl`, and `contentDisposition` per field with `AsFile::using()` or `#[File]`. An explicit cast takes precedence over the attribute. New uploads use the field’s disk, then fall back to `filoquent.filesystem` and `filesystems.default`. Visibility can be set with `FileVisibility::Public` or `FileVisibility::Private`. On native S3 disks, explicit visibility overrides a configured `options.ACL`, and writes retain `filoquent-owner` metadata. `Cache-Control` and `Content-Disposition` are supported only on native S3 disks, where object metadata supplies default response headers that can be overridden per link with `ResponseCacheControl` and `ResponseContentDisposition`.

Format-2 manifests record explicit settings in an optional `write_options` key. Variant regeneration reuses the disk and write options recorded in the original manifest, even if the field configuration has changed. Stale-write and post-save checks compare both assets and write options. Existing manifests and cast declarations remain compatible; direct callers of `ManagedStorage::put()` must now pass a `FileWriteOptions` argument.

Maintenance scope discovery uses each field’s current disk. The owner-rename command resolves the source disk from `--disk`, the original field, `filoquent.filesystem`, then `filesystems.default`, and reports the destination field’s current disk and `filoquent.base_path`. When moving a field to another disk, keep the old disk configured and register a historical alias so maintenance can still find existing files.

The changelog and development guide document the new options and S3 response-header behavior. Feature tests cover disk selection, write options, invalid header rejection, rejection of S3-only headers on local disks without saving files or the owner, and declared-disk handling in `filoquent:status --routes`.

## Unreleased

### Features

- Select `disk`, `visibility`, `cacheControl`, and `contentDisposition` per file field through `AsFile::using()` or `#[File]`. S3 supports both response headers. File regeneration uses the recorded disk and the original explicit write settings. Maintenance discovers the field's current disk. Existing manifests remain readable.

## [1.0.0-beta.9] - 2026-12-09

### Features

- **Replace the upload ledger with passive file maintenance** (`8e7cc43`)
  New immutable uploads use UUIDv4 directories and publish file bytes before saving the owner JSON. Uploads no longer require maintenance tables. The file cast reads format-2 manifests while retaining support for older manifests. Deleting an owner no longer immediately retires its files; orphan cleanup is handled separately. Managed file attributes are discovered automatically, and version-controlled owner aliases and migration commands support preparing, verifying, and renaming owners.

`filoquent:gc` now previews orphan candidates by default. `--apply` records verified candidates in quarantine rather than deleting them, and `--pages` replaces `--limit` to bound storage listings. Scans can target a writer connection or model/column hash. Queued scans require `--apply` and a non-`sync` queue; inline and queued scans both use a deadline. Deletion requires verified absence on 30 consecutive UTC dates, 30 full elapsed days, a final lookup on the writer, and a file identity check. Missed checks reset the streak, and soft-deleted owners still count as live references.

`filoquent:health` now checks stored file references and is read-only by default. The `/filoquent` dashboard separates quarantined files from missing referenced files. It supports connection selection, exact filename or full-path and disk filters, pagination, and acknowledgment of missing-file findings. Access outside `local` requires the `viewFiloquent` gate.

Breaking upgrade: the upload ledger, Redis recovery journal, and `filoquent:resolve-pending` are removed. The new maintenance migrations create quarantine and missing-file findings tables, with dashboard search indexes on supported databases. Before enabling cleanup, back up beta data and prepare existing owner columns and storage paths without rewriting historical JSON or moving files. Run migrations on every participating writer, use a stable signing key and an exclusive storage root, and configure `filoquent:verify-quarantine` for ongoing checks. The maintenance and development guides document the new workflow.

### Fixes

- **Use indexed invisible virtual columns for MySQL UUID lookups** (`ef0f40e`)
  Replace MySQL’s expression index for upload UUID lookups with an index on an invisible virtual column. New fields created with `$table->filoquent()` get UUID indexing automatically on MySQL, PostgreSQL, and SQLite. Breaking for earlier MySQL preview installations: before enabling maintenance, add a new migration that calls `indexFiloquentColumn()` for each affected field. This replaces the old index without rewriting stored JSON.

### Tests

- **Isolate the dashboard rollback test to the current schema** (`cfa94f3`)
  Scope the dashboard migration rollback test to the current maintenance schema so it verifies the rollback without depending on the retired upload-ledger schema. This is a test-only change; no application behavior or upgrade steps change.

## [1.0.0-beta.8] - 2026-11-20

### Continuous Integration

- **Test Filoquent on PHP 8.6 and consolidate quality checks** (`0f80d78`)
  Add PHP 8.6 alongside PHP 8.5 to the SQLite, SQLite Redis journal, MySQL, and PostgreSQL CI matrices, and show the selected PHP version in each job name. The shared setup action now pins Maintainer 1.14.4 and requires callers to pass `php-version`. Node setup and the AI sync check run only on Linux with PHP 8.5 and `prefer-stable`.

Use Maintainer’s strict `quality:check` command for PHPStan and Pint in SQLite and for Pest in the SQLite, MySQL, and PostgreSQL workflows. Static analysis and type coverage stay in the SQLite matrix rather than running again in MySQL and PostgreSQL. Pest defaults to four processes on Unix, uses two in the MySQL and PostgreSQL jobs, and runs serially on Windows by default. `MAINTAINER_PEST_PARALLEL` can override the platform default, and `MAINTAINER_PEST_PROCESSES` controls the process count.

`composer test` now requires `vendor/bin/maintainer` and runs PHPStan, Pint, and Pest through one strict check before the existing refactoring and type-coverage checks. The default Maintainer pipelines no longer fix or check with Vite Plus, run Vite Plus tests, or run Vue type checks; projects that rely on those steps must configure them explicitly. These changes do not alter Filoquent’s public API or runtime PHP requirements.

## [1.0.0-beta.7] - 2026-11-20

### Documentation

- **Clarify README badge, docs UI, and cross-package verification standards** (`da27356`)
  Updates the mirrored Artisan Toolbox skills and their manifest and lock metadata to standards version 1.3.0. Published package READMEs must place a GitHub Releases version badge first and a static badge linking to the package’s Packagist page second; unreleased packages use an in-development badge. The guidance keeps numeric versions in badges and compatibility constraints in the installation guide, recommends package-scoped Composer prerelease flags such as `@beta`, and requires verifying dependency resolution and the header regenerated by Maintainer. In the Vue docs app, contributors should prefer suitable Web Awesome Vue wrappers from public `@artisan-toolbox/front-awesome` entry points without copying internals or replacing ordinary semantic HTML. Existing domain wrappers, Inertia navigation, and keyboard, focus, and accessibility behavior must be preserved, with exceptions documented. The development standard also requires checking every Artisan Toolbox package for the same root cause after diagnosing a test, build, static analysis, or critical runtime failure, even if the package has not adopted the standards. Contributors compare resolved dependencies, code patterns, and CI matrices, run the smallest relevant check under the affected conditions, and record each outcome or blocker. Confirmed cases are fixed and verified when in scope and reported as pending otherwise. `AGENTS.md` now points to the standards lock file for installed skill versions instead of hard-coding them.

- **Update beta installation instructions and README badges** (`b1e6db6`)
  Replaces the hard-coded beta version in the new-install command with `composer require 'artisan-toolbox/filoquent:@beta'`, allowing prerelease resolution for Filoquent without changing the project’s global stability setting. The README still directs new users to run `php artisan migrate`, but clarifies that the consolidated migration requires a database that has never run Filoquent migrations. Existing installations should consult the installation guide before upgrading, and the README warns that the public API may change before the first stable release. The README header and `readmeHead()` replace the generic Beta badge with a version badge linked to GitHub Releases, followed by a Packagist badge linked to `artisan-toolbox/filoquent`. The PHP and Laravel requirement badges are unchanged. The README header test checks the new badge order and Packagist link.

### Continuous Integration

- **Standardize CI setup and enforce complete type coverage reports** (`3ea34dd`)
  Moves PHP and Composer setup for the SQLite, Redis, MySQL, and PostgreSQL test jobs into a reusable composite action. The action uses Maintainer 1.14.2, checks dependency resolution without a lock file or automatic Composer scripts, and explicitly runs `composer run prepare` for Testbench package discovery. CI keeps the PHP 8.5 and Laravel 13 matrix with `prefer-lowest` and `prefer-stable`, pins runner images, adds manual runs and 20-minute job timeouts, disables matrix fail-fast and checkout credential persistence, and cancels superseded pull-request runs. The standards sync check runs once in the Linux `prefer-stable` SQLite job. Service jobs pass dynamically assigned Redis, MySQL, and PostgreSQL ports to tests, and MySQL uses a nonempty test root password. MySQL and PostgreSQL jobs no longer repeat lint and refactor checks but retain PHPStan and type coverage. `composer test:types` still requires 100% coverage, disables caching, and uses a 512 MB memory limit; it now also checks Pest’s JSON report for every PHP file under `src/` except `src/Concerns/HasFiloquent.php`, which Pest omits. The checker forwards CLI arguments, reports missing files, fails the job when verification fails, and removes the temporary report. Symfony HTTP Foundation and Mime now require Symfony 8, so installations pinned to 7.4 must update those constraints before upgrading. Development requirements move to Testbench 11, Pest 5.3.6 or later, the Pest Laravel plugin 5, Larastan 3.12.1 or later, and Pest Type Coverage 5.1.1 or later. Pest now resolves ParaTest, and PHPStan is no longer a direct dependency; PHPStan 2.3.5 remains compatible alongside the collected-data API in 2.3.6 and later. The package raises its Maintainer dependency to `^1.14.3`, configures `tests.yml` as the release workflow, and adds per-task AI model and locale settings. Maintainer now runs Pest in parallel by default; set `MAINTAINER_PEST_PARALLEL=false` if serial execution is required.

## Unreleased

- Scope the dashboard migration test to the current database so parallel MySQL workers can verify rollback independently.
- Use an indexed invisible virtual column for MySQL UUID lookups. Run `indexFiloquentColumn()` in a new migration to replace an earlier preview's MySQL expression index.
- Run MySQL and PostgreSQL from one GitHub Actions matrix with the same compatibility checks.
- Update the responsive management dashboard with readable filenames, expandable storage paths, disk and variant labels, and independent cursor pagination. Add indexed search for exact filenames and paths, with a disk filter that applies to both reports. Run the dashboard index migration on each maintenance connection.
- Create the maintenance UUID index with new `filoquent()` columns on MySQL, PostgreSQL, and SQLite. `indexFiloquentColumn()` adds the index to existing columns and accepts an already indexed column. Use `dropFiloquentColumn()` to roll back both the index and column.
- Rewrite the central documentation around the current file cast, executable upload middleware examples, persisted variant regeneration, and maintenance commands. Use Composer metadata for installation and version display.
- Publish new file bytes before saving the owner JSON. New uploads use UUIDv4 directories. Remove the beta upload ledger, Redis recovery, and the pending resolution command. The new migration creates only quarantine and assetless tables. Existing beta deployments must back up their data and prepare their owner columns and paths before enabling cleanup. See the [upgrade guide](https://atb.dev.br/docs/filoquent/installation) for the sequence.
- Discover managed model attributes automatically. Add `indexFiloquentColumn()` and `renameFiloquentColumn()` blueprint helpers, version-controlled owner aliases, and commands that generate, verify, and prepare managed owner migrations.
- Discover orphans in bounded storage pages and verify each candidate on 30 consecutive UTC dates before exact removal. Missing checks restart the streak. Soft-deleted owners retain their files.
- Record missing referenced assets separately, review and acknowledge occurrences on `/filoquent`, and send opt-in health and prune summaries. Outside the local environment, a declared `viewFiloquent` gate must authorize dashboard access.

- Test PHP 8.5 and 8.6 in CI with the Maintainer 1.14.4 setup action.

- Use Maintainer 1.14.3 for PHP quality checks. Use four Pest processes on Unix and two in native SQL jobs. Run static analysis and type coverage in the SQLite matrix. Keep Pest serial on Windows.

- Require Pest 5.3.6 or later and let Pest resolve ParaTest for parallel tests.
- Use the Maintainer 1.14.2 root action for Composer setup in the SQLite, Redis, MySQL, and PostgreSQL jobs.
- Require Larastan 3.12.1 and Pest Type Coverage 5.1.1 as development minimums. The plugin preserves the PHPStan 2.3.5 minimum and supports the collected-data API in PHPStan 2.3.6 and later.
- Verify all reportable PHP sources in the Pest type-coverage gate and isolate the CI database and Redis ports.
- Use a beta stability flag in the README installation command and keep the clean migration prerequisite visible.

## [1.0.0-beta.6] - 2026-11-18

### Maintenance

- **Align beta.5 installation and Boost guidance documentation** (`e2798ae`)
  Updates project documentation for the 1.0.0-beta.6 release cycle (under the “Unreleased” section of CHANGELOG.md and related install guidance) to align with the beta.5 baseline.

Key changes include:
- Reorders the documented installation/migration steps so the “clean database” requirement is stated before running the migration command, reducing the likelihood of an incorrect migration sequence.
- Adds/clarifies documentation around “published variant regeneration,” ensuring users know when and how that regeneration step applies.

User impact:
- No direct code/config/API behavior changes are indicated; the change is limited to documentation guidance and the order of steps.

Compatibility/migration:
- Existing users are not affected by runtime behavior from this commit; only update your operational runbook/process to follow the clarified step ordering and the documented regeneration requirement.

## [1.0.0-beta.5] - 2026-11-17

### Refactoring

- **Consolidate Filoquent migrations into a single clean-installation baseline** (`2d7c689`)
  Updates Filoquent’s migration strategy by consolidating the prior multi-step migration chain into a single baseline migration that directly creates the full ledger schema for new (clean) installations.

What changed
- Documentation and release notes now state that the consolidated migration creates the complete `filoquent_uploads` ledger, the `filoquent_upload_namespace` journal namespace (seeded with `id=1` and a generated UUID), and the `filoquent_owner_tables` coordination schema.
- Compatibility posture changes: historical migration-chain upgrades are no longer supported by this development baseline. Upgrading existing environments that previously relied on the older stepwise migrations may require a different migration path (e.g., a fresh database on the new baseline) rather than expecting the old chain to upgrade forward.
- The new schema behavior preserves existing owner-route collation/indexing behavior and includes rollback recovery guards aligned with the new baseline structure.
- The migration set published/used by the package is expected to be exactly one timestamped file (`2026_11_12_000000_create_filoquent_tables.php`), and tests were updated accordingly.

What was removed/adjusted
- The earlier timestamped migrations that separately created/modified these pieces were deleted from the package migration set (upload table creation, journal namespace changes, and owner coordination table creation/normalization). This means environments that previously depended on those individual files to create or evolve tables will no longer get those changes unless another replacement migration path exists.
- Rollback expectations tied to the deleted migrations were removed/updated; rollback safety is now evaluated against the consolidated schema’s conditions.

Rollback/upgrade impact & migration considerations
- Rollbacks are now explicitly refused when coordination/pending states indicate it would be unsafe to revert (for example, if pending coordination exists, if relevant journal/upload state indicates writers are still active, or if required cleanup/disablement has not occurred).
- Because the baseline is for clean installations only, users upgrading from older migration chains should not assume the consolidated migration will “chain-up” existing historical states; plan to use a supported upgrade path or start from a new database instance as recommended in the updated documentation.

User impact
- New installations should work with a simpler migration publish/install flow (single migration file) and a consistent ledger/journal/coordination schema.
- Upgraders may experience breaking behavior if they previously relied on stepping through the older chain or on rollback sequences for those older migrations.

## [1.0.0-beta.4] - 2026-11-16

### Features

- **Add typed Assets and persisted regenerateMissing fallback** (`e7a4621`)
  Introduces and wires new persisted “missing asset regeneration” capabilities with typed/generic Assets support and middleware fallback behavior.

Key changes:
- Adds generic/typed Assets documentation and read-only “magic” variant properties plus passive isset() support, improving developer ergonomics and correctness when working with variant keys.
- Implements Assets::regenerateMissing(keys, source?) guarded by presence of a model AssetContext; throws FiloquentException when called without an appropriate context.
- Adds an optional model-aware regeneration context: Assets now accepts an optional AssetContext and get() can regenerate a missing key on demand when context is present (otherwise returns null).
- Adds a new #[RegenerateMissing] attribute on middleware classes to mark them and optionally configure a regeneration “source”.
- Creates src/Support/AssetContext to discover the configured middleware (via the attribute) and to call regeneration on models implementing regeneration support; includes strict validation and clear failure when the model cannot regenerate.
- Propagates AssetContext through AsFile casts so regeneration can occur based on the Eloquent model and cast key.
- Adds regeneration helpers on the HasFiloquent concern to regenerate missing file variants safely: verifies model idle/not-dirty, validates keys, rejects stale data mismatches, requires non-null middleware when regeneration is needed, and restores raw attributes when save fails.
- Adds strict key validation in PendingAsset (anchored ASCII regex and centralized validateKey/validateKeys helpers) to keep regeneration input handling consistent.
- Extends the PendingUpload value object with optional existing manifest tracking, a list of keys, and a source, enabling more precise regeneration/extension workflows.
- Updates FileWriter to centralize middleware validation and PendingAsset list normalization, and adds storeMissing() to regenerate only missing keys based on an existing manifest (selected by source/original/default rules).
- Updates Persistence to support “extension” uploads: when PendingUpload includes an existing manifest, it locks for extension, stores only missing files, merges new variants into the parent manifest, updates filing state (including orphan handling), and records per-key extension tracking to adjust finish-time behavior.
- Updates UploadIntent to support extension intents via an optional parentId, with UUIDv7 validation and payload versioning (decode supports versions 1 and 2; encode emits version 1 or 2 accordingly).

Why it matters / user impact:
- Enables persisted fallback regeneration of missing asset variants during read paths, reducing broken references and making asset reads more resilient.
- Introduces stricter lifecycle and state requirements (models must be idle/not dirty; dirty/stale/borrowed/detached states are rejected) to prevent unsafe writes and inconsistent manifests.

Compatibility / migration notes:
- Regeneration APIs/behavior depend on using an Assets instance created with a suitable AssetContext (derived from middleware + model/attribute). Calling regenerateMissing without context will throw.
- Older builds won’t understand/operate the new persisted “extended” manifests introduced by the extension workflow; downgrading may limit management of committed extended uploads.
- Middleware configuration is now mediated by the #[RegenerateMissing] attribute and optional source selection, so projects should ensure middleware classes are annotated appropriately and that cast configurations embed/derive middleware info as expected.

### Fixes

- **Disconnect native test DB sessions after lifecycle** (`c63d4d3`)
  Ensures native database sessions used during the test lifecycle are properly disconnected after lifecycle completion. This prevents test pollution/leaks and avoids resource exhaustion or cross-test interference in environments that reuse long-lived processes or native connection pools. User impact is limited to test stability and correctness; no public API changes are intended.

- **Restrict phpstan to <2.3.6 for type coverage compatibility** (`2b2710d`)
  Updates composer dependency constraints for phpstan/phpstan from ^2.3.5 to ^2.3.5 <2.3.6, preventing installation of phpstan 2.3.6+ where type coverage is reported as incompatible. This matters for CI/developer workflows that rely on consistent static analysis results. Potential compatibility impact: environments that previously resolved to 2.3.6 may now fail dependency resolution or use an older phpstan version until the constraint is relaxed again.

## [1.0.0-beta.3] - 2026-11-13

### Features

- **Add filoquent:status command and document release status** (`184e3a6`)
  Introduces a new Artisan command, `filoquent:status`, and updates documentation to reflect the 1.0.0-beta.2 release status/versioning context for beta users.

Functional additions (user impact):
- Adds `php artisan filoquent:status` to report the current Filoquent version and operational health across:
  - Filesystem accessibility via `filoquent.filesystem` / `filoquent.base_path`.
  - Database upload ledger health from the `filoquent_uploads` table, including per-state upload counts. The `--connection` option selects the writer connection used for reading ledger data.
  - Redis upload journal availability, including a Redis connectivity probe and journal intent counts (scoped via SQL journal scope for the selected DB connection).
- The command is read-only: it does not modify stored data, files, the database ledger table, or Redis journal contents.
- Exit codes and reliability: the command returns `SUCCESS` only when all relevant checks (filesystem, ledger, and Redis journal) succeed; otherwise it returns `FAILURE`. When checks are unavailable it emits issue keys like `status_filesystem_unavailable`, `status_ledger_unavailable`, `status_journal_unavailable`, and `status_journal_count_unavailable`, along with suggested remediation actions.
- Adds supporting implementation details and behavior changes required by the command:
  - Registers the command in `FiloquentServiceProvider`.
  - Enhances `CommandRun::context()` so mode metadata is correctly set for `filoquent:status` and so `limit` is only set when `--limit` is explicitly provided (prevents unintended mode/limit side effects for status reporting and downstream logic keyed off context).
  - Extends `RedisUploadJournal` with `ping()` (Redis connectivity verification) and `count(scope)` (journal intent cardinality via `zcard`) with strict validation.

Testing coverage (why it matters):
- Adds integration coverage ensuring the command:
  - Uses the private Redis journal connection and counts only intents for the selected ledger scope.
  - Does not mutate local storage files, does not add rows to `filoquent_uploads`, does not leak Redis marker state, and keeps transactional behavior stable.
- Adds a dedicated `StatusCommandTest` suite verifying output structure/fields, non-mutation guarantees, graceful handling when storage backends or ledger rows are unavailable, credential non-disclosure in Redis reporting, correct `--connection` behavior (including rejection of invalid names), `--silent` behavior, and remote storage accessibility via read probes.

Documentation and compatibility/migration notes:
- Updates `AGENTS.md` and `CHANGELOG.md` restructuring to document this capability under Added and to clarify beta/source identity. Wording is adjusted so the beta source explicitly references `1.0.0-beta.2` (and distinguishes pre-`1.0.0-beta.2` historical development).
- Updates `README.md` and skill docs to target `1.0.0-beta.2` instead of `1.0.0-beta.1`.
- Updates `resources/boost/skills/filoquent-development/SKILL.md` to document `filoquent:status`, including discovery (`php artisan list filoquent`), required migration context, `--connection=uploads` usage, what the report includes/excludes, how to interpret counts, and operational expectations (including that credentials and adapter exception text are omitted).

Compatibility considerations:
- API-level compatibility is not stated as changed beyond the `filoquent:status` addition and the internal context-mode/limit handling used by the command. Users should primarily expect a new read-only diagnostic capability.
- Install/upgrade guidance is updated to reference beta `1.0.0-beta.2`, and this release’s documentation emphasizes that beta artifacts may still change before stable release.

## Unreleased

- Align installation and Boost guidance with beta.5. Put the clean database requirement before the migration command and document published variant regeneration.

- Consolidate the three database migrations into one clean-installation baseline that creates the complete upload ledger, journal namespace, and owner coordination schema directly. Preserve binary owner-route collations, indexes, namespace initialization, and rollback recovery guards. Historical migration-chain upgrades are no longer supported by this development baseline.

### Added

- Generic `Assets<TKey, TVariants>` annotations, read-only magic variant properties, and passive `isset()` support. Model PHPDoc can declare literal keys for `get()` and nullable object shapes for IDE property completion.
- `Assets::regenerateMissing()` reruns current middleware from a retained source, uploads only requested absent keys, and saves the merged manifest and ownership receipt. Existing paths, bytes, defaults, and disk metadata remain unchanged. Missing physical files with existing keys are not repaired. Reduced or transformed originals cannot restore lost information.
- `#[RegenerateMissing]` on a concrete middleware enables persisted fallback for missing `get()` and property reads. Its optional `source` selects a retained variant. Reads remain passive without the attribute. Regeneration rejects dirty, stale, borrowed, or detached models and propagates save and storage failures.
- Independent UUID directories and version 2 journal intents for added variants protect originals during rollback recovery. Version 1 intents and existing serialized asset snapshots remain readable. No database migration is required. Before downgrading, drain extension intents and pending cleanup, then replace or remove every extended upload through the current public model API and finish its retirements. Older builds cannot manage committed extended manifests, even after the journal is empty.
- An existing `Asset` can supply source bytes to `Upload::from()` or a file assignment, producing an independent copy without transferring ownership.

- `filoquent:status` displays a Laravel-style two-column overview of filesystem access, effective private Redis connection parameters and health, scoped journal backlog, and current upload ledger counts. It supports `--connection`, preserves stored data, omits credentials and adapter exception text, and returns a nonzero exit code for unavailable checks.

### Fixed

- Disconnect all native test database connections after each application lifecycle, preventing PostgreSQL session exhaustion while preserving isolated worker databases and full parallel suites.
- Restrict the source checkout's PHPStan development dependency to `^2.3.5 <2.3.6`. Pest's type-coverage plugin 5.1.0 calls `AnalyserResult::getCollectedData()`, which PHPStan 2.3.6 removed. Preserve the uncached 100 percent type-coverage check and every CI dependency lane.
- Regeneration rejects duplicate upload references across fields on the same owner row. A borrowed manifest cannot alter the original field's receipt. A uniquely referenced upload remains regenerable after a column rename, preserving historical receipt provenance.
- Extension journal recovery remains valid after explicit owner table remapping or removal. Promotion synchronizes on the private child UUID before inspecting the parent, so committed additions never receive pending cleanup authority. PostgreSQL extension promotion uses transaction-local read committed isolation to observe a writer that commits while promotion waits, preserving the connection's configured default isolation.

### Compatibility

- Variant keys retain their existing grammar, including hyphens. Prefer camelCase or snake_case for ordinary property access; use `get('large-thumb')` or `$assets->{'large-thumb'}` for hyphenated keys.

### Documentation

- Align the package README, contributor release identity, and consumer skill with the published `1.0.0-beta.3` release and identify `filoquent:status` as available since beta 3.

- Align installation, configuration upgrade guidance, and consumer skill instructions with the published `1.0.0-beta.2` release.

## [1.0.0-beta.2] - 2026-11-13

### Added

- `php artisan filoquent:make-middleware NamedOriginal` generates a ready-to-use upload middleware under the application's `Files` namespace. Nested names and fully qualified application class names use Laravel's generator conventions. Existing files remain unchanged unless `--force` is supplied. The generated middleware returns the original pending asset and can be selected through `AsFile::using(middleware: ...)` or a native `File` attribute.
- Optional repeatable native `#[File('attachment', ...)]` attributes on Eloquent model classes using `HasFiloquent`. Attributes register the existing `AsFile` cast and accept the same naming, filename, and middleware options. Explicit casts take priority; children can replace inherited declarations. Duplicate declarations within one class and invalid column names fail before persistence.
- String-backed `UploadState`, `OwnerTableState`, and `OwnerTableResolution` enums for persisted upload states, owner-table states, and pending-issue resolutions. Runtime SQL reads and writes use their exact existing backing values. Existing rows, manifests, indexes, migrations, cleanup authority, and grace periods remain compatible; no schema migration is needed for this update.

### Changed

- Publish source identity `1.0.0-beta.2`. The central guides and consumer skill document the native attribute alternative and its precedence.

## [1.0.0-beta.1] - 2026-11-13

### Maintenance

- **Update beta release documentation and README installation steps** (`9681dd4`)
  Updates the 1.0.0-beta.1 release documentation to reflect the new Beta status and the correct prerelease version to install.

Key changes:
- CHANGELOG.md: Adds/updates a “Changed” entry documenting the documentation updates, including how to install the package from Packagist (without requiring a local checkout) and noting that maintainers may need to preserve version identifiers for later setup.
- README.md: 
  - Updates the maintainer/badge status from “Preview” to “Beta” and refines the head description text from “Preview file attributes…” to “File attributes…”.
  - Revises the setup/requirements section to state that Filoquent version 1.0.0-alpha.1 is available on Packagist under the beta channel and warns that APIs may change before the stable release.
  - Changes Composer installation guidance from a local path repository + dev requirement (e.g., using a `packages/filoquent` path repo and `artisan-toolbox/filoquent:1.x-dev`) to installing a specific version via Packagist: `composer require artisan-toolbox/filoquent:1.0.0-alpha.1`.
- Skill documentation (resources/boost/skills/filoquent-development/SKILL.md): Replaces guidance aimed at an unpublished dev preview (including PHP ^8.5/Laravel 13 and identity `0.1.0-alpha.1`) with instructions for the published prerelease and the same beta/API-change warning. It also removes custom Composer path repository setup and switches to a direct versioned Composer require (`composer require artisan-toolbox/filoquent:1.0.0-alpha.1`).
- Tests: Updates `tests/Unit/ReadmeHeadTest.php` expectations so automated checks for README head metadata match the updated description and badge alt text/image metadata (Preview → Beta).

Why it matters / user impact:
- This is guidance-only (no production behavior changes shown), but it directly affects how users install the prerelease: it switches from a local dev checkout setup to requiring an explicit prerelease version from Packagist.
- Users relying on the old “Preview” instructions or custom Composer repository configuration will need to follow the new direct `composer require` workflow.

Compatibility / migration notes:
- No runtime/API compatibility changes are claimed in this diff; the main migration consideration is installation configuration: moving away from local checkout/path repositories toward version-pinned Composer requirements for the prerelease.

## [1.0.0-alpha.1] - 2026-11-13

### Features

- **Expand CI test workflow for SQLite and native DBs** (`923edd1`)
  Extends the CI test matrix/workflow to cover additional database scenarios, specifically SQLite and native DBs. This improves confidence that the project behaves correctly across common database configurations and catches DB-specific regressions earlier. User impact is mostly for developers and maintainers (more robust validation before merges); end users benefit from higher-quality releases. Compatibility/migration: no changes required for consumers, but contributors should expect longer/more comprehensive CI runs due to added DB coverage.

- **Initial commit** (`d9b518f`)
  Adds the initial repository implementation. This establishes the baseline project structure and functionality that later documentation/CI fixes build upon. User impact: foundational—everything in later changes depends on this starting point. Compatibility/migration: none applicable beyond beginning from the initial state.

### Fixes

- **Limit phpstan parallelism on Windows with shared platform profile** (`6efafe2`)
  Adjusts phpstan configuration to limit parallelism on Windows by using a shared platform profile. This prevents platform-specific resource contention or configuration issues that can cause phpstan failures or instability in Windows-based CI runs. User impact is indirect: it improves developer/CI reliability for static analysis without changing production runtime code. Compatibility/migration: none for end users; contributors benefit when running phpstan locally or in Windows CI.

- **Allow maintainer checks to validate new source version** (`7526894`)
  Includes the changes introduced by commit 7526894: fix: allow maintainer checks to validate new source version.

### Maintenance

- **Add AI and documentation skills standards** (`a021d5c`)
  Introduces/updates repository standards related to AI/documentation skills, adding documentation skill guidance and related standards content (e.g., skill definition and authoring/review workflows). This matters because it standardizes how documentation and agent skills are written, verified, and kept consistent with actual package/API behavior. User impact is indirect: end users get better documentation consistency over time; maintainers/agents gain clearer process requirements. Compatibility/migration: none for runtime users; contributors/agent workflows may need to follow the new standards files when editing documentation or skill instructions.

- **Use 1.x for Filoquent development workflows** (`77997e2`)
  Changes the Filoquent development workflow to use the 1.x line. This is typically aimed at aligning dev dependencies/compatibility with the intended major version during development, reducing mismatch risk. User impact is for developers/maintainers working on the project (dependency resolution/compatibility); it may affect test/dev setup behavior but does not describe end-user runtime API changes. Compatibility/migration: developers may need to update local/dev dependency constraints or ensure their environment aligns with the 1.x workflow.

# Release notes

## Historical development notes

These notes record development before `1.0.0-beta.2` was published. Preview labels and version references below describe that earlier source state. Use the versioned entries above and the current installation guides for release guidance.

### Added

- Environment variables for the filesystem disk, upload base path, and base Redis connection. All active configuration values now have environment mappings, with Laravel-style comments explaining their purpose and limits.
- Read-only `filoquent:health` checks for files referenced by active ownership receipts, including variants, historical names, and soft-deleted owners. The default scans the full starting UUID range in bounded batches; optional `--limit`, `--after`, and `--connection` controls report their coverage explicitly.
- Automatic live health batch progress in supported interactive terminals, plain noninteractive summaries, and cooperative signal interruption with a continuation cursor.
- Application start and completion logs for health, garbage collection, and prune, independently of console verbosity. Summaries include bounded diagnostics, counters, coverage, duration, and exit status. Start logging failures abort work; completion logging failures return nonzero without repeating applied operations.
- Background scheduler recipes for health, garbage collection, and prune in the central documentation and consumer skill.

- Optional Redis upload recovery through `FILOQUENT_REDIS_DB`, with a private connection derived from Laravel's configured standalone Redis server.
- Transaction-private writing reservations and a persistent SQL ledger namespace, installed by a forward migration that permits provisional nullable owner keys.
- Bounded Redis intent import and due SQL pending cleanup in `filoquent:gc`. Each phase has its own `--limit` budget, and pending cleanup starts 24 hours after the first SQL promotion and continues without Redis. Root transaction commits acknowledge intents without making successful saves fail when Redis is unavailable.

- `FileNaming::Uuid` and `FileNaming::Original` enum cases for explicit filename policy configuration.

- Eloquent file attributes through `AsFile`, `HasFiloquent`, and the `Blueprint::filoquent()` JSON column macro.
- Uploaded file, absolute local path, and readable stream assignment with owned temporary snapshots and MIME-derived extensions.
- Immutable `Assets` and `Asset` access, default and named variants, URL generation, temporary URLs, and canonical JSON metadata.
- UUIDv7 upload directories, original or UUID filenames, custom stems, fixed model directories, and container-resolved upload middleware.
- Transactional indexed upload ownership, stale-write checks, soft-delete retention, and retryable exact-path retirement cleanup.
- Creation-only model FQN and attribute hashing; persisted receipt ownership and deletion remain valid after model, field, or base-path changes without recomputing the hash.
- Preview-first `filoquent:prune` with bounded cursor traversal for committed retirements.
- Preview-first `filoquent:gc` for removed columns and direct row deletions, with indexed rotation, renamed-column detection, soft-delete retention, and a minimum 24-hour absence confirmation.
- Behavior and access-path coverage for 100 and 1,000,000 rows, without a production throughput claim.

- Filoquent SVG identity with icon, light, and dark wordmarks in the Artisan Toolbox family.
- Maintainer version discovery through `Filoquent::VERSION` and a generated README head through `WithReadmeHead`.
- Central preview overview, installation, configuration, and development documentation at https://atb.dev.br/packages/filoquent/.
- Versioned contributor standards and a standalone CI consistency check.
- Consumer skill guidance for preview installation, singleton verification, configuration publishing, and current limitations.

### Changed

- Remove the unused `placeholder` configuration option. Remove it from previously published configuration files; it had no effect on package behavior. Existing active defaults remain unchanged.
- Update the README and consumer skill for Beta status and the published `1.0.0-alpha.1` release, with installation from Packagist without a local checkout. Preserve version identifiers for the maintainer to set.
- Run Rector in the Composer validation suite and every Windows/Linux dependency lane. Keep the declared Laravel 13.0 compatibility and explicit-null disk fallback. Install the official Mockery PHPStan extension and constrain development ParaTest to the compatible 7.27 series.
- Require PHPStan 2.3.5, Rector 2.8.4 with its Laravel extension 2.7.3, and the Pest type-coverage plugin 5.1 for compatible analysis and PHPUnit 13 type coverage in the lowest dependency lane.
- Run the full database behavior suite on MySQL 8.4 and PostgreSQL 18 in both lowest and stable dependency CI lanes, with private Redis recovery services and isolated per-worker databases. Preserve SQLite on Ubuntu and Windows, run native Redis checks in both dependency lanes, and retain explicit SQLite-only fixtures.

- Reject valueless maintenance bounds, empty or `0` connection values, and explicit reader connection selectors before health, garbage collection, or prune work. Valid writer connections keep their existing behavior.

- Declare Illuminate Console and Log ^13.0 and Laravel Prompts ^0.3.25 as direct runtime dependencies for the maintenance commands and their reporting.

- Require `FileNaming` cases in `AsFile::using(naming: ...)` instead of strings. Replace string arguments with the corresponding enum case. The cast still serializes `uuid` and `original`; existing file metadata needs no migration. Invalid serialized policies now fail during cast resolution before uploads.

- Share the PHPStan profile between Composer and Maintainer, auto-register extensions once, and analyze source, configuration, and tests with the official Pest 5 PHPStan adapter.
- Point Larastan at the package configuration directory when it boots through Testbench.
- Exclude installed dependencies, build outputs, and contributor standards from package archives while retaining consumer skills and artwork.
- Align the CI matrix with the declared PHP ^8.5 and Laravel 13 requirements.
- Keep the source identified as an unreleased preview. Receipt reconciliation handles direct row and column deletions. Storage objects without SQL receipts or Redis intents remain preserved rather than deleted without ownership proof.

### Fixed

- Allow Maintainer release checks to validate a newly selected source version without a README identity test requiring the previous version number. Keep semantic-version validation in its dedicated test.
- Run PHPStan with one process on Windows to avoid concurrent Larastan writes to the shared Testbench bootstrap files. Keep full level 7 analysis, both dependency lanes, and default parallelism on other systems.
- Preserve database-normalized primary keys, including PostgreSQL UUIDs, for immediate replacement and deletion. Reconcile unresolved JSON manifests through engine-compatible comparisons on MySQL and PostgreSQL.
- Persist schema-qualified PostgreSQL owner routes independently of later search-path changes. Quarantine older unqualified active receipts until a qualified destination proves every manifest, and refuse removal when another relation still occupies the source name.
- Select available owner routes through a durable bounded cursor when missing-table groups are blocked, avoiding scans across blocked uploads on MySQL and PostgreSQL.
- Record raw physical owner keys rather than accessor values, preventing collection of files still referenced by a model with a formatted primary key.
- Preserve committed model state when application callbacks fail after commit, while restoring snapshots and releasing failed root transactions for retry across supported Laravel 13 versions. Preserve a new transaction opened by a post-commit callback.
- Keep retired receipts retryable while local volumes or composite disk roots are unavailable. Cleanup resumes after storage recovery without forgetting the original files.
- Store UTC microsecond cleanup dates without MySQL session time-zone conversion, preserving the full 24-hour recovery grace period.
- Make `Asset::exists()` check for a file rather than accepting a directory at its path.
- Persist missing owner tables as blocked groups, skip their indexed receipt ranges, and emit one grouped error per table per UTC day. Preserve the block when the old name reappears.
- Add `filoquent:resolve-pending` for read-only pending listings, atomic verified table remapping, and explicit removal authorization with a new 24-hour cleanup grace period. Keep original Redis intent routes recognizable after successive table renames.

### Removed

- Remove `filoquent:move-subpath` from the unreleased preview. Paths are chosen at upload creation, and saved manifests and ownership receipts keep existing files trackable after model, field, or configuration changes. Remove any scheduled invocations of this command. Existing files and metadata need no migration.

Version `1.0.0-beta.2` is the published beta. The `1.x` branch remains a development branch and alone does not establish that a newer version has been published.
