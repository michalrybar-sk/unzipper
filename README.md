# The Unzipper

The Unzipper extracts .zip, .rar, .tar and .gz/tar.gz archives on webservers and creates .zip or .tar archives of a directory.
It's handy if you do not have shell access, e.g. to download a whole WordPress installation or to upload a large site as a single archive.

This fork is extended for very large sites:

* chunked unzip with streamed writes (resumable, progress bar)
* chunked zip/tar in two phases (directory enumeration, then archiving)
* streaming TAR writer, recommended for 50k+ files (no re-reading the archive between batches)
* exclude patterns (fnmatch syntax, matched against the relative path and the file name)
* exclude presets for WordPress (see below)
* zip-slip protection, optional password, error log capped at the last 100 entries


## Requirements
PHP 7.0 or newer. ZipArchive for .zip, Phar for .tar, zlib for .gz, RarArchive for .rar.


## Usage
* Upload unzipper.php to the directory you want to work in.
* Optional: set `UNZIPPER_PASSWORD` at the top of the file.
* Open unzipper.php in the browser.
* Delete unzipper.php from the server when you are done.

### Extract an archive
* Choose an archive from the current directory.
* (Optional) set a target subdirectory, defaults to the current directory.
* Click "Rozbaliť". Batches continue automatically until done.

### Create an archive
* Choose TAR (recommended, compress locally with `gzip`) or ZIP.
* (Optional) set the directory to archive, defaults to the current directory.
* Pick exclude presets and/or add your own patterns.
* Click "Vytvoriť archív".

### Exclude presets
Extensions are matched case-insensitively (`.JPG` = `.jpg`). All presets are checked by default.

| Preset | Scope | Excludes |
|---|---|---|
| Images | `wp-content/uploads` only | jpg, png, webp, avif, svg, ico, heic, psd, … |
| Video and audio | `wp-content/uploads` only | mp4, mov, webm, mp3, wav, … |
| Documents | `wp-content/uploads` only | pdf, doc(x), xls(x), ppt(x), csv, … |
| Logs | whole tree | `*.log`, `error_log`, `php_errorlog` |
| Backups, DB dumps, archives | whole tree | zip, tar, gz, sql, wpress, jpa, daf, `*.bak-*`, UpdraftPlus / All-in-One WP Migration / Duplicator / BackWPup folders |
| Cache | whole tree | `wp-content/cache`, `litespeed`, `et-cache`, `upgrade`, `upgrade-temp-backup` |

Images, media and documents are skipped in uploads only, so theme and plugin assets stay in the archive.
The backups preset also skips .zip/.sql inside themes and plugins (e.g. bundled TGM plugin zips). Uncheck it if you need them.


## Version
0.5.1. Use at your own risk.


## License
Released under GNU/GPL v3


## Credits
Original Unzipper by Andreas Tasch (attec.at), https://github.com/ndeet/unzipper
Extended by Michal Rybár, https://michalrybar.sk
