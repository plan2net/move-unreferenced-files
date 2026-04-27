# Move Unreferenced Files (p2n_move-unreferenced-files)

This TYPO3 extension moves unreferenced files from a source folder to a target folder, helping to keep your file storage clean.

## Requirements

- TYPO3 v12.4, v13.4 or v14.0
- PHP 8.1+

## Installation

Install via Composer:

`composer require plan2net/move-unreferenced-files`

## Usage

Run the command to move unreferenced files:

`./vendor/bin/typo3 plan2net:file:moveUnreferenced <source-folder> <target-folder>`

Where:

- `<source-folder>` and `<target-folder>` are FAL combined identifiers (e.g., `1:foldername`).
- Source and target must be in the same FAL storage.
- The target folder is excluded automatically when it is inside the source tree.

Before any files are moved, the command asks whether the TYPO3 reference index was updated. Run this first:

`./vendor/bin/typo3 referenceindex:update`

Then confirm the prompt with `Y`. For non-interactive runs, pass `--refindex-updated` after updating the reference index explicitly.

Example:

`./vendor/bin/typo3 plan2net:file:moveUnreferenced 1:/testfolder-source/ 1:/testfolder-target/`

When the source is the complete default fileadmin storage (`1:/`), use a target inside the same storage, for example:

`./vendor/bin/typo3 plan2net:file:moveUnreferenced 1:/ 1:/unreferencedFiles/`

This moves files to `public/fileadmin/unreferencedFiles/` for the default local fileadmin storage.

## Configuration

### Ignored folders

The extension configuration field `ignoredFolders` contains a comma-separated list of FAL folder identifiers that are skipped completely.
The storage UID is required, so ignores are explicit and do not accidentally apply to another storage with the same folder name.

Use TYPO3's canonical folder identifier form:

- `1:/bilderpool/`

Multiple ignored folders:

`1:/bilderpool/, 1:/form_definitions/, 1:/Icon_Element/`

With source `1:/`, these entries skip `/bilderpool/`, `/form_definitions/`, and `/Icon_Element/` in storage 1 including all nested files and folders.


## Features

- Moves files not referenced in the database.
- Cleans up corresponding `.webp` files.
- Skips blacklisted files and folders.
- Deletes empty folders.

## What counts as "unreferenced"

A file is unreferenced when `sys_refindex` has no rows pointing at it from any table other than `sys_file_metadata`. This includes FAL relations and soft references (RTE/typolink, `t3://file?uid=…`, TCA `softref` fields). 
A stale `sys_refindex` produces false positives - always run `referenceindex:update` first.

## What is never moved

- Folders listed in `ignoredFolders` (see Configuration).
- Direct subfolders of `BE/groupHomePath` and `BE/userHomePath` — kept even when empty. Nested subfolders may still be deleted.
- `user_upload/` — protected by name.
- Blacklisted folders: `_processed_`, `_temp_`, `_recycler_`, `_thumbs`.
- Blacklisted files: `.htaccess`, `index.html`.
- The target folder when it lives inside the source tree.

## Behaviour notes

- `.webp` companion files are **deleted, not moved** after the original moves.
- Empty source folders are deleted unless protected (as above).
- Empty target subfolders may remain because the target tree mirrors every visited source folder, including ones that contributed no moves. Sweep them after a run if needed:
  ```bash
  find <path-to-storage>/<target>/ -type d -empty           # preview
  find <path-to-storage>/<target>/ -type d -empty | wc -l   # amount
  find <path-to-storage>/<target>/ -type d -empty -delete   # cleanup
  ```
- Safe to re-run. Subsequent runs only move files that became unreferenced since the previous run.
- CLI-only - `schedulable: false`. Not exposed to the TYPO3 Scheduler so a stale `sys_refindex` cannot silently mass-move files.

## Development

```bash
composer install
composer run test          # PHPUnit 13 — use --testdox / --debug instead of -v
composer lint              # psalm + php-cs-fixer + phpcs (dry-run)
composer lint:fix          # auto-fix style
```

CI matrix: TYPO3 ^12.4 / ^13.4 / ^14.0 against PHP 8.1–8.5 (see `Build/gitlab-ci.yml`).
