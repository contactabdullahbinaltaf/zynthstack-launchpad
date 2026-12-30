<?php
/**
 * ZynthStack Launchpad - Site Pre-Warmer
 *
 * Run in the background (hidden, low priority) right after Apache starts:
 *   php.exe scripts\zynth_warmup.php
 *
 * The first visit to a WordPress site after Apache starts has to compile thousands of PHP
 * files (WooCommerce + Elementor is ~9,000) and Windows Defender scans each one as it is read.
 * That made first opens take 30-70 seconds. This script makes those first requests itself,
 * one site at a time, so OPcache is already warm when the user clicks "Open Site".
 *
 * Safe to launch more than once: a lock file makes extra copies exit immediately.
 * Writes timings to temp/zynth_warmup.log.
 */

set_time_limit(0);
ignore_user_abort(true);

$root    = dirname(__DIR__);
$tempDir = $root . DIRECTORY_SEPARATOR . 'temp';
@mkdir($tempDir, 0777, true);
$logFile = $tempDir . DIRECTORY_SEPARATOR . 'zynth_warmup.log';

$lock = @fopen($tempDir . DIRECTORY_SEPARATOR . 'zynth_warmup.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0); // another warm-up is already running
}

function zw_log(string $msg): void {
    global $logFile;
    @file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . "] $msg\n", FILE_APPEND);
}

function zw_get(string $url, int $timeout): array {
    $ctx = stream_context_create(['http' => [
        'method'          => 'GET',
        'timeout'         => $timeout,
        'ignore_errors'   => true,
        'follow_location' => 0,
        'header'          => "User-Agent: ZynthStack-Warmup/1.0\r\nConnection: close\r\n",
    ]]);
    $t = microtime(true);
    $body = @file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0] . ' ', $m)) {
        $code = (int)$m[1];
    }
    return [$code, round(microtime(true) - $t, 2), $body === false ? 0 : strlen($body)];
}

// Keep the log small.
if (is_file($logFile) && filesize($logFile) > 256 * 1024) {
    @file_put_contents($logFile, '');
}

$port = (int)((json_decode((string)@file_get_contents($root . '/config.json'), true) ?: [])['HttpPort'] ?? 80) ?: 80;
$webPort = $port !== 80 ? ':' . $port : '';

// 1. Wait for Apache (up to 90 s).
$up = false;
for ($i = 0; $i < 180; $i++) {
    $s = @fsockopen('127.0.0.1', $port, $en, $es, 0.5);
    if ($s) { fclose($s); $up = true; break; }
    usleep(500000);
}
if (!$up) { zw_log('Apache did not come up within 90s; skipping warm-up.'); exit(0); }

// Give the dashboard its own first request before we start competing for CPU.
usleep(1500000);

// 2. Warm every WordPress project through http://localhost/<project>/ (port 80 is always
//    listening; per-project ports only exist after an Apache restart). OPcache is keyed by
//    file path, so this also warms the same site on its dedicated port.
$htdocs = $root . DIRECTORY_SEPARATOR . 'htdocs';
$sites = [];
foreach (glob($htdocs . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
    $name = basename($dir);
    if ($name[0] === '.' || !is_file($dir . DIRECTORY_SEPARATOR . 'wp-config.php')) continue;
    $sites[$name] = @filemtime($dir) ?: 0;
}
// Most recently changed projects first: those are the ones the user is likely to open.
arsort($sites);

$start = microtime(true);
$warmed = 0;
foreach (array_keys($sites) as $site) {
    $base = 'http://localhost' . $webPort . '/' . rawurlencode($site);
    $parts = [];
    foreach (['/', '/wp-login.php'] as $p) {
        [$code, $secs] = zw_get($base . $p, 180);
        $parts[] = "{$p} {$code} {$secs}s";
    }
    zw_log("{$site} " . implode(', ', $parts));
    $warmed++;
}
zw_log(sprintf('Warm-up finished: %d sites in %.1fs', $warmed, microtime(true) - $start));
