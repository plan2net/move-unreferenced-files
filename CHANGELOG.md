# Changelog

## 3.0.0 — 2026-04-27

### Breaking

- The command requires confirmation that `referenceindex:update` was run. Non-interactive runs without `--refindex-updated` exit with `FAILURE`.

### Added

- TYPO3 v14.0 support.
- `ignoredFolders` configuration: comma-separated FAL combined identifiers (`1:/folder/`) are skipped completely. Storage UID is mandatory.
- Direct subfolders of `BE/groupHomePath` and `BE/userHomePath` are kept even when empty.
- Same-storage validation: source and target must share the same storage UID.
- Target folder auto-excluded when inside the source tree.
- Target subfolders are created only when a file is actually moved into them.
- Unit test suite.

## 2.0.1 — 2025-10-22

- Added `README.md`.

## 2.0.0 — 2025-10-17

- TYPO3 v12.4 compatibility.

## 1.0.1 — 2025-09-26

- Initial release.
