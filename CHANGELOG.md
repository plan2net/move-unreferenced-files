# Changelog

## 4.0.0 — 2026-12-16

### Breaking

- Dropped support for PHP 8.1 (end of life). The minimum supported PHP version is now 8.2.
- The extension key was renamed from `p2n_move-unreferenced-files` to `move-unreferenced-files`. Move your extension configuration (e.g. `ignoredFolders`) to the new key, there is no fallback.

### Changed

- Continuous integration moved from GitLab CI to GitHub Actions.
- Removed the internal "P2N" prefix from the package description.

## 3.1.0 — 2026-07-08

### Added

- Reusable `FileMoveService` for project-specific commands that need shared folder creation, mirrored target-folder resolution, file moving with rename-on-conflict behavior, and empty folder cleanup.

### Changed

- The `plan2net:file:moveUnreferenced` command now uses the shared file move service for target subfolder creation and file moves.
- Removed `roave/security-advisories` from development requirements and configured Composer audit not to block insecure packages.
  - This allows the use of packages that are known to be insecure but are required for older non eLTS versions of TYPO3.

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
