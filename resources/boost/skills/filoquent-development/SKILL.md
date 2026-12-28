---
name: filoquent-development
description: Use Filoquent for Laravel file attributes, upload middleware, variants, asset health, quarantine, and owner renames. Apply when configuring AsFile or File, assigning a source, generating a file attribute URL, preparing UUID lookups, or operating the management panel. Skip unrelated Laravel filesystem work.
license: MIT
metadata:
  author: Allan Mariucci Carvalho
---

# Use Filoquent file attributes

Filoquent requires PHP ^8.5 and Laravel 13. Check `composer show artisan-toolbox/filoquent` and `php artisan list filoquent` in the consuming application. The maintenance workflow below requires `filoquent:verify-quarantine`. Use the [installation guide](https://atb.dev.br/docs/filoquent/installation) and [How it works](https://atb.dev.br/docs/filoquent/how-it-works) for prerequisites and the lifecycle.

## Create a field and save a file

Use `$table->filoquent('attachment')->nullable()` in the application's migration. On SQLite, PostgreSQL, and MySQL, a new field also gets its upload UUID index. For a JSON column already in use, run `$table->indexFiloquentColumn('attachment')` in a new migration. To roll back a file column added to an existing table, use `$table->dropFiloquentColumn('attachment')`.

If the application installed the earlier preview's MySQL expression index, run `indexFiloquentColumn()` in a new migration before running maintenance. The helper replaces the index and preserves the JSON.

Add `HasFiloquent` to the model and map the field to `AsFile::class` in `casts()`. The class-level `#[File('attachment')]` is another declaration option. An explicit cast takes precedence.

With the `Document` model from the [quickstart](https://atb.dev.br/docs/filoquent/installation#first-file), try a local source in Tinker:

```php
use App\Models\Document;

$source = storage_path('app/filoquent-example.txt');
file_put_contents($source, 'Hello Filoquent');

$document = new Document;
$document->attachment = $source;
$document->save();

dump($document->fresh()->attachment->default()->exists()); // true
```

Uploaded files, absolute local paths, and streams are valid inputs. Validate uploads in the application and close streams you open. If an IDE flags assignment to a field annotated `@property-read`, use `$document->setAttribute('attachment', $source)` before `save()`.

A successful save writes bytes before owner JSON. New uploads use `assets/<model-column-hash>/<UUIDv4>/` by default. Use `default()`, `get('original')`, or `all()` to read stored assets. Each `Asset` exposes its saved disk and path, and supports `exists()`, `url()`, and `readStream()`. To replace a file, assign a new source and save. Assign `null` and save to clear the reference. Soft-deleted owners keep their references.

## Set storage options for a field

In a development build that provides `FileVisibility`, use `AsFile::using(disk: 'local', visibility: FileVisibility::Private)` for the quickstart attachment. Import `ArtisanToolbox\Filoquent\Enums\FileVisibility`. The equivalent attribute is `#[File('attachment', disk: 'local', visibility: FileVisibility::Private)]`. Save another file and check that its default asset reports `local`. Keep private local files outside web-served roots.

Filoquent applies all field options when it writes the file. On a native Laravel S3 disk, `cacheControl` and `contentDisposition` become object metadata. S3 uses them as default HTTP response headers. Bucket policies and ACL settings govern access. Regeneration uses the disk and explicit write settings recorded with the upload. If you change a field's disk, keep the old disk and register a historical alias for maintenance. See [file field storage options](https://atb.dev.br/docs/filoquent/configuration#field-storage).

To create a signed URL, authorize access to the saved file and select its default or named asset. If the disk supports signing, call `$asset->temporaryUrl(now()->addMinutes(5))`. On S3, pass `ResponseCacheControl` and `ResponseContentDisposition` in the second argument to change the headers for that URL. The link expires after five minutes and the saved object metadata still applies to other requests. See [temporary download URLs](https://atb.dev.br/docs/filoquent/files#temporary-urls).

## Generate variants with middleware

Run `php artisan filoquent:make-middleware NamedDocument` and attach the generated class using `AsFile::using(middleware: NamedDocument::class)`. Return `$file->asset(name: 'document')` to keep the bytes and change the filename. For converted bytes, write a readable local output and return it with `PendingAsset::fromPath()`. Use unique keys and filenames and exactly one default. Release temporary files after the save or regeneration completes. See the [JPEG example](https://atb.dev.br/docs/filoquent/middleware#variants).

On a saved model, call `$document->attachment->regenerateMissing(['preview'])` to add a variant from a retained source. The selected middleware must generate that key. Existing assets keep their paths. `#[RegenerateMissing]` opts into a read that may write to storage and update the model. Use typed `Assets` PHPDoc for named variants and reload the model after a rollback. See [typed variants and regeneration](https://atb.dev.br/docs/filoquent/assets).

## Operate maintenance

Run `php artisan migrate` on each participating writer before using the maintenance commands or dashboard. Keep a stable `FILOQUENT_SIGNING_KEY` or Laravel application key and an exclusive storage root. The collector discovers file declarations in `app/Models`. Use `filoquent.maintenance.models` or `model_paths` for other locations.

- **Inspect routes.** Use `php artisan filoquent:status --routes`. For historical uploads, back up owner JSON and files together and prepare the manifests in bounded batches with `filoquent:prepare-index`. Resolve inconclusive rows before enabling removal.
- **Collect orphans.** Preview with `filoquent:gc`, then use `--apply` to record candidates. For large S3 inventories, use the asynchronous queue option and a shared persistent cache. Apply `filoquent:verify-quarantine` every UTC day. A restored reference clears the candidate, and a missed day restarts the streak. Apply `filoquent:prune` after 30 consecutive checks, 30 full days, and the final ownership and object checks.
- **Audit missing files.** Preview with `filoquent:health`. Use `--apply` to save findings and `--issues --apply` to revisit them. Use `--notify` with applied health or prune and configure `filoquent.maintenance.recipients` for summary mail.
- **Review findings.** Open `/filoquent`. Define a `viewFiloquent` gate outside `local`. Search by exact filename or storage path and narrow the reports by disk. Acknowledge a missing file to take that occurrence out of open warnings. Use [the dashboard guide](https://atb.dev.br/docs/filoquent/health#find-files) for the review workflow.
- **Localize the dashboard.** In the development preview, set Laravel's locale to `en`, `es`, or `pt_BR`. Set the fallback locale to `en` for English when a translation is missing. Override individual keys in `lang/vendor/filoquent/{locale}/management.php`.
- **Inspect files in the development preview.** Set `per_page` to 10, 25, 50, or 100. Each report counts its filtered findings and shows the model and column when it resolves the route. Use **Temporary link (5 min)** for a verified quarantine object or **Check for restored file** for a missing asset. The latter requires the original owner variant to still reference the restored file. The disk must support temporary URLs. Keep signed URLs private.

See [garbage collection](https://atb.dev.br/docs/filoquent/garbage-collection) for queue and schedule examples.

## Rename a model or field

Pause maintenance for the affected scope. Preview with `filoquent:make-owner-rename` and register the historical alias in `filoquent.maintenance.aliases`. Use `renameFiloquentColumn()` for an actual column rename. Keep the model on the original writer and table. Verify with `filoquent:verify-owner-rename` before resuming maintenance. The original paths remain readable. See [rename file owners](https://atb.dev.br/docs/filoquent/rename-owners).

Assign new source bytes to copy a file between owners. Keep historical disks configured while references still use them. Assign uploads before `save()`, outside save observers, and save pending uploads before serialization or queueing the model.
