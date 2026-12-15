<?php
/**
 * Unzipper + Zipper s podporou chunked spracovania.
 *
 * Pôvodný autor: Andreas Tasch (attec.at) – v0.1.1
 * Rozšírené pre veľmi veľké weby:
 *   - chunked unzip s streamovaným zápisom (getStream + stream_copy_to_stream)
 *   - chunked zip s dvoma fázami (enumeration + archiving)
 *   - TAR mód (PharData) – odporúčaný pre >500k súborov (žiadne O(n²))
 *   - exclude patterny (vynechanie node_modules, cache, .git, ...)
 *   - exclude presety (obrázky/médiá/dokumenty v uploads, logy, zálohy, cache)
 *   - resume / progress / zip-slip ochrana / voliteľné heslo
 *   - cap chýb na posledných 100 (state file nenarastá)
 *
 * @license GNU GPL v3
 * @version 0.5.1
 */

define('VERSION', '0.5.1');

// === Konfigurácia ===========================================================
// Heslo (odporúčané!). Ak je prázdne, ochrana je vypnutá.
define('UNZIPPER_PASSWORD', '');

// Limity jednej dávky – OR kombinácia, končíme keď splní hocijaký.
define('CHUNK_FILES', 2000);             // max počet súborov v jednej dávke
define('CHUNK_BYTES', 250 * 1024 * 1024);// max bajtov v jednej dávke (250 MB)
define('CHUNK_SECONDS', 20);             // max sekúnd v jednej dávke
define('CHUNK_DIRS', 1000);              // max adresárov enumerovaných v dávke
define('MAX_ERRORS_KEPT', 100);          // koľko posledných chýb si pamätáme

// Predvolené exclude patterny pre WP (užívateľ ich môže prepísať v UI)
define('DEFAULT_EXCLUDES', "wp-content/cache\nwp-content/uploads/cache\nnode_modules\n.git\n.svn\n*.log\nerror_log\n.DS_Store\nThumbs.db");
// ===========================================================================

@set_time_limit(0);
@ignore_user_abort(true);
@ini_set('memory_limit', '512M');
@ini_set('max_execution_time', '0');

session_start();

$timestart = microtime(true);
$GLOBALS['status'] = array();

// --- Helpers ----------------------------------------------------------------

function mr_unzipper_state_path() { return __DIR__ . '/.unzipper-state.json'; }
function mr_unzipper_dirqueue_path() { return __DIR__ . '/.unzipper-zip-dirqueue.txt'; }
function mr_unzipper_filelist_path() { return __DIR__ . '/.unzipper-zip-filelist.txt'; }

function mr_unzipper_load_state() {
    $p = mr_unzipper_state_path();
    if (!file_exists($p)) return null;
    $raw = @file_get_contents($p);
    if ($raw === false || $raw === '') return null;
    $s = @json_decode($raw, true);
    return is_array($s) ? $s : null;
}

function mr_unzipper_save_state($state) {
    // Capni errors na posledných MAX_ERRORS_KEPT, aby state file nenarastal
    if (!empty($state['errors']) && is_array($state['errors'])) {
        $state['errors'] = array_slice($state['errors'], -MAX_ERRORS_KEPT);
    }
    @file_put_contents(mr_unzipper_state_path(), json_encode($state), LOCK_EX);
}

function mr_unzipper_clear_state() {
    foreach (array(
        mr_unzipper_state_path(),
        mr_unzipper_dirqueue_path(),
        mr_unzipper_filelist_path(),
    ) as $p) {
        if (file_exists($p)) @unlink($p);
    }
}

function mr_unzipper_format_bytes($b) {
    if ($b < 1024) return $b . ' B';
    if ($b < 1048576) return round($b / 1024, 1) . ' KB';
    if ($b < 1073741824) return round($b / 1048576, 1) . ' MB';
    return round($b / 1073741824, 2) . ' GB';
}

/**
 * Bezpečné rozlíšenie cieľovej cesty – ochrana proti zip-slip.
 */
function mr_unzipper_safe_path($base, $relative) {
    $relative = str_replace('\\', '/', $relative);
    $relative = ltrim($relative, '/');
    $parts = array();
    foreach (explode('/', $relative) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') {
            if (empty($parts)) return false;
            array_pop($parts);
            continue;
        }
        $parts[] = $seg;
    }
    $rel = implode('/', $parts);
    $full = rtrim($base, '/\\') . '/' . $rel;

    $baseReal = realpath($base);
    if ($baseReal === false) {
        @mkdir($base, 0755, true);
        $baseReal = realpath($base);
    }
    if ($baseReal === false) return false;

    $fullNorm = str_replace('\\', '/', $full);
    $baseNorm = rtrim(str_replace('\\', '/', $baseReal), '/') . '/';
    if (strpos($fullNorm, $baseNorm) !== 0 && rtrim($fullNorm, '/') . '/' !== $baseNorm) {
        return false;
    }
    return $full;
}

/**
 * Porovná cestu (relatívnu k zdroju) voči zoznamu glob patternov.
 */
function mr_unzipper_matches_excludes($relPath, $patterns) {
    if (empty($patterns)) return false;
    $basename = basename($relPath);
    $relPath = str_replace('\\', '/', $relPath);

    foreach ($patterns as $p) {
        $p = trim($p);
        if ($p === '' || $p[0] === '#') continue;
        if (fnmatch($p, $basename)) return true;
        if (fnmatch($p, $relPath)) return true;
        // Implicitne match aj na kdekoľvek v ceste: "node_modules" matchne aj "a/b/node_modules/c"
        if (strpos($p, '*') === false && strpos($p, '?') === false) {
            $segments = explode('/', $relPath);
            foreach ($segments as $seg) {
                if ($seg === $p) return true;
            }
            // prefixové matche typu "wp-content/cache"
            if (strpos($relPath . '/', $p . '/') === 0) return true;
            if (strpos('/' . $relPath, '/' . $p . '/') !== false) return true;
        }
    }
    return false;
}

function mr_unzipper_parse_excludes($raw) {
    if (!is_string($raw) || $raw === '') return array();
    $lines = preg_split("/\r\n|\r|\n/", $raw);
    $out = array();
    foreach ($lines as $l) {
        $l = trim($l);
        if ($l !== '' && $l[0] !== '#') $out[] = $l;
    }
    return $out;
}

