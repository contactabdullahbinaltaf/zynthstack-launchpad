<?php
/**
 * ZynthStack Launchpad - keep the WordPress package used for NEW projects on the latest official release.
 *
 * New projects are built from htdocs\wordpress-latest.zip. This script compares that zip with the
 * latest version reported by api.wordpress.org and, if it is older, downloads the official release,
 * verifies it against wordpress.org's published SHA-1 checksum and the version inside the archive,
 * then swaps it in (the previous zip is kept as wordpress-latest.prev.zip).
 *
 * Usage: php.exe zynth_wp_refresh.php [--latest=7.2]
 * Prints one JSON line: {"ok":bool,"action":"...","bundled":"x","latest":"y",...}
 * Safe to run repeatedly and concurrently (lock file); never leaves a half-written zip in place.
 */

@set_time_limit(0); // slow connections: the ~37 MB release can take several minutes
$root = dirname(__DIR__);
$htdocs = $root . DIRECTORY_SEPARATOR . 'htdocs';
$temp = $root . DIRECTORY_SEPARATOR . 'temp';
if (!is_dir($temp)) { @mkdir($temp, 0777, true); }

$bundledZip = $htdocs . DIRECTORY_SEPARATOR . 'wordpress-latest.zip';
$prevZip = $htdocs . DIRECTORY_SEPARATOR . 'wordpress-latest.prev.zip';
$logFile = $temp . DIRECTORY_SEPARATOR . 'zynth_wp_refresh.log';
$stateFile = $temp . DIRECTORY_SEPARATOR . 'zynth_wp_refresh_state.json';
$lockFile = $temp . DIRECTORY_SEPARATOR . 'zynth_wp_refresh.lock';

function zwr_log(string $logFile, string $msg): void {
    if (is_file($logFile) && filesize($logFile) > 262144) { @unlink($logFile); }
    @file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
}
function zwr_finish(array $result, string $stateFile, string $logFile): void {
    $result['checked_at'] = time();
    @file_put_contents($stateFile, json_encode($result, JSON_UNESCAPED_SLASHES));
    zwr_log($logFile, json_encode($result, JSON_UNESCAPED_SLASHES));
    echo json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";
    exit($result['ok'] ? 0 : 1);
}
function zwr_zip_version(string $zipPath): ?string {
    if (!is_file($zipPath) || !class_exists('ZipArchive')) { return null; }
    $z = new ZipArchive();
    if ($z->open($zipPath) !== true) { return null; }
    $src = $z->getFromName('wordpress/wp-includes/version.php');
    $z->close();
    if ($src !== false && preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $src, $m)) { return $m[1]; }
    return null;
}
function zwr_http_get(string $url, int $timeout) {
    $ctx = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => "User-Agent: ZynthStack/2.5 (WordPress package refresh)\r\n",
        'timeout' => $timeout,
        'follow_location' => 1,
    ]]);
    return @file_get_contents($url, false, $ctx);
}

// Only one refresh at a time.
$lock = @fopen($lockFile, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo json_encode(['ok' => true, 'action' => 'already_running']) . "\n";
    exit(0);
}

$bundled = zwr_zip_version($bundledZip);

// Latest version: from --latest=, else the dashboard's 30-minute cache, else ask wordpress.org.
$latest = null;
$noDownload = false; // --no-download: only verify + install an already-downloaded release (used while creating a site)
foreach ($argv as $arg) {
    if (strpos($arg, '--latest=') === 0) { $latest = substr($arg, 9); }
    if ($arg === '--no-download') { $noDownload = true; }
}
if (!$latest) {
    $cache = @json_decode(@file_get_contents($temp . DIRECTORY_SEPARATOR . 'wp_version_cache.json'), true);
    if (is_array($cache) && !empty($cache['version']) && (time() - (int)($cache['checked_at'] ?? 0)) < 21600) {
        $latest = $cache['version'];
    }
}
if (!$latest) {
    $resp = zwr_http_get('https://api.wordpress.org/core/version-check/1.7/', 10);
    $parsed = $resp ? @json_decode($resp, true) : null;
    if (!empty($parsed['offers'][0]['version'])) { $latest = $parsed['offers'][0]['version']; }
}
if (!$latest || !preg_match('/^\d+\.\d+(\.\d+)?$/', $latest)) {
    zwr_finish(['ok' => false, 'action' => 'no_latest_version', 'bundled' => $bundled, 'error' => 'Could not determine the latest WordPress version (offline?).'], $stateFile, $logFile);
}

if ($bundled && version_compare($bundled, $latest, '>=')) {
    zwr_finish(['ok' => true, 'action' => 'up_to_date', 'bundled' => $bundled, 'latest' => $latest], $stateFile, $logFile);
}

