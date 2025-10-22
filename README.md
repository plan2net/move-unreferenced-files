# Move Unreferenced Files (p2n_move-unreferenced-files)

This TYPO3 extension moves unreferenced files from a source folder to a target folder, helping to keep your file storage clean.

## Requirements

- TYPO3 v12.4 or v13.4
- PHP 8.1+

## Installation

Install via Composer:

`composer require plan2net/move-unreferenced-files`

## Usage

Run the command to move unreferenced files:

`./vendor/bin/typo3 plan2net:file:moveUnreferenced <source-folder> <target-folder>`

Where:

- `<source-folder>` and `<target-folder>` are FAL combined identifiers (e.g., `1:foldername`).

Example:

`./vendor/bin/typo3 plan2net:file:moveUnreferenced 1:testfolder-source 1:testfolder-target`


## Features

- Moves files not referenced in the database.
- Cleans up corresponding `.webp` files.
- Skips blacklisted files and folders.
- Deletes empty folders.