/**
 * Preset skupiny na rýchle vylúčenie pri zipovaní.
 *   scope    'uploads' = prípony sa vynechajú len vo wp-content/uploads,
 *            'all'     = v celom strome (aj v pluginoch a téme)
 *   exts     prípony, porovnávajú sa bez ohľadu na veľkosť písmen
 *   patterns pridajú sa k bežným exclude patternom (rovnaká logika ako textarea)
 */
function mr_unzipper_exclude_presets() {
    return array(
        'images' => array(
            'label'    => 'Obrázky',
            'scope'    => 'uploads',
            'exts'     => array('jpg', 'jpeg', 'jpe', 'png', 'gif', 'webp', 'avif', 'bmp', 'tif', 'tiff', 'svg', 'ico', 'heic', 'heif', 'psd'),
            'patterns' => array(),
            'default'  => true,
        ),
        'media' => array(
            'label'    => 'Video a audio',
            'scope'    => 'uploads',
            'exts'     => array('mp4', 'm4v', 'mov', 'avi', 'mkv', 'webm', 'wmv', 'flv', 'mpg', 'mpeg', '3gp', 'mp3', 'wav', 'ogg', 'oga', 'm4a', 'flac', 'aac', 'wma'),
            'patterns' => array(),
            'default'  => true,
        ),
        'documents' => array(
            'label'    => 'Dokumenty',
            'scope'    => 'uploads',
            'exts'     => array('pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'csv'),
            'patterns' => array(),
            'default'  => true,
        ),
        'logs' => array(
            'label'    => 'Logy',
            'scope'    => 'all',
            'exts'     => array('log'),
            'patterns' => array('error_log', 'php_errorlog'),
            'default'  => true,
        ),
        'backups' => array(
            'label'    => 'Zálohy, DB dumpy a archívy',
            'scope'    => 'all',
            'exts'     => array('zip', 'tar', 'gz', 'tgz', 'bz2', 'rar', '7z', 'sql', 'wpress', 'bak', 'jpa', 'daf'),
            'patterns' => array('*.bak-*', 'wp-content/ai1wm-backups', 'wp-content/updraft', 'backups-dup-lite', 'backups-dup-pro', 'wp-snapshots', 'backwpup-*-backups'),
            'default'  => true,
        ),
        'cache' => array(
            'label'    => 'Cache a dočasné adresáre',
            'scope'    => 'all',
            'exts'     => array(),
            'patterns' => array('wp-content/cache', 'wp-content/uploads/cache', 'wp-content/litespeed', 'wp-content/et-cache', 'wp-content/upgrade', 'wp-content/upgrade-temp-backup'),
            'default'  => true,
        ),
    );
}

/**
 * Z vybraných kľúčov presetov poskladá prípony (rozdelené podľa scope) a patterny.
 * Prípony sú kľúče poľa kvôli O(1) lookupu.
 */
function mr_unzipper_compile_presets($keys) {
    $all = mr_unzipper_exclude_presets();
    $out = array('keys' => array(), 'exts_all' => array(), 'exts_uploads' => array(), 'patterns' => array());
    foreach ((array)$keys as $k) {
        if (!is_string($k) || !isset($all[$k]) || in_array($k, $out['keys'], true)) continue;
        $p = $all[$k];
        $bucket = ($p['scope'] === 'uploads') ? 'exts_uploads' : 'exts_all';
        foreach ($p['exts'] as $e) $out[$bucket][strtolower($e)] = 1;
        foreach ($p['patterns'] as $pat) $out['patterns'][] = $pat;
        $out['keys'][] = $k;
    }
    return $out;
}

/** Leží relatívna cesta vo wp-content/uploads? (zdroj = root WP alebo wp-content) */
function mr_unzipper_is_in_uploads($relPath) {
    $relPath = str_replace('\\', '/', $relPath);
    if (strpos($relPath, 'uploads/') === 0) return true;
    return strpos('/' . $relPath, '/wp-content/uploads/') !== false;
}

/** Match súboru voči príponám z presetov. */
function mr_unzipper_matches_preset_ext($relPath, $extsAll, $extsUploads) {
    if (empty($extsAll) && empty($extsUploads)) return false;
    $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
    if ($ext === '') return false;
    if (isset($extsAll[$ext])) return true;
    if (isset($extsUploads[$ext]) && mr_unzipper_is_in_uploads($relPath)) return true;
    return false;
}

// --- Password gate ----------------------------------------------------------

if (UNZIPPER_PASSWORD !== '') {
    if (isset($_POST['mr_login_pwd'])) {
        if (hash_equals(UNZIPPER_PASSWORD, (string)$_POST['mr_login_pwd'])) {
            $_SESSION['mr_unzipper_auth'] = true;
        }
    }
    if (isset($_GET['logout'])) {
        unset($_SESSION['mr_unzipper_auth']);
    }
    if (empty($_SESSION['mr_unzipper_auth'])) {
        ?>
        <!doctype html><html><head><meta charset="utf-8"><title>Login</title>
        <style>body{font-family:Arial;max-width:360px;margin:80px auto;padding:20px}
        input{width:100%;padding:8px;font-size:14px;margin-top:8px}
        button{margin-top:12px;padding:10px 20px;background:#378de5;color:#fff;border:0;font-size:14px}</style>
        </head><body>
        <h2>Unzipper – prihlásenie</h2>
        <form method="post">
            <label>Heslo<input type="password" name="mr_login_pwd" autofocus></label>
            <button type="submit">Prihlásiť</button>
        </form>
        </body></html>
        <?php
        exit;
    }
}

// --- Dispatcher -------------------------------------------------------------

$unzipper = new Unzipper();

if (isset($_POST['cancel'])) {
    mr_unzipper_clear_state();
    $GLOBALS['status'] = array('info' => 'Priebeh resetnutý.');
}

if (isset($_POST['dounzip'])) {
    mr_unzipper_clear_state();
    $archive = isset($_POST['zipfile']) ? strip_tags($_POST['zipfile']) : '';
    $destination = isset($_POST['extpath']) ? strip_tags($_POST['extpath']) : '';
    $skipExisting = !empty($_POST['skip_existing']);
    $unzipper->startUnzip($archive, $destination, $skipExisting);
}

if (isset($_POST['dozip'])) {
    mr_unzipper_clear_state();
    $zippath = !empty($_POST['zippath']) ? strip_tags($_POST['zippath']) : '.';
    $format = (isset($_POST['archive_format']) && $_POST['archive_format'] === 'tar') ? 'tar' : 'zip';
    $excludes = mr_unzipper_parse_excludes(isset($_POST['excludes']) ? $_POST['excludes'] : '');
    $zipname = !empty($_POST['zipname'])
        ? strip_tags($_POST['zipname'])
        : 'zipper-' . date('Y-m-d--H-i') . ($format === 'tar' ? '.tar' : '.zip');
    $presetKeys = (isset($_POST['presets']) && is_array($_POST['presets'])) ? $_POST['presets'] : array();
    Zipper::startZip($zippath, $zipname, $format, $excludes, $presetKeys);
}

if (isset($_POST['continue'])) {
    $state = mr_unzipper_load_state();
    if ($state) {
        if ($state['mode'] === 'unzip') {
            $unzipper->runUnzipChunk($state);
        } elseif ($state['mode'] === 'zip') {
            Zipper::runZipChunk($state);
        }
    } else {
        $GLOBALS['status'] = array('info' => 'Žiadny rozpracovaný proces.');
    }
}

$state = mr_unzipper_load_state();
$timeend = microtime(true);
$time = round($timeend - $timestart, 4);

/**
 * Class Unzipper
 */
class Unzipper {

    public $localdir = '.';
    public $zipfiles = array();

    public function __construct() {
        if ($dh = opendir($this->localdir)) {
            while (($file = readdir($dh)) !== false) {
                $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                if (in_array($ext, array('zip', 'gz', 'rar', 'tar'), true)) {
                    $this->zipfiles[] = $file;
                }
            }
            closedir($dh);
            if (empty($GLOBALS['status'])) {
                if (!empty($this->zipfiles)) {
                    $GLOBALS['status'] = array('info' => 'Nájdené archívy, pripravené na rozbalenie.');
                } else {
                    $GLOBALS['status'] = array('info' => 'Žiadne .zip / .gz / .rar / .tar súbory v adresári.');
                }
            }
        }
    }

    public function startUnzip($archive, $destination, $skipExisting) {
        if (empty($archive) || !in_array($archive, $this->zipfiles, true)) {
            $GLOBALS['status'] = array('error' => 'Neplatný alebo neexistujúci archív.');
            return;
        }

        $base = realpath($this->localdir);
        if ($destination === '') {
            $destAbs = $base;
        } else {
            $destAbs = $base . '/' . trim($destination, '/\\');
            if (!is_dir($destAbs)) @mkdir($destAbs, 0755, true);
        }

        $ext = strtolower(pathinfo($archive, PATHINFO_EXTENSION));

        if ($ext === 'zip') {
            $archivePath = $base . '/' . $archive;
            $zip = new ZipArchive();
            $res = $zip->open($archivePath);
            if ($res !== true) {
                $GLOBALS['status'] = array('error' => 'Nedá sa otvoriť .zip archív (kód ' . $res . ').');
                return;
            }
            $total = $zip->numFiles;
            $zip->close();

            $state = array(
                'mode' => 'unzip',
                'archive' => $archive,
                'archive_path' => $archivePath,
                'destination' => $destAbs,
                'total' => $total,
                'index' => 0,
                'bytes_processed' => 0,
                'errors' => array(),
                'started' => time(),
                'skip_existing' => (bool)$skipExisting,
            );
            mr_unzipper_save_state($state);
            $this->runUnzipChunk($state);
            return;
        }

        if ($ext === 'tar') {
            self::extractTarFile($archive, $destAbs);
            return;
        }
        if ($ext === 'gz') {
            self::extractGzipFile($archive, $destAbs);
            return;
        }
        if ($ext === 'rar') {
            self::extractRarArchive($archive, $destAbs);
            return;
        }
    }

    public function runUnzipChunk(&$state) {
        if (!class_exists('ZipArchive')) {
            $GLOBALS['status'] = array('error' => 'PHP nemá ZipArchive.');
            return;
        }

        $zip = new ZipArchive();
        if ($zip->open($state['archive_path']) !== true) {
            $GLOBALS['status'] = array('error' => 'Nedá sa otvoriť archív: ' . $state['archive']);
            return;
        }

        $start = (int)$state['index'];
        $total = (int)$state['total'];
        $processed = 0;
        $bytesThisChunk = 0;
        $chunkStart = microtime(true);

        $i = $start;
        for (; $i < $total; $i++) {
            if ($processed >= CHUNK_FILES) break;
            if ($bytesThisChunk >= CHUNK_BYTES) break;
            if ((microtime(true) - $chunkStart) >= CHUNK_SECONDS) break;

            $stat = $zip->statIndex($i);
            if (!$stat) continue;
            $name = $stat['name'];
            $size = (int)$stat['size'];

            $target = mr_unzipper_safe_path($state['destination'], $name);
            if ($target === false) {
                $state['errors'][] = 'Nebezpečná cesta preskočená: ' . $name;
                continue;
            }

            if (substr($name, -1) === '/') {
                if (!is_dir($target)) @mkdir($target, 0755, true);
                $processed++;
                continue;
            }

            $parent = dirname($target);
            if (!is_dir($parent)) @mkdir($parent, 0755, true);

            if ($state['skip_existing'] && file_exists($target) && filesize($target) === $size) {
                $bytesThisChunk += $size;
                $processed++;
                continue;
            }

            $sp = $zip->getStream($name);
            if (!$sp) {
                $state['errors'][] = 'Nedá sa otvoriť stream: ' . $name;
                continue;
            }
            $fp = @fopen($target, 'wb');
            if (!$fp) {
                @fclose($sp);
                $state['errors'][] = 'Nedá sa zapísať: ' . $target;
                continue;
            }
            stream_copy_to_stream($sp, $fp);
            fclose($sp);
            fclose($fp);

            if (!empty($stat['mtime'])) @touch($target, (int)$stat['mtime']);

            $bytesThisChunk += $size;
            $state['bytes_processed'] += $size;
            $processed++;
        }

        $state['index'] = $i;
        $zip->close();

        if ($i >= $total) {
            $GLOBALS['status'] = array(
                'success' => 'Hotovo. Rozbalených ' . $total . ' položiek ('
                    . mr_unzipper_format_bytes($state['bytes_processed']) . ').'
                    . (empty($state['errors']) ? '' : ' Chyby: ' . count($state['errors']) . '.')
            );
            mr_unzipper_clear_state();
        } else {
            mr_unzipper_save_state($state);
            $GLOBALS['status'] = array(
                'info' => 'Dávka spracovaná: ' . $i . '/' . $total
                    . ' (' . mr_unzipper_format_bytes($state['bytes_processed']) . ').'
            );
        }
    }

    public static function extractGzipFile($archive, $destination) {
        if (!function_exists('gzopen')) {
            $GLOBALS['status'] = array('error' => 'PHP nemá zlib (gzopen).');
            return;
        }
        $filename = pathinfo($archive, PATHINFO_FILENAME);
        $gzipped = gzopen($archive, 'rb');
        $file = fopen($destination . '/' . $filename, 'wb');

        while (!gzeof($gzipped)) {
            $string = gzread($gzipped, 65536);
            if ($string === false) break;
            fwrite($file, $string);
        }
        gzclose($gzipped);
        fclose($file);

        if (file_exists($destination . '/' . $filename)) {
            $GLOBALS['status'] = array('success' => 'GZ rozbalený.');
            if (pathinfo($destination . '/' . $filename, PATHINFO_EXTENSION) === 'tar') {
                try {
                    $phar = new PharData($destination . '/' . $filename);
                    $phar->extractTo($destination, null, true);
                    @unlink($destination . '/' . $filename);
                    $GLOBALS['status'] = array('success' => 'tar.gz rozbalený.');
                } catch (Exception $e) {
                    $GLOBALS['status'] = array('error' => 'Chyba pri rozbaľovaní tar.gz: ' . $e->getMessage());
                }
            }
        } else {
            $GLOBALS['status'] = array('error' => 'Chyba pri rozbaľovaní GZ.');
        }
    }

    public static function extractTarFile($archive, $destination) {
        if (!class_exists('PharData')) {
            $GLOBALS['status'] = array('error' => 'PHP nemá PharData.');
            return;
        }
        try {
            $phar = new PharData($archive);
            $phar->extractTo($destination, null, true);
            $GLOBALS['status'] = array('success' => '.tar rozbalený.');
        } catch (Exception $e) {
            $GLOBALS['status'] = array('error' => 'Chyba TAR: ' . $e->getMessage());
        }
    }

    public static function extractRarArchive($archive, $destination) {
        if (!class_exists('RarArchive')) {
            $GLOBALS['status'] = array('error' => 'PHP nemá podporu .rar (RarArchive).');
            return;
        }
        if ($rar = RarArchive::open($archive)) {
            if (is_writable($destination . '/')) {
                $entries = $rar->getEntries();
                foreach ($entries as $entry) {
                    $entry->extract($destination);
                }
                $rar->close();
                $GLOBALS['status'] = array('success' => '.rar rozbalený.');
            } else {
                $GLOBALS['status'] = array('error' => 'Cieľový adresár nie je zapisovateľný.');
            }
        } else {
            $GLOBALS['status'] = array('error' => 'Nedá sa čítať .rar archív.');
        }
    }
}

/**
 * Streamovací TAR writer.
 * Žiadne re-čítanie existujúceho archívu pri append (na rozdiel od PharData).
 * Per súbor: 512 B header + dáta + padding. Open v 'ab' móde = O(1).
 */
class MrTarStream {

    private $fp = null;

    public function open($path, $append = false) {
        $this->fp = @fopen($path, $append ? 'ab' : 'wb');
        return $this->fp !== false;
    }

    public function addFile($realPath, $tarPath) {
        // Zdroj otvárame ako prvý, ešte pred zápisom hlavičky: ak sa nedá otvoriť,
        // v archíve nesmie ostať hlavička bez dát (poškodený TAR).
        $src = @fopen($realPath, 'rb');
        if (!$src) return false;
        $stat = @fstat($src);
        if (!$stat || !isset($stat['size'])) {
            fclose($src);
            return false;
        }
        $size = (int)$stat['size'];
        $mtime = @filemtime($realPath);
        if ($mtime === false) $mtime = time();
        $mode = @fileperms($realPath);
        if ($mode === false) $mode = 0644;
        $mode = $mode & 0777;

        $tarPath = str_replace('\\', '/', $tarPath);

        // GNU LongLink pre názvy >255 znakov (ustar limit je 100+155 cez prefix)
        if (strlen($tarPath) > 255 || !$this->canFitUstar($tarPath)) {
            $this->writeLongLink($tarPath);
        }

        $header = $this->makeHeader($tarPath, $size, $mtime, $mode, '0');
        if (fwrite($this->fp, $header) === false) {
            fclose($src);
            return false;
        }

        // Kopírujeme najviac $size bajtov vlastnou slučkou (pri $size === 0 sa nekopíruje nič)
        $written = 0;
        while ($written < $size) {
            $buf = @fread($src, min(65536, $size - $written));
            if ($buf === false || $buf === '') break;
            $n = fwrite($this->fp, $buf);
            if ($n !== strlen($buf)) {
                fclose($src);
                return false;
            }
            $written += $n;
        }
        fclose($src);

        // Súbor sa zmenil/skrátil: doplníme nulami do $size, aby zarovnanie ostalo platné
        $missing = $size - $written;
        while ($missing > 0) {
            $chunk = $missing > 8192 ? 8192 : $missing;
            if (fwrite($this->fp, str_repeat("\0", $chunk)) !== $chunk) return false;
            $missing -= $chunk;
        }

        // Padding na 512
        if ($size % 512 !== 0) {
            $pad = 512 - ($size % 512);
            fwrite($this->fp, str_repeat("\0", $pad));
        }
        return $written === $size;
    }

    public function addDir($tarPath) {
        $tarPath = rtrim(str_replace('\\', '/', $tarPath), '/') . '/';
        if (!$this->canFitUstar($tarPath)) $this->writeLongLink($tarPath);
        $header = $this->makeHeader($tarPath, 0, time(), 0755, '5');
        fwrite($this->fp, $header);
    }

    /** Zapíše dva nulové 512 B bloky = koniec archívu. */
    public function writeEndMarkers() {
        if ($this->fp) fwrite($this->fp, str_repeat("\0", 1024));
    }

    public function close() {
        if ($this->fp) { fclose($this->fp); $this->fp = null; }
    }

    private function canFitUstar($name) {
        if (strlen($name) <= 100) return true;
        if (strlen($name) > 255) return false;
        $splitPos = strrpos(substr($name, 0, 156), '/');
        if ($splitPos === false || $splitPos === 0) return false;
        return (strlen($name) - $splitPos - 1) <= 100;
    }

    private function writeLongLink($name) {
        $data = $name . "\0";
        $size = strlen($data);
        $header = $this->makeHeader('././@LongLink', $size, 0, 0644, 'L');
        fwrite($this->fp, $header);
        fwrite($this->fp, $data);
        if ($size % 512 !== 0) {
            fwrite($this->fp, str_repeat("\0", 512 - ($size % 512)));
        }
    }

    private function makeHeader($name, $size, $mtime, $mode, $typeflag) {
        $prefix = '';
        $useName = $name;
        if (strlen($name) > 100 && strlen($name) <= 255) {
            $splitPos = strrpos(substr($name, 0, 156), '/');
            if ($splitPos !== false && $splitPos > 0
                && (strlen($name) - $splitPos - 1) <= 100) {
                $prefix = substr($name, 0, $splitPos);
                $useName = substr($name, $splitPos + 1);
            }
        }
        if (strlen($useName) > 100)  $useName = substr($useName, 0, 100);
        if (strlen($prefix)  > 155)  $prefix  = substr($prefix, 0, 155);

        $h  = str_pad($useName, 100, "\0");
        $h .= str_pad(sprintf('%07o', $mode & 0777), 8, "\0");
        $h .= str_pad(sprintf('%07o', 0), 8, "\0"); // uid
        $h .= str_pad(sprintf('%07o', 0), 8, "\0"); // gid
        $h .= str_pad(sprintf('%011o', $size), 12, "\0");
        $h .= str_pad(sprintf('%011o', $mtime), 12, "\0");
        $h .= str_repeat(' ', 8); // chksum placeholder
        $h .= $typeflag;
        $h .= str_repeat("\0", 100); // linkname
        $h .= "ustar\0" . '00';
        $h .= str_repeat("\0", 32);  // uname
        $h .= str_repeat("\0", 32);  // gname
        $h .= str_repeat("\0", 8);   // devmajor
        $h .= str_repeat("\0", 8);   // devminor
        $h .= str_pad($prefix, 155, "\0");
        $h .= str_repeat("\0", 12);  // pad to 512

        $sum = 0;
        for ($i = 0; $i < 512; $i++) $sum += ord($h[$i]);
        $chk = sprintf('%06o', $sum) . "\0 ";
        return substr_replace($h, $chk, 148, 8);
    }
}

/**
 * Class Zipper – chunked zip/tar s dvoma fázami.
 *
 * Fáza 1 – enumerating: BFS scan adresárov, plnenie filelistu, aplikácia excludes
 * Fáza 2 – archiving: pridávanie súborov do archívu po dávkach
 */
class Zipper {

    public static function startZip($sourcePath, $outName, $format, $excludes, $presetKeys = array()) {
        if ($format === 'tar' && !class_exists('PharData')) {
            $GLOBALS['status'] = array('error' => 'TAR mód vyžaduje PharData (ext-phar). Použi ZIP.');
            return;
        }
        if ($format === 'zip' && !class_exists('ZipArchive')) {
            $GLOBALS['status'] = array('error' => 'ZIP mód vyžaduje ZipArchive.');
            return;
        }

        $base = realpath('.');
        $sourceAbs = realpath($sourcePath);
        if ($sourceAbs === false || !is_dir($sourceAbs)) {
            $GLOBALS['status'] = array('error' => 'Zdrojový adresár neexistuje: ' . $sourcePath);
            return;
        }

        $outZipPath = $base . '/' . basename($outName);
        if (file_exists($outZipPath)) @unlink($outZipPath);

        $pathInfo = pathinfo($sourceAbs);
        $parentPath = $pathInfo['dirname'];
        $exclusiveLength = ($sourceAbs === $parentPath) ? 0 : strlen($parentPath . DIRECTORY_SEPARATOR);

        // Presety: patterny sa pridajú k excludes, prípony idú do state zvlášť
        $presets = mr_unzipper_compile_presets($presetKeys);
        $excludes = array_merge((array)$excludes, $presets['patterns']);

        // Inicializuj dirqueue – obsahuje root zdroja
        @file_put_contents(mr_unzipper_dirqueue_path(), $sourceAbs . "\n");
        @file_put_contents(mr_unzipper_filelist_path(), '');

        $state = array(
            'mode' => 'zip',
            'format' => $format,                  // 'zip' | 'tar'
            'phase' => 'enumerating',             // 'enumerating' | 'archiving'
            'source' => $sourceAbs,
            'out' => $outZipPath,
            'exclusive_length' => $exclusiveLength,
            'excludes' => $excludes,
            'presets' => $presets['keys'],
            'preset_exts_all' => $presets['exts_all'],
            'preset_exts_uploads' => $presets['exts_uploads'],
            'total' => 0,
            'index' => 0,
            'enumerated' => 0,
            'dirs_processed' => 0,
            'bytes_processed' => 0,
            'errors' => array(),
            'started' => time(),
        );
        mr_unzipper_save_state($state);

        self::runZipChunk($state);
    }

    public static function runZipChunk(&$state) {
        if (!empty($state['phase']) && $state['phase'] === 'enumerating') {
            self::runEnumerateChunk($state);
            return;
        }
        self::runArchiveChunk($state);
    }

    /**
     * Fáza 1 – BFS adresárov s aplikáciou exclude masiek.
     */
    private static function runEnumerateChunk(&$state) {
        $queuePath = mr_unzipper_dirqueue_path();
        $listPath = mr_unzipper_filelist_path();

        if (!file_exists($queuePath)) {
            $GLOBALS['status'] = array('error' => 'Chýba dirqueue, resetuj a začni odznova.');
            return;
        }

        $queue = @file($queuePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($queue === false) $queue = array();
        $listFp = @fopen($listPath, 'ab');
        if (!$listFp) {
            $GLOBALS['status'] = array('error' => 'Nedá sa otvoriť filelist na zápis.');
            return;
        }

        $self = basename(__FILE__);
        $stateFile = basename(mr_unzipper_state_path());
        $listFile = basename($listPath);
        $queueFile = basename($queuePath);
        $outFile = basename($state['out']);

        $excludes = isset($state['excludes']) ? (array)$state['excludes'] : array();
        $extsAll = isset($state['preset_exts_all']) ? (array)$state['preset_exts_all'] : array();
        $extsUploads = isset($state['preset_exts_uploads']) ? (array)$state['preset_exts_uploads'] : array();
        $sourceLen = strlen($state['source']) + 1; // +1 za '/'
        // Ak sa zipuje priamo wp-content, patterny typu "wp-content/cache" by inak nezabrali
        $wpPrefix = (basename($state['source']) === 'wp-content') ? 'wp-content/' : '';

        $dirsThisChunk = 0;
        $filesThisChunk = 0;
        $chunkStart = microtime(true);

        while (!empty($queue)) {
            if ($dirsThisChunk >= CHUNK_DIRS) break;
            if ($filesThisChunk >= CHUNK_FILES * 5) break; // viac súborov ako pri archive
            if ((microtime(true) - $chunkStart) >= CHUNK_SECONDS) break;

            $dir = array_shift($queue);
            if (!is_dir($dir)) continue;
            $dirsThisChunk++;
            $state['dirs_processed']++;

            $dh = @opendir($dir);
            if (!$dh) {
                $state['errors'][] = 'Nedá sa otvoriť adresár: ' . $dir;
                continue;
            }
            while (($entry = readdir($dh)) !== false) {
                if ($entry === '.' || $entry === '..') continue;
                $full = $dir . '/' . $entry;
                $rel = (strpos($full, $state['source']) === 0)
                    ? substr($full, $sourceLen)
                    : $entry;

                // Preskočiť seba a state súbory
                if (in_array($entry, array($self, $stateFile, $listFile, $queueFile, $outFile), true)) continue;
                if ($full === $state['out']) continue;

                // Aplikuj excludes (pri zdroji wp-content aj voči ceste s prefixom wp-content/)
                if (mr_unzipper_matches_excludes($rel, $excludes)) continue;
                if ($wpPrefix !== '' && mr_unzipper_matches_excludes($wpPrefix . $rel, $excludes)) continue;

                if (is_dir($full)) {
                    $queue[] = $full;
                } elseif (is_file($full)) {
                    if (mr_unzipper_matches_preset_ext($rel, $extsAll, $extsUploads)) continue;
                    fwrite($listFp, $full . "\n");
                    $filesThisChunk++;
                    $state['enumerated']++;
                }
            }
            closedir($dh);
        }
        fclose($listFp);

        // Ulož zvyšok queue
        @file_put_contents($queuePath, $queue ? implode("\n", $queue) . "\n" : '');

        if (empty($queue)) {
            // Enumeration hotová → prejdi do archiving fázy
            $state['phase'] = 'archiving';
            $state['total'] = (int)$state['enumerated'];
            $state['index'] = 0;
            @unlink($queuePath);
            mr_unzipper_save_state($state);

            if ($state['total'] === 0) {
                $GLOBALS['status'] = array('info' => 'Po aplikácii excludes nezostali žiadne súbory.');
                mr_unzipper_clear_state();
                return;
            }
            $GLOBALS['status'] = array(
                'info' => 'Enumerácia hotová: ' . $state['total'] . ' súborov, '
                    . $state['dirs_processed'] . ' adresárov. Idem archivovať.'
            );
        } else {
            mr_unzipper_save_state($state);
            $GLOBALS['status'] = array(
                'info' => 'Enumerácia: ' . $state['enumerated'] . ' súborov, '
                    . $state['dirs_processed'] . ' adresárov (queue: ' . count($queue) . ').'
            );
        }
    }

    /**
     * Fáza 2 – pridanie súborov do archívu po dávkach.
     */
    private static function runArchiveChunk(&$state) {
        $listPath = mr_unzipper_filelist_path();
        if (!file_exists($listPath)) {
            $GLOBALS['status'] = array('error' => 'Chýba filelist, resetuj a začni odznova.');
            return;
        }

        $listFp = @fopen($listPath, 'rb');
        if (!$listFp) {
            $GLOBALS['status'] = array('error' => 'Filelist sa nedá otvoriť.');
            return;
        }

        // Skip k aktuálnemu indexu
        $current = 0;
        $start = (int)$state['index'];
        while ($current < $start && fgets($listFp) !== false) {
            $current++;
        }

        $processed = 0;
        $bytesThisChunk = 0;
        $chunkStart = microtime(true);

        if ($state['format'] === 'tar') {
            // Streamovací TAR – append-only, O(1) na otvorenie
            $tar = new MrTarStream();
            $append = (int)$state['index'] > 0; // prvá dávka = wb (truncate), ďalšie = ab
            if (!$tar->open($state['out'], $append)) {
                fclose($listFp);
                $GLOBALS['status'] = array('error' => 'Nedá sa otvoriť TAR na zápis.');
                return;
            }

            while (($line = fgets($listFp)) !== false) {
                if ($processed >= CHUNK_FILES) break;
                if ($bytesThisChunk >= CHUNK_BYTES) break;
                if ((microtime(true) - $chunkStart) >= CHUNK_SECONDS) break;

                $filePath = rtrim($line, "\r\n");
                $current++;
                if ($filePath === '' || !is_file($filePath)) continue;

                $localPath = substr($filePath, $state['exclusive_length']);
                $localPath = str_replace('\\', '/', $localPath);
                if (!$tar->addFile($filePath, $localPath)) {
                    $state['errors'][] = 'TAR addFile zlyhal: ' . $filePath;
                    continue;
                }
                $sz = @filesize($filePath);
                if ($sz) { $bytesThisChunk += $sz; $state['bytes_processed'] += $sz; }
                $processed++;
            }

            // End-of-archive markery len v poslednej dávke
            if ($current >= (int)$state['total']) {
                $tar->writeEndMarkers();
            }
            $tar->close();
        } else {
            // ZIP – ZipArchive, close per chunk = flush
            $z = new ZipArchive();
            if ($z->open($state['out'], ZipArchive::CREATE) !== true) {
                fclose($listFp);
                $GLOBALS['status'] = array('error' => 'Nedá sa otvoriť výstupný .zip.');
                return;
            }
            while (($line = fgets($listFp)) !== false) {
                if ($processed >= CHUNK_FILES) break;
                if ($bytesThisChunk >= CHUNK_BYTES) break;
                if ((microtime(true) - $chunkStart) >= CHUNK_SECONDS) break;

                $filePath = rtrim($line, "\r\n");
                $current++;
                if ($filePath === '' || !is_file($filePath)) continue;

                $localPath = substr($filePath, $state['exclusive_length']);
                $localPath = str_replace('\\', '/', $localPath);
                if (!$z->addFile($filePath, $localPath)) {
                    $state['errors'][] = 'addFile (zip) zlyhal: ' . $filePath;
                    continue;
                }
                $sz = @filesize($filePath);
                if ($sz) { $bytesThisChunk += $sz; $state['bytes_processed'] += $sz; }
                $processed++;
            }
            $z->close();
        }

        fclose($listFp);
        $state['index'] = $current;

        if ($current >= (int)$state['total']) {
            // Zoznam chýb sa po dokončení zmaže, preto ho pripojíme do hlášky
            // (výpis statusu v šablóne už prechádza cez htmlspecialchars)
            $errNote = '';
            if (!empty($state['errors']) && is_array($state['errors'])) {
                $errCount = count($state['errors']);
                $errNote = ' Vynechané alebo neúplné súbory: '
                    . ($errCount >= MAX_ERRORS_KEPT ? 'najmenej ' : '') . $errCount . '.'
                    . ' ' . implode(', ', array_slice($state['errors'], 0, 20));
            }
            $GLOBALS['status'] = array(
                'success' => 'Archív hotový: ' . basename($state['out'])
                    . ' (' . mr_unzipper_format_bytes(@filesize($state['out'])) . ').'
                    . ($state['format'] === 'tar' ? ' [TAR – môžeš lokálne gzipnúť]' : '')
                    . $errNote
            );
            mr_unzipper_clear_state();
        } else {
            mr_unzipper_save_state($state);
            $GLOBALS['status'] = array(
                'info' => 'Archivácia: ' . $current . '/' . $state['total']
                    . ' (' . mr_unzipper_format_bytes($state['bytes_processed']) . ').'
            );
        }
    }
}

$state = mr_unzipper_load_state();
$inProgress = is_array($state) && !empty($state['mode']);
$pct = 0;
$phaseLabel = '';
if ($inProgress) {
    if ($state['mode'] === 'zip' && !empty($state['phase']) && $state['phase'] === 'enumerating') {
        $phaseLabel = 'Enumerácia súborov';
        $pct = 0; // bez známeho totalu
    } elseif (!empty($state['total'])) {
        $pct = min(100, round(($state['index'] / $state['total']) * 100, 1));
        $phaseLabel = $state['mode'] === 'unzip'
            ? 'Rozbaľovanie'
            : ($state['format'] === 'tar' ? 'Archivácia (TAR)' : 'Archivácia (ZIP)');
    }
}
?>
<!DOCTYPE html>
<html lang="sk">
<head>
    <title>Unzipper + Zipper v<?php echo VERSION; ?></title>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <style>
        body { font-family: Arial, sans-serif; line-height: 1.5; max-width: 760px; margin: 20px auto; padding: 0 16px; }
        h1 { font-size: 1.3rem; margin-bottom: 4px; }
        fieldset { border: 1px solid #ddd; background: #fafafa; margin: 16px 0; padding: 16px; }
        label { display: block; margin-top: 12px; font-weight: bold; }
        .select, .form-field, textarea { padding: 8px; font-size: 14px; width: 100%; box-sizing: border-box; font-family: inherit; }
        textarea { font-family: monospace; font-size: 12px; }
        .status { padding: 12px; margin: 0 0 16px; font-size: 90%; background: #EEE; border-left: 4px solid #999; }
        .status--ERROR { background: #fde2e2; border-color: #c00; color: #800; }
        .status--SUCCESS { background: #e2f7e2; border-color: #2c7d2c; color: #265c26; }
        .status--INFO { background: #e2eefd; border-color: #2c6db2; color: #1a4570; }
        .small { font-size: 0.75rem; color: #666; }
        .submit { background: #378de5; border: 0; color: #fff; font-size: 14px; padding: 10px 22px; margin-top: 12px; cursor: pointer; }
        .submit:hover { background: #2c6db2; }
        .submit--danger { background: #c33; }
        .submit--danger:hover { background: #922; }
        .progress { background: #ddd; height: 18px; border-radius: 3px; overflow: hidden; margin: 8px 0; }
        .progress > div { background: linear-gradient(90deg, #378de5, #2c6db2); height: 100%; transition: width .3s; color: #fff; text-align: center; font-size: 12px; line-height: 18px; }
        .progress--indeterminate > div { width: 100% !important; background: repeating-linear-gradient(45deg, #378de5, #378de5 10px, #2c6db2 10px, #2c6db2 20px); animation: stripes 1s linear infinite; background-size: 28px 28px; }
        @keyframes stripes { from { background-position: 0 0; } to { background-position: 28px 0; } }
        .pathinfo { font-size: 0.75rem; color: #999; word-break: break-all; }
        .row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
        .checkbox { display: inline-flex; align-items: center; gap: 6px; font-weight: normal; }
        .version { font-size: 0.75rem; color: #999; }
        .errlist { max-height: 120px; overflow: auto; background: #fff; border: 1px solid #ddd; padding: 6px; font-size: 11px; }
        .hint { font-size: 0.8rem; color: #666; font-weight: normal; margin-top: 4px; }
        .preset { display: flex; align-items: baseline; gap: 6px; margin-top: 6px; font-weight: normal; }
        .preset strong { white-space: nowrap; }
        .preset .hint { margin: 0; word-break: break-word; }
    </style>
</head>
<body>

<?php $statusType = strtoupper(key($GLOBALS['status'])); ?>
<p class="status status--<?php echo $statusType ?: 'INFO'; ?>">
    <strong>Status:</strong> <?php echo htmlspecialchars(reset($GLOBALS['status']) ?: ''); ?><br>
    <span class="small">Čas spracovania dávky: <?php echo $time; ?> s</span>
</p>

<?php if ($inProgress): ?>
    <fieldset>
        <h1><?php echo htmlspecialchars($phaseLabel); ?>…</h1>
        <?php $isEnum = ($state['mode'] === 'zip' && !empty($state['phase']) && $state['phase'] === 'enumerating'); ?>
        <div class="progress<?php echo $isEnum ? ' progress--indeterminate' : ''; ?>">
            <div style="width: <?php echo $pct; ?>%"><?php echo $isEnum ? '...' : $pct . '%'; ?></div>
        </div>
        <p class="small">
            <?php if ($isEnum): ?>
                Nájdených: <?php echo (int)$state['enumerated']; ?> súborov,
                spracovaných <?php echo (int)$state['dirs_processed']; ?> adresárov
            <?php else: ?>
                <?php echo (int)$state['index']; ?> / <?php echo (int)$state['total']; ?> položiek,
                <?php echo mr_unzipper_format_bytes((int)$state['bytes_processed']); ?>
            <?php endif; ?>
            <?php if (!empty($state['errors'])): ?>
                · chyby: <?php echo count($state['errors']); ?>
            <?php endif; ?>
        </p>
        <?php if (!empty($state['errors'])): ?>
            <details>
                <summary class="small">Posledné chyby</summary>
                <div class="errlist"><?php echo htmlspecialchars(implode("\n", array_slice($state['errors'], -20))); ?></div>
            </details>
        <?php endif; ?>
        <form method="post" id="mr_continue_form">
            <input type="hidden" name="continue" value="1">
            <div class="row">
                <button type="submit" class="submit">Pokračovať v ďalšej dávke</button>
                <button type="submit" formaction="?" name="cancel" value="1" class="submit submit--danger"
                        onclick="return confirm('Naozaj resetnúť priebeh?');">Zrušiť / Reset</button>
            </div>
        </form>
        <script>setTimeout(function(){document.getElementById('mr_continue_form').submit();}, 600);</script>
        <p class="small">Stránka sa za chvíľu sama posunie na ďalšiu dávku.</p>
    </fieldset>
<?php else: ?>

<form method="post">
    <fieldset>
        <h1>Rozbaliť archív</h1>
        <label for="zipfile">Archív v aktuálnom adresári:</label>
        <select name="zipfile" id="zipfile" size="1" class="select">
            <?php foreach ($unzipper->zipfiles as $zip): ?>
                <option><?php echo htmlspecialchars($zip); ?></option>
            <?php endforeach; ?>
        </select>
        <label for="extpath">Cieľový podadresár (voliteľné):</label>
        <input type="text" name="extpath" id="extpath" class="form-field"
               placeholder="napr. wp-content alebo prázdne pre aktuálny adresár">
        <label class="checkbox">
            <input type="checkbox" name="skip_existing" value="1" checked>
            Preskočiť existujúce súbory s rovnakou veľkosťou (rýchle resume)
        </label>
        <button type="submit" name="dounzip" class="submit">Rozbaliť</button>
    </fieldset>

    <fieldset>
        <h1>Zazipovať adresár</h1>
        <label for="archive_format">Formát archívu:</label>
        <select name="archive_format" id="archive_format" class="select">
            <option value="tar" selected>TAR (odporúčané — streamovaný zápis, rádovo rýchlejšie)</option>
            <option value="zip">ZIP (univerzálny, ale pri >50k súboroch sa znateľne spomaľuje)</option>
        </select>
        <p class="hint">TAR sa zapisuje streamovaním (žiadne re-čítanie archívu medzi dávkami), takže pri 70k+ súboroch je 10–50× rýchlejší než ZIP. Kompresiu spravíš lokálne (<code>gzip web.tar</code>).</p>

        <label for="zippath">Adresár na zazipovanie (voliteľné):</label>
        <input type="text" name="zippath" id="zippath" class="form-field"
               placeholder="napr. wp-content, prázdne = aktuálny adresár">

        <label for="zipname">Názov výstupného archívu (voliteľné):</label>
        <input type="text" name="zipname" id="zipname" class="form-field"
               placeholder="zipper-YYYY-MM-DD--HH-MM.zip">

        <label>Rýchle vylúčenie:</label>
        <?php foreach (mr_unzipper_exclude_presets() as $mrKey => $mrPreset):
            $mrItems = array();
            foreach ($mrPreset['exts'] as $mrExt) $mrItems[] = '.' . $mrExt;
            foreach ($mrPreset['patterns'] as $mrPat) $mrItems[] = $mrPat;
            $mrScope = ($mrPreset['scope'] === 'uploads') ? 'len wp-content/uploads' : 'celý strom';
        ?>
            <label class="preset">
                <input type="checkbox" name="presets[]" value="<?php echo htmlspecialchars($mrKey); ?>"<?php echo !empty($mrPreset['default']) ? ' checked' : ''; ?>>
                <strong><?php echo htmlspecialchars($mrPreset['label']); ?></strong>
                <span class="hint">(<?php echo $mrScope; ?>) <?php echo htmlspecialchars(implode(', ', $mrItems)); ?></span>
            </label>
        <?php endforeach; ?>
        <p class="hint">Prípony sa porovnávajú bez ohľadu na veľkosť písmen (.JPG = .jpg). Obrázky, médiá a dokumenty sa vynechajú len v uploads, assety témy a pluginov zostanú. Presety sa sčítajú s patternmi nižšie.</p>

        <label for="excludes">Vynechať (1 pattern na riadok, fnmatch syntax):</label>
        <textarea name="excludes" id="excludes" rows="6" class="form-field"><?php echo htmlspecialchars(DEFAULT_EXCLUDES); ?></textarea>
        <p class="hint">Príklady: <code>node_modules</code>, <code>*.log</code>, <code>wp-content/cache</code>. Match je proti relatívnej ceste aj proti názvu súboru.</p>

        <button type="submit" name="dozip" class="submit">Vytvoriť archív</button>
    </fieldset>
</form>

<?php endif; ?>

<p class="version">
    Unzipper verzia <?php echo VERSION; ?>
    <?php if (UNZIPPER_PASSWORD !== ''): ?> · <a href="?logout=1">odhlásiť</a><?php endif; ?>
</p>
<p class="pathinfo">
    CWD: <?php echo htmlspecialchars(getcwd()); ?><br>
    DOCROOT: <?php echo htmlspecialchars($_SERVER['DOCUMENT_ROOT'] ?? ''); ?><br>
    PHP: <?php echo PHP_VERSION; ?>, memory_limit: <?php echo ini_get('memory_limit'); ?>,
    max_execution_time: <?php echo ini_get('max_execution_time'); ?>,
    ZipArchive: <?php echo class_exists('ZipArchive') ? 'áno' : 'NIE'; ?>,
    PharData: <?php echo class_exists('PharData') ? 'áno' : 'NIE'; ?>
</p>

</body>
</html>
