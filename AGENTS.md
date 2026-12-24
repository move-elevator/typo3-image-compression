# AGENTS.md

## Project overview

TYPO3 extension (`typo3_image_compression`) that automatically compresses images uploaded to the TYPO3 backend, using the TinyPNG API or local tools (optimized tools, ImageMagick/GraphicsMagick). It also offers a batch CLI command, backup and restore of originals, and backend integration (toolbar statistics, file metadata, system report).

- Package: `move-elevator/typo3-image-compression`, namespace `MoveElevator\Typo3ImageCompression` (PSR-4, `Classes/`)
- Requirements: PHP 8.2 to 8.5, TYPO3 12.4, 13.4 and 14.3, `ext-fileinfo`
- Only FAL storages with the built-in `Local` driver are compressed

## Structure

- `Classes/Compression/` `CompressorInterface` and providers (`TinifyCompressor`, `LocalToolsCompressor`, `LocalBasicCompressor`), `CompressorFactory`, `CompressorChain`, optional capability interfaces (quota, availability, MIME type aware)
- `Classes/Message/` and `Classes/MessageHandler/` `CompressImageMessage` and its handler (Symfony Messenger)
- `Classes/EventListener/` upload, replace, delete, file list and toolbar listeners, `Classes/Event/` before and after compression events
- `Classes/Command/` `imagecompression:compressImages`, restore and prune backups commands
- `Classes/Backup/`, `Classes/Backend/`, `Classes/ContextMenu/`, `Classes/Controller/` backup, restore and backend UI
- `Classes/Domain/`, `Classes/Resource/`, `Classes/Report/`, `Classes/Updates/`, `Classes/Utility/`, `Classes/Configuration/`, `Classes/Form/`
- `Configuration/` `Services.yaml`, `TCA/`, `Backend/`, `Extbase/`, `JavaScriptModules.php`
- `Resources/` templates, language files, JavaScript
- `Tests/Unit/` and `Tests/Functional/` PHPUnit tests, mirror `Classes/`
- `Tests/CGL/` separate Composer project with code style, static analysis and migration tooling. Its `composer.lock` is committed and updated by Renovate, so tool releases only reach CI through a Renovate PR
- `docs/` user documentation (`configuration.md`, `usage.md`)
- `.ddev/` DDEV setup and commands to install TYPO3 test instances

Architecture notes:

- Compression runs through a provider pattern. `Services.yaml` builds `CompressorInterface` via `CompressorFactory`. To add a provider, implement the interfaces and register it there.
- Upload and replace listeners dispatch a `CompressImageMessage` through `MessageBusInterface`. `CompressImageMessageHandler` (tagged `messenger.message_handler`) compresses. The default transport is synchronous, projects can route it to an async transport.
- Event listeners and commands are registered in `Services.yaml`, not with PHP attributes, to stay compatible with TYPO3 12.4.
- `RestoreFileProvider` (context menu) needs a priority below 100, the fixed priority of the core `FileProvider`. An equal priority silently overwrites that provider.
- `RestoreFileController` is registered `public: true` because TYPO3 resolves backend routes through the container. The restore UI submits via a detached `<form>` built in JavaScript, never a form nested in the file list markup.
- The file list restore button (`AfterFileListRendered`) only works on TYPO3 12.4 and 13.4, the event changed in 14.
- `AfterFileDeleted` runs `before: delete-processed-files-after-delete`. That core listener removes the `sys_file` row, and `backup_path` is not among the properties of the `File` object, so the backup path can only be read before it runs.

## Development commands

The project uses DDEV. Prefix commands with `ddev`.

```bash
ddev start
ddev composer install
ddev install all      # or: ddev install 13
ddev 13 typo3 cache:flush
```

Lint, fix, static analysis and migration run through `ddev cgl`, which executes the scripts of `Tests/CGL/composer.json`:

```bash
ddev cgl lint       # composer, editorconfig, php
ddev cgl fix        # composer, editorconfig, php
ddev cgl sca        # PHPStan
ddev cgl migration  # Rector
```

Single linters: `ddev cgl lint:composer`, `lint:editorconfig`, `lint:php`. Matching fixers: `fix:composer`, `fix:editorconfig`, `fix:php`.

## Testing

PHPUnit with unit tests (`phpunit.xml`) and functional tests (`FunctionalTests.xml`, TYPO3 testing framework). Test classes use PHPUnit attributes (`#[Test]`, `#[CoversClass]`).

```bash
ddev composer test              # unit and functional
ddev composer test:unit         # without coverage
ddev composer test:functional
ddev composer test:coverage     # both suites, merged with phpcov into .Build/coverage/
```

CI runs the shared `tests-typo3` workflow on TYPO3 12.4, 13.4 and 14.3, PHP 8.2 to 8.5, with `highest` and `lowest` dependencies. The CGL workflow runs the linters on every push.

## Code style and static analysis

- PHP CS Fixer with `konradmichalik/php-cs-fixer-preset`, config in `Tests/CGL/.php-cs-fixer.php`. The fixer generates the license header, run `ddev cgl fix:php`
- `declare(strict_types=1);` in every PHP file
- PHPStan level 8 with baseline, config in `Tests/CGL/phpstan.neon`
- Rector config in `Tests/CGL/rector.php`
- `composer-dependency-analyser` and `composer-require-checker` check dependencies
- EditorConfig is enforced via `.editorconfig`
- Secret scanning ignores are listed in `.gitleaksignore`
- Read the current time from the TYPO3 date aspect. `BackupService` and `Domain\Repository\FileRepository` take `Context $context = new Context()` as last constructor argument, `CompressorTrait` resolves it with `GeneralUtility::makeInstance(Context::class)`. `time()`, `date()` without a timestamp and `new DateTimeImmutable()` without an argument are disallowed in `Classes/` by `konradmichalik/phpstan-typo3-preset`, tests are exempt. Tests that reach this code need `#[FreezeTime('now')]` from `konradmichalik/ttt`, otherwise TYPO3 reports `Undefined global variable $EXEC_TIME`
- Exception codes are checked by `konradmichalik/phpstan-exception-codes`: every `throw` needs a code between `1000000000` and `2147483647`, and a code is thrown in one place only
- Dead code is found by `shipmonk/dead-code-detector` with `konradmichalik/phpstan-typo3-dead-code`, which knows the TYPO3 entry points. A public member kept for other packages gets `@api` in its PHPDoc. Framework overrides are ignored in `Tests/CGL/phpstan-baseline.neon`, because TYPO3, Symfony and PHPUnit are not in the vendor directory of `Tests/CGL`. After a change to configuration, `Services.yaml` or templates alone run `vendor/bin/phpstan clear-result-cache` there first
- Tests change global state through the `konradmichalik/ttt` attributes. Its PHPStan rule `ttt.directGlobalState` is loaded from the root `vendor/` (the `autoload` entry in `Tests/CGL/composer.json`, ttt cannot be required there next to the root `replace`). Existing direct changes with mocks are ignored in the baseline, new tests use the attributes

## Git workflow

- Commit format: `<type>: <description>` with type one of `feat`, `fix`, `refactor`, `docs`, `test`, `chore`, `perf`, `ci`
- The type is mandatory on commits and on PR titles. `.github/workflows/pr-labels.yml` turns it into a label and `.github/release.yml` sorts the generated release notes by it: `feat` and `perf` are Improved, `fix` is Fixed, `docs` is Documentation, `chore(deps)` is Dependencies, the rest is Changed. The scope `security` (`fix(security):`) marks a security fix, a `!` (`feat!:`) a breaking change
- Single-line messages, no co-author trailers
- One commit per logical change, open a pull request against `main`