// Download (reuse an earlier download of the same release if present), then verify.
$zipUrl = "https://downloads.wordpress.org/release/wordpress-{$latest}.zip";
$candidate = $temp . DIRECTORY_SEPARATOR . "wordpress-{$latest}.zip";
$expectedSha1 = trim((string)zwr_http_get($zipUrl . '.sha1', 15));
if (!preg_match('/^[a-f0-9]{40}$/i', $expectedSha1)) {
    zwr_finish(['ok' => false, 'action' => 'checksum_unavailable', 'bundled' => $bundled, 'latest' => $latest, 'error' => 'Could not fetch the official SHA-1 checksum.'], $stateFile, $logFile);
}
if (!is_file($candidate) || strtolower(sha1_file($candidate)) !== strtolower($expectedSha1)) {
    if ($noDownload) {
        // Not a failure: don't record state, so the background download is not throttled.
        echo json_encode(['ok' => false, 'action' => 'not_downloaded_yet', 'bundled' => $bundled, 'latest' => $latest]) . "\n";
        exit(1);
    }
    $part = $candidate . '.part';
    @unlink($part);
    $in = @fopen($zipUrl, 'rb', false, stream_context_create(['http' => ['timeout' => 120, 'header' => "User-Agent: ZynthStack/2.5 (WordPress package refresh)\r\n"]]));
    $out = $in ? @fopen($part, 'wb') : false;
    if (!$in || !$out) {
        zwr_finish(['ok' => false, 'action' => 'download_failed', 'bundled' => $bundled, 'latest' => $latest, 'error' => 'Could not download ' . $zipUrl], $stateFile, $logFile);
    }
    // Chunked copy; give up if the connection stalls (socket read timeout) instead of hanging forever.
    stream_set_timeout($in, 90);
    $stalled = false;
    while (!feof($in)) {
        $chunk = fread($in, 65536);
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($in);
            if (!empty($meta['timed_out'])) { $stalled = true; break; }
            if (feof($in)) break;
            continue;
        }
        fwrite($out, $chunk);
    }
    fclose($in);
    fclose($out);
    if ($stalled) {
        @unlink($part);
        zwr_finish(['ok' => false, 'action' => 'download_stalled', 'bundled' => $bundled, 'latest' => $latest, 'error' => 'Download stalled for 90 seconds; will retry later.'], $stateFile, $logFile);
    }
    if (strtolower((string)sha1_file($part)) !== strtolower($expectedSha1)) {
        @unlink($part);
        zwr_finish(['ok' => false, 'action' => 'checksum_mismatch', 'bundled' => $bundled, 'latest' => $latest, 'error' => 'Downloaded file did not match the official checksum; discarded.'], $stateFile, $logFile);
    }
    @unlink($candidate);
    if (!@rename($part, $candidate)) {
        zwr_finish(['ok' => false, 'action' => 'write_failed', 'bundled' => $bundled, 'latest' => $latest, 'error' => 'Could not save the verified download.'], $stateFile, $logFile);
    }
}
$candVer = zwr_zip_version($candidate);
if ($candVer !== $latest) {
    zwr_finish(['ok' => false, 'action' => 'version_mismatch', 'bundled' => $bundled, 'latest' => $latest, 'error' => 'Archive reports version ' . var_export($candVer, true)], $stateFile, $logFile);
}

// Swap in: copy next to the target first, then rename (keeps the old zip until the new one is complete).
$staging = $bundledZip . '.new';
if (!@copy($candidate, $staging) || strtolower((string)sha1_file($staging)) !== strtolower($expectedSha1)) {
    @unlink($staging);
    zwr_finish(['ok' => false, 'action' => 'write_failed', 'bundled' => $bundled, 'latest' => $latest, 'error' => 'Could not stage the new package in htdocs.'], $stateFile, $logFile);
}
if (is_file($bundledZip)) {
    @unlink($prevZip);
    @rename($bundledZip, $prevZip);
}
if (!@rename($staging, $bundledZip)) {
    if (is_file($prevZip) && !is_file($bundledZip)) { @rename($prevZip, $bundledZip); }
    @unlink($staging);
    zwr_finish(['ok' => false, 'action' => 'write_failed', 'bundled' => $bundled, 'latest' => $latest, 'error' => 'Could not replace wordpress-latest.zip.'], $stateFile, $logFile);
}

zwr_finish(['ok' => true, 'action' => 'updated', 'from' => $bundled, 'bundled' => $latest, 'latest' => $latest, 'sha1' => strtolower($expectedSha1)], $stateFile, $logFile);
