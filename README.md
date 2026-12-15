# The Unzipper

The Unzipper extracts .zip, .rar, .tar and .gz/tar.gz archives on webservers and creates .zip or .tar archives of a directory.
It's handy if you do not have shell access, e.g. to download a whole WordPress installation or to upload a large site as a single archive.

This fork is extended for very large sites:

* chunked unzip with streamed writes (resumable, progress bar)
* chunked zip/tar in two phases (directory enumeration, then archiving)
* streaming TAR writer, recommended for 50k+ files (no re-reading the archive between batches)
* exclude patterns (fnmatch syntax, matched against the relative path and the file name)
* exclude presets for WordPress (see below)
* download an archive from a URL server-to-server (HTTP Range, resumable) – migration between hostings
* chunked TAR extraction (own reader: ustar, GNU long names, PAX), no time limit issues on large archives
* zip-slip protection, optional password, error log capped at the last 100 entries


## Requirements
PHP 7.0 or newer. ZipArchive for .zip, Phar for creating .tar, zlib for .gz, RarArchive for .rar,
cURL or `allow_url_fopen` for downloading from a URL.


## Usage
* Upload unzipper.php to the directory you want to work in.
* Optional: set `UNZIPPER_PASSWORD` at the top of the file.
* Open unzipper.php in the browser.
* Delete unzipper.php from the server when you are done.

### Extract an archive
* Choose an archive from the current directory.
* (Optional) set a target subdirectory, defaults to the current directory.
* (Optional) "Odstrániť prvý adresár" strips the top-level folder (`web/wp-config.php` → `wp-config.php`).
* Click "Rozbaliť". Batches continue automatically until done.

.zip and .tar are extracted in batches. A .tar.gz is first decompressed to .tar in a single request, then extracted in batches.
Symlinks and paths leading outside the target directory are skipped and reported.

### Migrate a site between hostings
1. On the old hosting: upload unzipper.php, set the password, create a TAR of the site root
   (exclude presets as needed). The default archive name contains a random suffix so it can't be guessed.
2. On the new hosting: upload unzipper.php, set the password, paste the archive URL into
   "Stiahnuť archív z URL" and click "Stiahnuť". The file is downloaded in 32 MB ranges straight from the old server;
   after a network error it resumes from where it stopped. Optional basic auth credentials are kept in the session only.
3. Extract it with "Odstrániť prvý adresár" checked.
4. **Delete the archive and unzipper.php on both hostings.** The archive contains `wp-config.php` with database credentials.

Only .zip, .tar and .gz files can be downloaded (so the tool can't be used to drop a .php file into the web root).
Files only – migrate the database and update `wp-config.php` / URLs separately.
Empty directories are not included in archives created by the zipper.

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
0.6.0. Use at your own risk.


## License
Released under GNU/GPL v3


## Credits
Original Unzipper by Andreas Tasch (attec.at), https://github.com/ndeet/unzipper
Extended by Michal Rybár, https://michalrybar.sk
