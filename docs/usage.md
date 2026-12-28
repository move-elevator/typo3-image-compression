# Usage

Once configured, all images with a supported MIME type that are added or replaced through FAL are compressed automatically, see [Which uploads are compressed](#which-uploads-are-compressed). The sections below cover automatic compression, batch processing existing images, and the backend UI surfaces the extension adds.

## Automatic compression

By default, compression runs synchronously within the upload request. To run it on a queue worker instead (recommended with the `tinify` provider, so an editor's upload does not wait on a round trip to the TinyPNG API), route `MoveElevator\Typo3ImageCompression\Message\CompressImageMessage` to an async [Messenger transport](https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/ApiOverview/MessageBus/Index.html). If processed files of the image were created before the compression ran, they are deleted and the page cache (cache group `pages`) is flushed, because their successors get new URLs. Example:

```php
// config/system/additional.php
$GLOBALS['TYPO3_CONF_VARS']['SYS']['messenger']['routing'][\MoveElevator\Typo3ImageCompression\Message\CompressImageMessage::class] = 'doctrine';
```

With that in place, run `vendor/bin/typo3 messenger:consume doctrine` (typically as a scheduler task) to process compressions in the background.

### Which uploads are compressed

Compression is triggered whenever a file is added or replaced through FAL, regardless of the request context. Besides uploads in the backend this includes:

- frontend uploads stored through FAL, for example by the file upload element of EXT:form
- files added or replaced by CLI commands, scheduler tasks or other extensions through the FAL API

Without an async transport, visitors wait for the compression too. With `tinify`, these images are sent to the TinyPNG API like any other upload and count against the API quota. Images uploaded by website visitors can contain personal data, so include this transfer in the site's privacy documentation.

To keep the uploads of one context out, store them in a dedicated folder and add that folder to [`excludeFolders`](configuration.md#excludefolders). For EXT:form, set the upload folder of the file upload element to, for example, `1:/form_uploads/` and add `/form_uploads/` to `excludeFolders`.

## `imagecompression:compressImages`

> [!IMPORTANT]
> Before running the CLI command, ensure your TYPO3 file index is up to date. Run the scheduler task **"File Abstraction Layer: Update storage index"** first.

```bash
vendor/bin/typo3 imagecompression:compressImages [<limit>] [-p|--include-processed] [-r|--retry-errors] [-d|--dry-run] [-s|--storage=<uid>] [--folder=<path>] [--no-cache-flush]
```

Compresses images that were uploaded before the extension was installed, or that were skipped by an earlier run. Only MIME types that the active provider can handle are selected. A file that cannot be compressed (missing, empty or rejected by the tool) is recorded as failed and not selected again until `--retry-errors`. The whole page cache (cache group `pages`) is flushed once per run, only if at least one original file was compressed, because its processed files are regenerated under new URLs. Compressed processed files keep their URL and do not cause a flush. The run's summary reports compressed, skipped (excluded folder, below the minimum saving threshold) and failed files separately, so it distinguishes "nothing to do" from "something went wrong".

```bash
# Compress up to 100 original images (default)
vendor/bin/typo3 imagecompression:compressImages
```

### `limit`

Number of files to process. Default: `100`. A file that is skipped without a recorded status, for example by a `BeforeImageCompressionEvent` listener or by `debug` mode with `tinify`, stays selectable. The time of the attempt is recorded and files never tried come first, so such files move to the back and cannot block the files behind them in later runs. The same applies to `--retry-errors` and to processed files, for example after a transient TinyPNG error.

```bash
vendor/bin/typo3 imagecompression:compressImages 50
```

### `--include-processed`, `-p`

Also compress processed files (thumbnails, crops, etc.), in addition to originals. Omit this flag to save API quota: processed files are regenerated from already-compressed originals anyway. Originals are compressed first, processed files get the remaining limit. Compressing an original deletes its processed files, so they are not compressed twice. A processed file is selected only if its original would be: outside `excludeFolders` and inside `--storage` and `--folder`.

```bash
vendor/bin/typo3 imagecompression:compressImages --include-processed
```

### `--retry-errors`, `-r`

Retry compression for files that previously failed, clearing the error status on success. A failed attempt is recorded with its time, and files tried least recently come first, so a limit smaller than the number of failed files still gets through all of them over several runs.

```bash
vendor/bin/typo3 imagecompression:compressImages --retry-errors
```

### `--no-cache-flush`

Skip the page cache flush after the run. Until the page cache is flushed, cached pages that show a compressed original reference its deleted processed files, so the images are missing there. The run prints a reminder.

```bash
vendor/bin/typo3 imagecompression:compressImages --no-cache-flush
```

> [!TIP]
> To work off a large backlog without emptying the page cache on every scheduler interval, either run few runs with a high limit off-peak, or run a series with `--no-cache-flush` off-peak (narrowed down with `--storage` and `--folder` if needed) and flush once at the end with `vendor/bin/typo3 cache:flush --group pages`.

<details>
<summary>Combining all options</summary>

```bash
vendor/bin/typo3 imagecompression:compressImages 200 --include-processed --retry-errors
```

</details>

> [!TIP]
> When using the `tinify` provider, omit `--include-processed` to conserve your monthly API quota.

## Backup & restore

Compression overwrites the original file in place. Enable [`enableBackup`](configuration.md#backup--restore) to keep a copy outside FAL (`var/image_compression/backup/`, not indexed, not shown in the file list) right before a compressed version replaces it, so it can be restored later. A restored file is excluded from batch compression until it is compressed again explicitly. The hash of the compressed result is stored with the file: compressing that result again keeps the backup of the original, while any other content, such as a new upload over the file, gets its own backup. For a file with a stored hash, a restore only ever returns the original of the content the file holds now. A backup of earlier content is dropped, and deleted unless another file with identical content shares it, when new content is uploaded, when a compression ends without replacing the file (already optimal or failed) and at the latest when a restore is attempted. A file compressed before the hash was stored has none: its backup is kept and restored as before until new content is uploaded over the file, and the next compression that replaces the file backs it up again. Deleting a file, including a move to a recycler folder, also deletes its backup, unless another file with identical content shares it.

A "Restore original file" action appears for any file with a backup, in two places: the file list's right-click context menu (List and Grid/Tiles view, all supported TYPO3 versions) and, on TYPO3 v12.4/v13.4, the List-view row's "More options" dropdown. From the CLI:

```bash
vendor/bin/typo3 imagecompression:restore <uid>
vendor/bin/typo3 imagecompression:restore --all
```

Restores the given file (or every file with a backup) and deletes its processed files, which TYPO3 creates again when a page needs them. The action and the command both flush the page cache afterwards, because cached pages may still reference the deleted files.

```bash
vendor/bin/typo3 imagecompression:pruneBackups [--dry-run]
```

Deletes backups older than [`backupRetentionDays`](configuration.md#backup--restore). `--dry-run` reports how many backups would be deleted without deleting them. A retention of `0` disables pruning, backups are then kept indefinitely.

## Backend integration

- **Upload progress** — the file list's drag-uploader shows a "Compressing…" label while a JPEG or PNG upload is being processed.
- **System information toolbar** — shows current TinyPNG API usage (`compressed / limit`). Only appears when the `tinify` provider is active, an API key is configured, and [`systemInformationToolbar`](configuration.md#systeminformationtoolbar-showcompressionstatus-showstatusreport) is enabled.
- **System Reports** (`Admin Tools > System Reports`) — the active provider, compression statistics for original and processed files, total bytes saved, and (with `tinify`) API usage. Controlled by [`showStatusReport`](configuration.md#systeminformationtoolbar-showcompressionstatus-showstatusreport).
- **File metadata** (`sys_file_metadata`) — per-file compression status and error messages, next to the file's other metadata. Controlled by [`showCompressionStatus`](configuration.md#systeminformationtoolbar-showcompressionstatus-showstatusreport).

## See also

- [Configuration](configuration.md) — providers, every extension configuration option, and quality tuning
