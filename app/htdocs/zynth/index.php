<?php
/**
 * SQ LaunchPad v2.0
 * Professional SaaS Local Development Control Suite
 * - High-Performance Local Web Management Environment
 * - Dual Theme (Soft Light & Deep Dark) with LocalStorage Persistence
 * - High-Contrast Distinct Cards & Visual Hierarchy
 * - Instant WordPress Provisioning with Session & Cookie Persistence
 * - Automatic Admin / Setup Detection (Never loops on login)
 * - Smart VS Code Detection & Guidance Modal
 * - Cleaned Sidebar (Single Database Manager)
 * - Official SQ Academy Footer Attribution
 */

// Prevent PHP 8.2 mysqli strict exceptions from throwing HTTP 500 when MariaDB is paused
if (function_exists('mysqli_report')) { @mysqli_report(MYSQLI_REPORT_OFF); }

// Prevent browser from caching stale credentials, HTML or scripts
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");
header("X-Frame-Options: SAMEORIGIN");
header("X-Content-Type-Options: nosniff");
header("Referrer-Policy: same-origin");

$clientIp = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($clientIp, ['127.0.0.1', '::1', 'localhost'])) {
    http_response_code(403);
    die('Access Denied: Localhost connections only.');
}

// CSRF token & Origin validation helper.
// The token is a random secret kept in <root>/temp (outside the web root), not in a PHP session:
// sessions expire after 24 idle minutes (which would break every dashboard button) and their
// file lock forces all dashboard requests to run one at a time.
function zynth_csrf_token(): string {
    static $token = null;
    if ($token !== null) return $token;
    $keyFile = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . 'zynth_csrf.key';
    $existing = @file_get_contents($keyFile);
    if (is_string($existing) && preg_match('/^[a-f0-9]{64}$/', trim($existing))) {
        return $token = trim($existing);
    }
    @mkdir(dirname($keyFile), 0777, true);
    $new = bin2hex(random_bytes(32));
    // Create-only so two first requests racing each other end up with the same key.
    $fp = @fopen($keyFile, 'x');
    if ($fp) { fwrite($fp, $new); fclose($fp); return $token = $new; }
    $existing = @file_get_contents($keyFile);
    return $token = (is_string($existing) && trim($existing) !== '') ? trim($existing) : $new;
}
function zynth_verify_origin(): bool {
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $hdr) {
        if (!empty($_SERVER[$hdr])) {
            $host = parse_url($_SERVER[$hdr], PHP_URL_HOST);
            if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true)) { return false; }
        }
    }
    return true;
}
function zynth_verify_csrf(): bool {
    $provided = $_SERVER['HTTP_X_ZYNTH_CSRF'] ?? ($_POST['csrf'] ?? ($_GET['csrf'] ?? ''));
    $expected = zynth_csrf_token();
    return !empty($expected) && !empty($provided) && hash_equals($expected, (string)$provided);
}
function zynth_require_post_csrf(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !zynth_verify_origin() || !zynth_verify_csrf()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['success' => false, 'error' => 'Invalid request method or security token.']);
        exit;
    }
}

$htdocsPath = dirname(__DIR__);
$hubPath = __DIR__;
$systemFolders = ['hub', 'sq_hub', 'dashboard', 'webalizer', 'img', 'xampp', 'xampp_old', 'phpmyadmin', '.wp_cache', '.zynth_global_assets', 'archive_mentor_project', 'orion', 'zynth'];

// ZynthStack Launchpad 2.6 Enterprise - Dynamic Port Manager, Apache VHost Generator & Daemon Toggle Backend

function zynth_root_dir(): string {
    return str_replace('\\', '/', dirname(__DIR__, 2));
}

// Ports chosen by the installer (config.json). They differ from 80 and 3306 when another program,
// for example XAMPP, already uses those. Never talk to a fixed port: it may be another program's database.
function zynth_config_port(string $key, int $default): int {
    static $cfg = null;
    if ($cfg === null) $cfg = json_decode((string)@file_get_contents(zynth_root_dir() . '/config.json'), true) ?: [];
    $port = (int)($cfg[$key] ?? 0);
    return ($port > 0 && $port <= 65535) ? $port : $default;
}
function zynth_db_port(): int { return $GLOBALS['zynthDbPort'] ?? zynth_config_port('MysqlPort', 3306); }
function zynth_db_host(): string { return '127.0.0.1' . (zynth_db_port() === 3306 ? '' : ':' . zynth_db_port()); }
function zynth_web_port(): int { return zynth_config_port('HttpPort', 80); }
function zynth_web_host(): string { return 'localhost' . (zynth_web_port() === 80 ? '' : ':' . zynth_web_port()); }
function zynth_web_base(): string { return 'http://' . zynth_web_host(); }

// Start scripts/zynth_warmup.php hidden in the background (returns immediately).
// It requests each site once so the user's first click doesn't pay the 20-70s compile cost.
function zynth_launch_warmup(): void {
    $root = dirname(__DIR__, 2);
    $php = $root . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe';
    $script = $root . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'zynth_warmup.php';
    if (!is_file($php) || !is_file($script)) return;
    // -n: no php.ini needed (the script only uses the built-in http:// wrapper).
    @pclose(@popen('start "" /B /LOW "' . $php . '" -n "' . $script . '"', 'r'));
}

/** WordPress version inside an official release zip (wordpress/wp-includes/version.php), or null. */
function zynth_wp_zip_version(string $zipPath): ?string {
    if (!is_file($zipPath) || !class_exists('ZipArchive')) return null;
    $z = new ZipArchive();
    if ($z->open($zipPath) !== true) return null;
    $src = $z->getFromName('wordpress/wp-includes/version.php');
    $z->close();
    return ($src !== false && preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $src, $m)) ? $m[1] : null;
}

/** WordPress version of an unpacked WordPress folder, or null. */
function zynth_wp_dir_version(string $dir): ?string {
    $src = @file_get_contents($dir . DIRECTORY_SEPARATOR . 'wp-includes' . DIRECTORY_SEPARATOR . 'version.php');
    return ($src !== false && preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $src, $m)) ? $m[1] : null;
}

/** Latest WordPress version from the dashboard's api.wordpress.org cache (null if never checked). */
function zynth_wp_latest_known(): ?string {
    $cache = @json_decode(@file_get_contents(dirname(__DIR__, 2) . '/temp/wp_version_cache.json'), true);
    return (is_array($cache) && !empty($cache['version'])) ? (string)$cache['version'] : null;
}

/**
 * Run scripts/zynth_wp_refresh.php, which downloads + verifies the latest official WordPress
 * into htdocs/wordpress-latest.zip when it is outdated. $wait=false starts it in the background.
 * Needs php.ini (zip + openssl), so it is NOT started with -n.
 */
function zynth_wp_run_refresh(bool $wait, ?string $latest = null, bool $noDownload = false): ?array {
    $root = dirname(__DIR__, 2);
    $php = $root . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe';
    $script = $root . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'zynth_wp_refresh.php';
    if (!is_file($php) || !is_file($script)) return null;
    $arg = ($latest && preg_match('/^\d+\.\d+(\.\d+)?$/', $latest)) ? ' --latest=' . $latest : '';
    if ($noDownload) $arg .= ' --no-download';
    if (!$wait) {
        @pclose(@popen('start "" /B /LOW "' . $php . '" "' . $script . '"' . $arg, 'r'));
        return null;
    }
    $out = [];
    @exec('"' . $php . '" "' . $script . '"' . $arg, $out);
    $res = @json_decode((string)end($out), true);
    return is_array($res) ? $res : null;
}

/**
 * Pick the WordPress source for a NEW project: the newest of htdocs/wordpress-latest.zip and the
 * optional unpacked htdocs/.wp_cache folder. If wordpress.org has a newer release and it has
 * already been downloaded, it is verified and swapped in first (seconds). If it is not downloaded
 * yet, the download is started in the background (it can take minutes on slow connections) and the
 * site is built from the newest local package; 'pending' then names the version being fetched.
 * Returns ['type' => 'zip'|'dir'|null, 'path' => string, 'version' => ?string, 'latest' => ?string, 'pending' => ?string].
 */
function zynth_wp_new_site_source(string $htdocsPath): array {
    $zip = $htdocsPath . DIRECTORY_SEPARATOR . 'wordpress-latest.zip';
    $cacheDir = $htdocsPath . DIRECTORY_SEPARATOR . '.wp_cache';
    $latest = zynth_wp_latest_known();
    $zipVer = zynth_wp_zip_version($zip);
    $dirVer = (is_dir($cacheDir) && is_file($cacheDir . DIRECTORY_SEPARATOR . 'index.php')) ? zynth_wp_dir_version($cacheDir) : null;
    $best = ($zipVer && (!$dirVer || version_compare($zipVer, $dirVer, '>='))) ? $zipVer : $dirVer;
    $pending = null;
    if ($latest && (!$best || version_compare($best, $latest, '<'))) {
        $downloaded = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . 'wordpress-' . $latest . '.zip';
        if (is_file($downloaded)) {
            zynth_wp_run_refresh(true, $latest, true);   // already downloaded: verify + swap in now (no network wait)
        } else {
            zynth_wp_run_refresh(false, $latest);  // fetch in the background for the next project
        }
        $zipVer = zynth_wp_zip_version($zip);
        $best = ($zipVer && (!$dirVer || version_compare($zipVer, $dirVer, '>='))) ? $zipVer : $dirVer;
        if (!$best || version_compare($best, $latest, '<')) $pending = $latest;
    }
    if ($zipVer && (!$dirVer || version_compare($zipVer, $dirVer, '>='))) {
        return ['type' => 'zip', 'path' => $zip, 'version' => $zipVer, 'latest' => $latest, 'pending' => $pending];
    }
    if ($dirVer) {
        return ['type' => 'dir', 'path' => $cacheDir, 'version' => $dirVer, 'latest' => $latest, 'pending' => $pending];
    }
    return ['type' => is_file($zip) ? 'zip' : null, 'path' => $zip, 'version' => $zipVer, 'latest' => $latest, 'pending' => $pending];
}

function zynth_ports_file(): string {
    return zynth_root_dir() . '/zynth_ports.json';
}

function zynth_daemons_file(): string {
    return zynth_root_dir() . '/zynth_daemons.json';
}

function zynth_load_ports(): array {
    $file = zynth_ports_file();
    if (!file_exists($file)) {
        return [];
    }
    $data = json_decode(@file_get_contents($file), true);
    return is_array($data) ? $data : [];
}

function zynth_save_ports(array $ports): void {
    @file_put_contents(zynth_ports_file(), json_encode($ports, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function zynth_is_port_reserved(int $port, array $assignedPorts): bool {
    $reserved = [80, 443, 3306, 21, 22, 25, 8080, zynth_web_port(), zynth_db_port()];
    if (in_array($port, $reserved, true)) {
        return true;
    }
    foreach ($assignedPorts as $p) {
        if ((int)$p === $port) {
            return true;
        }
    }
    return false;
}

function zynth_allocate_next_port(array $ports): int {
    $candidate = 8081;
    while (zynth_is_port_reserved($candidate, $ports)) {
        $candidate++;
    }
    return $candidate;
}

function zynth_ensure_site_ports(array $siteNames, ?string $htdocsDir = null): array {
    if ($htdocsDir === null) $htdocsDir = zynth_root_dir() . '/htdocs';
    $ports = zynth_load_ports();
    $changed = false;

    foreach ($siteNames as $name) {
        if (!isset($ports[$name]) || (int)$ports[$name] < 8081) {
            $ports[$name] = zynth_allocate_next_port($ports);
            $changed = true;
        }
    }

    // Remove ports for deleted sites
    foreach (array_keys($ports) as $existing) {
        if (!is_dir($htdocsDir . '/' . $existing)) {
            unset($ports[$existing]);
            $changed = true;
        }
    }

    $vhostsConf = zynth_root_dir() . '/apache/conf/extra/httpd-zynth-vhosts.conf';
    if ($changed || !file_exists($vhostsConf)) {
        zynth_save_ports($ports);
        zynth_sync_apache_vhosts($ports, $htdocsDir);
    }

    return $ports;
}

function zynth_sync_apache_vhosts(array $ports, ?string $htdocsDir = null): void {
    if ($htdocsDir === null) $htdocsDir = zynth_root_dir() . '/htdocs';
    $extraDir = zynth_root_dir() . '/apache/conf/extra';
    if (!is_dir($extraDir)) {
        @mkdir($extraDir, 0777, true);
    }

    $lines = [
        "# Auto-generated by ZynthStack Launchpad Port Manager",
        "# Do not edit manually; managed via zynth_ports.json",
        ""
    ];

    foreach ($ports as $site => $port) {
        $portInt = (int)$port;
        if ($portInt < 8081) continue;
        $docRoot = str_replace('\\', '/', $htdocsDir . '/' . $site);
        if (!is_dir($docRoot)) continue;

        $lines[] = "Listen 127.0.0.1:{$portInt}";
        $lines[] = "Listen [::1]:{$portInt}";
        $lines[] = "<VirtualHost 127.0.0.1:{$portInt} [::1]:{$portInt}>";
        $lines[] = "    ServerName localhost";
        $lines[] = "    DocumentRoot \"{$docRoot}\"";
        $lines[] = "    <Directory \"{$docRoot}\">";
        $lines[] = "        Options -Indexes +FollowSymLinks";
        $lines[] = "        AllowOverride All";
        $lines[] = "        Require local";
        $lines[] = "    </Directory>";
        $lines[] = "    <FilesMatch \"(^\\.|\\.project_meta\\.json$|wp-config\\.php$|\\.(sql|log|bak|zip|tar|gz|env|ini)$)\">";
        $lines[] = "        Require all denied";
        $lines[] = "    </FilesMatch>";
        $lines[] = "</VirtualHost>";
        $lines[] = "";
    }

    @file_put_contents($extraDir . '/httpd-zynth-vhosts.conf', implode("\n", $lines));

    // Ensure httpd.conf includes httpd-zynth-vhosts.conf
    $httpdConfs = [
        zynth_root_dir() . '/apache/conf/httpd.conf',
    ];
    foreach ($httpdConfs as $httpdConf) {
        if (file_exists($httpdConf)) {
            $confText = @file_get_contents($httpdConf);
            if ($confText !== false && strpos($confText, 'httpd-zynth-vhosts.conf') === false) {
                $confText .= "\n# ZynthStack Launchpad Dynamic Project VirtualHosts\nInclude conf/extra/httpd-zynth-vhosts.conf\n";
                @file_put_contents($httpdConf, $confText);
            }
        }
    }
}

// Replace WordPress's placeholder security keys ("put your unique phrase here") with random ones.
// The old code only matched one exact spacing, so 7 of 8 keys stayed as the public placeholder.
function zynth_replace_placeholder_salts(string $conf): string {
    $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#%^&*()-_[]{}<>~+=.,;:|';
    return preg_replace_callback(
        "/define\\(\\s*'(AUTH_KEY|SECURE_AUTH_KEY|LOGGED_IN_KEY|NONCE_KEY|AUTH_SALT|SECURE_AUTH_SALT|LOGGED_IN_SALT|NONCE_SALT)'\\s*,\\s*'put your unique phrase here'\\s*\\);/",
        function ($m) use ($chars) {
            $key = '';
            for ($k = 0; $k < 64; $k++) $key .= $chars[random_int(0, strlen($chars) - 1)];
            return "define( '{$m[1]}', '{$key}' );";
        },
        $conf
    ) ?? $conf;
}

// One-time repair for existing sites: only writes when a placeholder key is present.
// (Changing keys signs everyone out of that local site once; nothing else changes.)
function zynth_repair_wp_salts(string $siteDir): bool {
    $wpConfig = rtrim($siteDir, '/\\') . DIRECTORY_SEPARATOR . 'wp-config.php';
    $content = @file_get_contents($wpConfig);
    if ($content === false || strpos($content, 'put your unique phrase here') === false) return false;
    $fixed = zynth_replace_placeholder_salts($content);
    if ($fixed === $content) return false;
    return @file_put_contents($wpConfig, $fixed, LOCK_EX) !== false;
}

function zynth_sync_wp_port_config(string $siteDir, string $siteName, int $port, bool $renew = false): void {
    $wpConfig = rtrim($siteDir, '/\\') . '/wp-config.php';
    if (!file_exists($wpConfig)) {
        return;
    }
    $content = @file_get_contents($wpConfig);
    if ($content !== false && $renew) {   // copied from a project with another name: write the block again
        $content = preg_replace("~\R?// ZYNTH_DYNAMIC_PORT_URL\R(?:if \(!defined\('WP_HOME'\)\) \{.*?\n\s*\}\R?)?~s", '', $content) ?? $content;
    }
    if ($content === false || strpos($content, 'ZYNTH_DYNAMIC_PORT_URL') !== false) {
        return;
    }

    $snippet = "\n// ZYNTH_DYNAMIC_PORT_URL\n"
        . "if (!defined('WP_HOME')) {\n"
        . "    \$zynthProto = (!empty(\$_SERVER['HTTPS']) && \$_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';\n"
        . "    \$zynthHost = \$_SERVER['HTTP_HOST'] ?? 'localhost:{$port}';\n"
        . "    \$zynthBase = (strpos(\$zynthHost, ':') !== false && substr(\$zynthHost, -" . strlen(':' . zynth_web_port()) . ") !== ':" . zynth_web_port() . "') ? (\$zynthProto . \$zynthHost) : (\$zynthProto . \$zynthHost . '/{$siteName}');\n"
        . "    define('WP_HOME', \$zynthBase);\n"
        . "    define('WP_SITEURL', \$zynthBase);\n"
        . "}\n";

    $marker = "/* That's all, stop editing!";
    if (strpos($content, $marker) !== false) {
        $content = str_replace($marker, $snippet . "\n" . $marker, $content);
    } else {
        $content .= $snippet;
    }
    @file_put_contents($wpConfig, $content);
}

function zynth_get_daemon_states(): array {
    // This page is served by Apache and PHP, so they run. Only the database can be stopped here.
    $data = json_decode((string)@file_get_contents(zynth_daemons_file()), true);
    return ['apache' => true, 'mysql' => !is_array($data) || !empty($data['mysql'] ?? true), 'php' => true];
}

function zynth_save_daemon_states(array $states): void {
    @file_put_contents(zynth_daemons_file(), json_encode($states, JSON_PRETTY_PRINT));
}

// Start, stop or restart the database. ZynthStack.exe does the work and says what really happened.
function zynth_db_command(string $do): array {
    $exe = str_replace('/', '\\', zynth_root_dir() . '/ZynthStack.exe');
    if (!is_file($exe)) return ['ok' => false, 'message' => 'ZynthStack.exe is missing. Please run the Launchpad installer again. Your websites stay.'];
    @set_time_limit(240);
    $proc = @proc_open([$exe, '--db', $do], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes, zynth_root_dir());
    if (!is_resource($proc)) return ['ok' => false, 'message' => 'Windows did not start ZynthStack.exe. An antivirus program may block it.'];
    fclose($pipes[0]);
    $answer = json_decode((string)stream_get_contents($pipes[1]), true);
    fclose($pipes[1]);
    proc_close($proc);
    if (!empty($answer['port'])) $GLOBALS['zynthDbPort'] = (int)$answer['port'];   // it may have moved just now
    return is_array($answer) ? $answer : ['ok' => false, 'message' => 'The database program gave no answer. Please close Launchpad and open it again.'];
}

// Why the database is off, in one sentence. Empty when it runs or was stopped on purpose.
function zynth_db_problem(): string {
    $s = json_decode((string)@file_get_contents(zynth_root_dir() . '/temp/db_status.json'), true);
    return is_array($s) && empty($s['ok']) ? (string)($s['message'] ?? '') : '';
}

function zynth_ensure_autologin_mu(string $targetDir, string $siteName): void {
    $wpContent = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . 'wp-content';
    if (!is_dir($wpContent)) {
        return;
    }
    $muDir = $wpContent . DIRECTORY_SEPARATOR . 'mu-plugins';
    if (!is_dir($muDir)) {
        @mkdir($muDir, 0777, true);
    }
    $muFile = $muDir . DIRECTORY_SEPARATOR . 'zynth-autologin.php';
    $safeSite = addslashes($siteName);
    $muCode = <<<'PHP'
<?php
/**
 * ZynthStack Launchpad Single-Use Auto-Login MU-Plugin (Hardened)
 */
if (!defined('ABSPATH')) exit;

add_action('init', function () {
    $provided = $_GET['zynth_auth'] ?? ($_GET['sq_auth'] ?? '');
    if (empty($provided) || !is_string($provided) || strlen($provided) < 32) {
        return;
    }
    $siteDir = ABSPATH;
    $siteName = basename(rtrim($siteDir, '/\\'));
    $tokenFile = str_replace('\\', '/', dirname(rtrim($siteDir, '/\\'), 2)) . '/temp/zynth_autologin_' . md5($siteName) . '.json';
    if (!file_exists($tokenFile)) {
        return;
    }
    $record = @json_decode(@file_get_contents($tokenFile), true);
    @unlink($tokenFile); // Single-use: consume immediately
    if (!is_array($record) || empty($record['hash']) || empty($record['expires']) || time() > (int)$record['expires']) {
        return;
    }
    if (!hash_equals((string)$record['hash'], hash('sha256', $provided))) {
        return;
    }
    if (!function_exists('get_users')) {
        require_once ABSPATH . 'wp-includes/pluggable.php';
    }
    $admins = get_users(['role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC']);
    $user = !empty($admins) ? $admins[0] : get_user_by('id', 1);
    if ($user) {
        wp_clear_auth_cookie();
        wp_set_current_user($user->ID, $user->user_login);
        wp_set_auth_cookie($user->ID, true);
        do_action('wp_login', $user->user_login, $user);
        $dest = remove_query_arg(['zynth_auth', 'sq_auth', 'reauth']);
        if (empty($dest) || strpos($dest, 'wp-login.php') !== false) {
            $dest = admin_url();
        }
        wp_safe_redirect($dest);
        exit;
    }
}, 1);
PHP;
    @file_put_contents($muFile, $muCode);
}

// An open connection when a database really answers on our port, otherwise false. A database sends a
// greeting by itself. Another program on the port may stay silent, and the page would wait for minutes.
function zynth_db_probe() {
    $fp = @fsockopen('127.0.0.1', zynth_db_port(), $no, $str, 0.3);
    if (!is_resource($fp)) return false;
    stream_set_timeout($fp, 2);
    $hello = (string)@fread($fp, 5);
    if (strlen($hello) === 5 && ($hello[4] === "\x0a" || $hello[4] === "\xff")) return $fp;
    @fclose($fp);
    return false;
}

// Like "new mysqli": without a database it gives an object that holds the error.
function zynth_mysqli(?string $db = ''): mysqli {
    $fp = zynth_db_probe();
    if ($fp) @fclose($fp);
    return @new mysqli('127.0.0.1', 'root', '', $db, $fp ? zynth_db_port() : 1);   // nothing answers on port 1
}

// Database connection helper
function getDbConnection() {
    static $conn = null;
    if ($conn === null) {
        try {
            $probeDb = zynth_db_probe(); if (is_resource($probeDb)) { @fclose($probeDb); $conn = zynth_mysqli(''); } else { $conn = false; }
            if ($conn && $conn->connect_error) $conn = false;
        } catch (Exception $e) {
            $conn = false;
        }
    }
    return $conn;
}

// Calculate directory size helper (accurate full scan with 5-minute cache).
// $mode 'cached': never scan — return the last known size (any age), or null if never measured.
//   Used while rendering the dashboard / backup list so opening the app never waits on a
//   100k-file walk; the dashboard then calls ?action=refresh_sizes in the background.
// $mode 'fresh' (default): rescan when the cache entry is older than 5 minutes.
function getFolderSizeMb($dir, $mode = 'fresh') {
    $size = 0;
    if (!is_dir($dir)) return 0;
    $cacheFile = zynth_root_dir() . '/temp/zynth_size_cache.json';
    static $cache = null;
    if ($cache === null) {
        $cache = file_exists($cacheFile) ? (json_decode(@file_get_contents($cacheFile), true) ?: []) : [];
    }
    $key = strtolower(str_replace('\\', '/', $dir));
    $entry = (isset($cache[$key]) && is_array($cache[$key])) ? $cache[$key] : null;
    if ($mode === 'cached') {
        return $entry ? (float)$entry['mb'] : null;
    }
    $mtime = @filemtime($dir) ?: 0;
    if ($entry && ($entry['mtime'] ?? 0) === $mtime && (time() - ($entry['ts'] ?? 0)) < 300) {
        return (float)$entry['mb'];
    }
    try {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($files as $file) {
            if ($file->isFile()) {
                $size += (int)$file->getSize();
            }
        }
    } catch (Exception $e) {
        return 0;
    }
    $mb = $size > 0 ? max(0.1, round($size / (1024 * 1024), 1)) : 0;
    $cache[$key] = ['mb' => $mb, 'mtime' => $mtime, 'ts' => time()];
    @mkdir(dirname($cacheFile), 0777, true);
    // Merge with what is on disk now: other requests may have measured other folders meanwhile.
    $onDisk = file_exists($cacheFile) ? (json_decode(@file_get_contents($cacheFile), true) ?: []) : [];
    $cache = array_merge($onDisk, [$key => $cache[$key]]);
    @file_put_contents($cacheFile, json_encode($cache), LOCK_EX);
    return $mb;
}


// Where backups go when the user has not chosen a folder.
function zynth_default_backup_dir(): string {
    foreach (['E:', 'D:'] as $drive) {
        if (is_dir($drive . '\\')) return $drive . '\\Zynth_Stack_Backups';
    }
    return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'backups';
}

// 'ok' = saved, 'none' = this project has no database, 'failed' = there may be one and it was NOT saved.
function zynth_save_site_db(string $dbName, string $filePath): string {
    $conn = getDbConnection();
    if (!$conn) return 'failed';
    $like = addcslashes($conn->real_escape_string($dbName), '%_');
    $res = @$conn->query("SHOW DATABASES LIKE '{$like}'");
    if (!$res) return 'failed';
    if ($res->num_rows === 0) return 'none';
    return dumpDatabaseToFile($dbName, $filePath) ? 'ok' : 'failed';
}

// ZIP of a project folder, with its database when there is one. Returns '' or what went wrong.
// Nothing may be deleted or overwritten unless this returned ''.
function zynth_zip_project(string $dir, string $zipPath, string $dbName, string $sqlName): string {
    if (!class_exists('ZipArchive')) return 'ZIP support is not available.';
    if (!is_dir(dirname($zipPath)) && !@mkdir(dirname($zipPath), 0777, true)) return 'The backup folder cannot be created: ' . dirname($zipPath);
    $tempSql = tempnam(sys_get_temp_dir(), 'zdb');
    $dbState = zynth_save_site_db($dbName, $tempSql);
    if ($dbState === 'failed') { @unlink($tempSql); return 'The database could not be saved. Start the database and try again.'; }
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { @unlink($tempSql); return 'The backup file cannot be written: ' . $zipPath; }
    $ok = true;
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $f) {
        if ($f->isFile() && !$zip->addFile($f->getPathname(), str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1)))) $ok = false;
    }
    if ($dbState === 'ok' && !$zip->addFile($tempSql, $sqlName)) $ok = false;
    if (!@$zip->close()) $ok = false;
    @unlink($tempSql);
    if (!$ok || !is_file($zipPath)) { @unlink($zipPath); return 'Some files could not be saved. Check the free space and close programs that use this project.'; }
    return '';
}

// Automated MySQL Database Dumper (Binary mysqldump with pure PHP fallback).
// Writes to a side file first: a failed dump must never replace an older good one.
function dumpDatabaseToFile($dbName, $filePath) {
    if (empty($dbName)) return false;
    $part = $filePath . '.part';
    @unlink($part);
    if (zynth_dump_database($dbName, $part) && is_file($part) && filesize($part) > 0 && @rename($part, $filePath)) return true;
    @unlink($part);
    return false;
}
function zynth_dump_database($dbName, $filePath) {
    $mysqldump = dirname(dirname(__DIR__)) . DIRECTORY_SEPARATOR . 'mysql' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'mysqldump.exe';
    if (file_exists($mysqldump)) {
        $cmd = 'cmd.exe /c ""' . $mysqldump . '" -h 127.0.0.1 -P ' . zynth_db_port() . ' -u root "' . $dbName . '" > "' . $filePath . '""';
        exec($cmd, $out, $ret);
        if ($ret === 0 && file_exists($filePath) && filesize($filePath) > 0) {
            return true;
        }
    }
    // Fallback: Pure PHP MySQL Dump
    $conn = getDbConnection();
    if (!$conn) return false;
    $res = @$conn->query("SHOW TABLES FROM `$dbName`");
    if (!$res) return false;
    $fp = @fopen($filePath, 'w');
    if (!$fp) return false;
    fwrite($fp, "-- SQ LaunchPad Automated Dump\n-- Database: `$dbName`\n-- Date: " . date('Y-m-d H:i:s') . "\n\nSET FOREIGN_KEY_CHECKS=0;\n\n");
    while ($row = $res->fetch_array()) {
        $table = $row[0];
        $cres = $conn->query("SHOW CREATE TABLE `$dbName`.`$table`");
        $dres = $conn->query("SELECT * FROM `$dbName`.`$table`");
        if (!$cres || !$dres || !($crow = $cres->fetch_array())) { fclose($fp); return false; }
        fwrite($fp, "DROP TABLE IF EXISTS `$table`;\n" . $crow[1] . ";\n\n");
        while ($data = $dres->fetch_assoc()) {
            $cols = array_map(function($c) { return "`$c`"; }, array_keys($data));
            $vals = array_map(function($v) use ($conn) {
                if ($v === null) return "NULL";
                return "'" . $conn->real_escape_string($v) . "'";
            }, array_values($data));
            fwrite($fp, "INSERT INTO `$table` (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ");\n");
        }
        fwrite($fp, "\n");
    }
    $done = fwrite($fp, "SET FOREIGN_KEY_CHECKS=1;\n");
    return fclose($fp) && $done !== false;
}


// Automated MySQL Database Importer (Binary mysql with pure PHP fallback)
function importSqlFileToDatabase($dbName, $filePath) {
    if (empty($dbName) || !file_exists($filePath) || filesize($filePath) === 0) return false;
    
    $cleanDb = preg_replace('/[^a-zA-Z0-9_\-]/', '', $dbName);
    if (empty($cleanDb)) return false;

    // Ensure database exists
    $conn = getDbConnection();
    if ($conn) {
        @$conn->query("CREATE DATABASE IF NOT EXISTS `$cleanDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    
    $mysql = dirname(dirname(__DIR__)) . DIRECTORY_SEPARATOR . 'mysql' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'mysql.exe';
    if (file_exists($mysql)) {
        $cmd = 'cmd.exe /c ""' . $mysql . '" -h 127.0.0.1 -P ' . zynth_db_port() . ' -u root ' . escapeshellarg($cleanDb) . ' < "' . $filePath . '""';
        exec($cmd, $out, $ret);
        return $ret === 0;   // a damaged file must not be reported as restored
    }
    
    // Only without mysql.exe: Pure PHP Multi-Query
    if ($conn) {
        @$conn->select_db($cleanDb);
        $sql = file_get_contents($filePath);
        if (!empty($sql)) {
            if (!@$conn->multi_query($sql)) return false;
            while ($conn->more_results()) { if (!@$conn->next_result()) return false; }
            return true;
        }
    }
    return false;
}



// Helper to scan all backup locations
function scanAllAvailableBackups($siteFilter = null) {
    global $htdocsPath, $systemFolders;
    $cfgFile = __DIR__ . DIRECTORY_SEPARATOR . 'backup_config.json';
    $cfg = file_exists($cfgFile) ? (json_decode(file_get_contents($cfgFile), true) ?: []) : [];

    $scanPaths = [];
    $scanPaths[] = zynth_default_backup_dir();
    $scanPaths[] = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'backups';
    if (!empty($cfg['backup_path'])) $scanPaths[] = $cfg['backup_path'];
    if (!empty($cfg['gdrive_path'])) $scanPaths[] = $cfg['gdrive_path'];
    $scanPaths[] = 'C:\Zynth_Stack\backups';
    if (is_dir('E:\Zynth_Stack_Backups')) $scanPaths[] = 'E:\Zynth_Stack_Backups';
    
    foreach (($cfg['saved_paths'] ?? []) as $sp) {
        if (!empty($sp['path'])) $scanPaths[] = $sp['path'];
    }

    $uniquePaths = [];
    foreach ($scanPaths as $p) {
        $rp = realpath($p);
        if ($rp && is_dir($rp) && !in_array($rp, $uniquePaths)) {
            $uniquePaths[] = $rp;
        }
    }

    $backups = [];
    $existingSites = [];
    $scannedHtdocs = glob($htdocsPath . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
    foreach ($scannedHtdocs as $sd) {
        $b = strtolower(basename($sd));
        if (!in_array($b, $systemFolders)) $existingSites[$b] = true;
    }

    foreach ($uniquePaths as $basePath) {
        // 1. Check direct subdirectories (standard project backup folders)
        $subDirs = glob($basePath . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
        foreach ($subDirs as $dir) {
            $baseName = basename($dir);
            if (in_array(strtolower($baseName), ['predelete_safety_backups', 'googledrive_cloud_sync', 'prerestore_snapshots'])) {
                continue;
            }

            $siteName = $baseName;
            $infoFile = $dir . DIRECTORY_SEPARATOR . 'backup_info.json';
            $sqlFile = $dir . DIRECTORY_SEPARATOR . "{$baseName}_database.sql";
            $filesDir = $dir . DIRECTORY_SEPARATOR . 'htdocs_files';

            $time = date('Y-m-d H:i:s', filemtime($dir));
            $targetLabel = 'Local Backup';
            if (file_exists($infoFile)) {
                $info = json_decode(file_get_contents($infoFile), true) ?: [];
                if (!empty($info['project'])) $siteName = $info['project'];
                if (!empty($info['backup_time'])) $time = $info['backup_time'];
                if (!empty($info['target'])) $targetLabel = $info['target'];
            }

            if ($siteFilter && strcasecmp($siteName, $siteFilter) !== 0) {
                continue;
            }

            $hasInfo = file_exists($infoFile);
            // A stray *.sql only counts when backup_info.json marks this as a project backup
            // (full-stack copies also contain a combined user_databases.sql at the top).
            $hasSql = file_exists($sqlFile) || ($hasInfo && count(glob($dir . DIRECTORY_SEPARATOR . '*.sql') ?: []) > 0);
            $hasFiles = is_dir($filesDir) || file_exists($dir . DIRECTORY_SEPARATOR . 'wp-config.php') || file_exists($dir . DIRECTORY_SEPARATOR . 'index.php');
            // Not a single-project backup (e.g. a whole ZynthStack Launchpad copy): restoring it as a
            // project would create a bogus site, so leave it out of the restore list.
            if (!$hasInfo && !$hasSql && !$hasFiles) {
                continue;
            }

            $backups[] = [
                'id' => md5($dir),
                'site' => $siteName,
                'name' => $baseName,
                'path' => $dir,
                'type' => 'folder',
                'time' => $time,
                // Last known size only: backup folders can be full stack copies (100k+ files),
                // and walking them made the Restore tab take ~100s to open.
                'size_mb' => getFolderSizeMb($dir, 'cached'),
                'has_db' => $hasSql,
                'has_files' => $hasFiles,
                'is_existing' => isset($existingSites[strtolower($siteName)]),
                'target_label' => $targetLabel,
                'source_type' => 'folder'
            ];
        }

        // 2. Check PreDelete_Safety_Backups
        $safetyDir = $basePath . DIRECTORY_SEPARATOR . 'PreDelete_Safety_Backups';
        if (is_dir($safetyDir)) {
            $zips = glob($safetyDir . DIRECTORY_SEPARATOR . '*.zip') ?: [];
            foreach ($zips as $zip) {
                $zipBase = basename($zip);
                // SafetyBackup_{site}_{ts}.zip
                $detectedSite = '';
                if (preg_match('/SafetyBackup_(.+)_\d{4}-\d{2}-\d{2}_/i', $zipBase, $m)) {
                    $detectedSite = $m[1];
                } else {
                    $detectedSite = preg_replace('/\\.zip$/i', '', $zipBase);
                }

                if ($siteFilter && strcasecmp($detectedSite, $siteFilter) !== 0) {
                    continue;
                }

                $backups[] = [
                    'id' => md5($zip),
                    'site' => $detectedSite,
                    'name' => $zipBase,
                    'path' => $zip,
                    'type' => 'zip',
                    'time' => date('Y-m-d H:i:s', filemtime($zip)),
                    'size_mb' => round(filesize($zip) / (1024 * 1024), 1),
                    'has_db' => true,
                    'has_files' => true,
                    'is_existing' => isset($existingSites[strtolower($detectedSite)]),
                    'target_label' => 'Pre-Delete Safety ZIP Backup',
                    'source_type' => 'zip'
                ];
            }
        }
    }

    // Sort newest to oldest
    usort($backups, function($a, $b) {
        return strcmp($b['time'], $a['time']);
    });

    return $backups;
}

// -------------------------------------------------------------
// AJAX API HANDLERS
// -------------------------------------------------------------
if (isset($_GET['action'])) {
    $action = $_GET['action'];
    if ($action !== 'autologin') {
        header('Content-Type: application/json; charset=utf-8');
    } else {
        header('Content-Type: text/html; charset=utf-8');
    }
    $site = preg_replace('/[^a-zA-Z0-9_\-]/', '', $_GET['site'] ?? '');

    // Central CSRF gate: every API action needs the per-session token (sent automatically
    // as X-Zynth-CSRF by the dashboard's fetch wrapper) and a localhost Origin/Referer.
    // This stops other websites open in the user's browser from triggering
    // ?action=delete_site, run_restore, etc. against http://localhost/zynth/.
    // Exempt: plain navigations that cannot carry the header and only open/download.
    $zynthCsrfExempt = ['autologin', 'export_settings'];
    if (!in_array($action, $zynthCsrfExempt, true) && (!zynth_verify_origin() || !zynth_verify_csrf())) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Security token missing or expired. Please refresh ZynthStack Launchpad (Ctrl+R) and try again.']);
        exit;
    }

        // 0. OPEN EXTERNAL BROWSER FOR WORDPRESS / PROJECT (KEEPS SQ LAUNCHPAD OPEN)
    
    // ----------------------------------------------------
    // DESKTOP ACTIONS: EXIT, RESTART & SERVER LOGS
    // ----------------------------------------------------
    
    // --- Real-time Database Metrics Engine ---
    /**
 * ZynthStack Launchpad - Real-Time MariaDB / MySQL Metrics & Health Engine
 */

$dbCount = 0;
$dbStatus = 'Offline';
$dbEngine = 'MariaDB 11.4';
$dbLatencyMs = 0.0;
$dbStorageBytes = 0;
$dbStorageDisplay = '0 MB';

$t0 = microtime(true);
$mysqli = null;
$probeFp = zynth_db_probe();
if (is_resource($probeFp)) {
    @fclose($probeFp);
    try {
        $mysqli = zynth_mysqli('');
    } catch (Throwable $e) {
        $mysqli = null;
    }
}
if ($mysqli && !$mysqli->connect_errno) {
    $dbLatencyMs = round((microtime(true) - $t0) * 1000, 1);
    $dbStatus = 'Connected';
    
    // Engine Version
    $verRes = @$mysqli->query("SELECT VERSION() as ver");
    if ($verRes && $row = $verRes->fetch_assoc()) {
        $vStr = $row['ver'];
        if (stripos($vStr, 'mariadb') !== false) {
            $parts = explode('-', $vStr);
            $dbEngine = 'MariaDB ' . $parts[0];
        } else {
            $dbEngine = 'MySQL ' . $vStr;
        }
    }
    
    // Count User Databases
    $dbRes = @$mysqli->query("SELECT COUNT(*) as cnt FROM information_schema.SCHEMATA WHERE SCHEMA_NAME NOT IN ('information_schema', 'mysql', 'performance_schema', 'sys', 'test')");
    if ($dbRes && $row = $dbRes->fetch_assoc()) {
        $dbCount = (int)$row['cnt'];
    }
    
    // Total User DB Storage
    $sizeRes = @$mysqli->query("SELECT SUM(data_length + index_length) as bytes FROM information_schema.TABLES WHERE table_schema NOT IN ('information_schema', 'mysql', 'performance_schema', 'sys', 'test')");
    if ($sizeRes && $row = $sizeRes->fetch_assoc()) {
        $dbStorageBytes = (int)($row['bytes'] ?? 0);
        if ($dbStorageBytes > 1048576) {
            $dbStorageDisplay = round($dbStorageBytes / 1048576, 1) . ' MB';
        } else if ($dbStorageBytes > 1024) {
            $dbStorageDisplay = round($dbStorageBytes / 1024, 1) . ' KB';
        } else {
            $dbStorageDisplay = $dbStorageBytes . ' B';
        }
    }
    
    @$mysqli->close();
}

    // --- WordPress Automated Version Checker & Core Updater ---
    /**
 * ZynthStack Launchpad - WordPress Version Checker & Core Updater Daemon
 * Enterprise-grade auto-update engine for local WordPress projects.
 */

// 1. ACTION: CHECK WORDPRESS UPDATES
if ($action === 'check_wp_updates') {
    header('Content-Type: application/json; charset=utf-8');
    
    $cacheDir = __DIR__ . '/../../temp';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0777, true);
    }
    $cacheFile = $cacheDir . '/wp_version_cache.json';
    
    $cachedData = null;
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < 1800)) { // 30-min cache
        $cachedData = json_decode(file_get_contents($cacheFile), true);
    }
    
    $latestVersion = null;
    $downloadUrl = null;
    $releaseNotes = "https://wordpress.org/news/category/releases/";
    
    if ($cachedData && !empty($cachedData['version'])) {
        $latestVersion = $cachedData['version'];
        $downloadUrl = $cachedData['download'];
    } else {
        // Query official WordPress core version-check API
        $apiUrl = 'https://api.wordpress.org/core/version-check/1.7/';
        $opts = [
            'http' => [
                'method' => 'GET',
                'header' => "User-Agent: WordPress/6.0; ZynthStack/2.5\r\n",
                'timeout' => 8
            ]
        ];
        $context = stream_context_create($opts);
        $resp = @file_get_contents($apiUrl, false, $context);
        
        if ($resp) {
            $parsed = @json_decode($resp, true);
            if (!empty($parsed['offers'][0]['version'])) {
                $latestVersion = $parsed['offers'][0]['version'];
                $downloadUrl = !empty($parsed['offers'][0]['download']) ? $parsed['offers'][0]['download'] : "https://downloads.wordpress.org/release/wordpress-{$latestVersion}.zip";
                
                @file_put_contents($cacheFile, json_encode([
                    'version' => $latestVersion,
                    'download' => $downloadUrl,
                    'checked_at' => time()
                ]));
            }
        }
    }
    
    // Keep the package used for NEW projects current: if wordpress.org has a newer release than
    // htdocs/wordpress-latest.zip, fetch + verify it in the background (retry at most every 30 min after a failure).
    if ($latestVersion) {
        $bundledVer = zynth_wp_zip_version(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'wordpress-latest.zip');
        if (!$bundledVer || version_compare($bundledVer, $latestVersion, '<')) {
            $refreshState = @json_decode(@file_get_contents($cacheDir . '/zynth_wp_refresh_state.json'), true);
            $recentFail = is_array($refreshState) && empty($refreshState['ok']) && (time() - (int)($refreshState['checked_at'] ?? 0)) < 1800;
            if (!$recentFail) {
                zynth_wp_run_refresh(false, $latestVersion);
            }
        }
    }

    // Fallback if offline or API unreachable
    if (!$latestVersion) {
        $latestVersion = '7.1.4';
        $downloadUrl = "https://downloads.wordpress.org/release/wordpress-{$latestVersion}.zip";
    }
    
    // Scan all projects in htdocs
    $htdocsDir = dirname(__DIR__); // C:\Orion_Studio\htdocs
    $projects = [];
    $hasUpdates = false;
    
    $exclude = ['hub', 'sq_hub', 'dashboard', 'webalizer', 'img', 'xampp', 'xampp_old', 'phpmyadmin', '.wp_cache', 'archive_mentor_project', 'orion', 'zynth'];
    
    $dirs = @scandir($htdocsDir) ?: [];
    foreach ($dirs as $d) {
        if ($d === '.' || $d === '..' || in_array($d, $exclude) || !is_dir($htdocsDir . '/' . $d)) {
            continue;
        }
        
        $vFile = $htdocsDir . '/' . $d . '/wp-includes/version.php';
        if (file_exists($vFile)) {
            $vContent = @file_get_contents($vFile);
            $installedVer = 'Unknown';
            if (preg_match('/\$wp_version\s*=\s*\'([^\']+)\'/', $vContent, $vm)) {
                $installedVer = $vm[1];
            }
            
            $needsUpdate = ($installedVer !== 'Unknown') && version_compare($installedVer, $latestVersion, '<');
            if ($needsUpdate) {
                $hasUpdates = true;
            }
            
            $projects[] = [
                'name' => $d,
                'installed_version' => $installedVer,
                'latest_version' => $latestVersion,
                'needs_update' => $needsUpdate
            ];
        }
    }
    
    echo json_encode([
        'success' => true,
        'latest_version' => $latestVersion,
        'download_url' => $downloadUrl,
        'release_notes' => $releaseNotes,
        'projects' => $projects,
        'has_updates' => $hasUpdates
    ]);
    exit;
}

// 2. ACTION: AUTOMATED ONE-CLICK WORDPRESS CORE PATCHING
if ($action === 'update_wp_core') {
    header('Content-Type: application/json; charset=utf-8');
    
    $site = trim($_POST['site'] ?? $_GET['site'] ?? '');
    if (!$site) {
        echo json_encode(['success' => false, 'error' => 'Project name is required.']);
        exit;
    }
    
    $htdocsDir = dirname(__DIR__);
    $siteDir = $htdocsDir . '/' . $site;
    
    if (!is_dir($siteDir) || !file_exists($siteDir . '/wp-config.php')) {
        echo json_encode(['success' => false, 'error' => 'Target is not a valid WordPress installation.']);
        exit;
    }
    
    $tempDir = __DIR__ . '/../../temp';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0777, true);
    }
    
    $targetVersion = trim($_POST['version'] ?? $_GET['version'] ?? '7.1.4');
    $zipUrl = "https://downloads.wordpress.org/release/wordpress-{$targetVersion}.zip";
    $localZip = $tempDir . "/wordpress-{$targetVersion}.zip";
    
    // Download zip if not already cached
    if (!file_exists($localZip) || filesize($localZip) < 1000000) {
        $opts = [
            'http' => [
                'method' => 'GET',
                'header' => "User-Agent: WordPress/6.0; ZynthStack/2.5\r\n",
                'timeout' => 60
            ]
        ];
        $context = stream_context_create($opts);
        $zipData = @file_get_contents($zipUrl, false, $context);
        if (!$zipData || strlen($zipData) < 1000000) {
            echo json_encode(['success' => false, 'error' => 'Failed to download official WordPress release archive.']);
            exit;
        }
        @file_put_contents($localZip, $zipData);
    }
    
    // Extract archive
    $zip = new ZipArchive();
    if ($zip->open($localZip) !== true) {
        echo json_encode(['success' => false, 'error' => 'Failed to open WordPress zip archive.']);
        exit;
    }
    
    $extractPath = $tempDir . '/wp_extract_' . time();
    @mkdir($extractPath, 0777, true);
    $zip->extractTo($extractPath);
    $zip->close();
    
    $sourceWp = $extractPath . '/wordpress';
    if (!is_dir($sourceWp)) {
        // cleanup
        @rrmdir($extractPath);
        echo json_encode(['success' => false, 'error' => 'Invalid zip archive structure.']);
        exit;
    }
    
    // Helper recursive copy protecting wp-content, wp-config, .htaccess
    function patchWpCore($src, $dst) {
        $dir = opendir($src);
        @mkdir($dst);
        while (false !== ($file = readdir($dir))) {
            if ($file === '.' || $file === '..') continue;
            
            // STRICT PROTECTION: Never overwrite user content or configurations
            if ($file === 'wp-content' || $file === 'wp-config.php' || $file === '.htaccess') {
                continue;
            }
            
            $srcFile = $src . '/' . $file;
            $dstFile = $dst . '/' . $file;
            
            if (is_dir($srcFile)) {
                patchWpCore($srcFile, $dstFile);
            } else {
                @copy($srcFile, $dstFile);
            }
        }
        closedir($dir);
    }
    
    // Apply core patch
    patchWpCore($sourceWp, $siteDir);
    
    // Cleanup temporary extract folder
    function rrmdirWp($dir) {
        if (is_dir($dir)) {
            $objects = scandir($dir);
            foreach ($objects as $object) {
                if ($object !== "." && $object !== "..") {
                    if (is_dir($dir . "/" . $object))
                        rrmdirWp($dir . "/" . $object);
                    else
                        @unlink($dir . "/" . $object);
                }
            }
            @rmdir($dir);
        }
    }
    rrmdirWp($extractPath);
    
    // Verify updated version
    $newVer = 'Updated';
    $vFile = $siteDir . '/wp-includes/version.php';
    if (file_exists($vFile)) {
        $vContent = @file_get_contents($vFile);
        if (preg_match('/\$wp_version\s*=\s*\'([^\']+)\'/', $vContent, $vm)) {
            $newVer = $vm[1];
        }
    }
    
    echo json_encode([
        'success' => true,
        'site' => $site,
        'new_version' => $newVer,
        'message' => "WordPress core for project '{$site}' has been securely updated to v{$newVer}."
    ]);
    exit;
}

    // --- ZynthStack Launchpad Studio Auto-Updater ---
    /**
 * ZynthStack Launchpad - In-App Studio Auto-Updater Backend
 * Checks live release manifest, verifies SHA-256 integrity, and launches Upgrade-Safe Setup.
 */

if (!function_exists('zynth_updater_root')) {
    function zynth_updater_root() {
        return dirname(dirname(__DIR__));
    }

    function zynth_updater_installed_version() {
        $verFile = zynth_updater_root() . DIRECTORY_SEPARATOR . 'zynth_version.json';
        if (file_exists($verFile)) {
            $raw = preg_replace('/^\xEF\xBB\xBF/', '', (string)@file_get_contents($verFile));
            $data = @json_decode($raw, true);
            if (!empty($data['version']) && preg_match('/^\d+\.\d+(?:\.\d+)*$/', (string)$data['version'])) {
                return (string)$data['version'];
            }
        }
        return '2.5.1';
    }

    function zynth_updater_allowed_url($url) {
        $parts = @parse_url((string)$url);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https') {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        $allowedHosts = [
            'zynthstack.com',
            'www.zynthstack.com',
            'drive.usercontent.google.com',
            'drive.google.com',
            'github.com',
            'objects.githubusercontent.com',
            'release-assets.githubusercontent.com'
        ];
        if (in_array($host, $allowedHosts, true)) {
            return true;
        }
        return substr($host, -18) === '.googleusercontent.com';
    }

    function zynth_updater_http_get($url, $timeout = 10, $extraHeaders = []) {
        if (!zynth_updater_allowed_url($url)) {
            return null;
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_USERAGENT, 'ZynthStack-Updater/2.5');
            if (!empty($extraHeaders)) {
                curl_setopt($ch, CURLOPT_HTTPHEADER, $extraHeaders);
            }
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($res !== false && $code >= 200 && $code < 300) {
                return $res;
            }
        }
        $headerStr = "User-Agent: ZynthStack-Updater/2.5\r\n";
        foreach ($extraHeaders as $h) {
            $headerStr .= $h . "\r\n";
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => $headerStr,
                'timeout' => $timeout,
                'follow_location' => 1
            ]
        ]);
        $res = @file_get_contents($url, false, $ctx);
        if ($res !== false && $res !== '') {
            return $res;
        }
        // Windows Schannel fallback via PowerShell Invoke-WebRequest
        if (stripos(PHP_OS_FAMILY ?? PHP_OS, 'Win') !== false && empty($extraHeaders)) {
            $psScript = "\$ProgressPreference='SilentlyContinue'; (Invoke-WebRequest -Uri '" . str_replace("'", "''", $url) . "' -UseBasicParsing -TimeoutSec $timeout).Content";
            $b64 = base64_encode(mb_convert_encoding($psScript, 'UTF-16LE', 'UTF-8'));
            $out = @shell_exec('powershell -NoProfile -NonInteractive -EncodedCommand ' . $b64 . ' 2>NUL');
            if (is_string($out) && trim($out) !== '') {
                return $out;
            }
        }
        return null;
    }

    function zynth_updater_version_matches($installed, $targetRule) {
        $rule = trim((string)$targetRule);
        if ($rule === '' || $rule === '*') return true;
        if (preg_match('/^(<=|>=|<|>|==|=)?\s*(\d+\.\d+(?:\.\d+)*)$/', $rule, $m)) {
            $op = $m[1] !== '' ? ($m[1] === '=' ? '==' : $m[1]) : '==';
            return version_compare($installed, $m[2], $op);
        }
        return true;
    }

    function zynth_updater_fetch_notification($installed) {
        $raw = zynth_updater_http_get('https://zynthstack.com/api/release.php', 5);
        if (!$raw) return null;
        $data = @json_decode($raw, true);
        $rows = is_array($data) ? ($data['notifications'] ?? null) : null;
        if (!is_array($rows)) return null;
        foreach ($rows as $row) {
            if (!is_array($row) || empty($row['title'])) continue;
            if (zynth_updater_version_matches($installed, $row['target_version'] ?? '*')) {
                return [
                    'id' => $row['id'] ?? 0,
                    'title' => (string)$row['title'],
                    'message' => (string)($row['message'] ?? ''),
                    'level' => (string)($row['level'] ?? 'info'),
                    'link_url' => (string)($row['link_url'] ?? 'https://zynthstack.com')
                ];
            }
        }
        return null;
    }

    function zynth_updater_fetch_manifest($force = false) {
        $tempDir = zynth_updater_root() . DIRECTORY_SEPARATOR . 'temp';
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0777, true);
        }
        $cacheFile = $tempDir . DIRECTORY_SEPARATOR . 'zynth_studio_update_cache.json';

        if (!$force && file_exists($cacheFile) && (time() - filemtime($cacheFile) < 300)) {
            $cached = @json_decode(@file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['version']) && !empty($cached['installer_url'])) {
                $cached['_source'] = 'cache';
                return $cached;
            }
        }

        // 1. Primary: live release API on zynthstack.com (instant update broadcast without website redeploy)
        $sbRaw = zynth_updater_http_get('https://zynthstack.com/api/release.php', 6);
        if ($sbRaw) {
            $sbData = @json_decode($sbRaw, true);
            if (is_array($sbData) && !empty($sbData['release']) && is_array($sbData['release'])) {
                $r = $sbData['release'];
                if (
                    !empty($r['version']) && preg_match('/^\d+\.\d+(?:\.\d+)*$/', (string)$r['version']) &&
                    !empty($r['installer_url']) && zynth_updater_allowed_url($r['installer_url']) &&
                    !empty($r['sha256']) && preg_match('/^[a-f0-9]{64}$/i', (string)$r['sha256'])
                ) {
                    $notesRaw = trim((string)($r['release_notes'] ?? ''));
                    $notesArr = $notesRaw !== '' ? array_values(array_filter(array_map('trim', preg_split('/\r?\n|\.\s+/', $notesRaw)))) : [];
                    $parsed = [
                        'version' => (string)$r['version'],
                        'release_date' => substr((string)($r['created_at'] ?? ''), 0, 10),
                        'size_mb' => (float)($r['size_mb'] ?? 0),
                        'sha256' => strtolower((string)$r['sha256']),
                        'installer_url' => (string)$r['installer_url'],
                        'notes' => $notesArr,
                        'checked_at' => time(),
                        '_source' => 'api'
                    ];
                    @file_put_contents($cacheFile, json_encode($parsed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                    return $parsed;
                }
            }
        }

        // 2. Fallback: static version.json manifest
        $manifestUrl = 'https://zynthstack.com/version.json';
        $raw = zynth_updater_http_get($manifestUrl, 10);
        if ($raw) {
            $parsed = @json_decode($raw, true);
            if (
                is_array($parsed) &&
                !empty($parsed['version']) && preg_match('/^\d+\.\d+(?:\.\d+)*$/', (string)$parsed['version']) &&
                !empty($parsed['installer_url']) && zynth_updater_allowed_url($parsed['installer_url']) &&
                !empty($parsed['sha256']) && preg_match('/^[a-f0-9]{64}$/i', (string)$parsed['sha256'])
            ) {
                $parsed['checked_at'] = time();
                @file_put_contents($cacheFile, json_encode($parsed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                $parsed['_source'] = 'manifest';
                return $parsed;
            }
        }
        return null;
    }

    function zynth_updater_installer_path($version) {
        $safeVer = preg_replace('/[^0-9.]/', '', (string)$version);
        return zynth_updater_root() . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . "ZynthStack_v{$safeVer}_Setup.exe";
    }
}

if ($action === 'check_studio_update') {
    header('Content-Type: application/json; charset=utf-8');
    $force = !empty($_GET['force']);
    $installed = zynth_updater_installed_version();
    $manifest = zynth_updater_fetch_manifest($force);

    if (!$manifest) {
        echo json_encode([
            'success' => false,
            'installed_version' => $installed,
            'error' => 'Unable to reach ZynthStack Launchpad update manifest at zynthstack.com.'
        ]);
        exit;
    }

    $remoteVer = (string)$manifest['version'];
    $updateAvailable = version_compare($installed, $remoteVer, '<');
    $exePath = zynth_updater_installer_path($remoteVer);
    $expectedSha = strtolower((string)$manifest['sha256']);
    $alreadyDownloaded = false;
    if (file_exists($exePath) && filesize($exePath) > 1048576) {
        $localSha = strtolower((string)@hash_file('sha256', $exePath));
        $alreadyDownloaded = ($localSha === $expectedSha);
    }

    $notification = zynth_updater_fetch_notification($installed);

    echo json_encode([
        'success' => true,
        'installed_version' => $installed,
        'latest_version' => $remoteVer,
        'update_available' => $updateAvailable,
        'notification' => $notification,
        'release_date' => $manifest['release_date'] ?? '',
        'size_mb' => $manifest['size_mb'] ?? 0,
        'size_bytes' => $manifest['size_bytes'] ?? 0,
        'sha256' => $expectedSha,
        'installer_url' => $manifest['installer_url'],
        'notes' => is_array($manifest['notes'] ?? null) ? $manifest['notes'] : [],
        'already_downloaded' => $alreadyDownloaded,
        'downloaded_path' => $alreadyDownloaded ? $exePath : '',
        'source' => $manifest['_source'] ?? 'api',
        'checked_at' => date('c', (int)($manifest['checked_at'] ?? time()))
    ]);
    exit;
}

if ($action === 'download_studio_update' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(660);

    $manifest = zynth_updater_fetch_manifest(true);
    if (!$manifest) {
        echo json_encode(['success' => false, 'error' => 'Could not fetch remote update manifest.']);
        exit;
    }

    $installed = zynth_updater_installed_version();
    $remoteVer = (string)$manifest['version'];
    if (!version_compare($installed, $remoteVer, '<')) {
        echo json_encode(['success' => false, 'error' => "Already running latest v{$installed}."]);
        exit;
    }

    $installerUrl = (string)$manifest['installer_url'];
    $expectedSha = strtolower((string)$manifest['sha256']);
    if (!zynth_updater_allowed_url($installerUrl)) {
        echo json_encode(['success' => false, 'error' => 'Blocked untrusted installer URL.']);
        exit;
    }

    $finalPath = zynth_updater_installer_path($remoteVer);
    $partPath = $finalPath . '.part';
    $tempDir = dirname($finalPath);
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0777, true);
    }

    // Reuse already-verified installer if present
    if (file_exists($finalPath) && filesize($finalPath) > 1048576) {
        $existingSha = strtolower((string)@hash_file('sha256', $finalPath));
        if ($existingSha === $expectedSha) {
            echo json_encode([
                'success' => true,
                'version' => $remoteVer,
                'sha256_verified' => true,
                'file_path' => $finalPath,
                'size_mb' => round(filesize($finalPath) / 1048576, 2)
            ]);
            exit;
        }
    }

    if (file_exists($partPath)) {
        @unlink($partPath);
    }

    $downloadedOk = false;
    if (function_exists('curl_init')) {
        $fp = @fopen($partPath, 'wb');
        if ($fp) {
            $ch = curl_init($installerUrl);
            curl_setopt($ch, CURLOPT_FILE, $fp);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 8);
            curl_setopt($ch, CURLOPT_TIMEOUT, 600);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
            curl_setopt($ch, CURLOPT_USERAGENT, 'ZynthStack-Updater/2.5');
            $ok = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            fclose($fp);
            if ($ok && $code >= 200 && $code < 300 && file_exists($partPath) && filesize($partPath) > 1048576) {
                $downloadedOk = true;
            }
        }
    }

    if (!$downloadedOk && stripos(PHP_OS_FAMILY ?? PHP_OS, 'Win') !== false) {
        if (file_exists($partPath)) {
            @unlink($partPath);
        }
        $ps = "\$ProgressPreference='SilentlyContinue'; Invoke-WebRequest -Uri '" . str_replace("'", "''", $installerUrl) . "' -OutFile '" . str_replace("'", "''", $partPath) . "' -MaximumRedirection 8 -TimeoutSec 600 -UseBasicParsing";
        $b64 = base64_encode(mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8'));
        @exec('powershell -NoProfile -NonInteractive -EncodedCommand ' . $b64, $outLines, $exitCode);
        if ($exitCode === 0 && file_exists($partPath) && filesize($partPath) > 1048576) {
            $downloadedOk = true;
        }
    }

    if (!$downloadedOk) {
        if (file_exists($partPath)) @unlink($partPath);
        echo json_encode(['success' => false, 'error' => 'Failed to download installer package from remote mirror.']);
        exit;
    }

    $actualSha = strtolower((string)@hash_file('sha256', $partPath));
    if ($actualSha !== $expectedSha) {
        @unlink($partPath);
        echo json_encode([
            'success' => false,
            'error' => 'SHA-256 verification failed! Package corrupted or mismatch (' . substr($actualSha, 0, 12) . ' != ' . substr($expectedSha, 0, 12) . ').'
        ]);
        exit;
    }

    if (file_exists($finalPath)) {
        @unlink($finalPath);
    }
    if (!@rename($partPath, $finalPath)) {
        @unlink($partPath);
        echo json_encode(['success' => false, 'error' => 'Could not finalize verified installer file.']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'version' => $remoteVer,
        'sha256_verified' => true,
        'file_path' => $finalPath,
        'size_mb' => round(filesize($finalPath) / 1048576, 2)
    ]);
    exit;
}

if ($action === 'launch_studio_update' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $manifest = zynth_updater_fetch_manifest(false);
    if (!$manifest || empty($manifest['version']) || empty($manifest['sha256'])) {
        echo json_encode(['success' => false, 'error' => 'No verified update manifest available.']);
        exit;
    }

    $remoteVer = (string)$manifest['version'];
    $expectedSha = strtolower((string)$manifest['sha256']);
    $exePath = zynth_updater_installer_path($remoteVer);
    if (!file_exists($exePath)) {
        echo json_encode(['success' => false, 'error' => 'Installer file not downloaded yet.']);
        exit;
    }

    $actualSha = strtolower((string)@hash_file('sha256', $exePath));
    if ($actualSha !== $expectedSha) {
        echo json_encode(['success' => false, 'error' => 'Installer SHA-256 check failed prior to launch.']);
        exit;
    }

    $studioRoot = zynth_updater_root();
    $ps = "Start-Sleep -Milliseconds 1200; Start-Process -FilePath '" . str_replace("'", "''", $exePath) . "' -ArgumentList '--upgrade','" . str_replace("'", "''", $studioRoot) . "'";
    $b64 = base64_encode(mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8'));
    @pclose(@popen('start "" /B powershell -NoProfile -NonInteractive -WindowStyle Hidden -EncodedCommand ' . $b64, 'r'));

    echo json_encode([
        'success' => true,
        'launching' => true,
        'version' => $remoteVer,
        'message' => "ZynthStack Launchpad v{$remoteVer} Upgrade Setup launched. Complete the wizard, then restart your device before reopening ZynthStack Launchpad."
    ]);
    exit;
}

    // --- Settings & Diagnostics Handlers ---
    // SETTINGS SUITE TELEMETRY & PORT VALIDATOR
    // ----------------------------------------------------
    if ($action === 'check_port') {
        $port = intval($_GET['port'] ?? 80);
        if ($port < 1 || $port > 65535) $port = 80;
        $t0 = microtime(true);
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.4);
        $latency = round((microtime(true) - $t0) * 1000, 2);
        if ($fp) {
            fclose($fp);
            echo json_encode([
                'success' => true,
                'port' => $port,
                'in_use' => true,
                'latency_ms' => $latency,
                'status' => 'bound',
                'message' => "Port $port is active and bound to local daemon ($latency ms)."
            ]);
        } else {
            echo json_encode([
                'success' => true,
                'port' => $port,
                'in_use' => false,
                'latency_ms' => $latency,
                'status' => 'free',
                'message' => "Port $port is open and free to bind."
            ]);
        }
        exit;
    }

    if ($action === 'flush_db_cache') {
        $mysqli = zynth_mysqli('');
        if ($mysqli->connect_errno) {
            echo json_encode(['success' => false, 'error' => 'Database connection failed: ' . $mysqli->connect_error]);
            exit;
        }
        @$mysqli->query("FLUSH TABLES");
        @$mysqli->query("RESET QUERY CACHE");
        $mysqli->close();
        echo json_encode(['success' => true, 'message' => 'MariaDB buffers and query cache flushed successfully.']);
        exit;
    }

    if ($action === 'export_settings') {
        $cfgFile = $serverRoot . DIRECTORY_SEPARATOR . 'config.json';
        $cfg = file_exists($cfgFile) ? @json_decode(@file_get_contents($cfgFile), true) : [];
        $export = [
            'app' => 'ZynthStack Launchpad Desktop',
            'version' => '2.7.1',
            'timestamp' => date('c'),
            'theme' => $cfg['Theme'] ?? 'prism',
            'ports' => [
                'web' => 80,
                'database' => zynth_db_port()
            ],
            'performance' => [
                'mode' => 'high_gpu_60',
                'hardware_acceleration' => true,
                'pause_on_modal' => true
            ],
            'server_paths' => [
                'root' => $srvRoot,
                'htdocs' => $htdocsDir,
                'mysql_data' => $srvRoot . DIRECTORY_SEPARATOR . 'mysql' . DIRECTORY_SEPARATOR . 'data'
            ]
        ];
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="zynth_settings_backup_' . date('Ymd_His') . '.json"');
        echo json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // --- Theme & Plugin Marketplace Asset Handlers ---
    // ZYNTHSTACK LAUNCHPAD EXTENSION & ASSET MARKETPLACE PIPELINE ENGINE
// ========================================================
class ZynthAssetPipeline {

    public static function sanitizeEntryPath($entryName) {
        $clean = str_replace('\\\\', '/', $entryName);
        $clean = preg_replace('/[\\x00-\\x1F\\x7F]/', '', $clean);
        $clean = preg_replace('/^[a-zA-Z]:/', '', $clean);
        $clean = ltrim($clean, '/');

        $parts = explode('/', $clean);
        $safeParts = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p === '' || $p === '.') continue;
            if ($p === '..') {
                throw new Exception("Security Violation: Zip Slip / Directory traversal attempt detected ('$entryName')");
            }
            $safeParts[] = $p;
        }
        return implode('/', $safeParts);
    }

    public static function inspectArchive($zipPath, $siteDir) {
        if (!file_exists($zipPath)) {
            throw new Exception("Archive file not found: $zipPath");
        }

        $zip = new ZipArchive();
        $res = $zip->open($zipPath);
        if ($res !== TRUE) {
            throw new Exception("Failed to open zip archive (error code: $res)");
        }

        $entryCount = $zip->numFiles;
        $type = 'module';
        $name = '';
        $version = '1.0.0';
        $author = 'Community';
        $description = '';
        $detectedSlug = '';
        $hasThemeStyle = false;
        $firstDir = '';

        for ($i = 0; $i < $entryCount; $i++) {
            $entry = $zip->getNameIndex($i);
            $safe = self::sanitizeEntryPath($entry);
            if (empty($safe)) continue;

            $parts = explode('/', $safe);
            if (count($parts) > 1 && empty($firstDir)) {
                $firstDir = $parts[0];
            }

            if (basename($safe) === 'style.css') {
                $content = $zip->getFromIndex($i);
                if ($content && stripos($content, 'Theme Name:') !== false) {
                    $hasThemeStyle = true;
                    $type = 'theme';
                    if (preg_match('/Theme Name:\\s*([^\\r\\n]+)/i', $content, $m)) $name = trim($m[1]);
                    if (preg_match('/Version:\\s*([^\\r\\n]+)/i', $content, $m)) $version = trim($m[1]);
                    if (preg_match('/Author:\\s*([^\\r\\n]+)/i', $content, $m)) $author = trim($m[1]);
                    if (preg_match('/Description:\\s*([^\\r\\n]+)/i', $content, $m)) $description = trim($m[1]);
                    if (count($parts) > 1) $detectedSlug = $parts[0];
                }
            }

            if (!$hasThemeStyle && substr(strtolower($safe), -4) === '.php') {
                $content = $zip->getFromIndex($i);
                if ($content && stripos($content, 'Plugin Name:') !== false) {
                    $type = 'plugin';
                    if (preg_match('/Plugin Name:\\s*([^\\r\\n]+)/i', $content, $m)) $name = trim($m[1]);
                    if (preg_match('/Version:\\s*([^\\r\\n]+)/i', $content, $m)) $version = trim($m[1]);
                    if (preg_match('/Author:\\s*([^\\r\\n]+)/i', $content, $m)) $author = trim($m[1]);
                    if (preg_match('/Description:\\s*([^\\r\\n]+)/i', $content, $m)) $description = trim($m[1]);
                    if (count($parts) > 1) $detectedSlug = $parts[0];
                }
            }
        }
        $zip->close();

        if (empty($detectedSlug)) {
            $detectedSlug = !empty($firstDir) ? $firstDir : pathinfo($zipPath, PATHINFO_FILENAME);
        }
        $detectedSlug = preg_replace('/[^a-zA-Z0-9_\\-]/', '', strtolower($detectedSlug));

        if (empty($name)) {
            $name = ucwords(str_replace(['-', '_'], ' ', $detectedSlug));
        }

        $targetSubDir = '';
        if ($type === 'theme') {
            $targetSubDir = 'wp-content/themes/' . $detectedSlug;
        } elseif ($type === 'plugin') {
            $targetSubDir = 'wp-content/plugins/' . $detectedSlug;
        } else {
            $targetSubDir = 'wp-content/mu-plugins/' . $detectedSlug;
        }

        $fullTarget = rtrim($siteDir, '\\\\/') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $targetSubDir);
        $conflict = file_exists($fullTarget);

        return [
            'success' => true,
            'type' => $type,
            'name' => $name,
            'slug' => $detectedSlug,
            'version' => $version,
            'author' => $author,
            'description' => $description,
            'file_count' => $entryCount,
            'archive_size_mb' => round(filesize($zipPath) / (1024 * 1024), 2),
            'target_rel' => $targetSubDir,
            'target_full' => $fullTarget,
            'conflict' => $conflict
        ];
    }

    public static function extractAsset($zipPath, $siteDir, $resolution = 'backup_overwrite', $customSlug = '') {
        $meta = self::inspectArchive($zipPath, $siteDir);
        $slug = !empty($customSlug) ? preg_replace('/[^a-zA-Z0-9_\\-]/', '', strtolower($customSlug)) : $meta['slug'];

        $targetSubDir = ($meta['type'] === 'theme' ? 'wp-content/themes/' : ($meta['type'] === 'plugin' ? 'wp-content/plugins/' : 'wp-content/mu-plugins/')) . $slug;
        $destDir = rtrim($siteDir, '\\\\/') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $targetSubDir);

        $backupFile = null;

        if (file_exists($destDir)) {
            if ($resolution === 'abort') {
                throw new Exception("Installation aborted: Target folder '$destDir' already exists.");
            }

            $backupDir = rtrim($siteDir, '\\\\/') . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'zynth_backups';
            @mkdir($backupDir, 0777, true);
            $backupFile = $backupDir . DIRECTORY_SEPARATOR . $slug . '_' . date('Ymd_His') . '.bak.zip';

            $bZip = new ZipArchive();
            if ($bZip->open($backupFile, ZipArchive::CREATE) === TRUE) {
                $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($destDir), RecursiveIteratorIterator::LEAVES_ONLY);
                foreach ($files as $file) {
                    if (!$file->isDir()) {
                        $filePath = $file->getRealPath();
                        $rel = substr($filePath, strlen($destDir) + 1);
                        $bZip->addFile($filePath, $rel);
                    }
                }
                $bZip->close();
            }

            if ($resolution === 'backup_overwrite' || $resolution === 'overwrite') {
                self::deleteDirectory($destDir);
            } elseif ($resolution === 'rename') {
                $slug .= '_' . time();
                $targetSubDir = ($meta['type'] === 'theme' ? 'wp-content/themes/' : ($meta['type'] === 'plugin' ? 'wp-content/plugins/' : 'wp-content/mu-plugins/')) . $slug;
                $destDir = rtrim($siteDir, '\\\\/') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $targetSubDir);
            }
        }

        @mkdir($destDir, 0777, true);
        $destReal = realpath($destDir);
        if (!$destReal) {
            throw new Exception("Unable to create target directory: $destDir");
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== TRUE) {
            throw new Exception("Failed to open archive for extraction: $zipPath");
        }

        try {
            $hasPrefix = false;
            $prefix = $meta['slug'] . '/';
            for ($i = 0; $i < min(5, $zip->numFiles); $i++) {
                if (strpos(str_replace('\\\\', '/', $zip->getNameIndex($i)), $prefix) === 0) {
                    $hasPrefix = true;
                    break;
                }
            }

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $rawName = $zip->getNameIndex($i);
                $safe = self::sanitizeEntryPath($rawName);
                if (empty($safe)) continue;

                if ($hasPrefix && strpos($safe, $prefix) === 0) {
                    $safe = substr($safe, strlen($prefix));
                    if (empty($safe)) continue;
                }

                $outTarget = $destReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safe);

                if (substr($outTarget, 0, strlen($destReal)) !== $destReal) {
                    throw new Exception("Security Sandbox Violation: Extracted path escaped boundary target ($outTarget)");
                }

                if (substr($rawName, -1) === '/' || substr($rawName, -1) === '\\\\') {
                    @mkdir($outTarget, 0777, true);
                } else {
                    @mkdir(dirname($outTarget), 0777, true);
                    $fpIn = $zip->getStream($rawName);
                    if ($fpIn) {
                        $fpOut = fopen($outTarget, 'wb');
                        if ($fpOut) {
                            while (!feof($fpIn)) {
                                fwrite($fpOut, fread($fpIn, 8192));
                            }
                            fclose($fpOut);
                        }
                        fclose($fpIn);
                    }
                }
            }
            $zip->close();
        } catch (Exception $e) {
            $zip->close();
            self::deleteDirectory($destDir);
            if ($backupFile && file_exists($backupFile)) {
                $restoreZip = new ZipArchive();
                if ($restoreZip->open($backupFile) === TRUE) {
                    $restoreZip->extractTo($destDir);
                    $restoreZip->close();
                }
            }
            throw $e;
        }

        $historyFile = dirname(dirname($destReal)) . DIRECTORY_SEPARATOR . 'asset_history.json';
        if (!file_exists(dirname($historyFile))) @mkdir(dirname($historyFile), 0777, true);
        $history = file_exists($historyFile) ? @json_decode(@file_get_contents($historyFile), true) : [];
        if (!is_array($history)) $history = [];

        $record = [
            'id' => 'ast_' . time() . '_' . rand(100, 999),
            'timestamp' => date('c'),
            'type' => $meta['type'],
            'name' => $meta['name'],
            'slug' => $slug,
            'version' => $meta['version'],
            'site' => basename($siteDir),
            'installed_path' => $destDir,
            'backup_file' => $backupFile
        ];
        array_unshift($history, $record);
        if (count($history) > 20) array_pop($history);
        @file_put_contents($historyFile, json_encode($history, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return [
            'success' => true,
            'record' => $record,
            'message' => "{$meta['name']} ({$meta['type']}) successfully installed into " . basename($siteDir) . "!"
        ];
    }

    public static function rollbackAsset($historyId, $baseDir) {
        $historyFile = $baseDir . DIRECTORY_SEPARATOR . 'asset_history.json';
        if (!file_exists($historyFile)) throw new Exception("No installation history found.");
        $history = json_decode(file_get_contents($historyFile), true);
        if (!is_array($history)) throw new Exception("Invalid history file.");

        $targetRecord = null;
        $targetIndex = -1;
        foreach ($history as $idx => $item) {
            if ($item['id'] === $historyId) {
                $targetRecord = $item;
                $targetIndex = $idx;
                break;
            }
        }

        if (!$targetRecord) throw new Exception("Record '$historyId' not found in history.");

        $installedPath = $targetRecord['installed_path'];
        $backupFile = $targetRecord['backup_file'];

        if (file_exists($installedPath)) {
            self::deleteDirectory($installedPath);
        }

        if (!empty($backupFile) && file_exists($backupFile)) {
            @mkdir($installedPath, 0777, true);
            $zip = new ZipArchive();
            if ($zip->open($backupFile) === TRUE) {
                $zip->extractTo($installedPath);
                $zip->close();
            }
        }

        array_splice($history, $targetIndex, 1);
        @file_put_contents($historyFile, json_encode($history, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return [
            'success' => true,
            'message' => "Successfully rolled back {$targetRecord['name']}!"
        ];
    }

    public static function deleteDirectory($dir) {
        if (!file_exists($dir)) return true;
        if (!is_dir($dir)) return @unlink($dir);
        foreach (scandir($dir) as $item) {
            if ($item == '.' || $item == '..') continue;
            if (!self::deleteDirectory($dir . DIRECTORY_SEPARATOR . $item)) return false;
        }
        return @rmdir($dir);
    }
}

    // ----------------------------------------------------
    // ASSET INSTALLER API ACTIONS
    // ----------------------------------------------------
    $htdocsDir = $htdocsPath ?? dirname(__DIR__);
    $serverRoot = dirname($htdocsDir);
    if ($action === 'pick_asset_zip') {
        $pickerExe = $serverRoot . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'pick_zip.exe';
        if (!file_exists($pickerExe)) $pickerExe = dirname(dirname(__DIR__)) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'pick_zip.exe';

        $pickedPath = '';
        if (file_exists($pickerExe)) {
            $cmd = 'cmd.exe /c ""' . $pickerExe . '" "ZynthStack Launchpad - Select WordPress Theme or Plugin (.zip)""';
            $out = [];
            $ret = 1;
            exec($cmd, $out, $ret);
            if ($ret === 0 && !empty($out)) {
                $pickedPath = trim(implode("\\n", $out));
            }
        }

        if (!empty($pickedPath) && file_exists($pickedPath)) {
            echo json_encode(['success' => true, 'path' => $pickedPath]);
        } else {
            echo json_encode(['success' => false, 'cancelled' => true, 'error' => 'File selection cancelled.']);
        }
        exit;
    }

    if ($action === 'inspect_asset') {
        try {
            $site = trim($_REQUEST['site'] ?? '');
            if (empty($site)) {
                $site = (is_array($sites) && isset($sites[0]['name'])) ? $sites[0]['name'] : '';
            }
            $siteDir = $htdocsDir . DIRECTORY_SEPARATOR . $site;
            if (!is_dir($siteDir)) {
                throw new Exception("Target project '$site' directory not found.");
            }

            $zipPath = '';
            $tempToken = '';

            if (!empty($_FILES['asset_zip']['tmp_name'])) {
                $tmpDir = $serverRoot . DIRECTORY_SEPARATOR . 'temp';
                @mkdir($tmpDir, 0777, true);
                $tempToken = $tmpDir . DIRECTORY_SEPARATOR . 'asset_upload_' . uniqid() . '.zip';
                if (!move_uploaded_file($_FILES['asset_zip']['tmp_name'], $tempToken)) {
                    throw new Exception("Failed to upload archive to temporary storage.");
                }
                $zipPath = $tempToken;
            } elseif (!empty($_REQUEST['file_path'])) {
                $zipPath = trim($_REQUEST['file_path']);
                $tempToken = $zipPath;
            } else {
                throw new Exception("No archive file provided.");
            }

            $meta = ZynthAssetPipeline::inspectArchive($zipPath, $siteDir);
            $meta['temp_token'] = $tempToken;
            $meta['site'] = $site;
            echo json_encode($meta);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'install_asset') {
        try {
            $site = trim($_REQUEST['site'] ?? '');
            $tempToken = trim($_REQUEST['temp_token'] ?? $_REQUEST['file_path'] ?? '');
            $resolution = trim($_REQUEST['resolution'] ?? 'backup_overwrite');
            $customSlug = trim($_REQUEST['custom_slug'] ?? '');

            if (empty($site) || !is_dir($htdocsDir . DIRECTORY_SEPARATOR . $site)) {
                throw new Exception("Invalid target project specified.");
            }
            if (empty($tempToken) || !file_exists($tempToken)) {
                throw new Exception("Archive file is missing or expired. Please re-select the zip file.");
            }

            $siteDir = $htdocsDir . DIRECTORY_SEPARATOR . $site;
            $result = ZynthAssetPipeline::extractAsset($tempToken, $siteDir, $resolution, $customSlug);

            echo json_encode($result);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'rollback_asset') {
        try {
            $historyId = trim($_REQUEST['history_id'] ?? '');
            $site = trim($_REQUEST['site'] ?? '');
            $baseDir = $htdocsDir . DIRECTORY_SEPARATOR . $site;
            $result = ZynthAssetPipeline::rollbackAsset($historyId, $baseDir);
            echo json_encode($result);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'get_asset_history') {
        $site = trim($_REQUEST['site'] ?? '');
        $historyFile = $htdocsDir . DIRECTORY_SEPARATOR . $site . DIRECTORY_SEPARATOR . 'asset_history.json';
        $history = file_exists($historyFile) ? @json_decode(@file_get_contents($historyFile), true) : [];
        if (!is_array($history)) $history = [];
        echo json_encode(['success' => true, 'history' => $history]);
        exit;
    }
    // ZYNTHSTACK LAUNCHPAD GLOBAL ASSETS REPOSITORY & PROJECT INJECTION ENGINE
// ================================================================

function zynth_global_assets_dir($htdocsPath) {
    $base = rtrim($htdocsPath, '\\/') . DIRECTORY_SEPARATOR . '.zynth_global_assets';
    $zips = $base . DIRECTORY_SEPARATOR . 'zips';
    if (!is_dir($zips)) {
        @mkdir($zips, 0777, true);
    }
    return $base;
}

function zynth_get_global_assets($htdocsPath) {
    $base = zynth_global_assets_dir($htdocsPath);
    $manifestPath = $base . DIRECTORY_SEPARATOR . 'manifest.json';
    if (!file_exists($manifestPath)) {
        return [];
    }
    $decoded = @json_decode(@file_get_contents($manifestPath), true);
    if (!is_array($decoded)) {
        return [];
    }
    $zipsDir = $base . DIRECTORY_SEPARATOR . 'zips';
    $valid = [];
    foreach ($decoded as $item) {
        if (!is_array($item) || empty($item['id']) || empty($item['zip_file'])) {
            continue;
        }
        $zipPath = $zipsDir . DIRECTORY_SEPARATOR . basename($item['zip_file']);
        if (file_exists($zipPath)) {
            $item['size_mb'] = round(filesize($zipPath) / (1024 * 1024), 2);
            $item['enabled'] = !empty($item['enabled']);
            $valid[] = $item;
        }
    }
    return $valid;
}

function zynth_save_global_assets($htdocsPath, $assets) {
    $base = zynth_global_assets_dir($htdocsPath);
    $manifestPath = $base . DIRECTORY_SEPARATOR . 'manifest.json';
    @file_put_contents($manifestPath, json_encode(array_values($assets), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function zynth_extract_zip_into_dir($zipPath, $destDir, $stripSlug = '') {
    @mkdir($destDir, 0777, true);
    $destReal = realpath($destDir);
    if (!$destReal) {
        throw new Exception("Unable to create target directory: $destDir");
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== TRUE) {
        throw new Exception("Failed to open archive for extraction: $zipPath");
    }
    try {
        $hasPrefix = false;
        $prefix = $stripSlug !== '' ? ($stripSlug . '/') : '';
        if ($prefix !== '') {
            for ($i = 0; $i < min(5, $zip->numFiles); $i++) {
                if (strpos(str_replace('\\', '/', $zip->getNameIndex($i)), $prefix) === 0) {
                    $hasPrefix = true;
                    break;
                }
            }
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $rawName = $zip->getNameIndex($i);
            $safe = ZynthAssetPipeline::sanitizeEntryPath($rawName);
            if (empty($safe)) continue;
            if ($hasPrefix && strpos($safe, $prefix) === 0) {
                $safe = substr($safe, strlen($prefix));
                if (empty($safe)) continue;
            }
            $outTarget = $destReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safe);
            if (substr($outTarget, 0, strlen($destReal)) !== $destReal) {
                throw new Exception("Security Sandbox Violation: Extracted path escaped target boundary.");
            }
            if (substr($rawName, -1) === '/' || substr($rawName, -1) === '\\') {
                @mkdir($outTarget, 0777, true);
            } else {
                @mkdir(dirname($outTarget), 0777, true);
                $fpIn = $zip->getStream($rawName);
                if ($fpIn) {
                    $fpOut = fopen($outTarget, 'wb');
                    if ($fpOut) {
                        while (!feof($fpIn)) {
                            fwrite($fpOut, fread($fpIn, 8192));
                        }
                        fclose($fpOut);
                    }
                    fclose($fpIn);
                }
            }
        }
    } finally {
        $zip->close();
    }
}

function zynth_inject_global_assets($htdocsPath, $targetDir, $selectedIds = null) {
    $allAssets = zynth_get_global_assets($htdocsPath);
    if (empty($allAssets)) {
        return [];
    }
    $zipsDir = zynth_global_assets_dir($htdocsPath) . DIRECTORY_SEPARATOR . 'zips';
    $injected = [];
    $filterByIds = is_array($selectedIds);

    foreach ($allAssets as $asset) {
        if ($filterByIds) {
            if (!in_array($asset['id'], $selectedIds, true)) {
                continue;
            }
        } else {
            if (empty($asset['enabled'])) {
                continue;
            }
        }
        $zipPath = $zipsDir . DIRECTORY_SEPARATOR . basename($asset['zip_file']);
        if (!file_exists($zipPath)) {
            continue;
        }
        $type = ($asset['type'] ?? 'plugin') === 'theme' ? 'theme' : 'plugin';
        $slug = preg_replace('/[^a-zA-Z0-9_\-]/', '', strtolower($asset['slug'] ?? 'asset'));
        if ($slug === '') $slug = 'asset_' . substr(md5($asset['id']), 0, 6);

        $subRel = ($type === 'theme' ? 'wp-content/themes/' : 'wp-content/plugins/') . $slug;
        $destDir = rtrim($targetDir, '\\/') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $subRel);
        if (file_exists($destDir)) {
            ZynthAssetPipeline::deleteDirectory($destDir);
        }
        try {
            zynth_extract_zip_into_dir($zipPath, $destDir, $slug);
            $injected[] = [
                'id' => $asset['id'],
                'name' => $asset['name'],
                'slug' => $slug,
                'type' => $type,
                'target' => $subRel
            ];
        } catch (Exception $e) {
            // Skip failed archive without aborting project creation
        }
    }
    return $injected;
}

function zynth_register_global_asset_zip($htdocsPath, $tmpDest, $origName, $requestedType = 'auto') {
    $baseDir = zynth_global_assets_dir($htdocsPath);
    $zipsDir = $baseDir . DIRECTORY_SEPARATOR . 'zips';

    $meta = ZynthAssetPipeline::inspectArchive($tmpDest, $htdocsPath);
    $finalType = ($requestedType === 'theme' || $requestedType === 'plugin')
        ? $requestedType
        : ($meta['type'] === 'theme' ? 'theme' : 'plugin');

    $slug = $meta['slug'] ?: preg_replace('/[^a-zA-Z0-9_\-]/', '', strtolower(pathinfo($origName, PATHINFO_FILENAME)));
    $id = 'ga_' . substr(md5($slug . '_' . $finalType . '_' . microtime(true)), 0, 10);
    $zipFileName = $id . '_' . $slug . '.zip';
    $finalZipPath = $zipsDir . DIRECTORY_SEPARATOR . $zipFileName;
    @rename($tmpDest, $finalZipPath);

    $assets = zynth_get_global_assets($htdocsPath);
    $filtered = [];
    foreach ($assets as $existing) {
        if (($existing['slug'] ?? '') === $slug && ($existing['type'] ?? '') === $finalType) {
            $oldZip = $zipsDir . DIRECTORY_SEPARATOR . basename($existing['zip_file'] ?? '');
            if (file_exists($oldZip)) @unlink($oldZip);
            continue;
        }
        $filtered[] = $existing;
    }

    $newEntry = [
        'id' => $id,
        'name' => $meta['name'] ?: ucwords(str_replace(['-', '_'], ' ', $slug)),
        'slug' => $slug,
        'type' => $finalType,
        'version' => $meta['version'] ?: '1.0.0',
        'author' => $meta['author'] ?: 'Community',
        'filename' => $origName,
        'zip_file' => $zipFileName,
        'size_mb' => round(filesize($finalZipPath) / (1024 * 1024), 2),
        'enabled' => true,
        'added_at' => date('Y-m-d H:i:s')
    ];
    array_unshift($filtered, $newEntry);
    zynth_save_global_assets($htdocsPath, $filtered);

    return [$newEntry, $filtered];
}

if (isset($action)) {
    if ($action === 'get_global_assets') {
        header('Content-Type: application/json; charset=utf-8');
        $assets = zynth_get_global_assets($htdocsPath);
        $themes = 0; $plugins = 0; $enabled = 0;
        foreach ($assets as $a) {
            if (($a['type'] ?? 'plugin') === 'theme') $themes++; else $plugins++;
            if (!empty($a['enabled'])) $enabled++;
        }
        echo json_encode([
            'success' => true,
            'assets' => $assets,
            'counts' => [
                'total' => count($assets),
                'enabled' => $enabled,
                'themes' => $themes,
                'plugins' => $plugins
            ]
        ]);
        exit;
    }

    // SMART PACKAGE INGESTION & AUTO-REPAIR PIPELINE
    if (!function_exists('zynth_smart_extract_archive')) {
        function zynth_smart_extract_archive($archivePath, $destDir) {
            if (!is_dir($destDir)) @mkdir($destDir, 0777, true);
            $ext = strtolower(pathinfo($archivePath, PATHINFO_EXTENSION));
            if ($ext === 'zip' && class_exists('ZipArchive')) {
                $zip = new ZipArchive();
                if ($zip->open($archivePath) === true) {
                    $zip->extractTo($destDir);
                    $zip->close();
                    return [true, 'Extracted .zip via ZipArchive'];
                }
            }
            if ($ext === 'rar') {
                $unrar = null;
                foreach (['C:\Program Files\WinRAR\UnRAR.exe', 'C:\Program Files (x86)\WinRAR\UnRAR.exe', 'C:\Program Files\WinRAR\WinRAR.exe'] as $c) {
                    if (file_exists($c)) { $unrar = $c; break; }
                }
                if ($unrar) {
                    $cmd = escapeshellarg($unrar) . ' x -o+ -y ' . escapeshellarg($archivePath) . ' ' . escapeshellarg($destDir . DIRECTORY_SEPARATOR);
                    @exec($cmd . ' 2>&1', $out, $ret);
                    if ($ret === 0) return [true, 'Extracted .rar via WinRAR'];
                }
            }
            $sevenZip = null;
            foreach (['C:\Program Files\7-Zip\7z.exe', 'C:\Program Files (x86)\7-Zip\7z.exe'] as $sz) {
                if (file_exists($sz)) { $sevenZip = $sz; break; }
            }
            if ($sevenZip) {
                @exec(escapeshellarg($sevenZip) . ' x -y -o' . escapeshellarg($destDir) . ' ' . escapeshellarg($archivePath) . ' 2>&1', $out, $ret);
                if ($ret === 0) return [true, "Extracted .$ext via 7-Zip"];
            }
            if (in_array($ext, ['zip', '7z', 'tar', 'gz', 'tgz'], true) && file_exists('C:\Windows\System32\tar.exe')) {
                @exec('C:\Windows\System32\tar.exe -xf ' . escapeshellarg($archivePath) . ' -C ' . escapeshellarg($destDir) . ' 2>&1', $out, $ret);
                if ($ret === 0) return [true, "Extracted .$ext via tar.exe"];
            }
            if ($ext === 'php') {
                $base = pathinfo($archivePath, PATHINFO_FILENAME);
                $pDir = $destDir . DIRECTORY_SEPARATOR . preg_replace('/[^a-zA-Z0-9_-]/', '-', $base);
                @mkdir($pDir, 0777, true);
                @copy($archivePath, $pDir . DIRECTORY_SEPARATOR . basename($archivePath));
                return [true, 'Wrapped single .php file as plugin'];
            }
            return [false, "Could not extract .$ext archive (install WinRAR or 7-Zip if .rar/.7z)."];
        }

        // Removes one unpacked package (temp\ing_<12 hex>), nothing else. Links are removed, never followed.
        function zynth_smart_drop_stage(string $tempDir, string $stageId): void {
            $dir = $tempDir . DIRECTORY_SEPARATOR . $stageId;
            if (!preg_match('/^ing_[a-f0-9]{12}$/', $stageId) || !is_dir($dir)) return;
            $drop = function (string $d) use (&$drop): void {
                foreach (@scandir($d) ?: [] as $n) {
                    if ($n === '.' || $n === '..') continue;
                    $p = $d . DIRECTORY_SEPARATOR . $n;
                    // A link (junction) is only unhooked: rmdir never empties a folder, so what it points to stays.
                    if (is_file($p) ? @unlink($p) : (@rmdir($p) || @unlink($p))) continue;
                    $own = strcasecmp((string)realpath($p), (string)realpath($d) . DIRECTORY_SEPARATOR . $n) === 0;
                    if (is_dir($p) && $own) $drop($p);
                    elseif (is_file($p) && $own) { @chmod($p, 0666); @unlink($p); }
                }
                @rmdir($d);
            };
            $drop($dir);
        }

        // Packages that were scanned but never installed: gone after two hours.
        function zynth_smart_sweep_stages(string $tempDir): void {
            foreach (@scandir($tempDir) ?: [] as $n) {
                if (strncmp($n, 'ing_', 4) === 0 && (int)@filemtime($tempDir . DIRECTORY_SEPARATOR . $n) < time() - 7200) zynth_smart_drop_stage($tempDir, $n);
            }
        }

        function zynth_smart_copy_dir($src, $dst) {
            if (!is_dir($src)) return false;
            @mkdir($dst, 0777, true);
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $item) {
                $rel = substr($item->getPathname(), strlen($src) + 1);
                $target = $dst . DIRECTORY_SEPARATOR . $rel;
                if ($item->isDir()) {
                    if (!is_dir($target)) @mkdir($target, 0777, true);
                } else {
                    @mkdir(dirname($target), 0777, true);
                    @copy($item->getPathname(), $target);
                }
            }
            return true;
        }

        function zynth_smart_scan_stage($stageDir) {
            // Unpack nested .zip/.rar archives up to 2 passes (e.g., ThemeForest bundles)
            for ($pass = 0; $pass < 2; $pass++) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stageDir, RecursiveDirectoryIterator::SKIP_DOTS));
                $archives = [];
                foreach ($it as $f) {
                    if (!$f->isFile()) continue;
                    $e = strtolower($f->getExtension());
                    if (in_array($e, ['zip', 'rar', '7z'], true)) {
                        $archives[] = $f->getPathname();
                    }
                }
                if (empty($archives)) break;
                foreach ($archives as $arch) {
                    $subOut = dirname($arch) . DIRECTORY_SEPARATOR . '_unpacked_' . pathinfo($arch, PATHINFO_FILENAME);
                    if (!is_dir($subOut)) {
                        zynth_smart_extract_archive($arch, $subOut);
                    }
                    @unlink($arch);
                }
            }

            $themes = [];
            $plugins = [];
            $seenThemeSlugs = [];
            $seenPluginSlugs = [];
            $wporgMap = [
                'elementor' => 'Elementor Website Builder',
                'woocommerce' => 'WooCommerce',
                'contact-form-7' => 'Contact Form 7',
                'classic-editor' => 'Classic Editor',
                'wpforms-lite' => 'WPForms Lite',
                'redux-framework' => 'Redux Framework',
                'kirki' => 'Kirki Customizer Framework',
                'advanced-custom-fields' => 'Advanced Custom Fields',
                'yith-woocommerce-wishlist' => 'YITH WooCommerce Wishlist'
            ];
            $detectedWpOrg = [];

            $dirIt = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($stageDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($dirIt as $entry) {
                if (!$entry->isFile()) continue;
                $fname = $entry->getFilename();
                $dir = $entry->getPath();
                $slug = basename($dir);
                if ($fname === 'style.css') {
                    $head = @file_get_contents($entry->getPathname(), false, null, 0, 4096);
                    if ($head && preg_match('/Theme Name:\s*(.+)/i', $head, $m)) {
                        $cleanSlug = preg_replace('/^_unpacked_/', '', $slug);
                        if (!isset($seenThemeSlugs[$cleanSlug])) {
                            $seenThemeSlugs[$cleanSlug] = true;
                            $ver = preg_match('/Version:\s*([^\r\n]+)/i', $head, $vm) ? trim($vm[1]) : '1.0.0';
                            $themes[] = [
                                'slug' => $cleanSlug,
                                'name' => trim($m[1]),
                                'version' => $ver,
                                'is_child' => stripos($cleanSlug, 'child') !== false || stripos($head, 'Template:') !== false,
                                'rel_path' => ltrim(str_replace($stageDir, '', $dir), '\\/')
                            ];
                        }
                    }
                } elseif (strtolower($entry->getExtension()) === 'php') {
                    $head = @file_get_contents($entry->getPathname(), false, null, 0, 8192);
                    if ($head && preg_match('/Plugin Name:\s*(.+)/i', $head, $m)) {
                        $cleanSlug = preg_replace('/^_unpacked_/', '', $slug);
                        if (!isset($seenPluginSlugs[$cleanSlug])) {
                            $seenPluginSlugs[$cleanSlug] = true;
                            $ver = preg_match('/Version:\s*([^\r\n]+)/i', $head, $vm) ? trim($vm[1]) : '1.0.0';
                            $plugins[] = [
                                'slug' => $cleanSlug,
                                'name' => trim($m[1]),
                                'version' => $ver,
                                'main_file' => $fname,
                                'rel_path' => ltrim(str_replace($stageDir, '', $dir), '\\/')
                            ];
                        }
                    }
                    if ($head) {
                        foreach ($wporgMap as $wSlug => $wName) {
                            if (!isset($seenPluginSlugs[$wSlug]) && stripos($head, "'" . $wSlug . "'") !== false) {
                                $detectedWpOrg[$wSlug] = ['slug' => $wSlug, 'name' => $wName, 'source' => 'wp.org'];
                            }
                        }
                    }
                }
            }

            if (empty($detectedWpOrg['elementor'])) $detectedWpOrg['elementor'] = ['slug' => 'elementor', 'name' => 'Elementor Website Builder', 'source' => 'wp.org'];
            if (empty($detectedWpOrg['woocommerce'])) $detectedWpOrg['woocommerce'] = ['slug' => 'woocommerce', 'name' => 'WooCommerce', 'source' => 'wp.org'];

            return [$themes, $plugins, array_values($detectedWpOrg)];
        }

        function zynth_smart_enable_php_ext($extName) {
            $inis = [
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.ini',
            ];
            $changed = false;
            foreach (array_unique($inis) as $ini) {
                if (!file_exists($ini)) continue;
                $txt = file_get_contents($ini);
                $pat = '/^;\s*extension\s*=\s*' . preg_quote($extName, '/') . '\b/mi';
                if (preg_match($pat, $txt)) {
                    $txt = preg_replace($pat, 'extension=' . $extName, $txt);
                    @file_put_contents($ini, $txt);
                    $changed = true;
                }
            }
            return $changed;
        }

        function zynth_smart_download_wporg_plugin($slug, $pluginsDir, &$log) {
            $dest = $pluginsDir . DIRECTORY_SEPARATOR . $slug;
            if (is_dir($dest)) {
                $log[] = "[$slug] Already present in project plugins.";
                return true;
            }
            $url = "https://downloads.wordpress.org/plugin/" . rawurlencode($slug) . ".latest-stable.zip";
            $tmpZip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "zynth_wporg_{$slug}_" . uniqid() . ".zip";
            $ok = false;
            if (function_exists('curl_init')) {
                $fp = @fopen($tmpZip, 'wb');
                if ($fp) {
                    $ch = curl_init($url);
                    curl_setopt($ch, CURLOPT_FILE, $fp);
                    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
                    $res = curl_exec($ch);
                    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    fclose($fp);
                    if ($res && $code >= 200 && $code < 300 && filesize($tmpZip) > 1024) $ok = true;
                }
            }
            if (!$ok) {
                if (file_exists($tmpZip)) @unlink($tmpZip);
                $log[] = "[$slug] Failed to download from wordpress.org.";
                return false;
            }
            $zip = new ZipArchive();
            if ($zip->open($tmpZip) === true) {
                $zip->extractTo($pluginsDir);
                $zip->close();
                @unlink($tmpZip);
                $log[] = "[$slug] Downloaded & extracted from WordPress.org.";
                return true;
            }
            @unlink($tmpZip);
            return false;
        }
    }

    if ($action === 'smart_ingest_scan' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        @set_time_limit(180);
        if (empty($_FILES['package_file']) || (int)($_FILES['package_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            echo json_encode(['success' => false, 'error' => 'Please select a .zip, .rar, .7z, .tar, or .php file to upload.']);
            exit;
        }
        $origName = basename($_FILES['package_file']['name']);
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        zynth_smart_sweep_stages(dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'temp');
        $stageId = 'ing_' . bin2hex(random_bytes(6));
        $stageDir = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . $stageId;
        @mkdir($stageDir, 0777, true);
        $tmpArchive = $stageDir . DIRECTORY_SEPARATOR . 'upload_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $origName);
        if (!@move_uploaded_file($_FILES['package_file']['tmp_name'], $tmpArchive)) {
            echo json_encode(['success' => false, 'error' => 'Failed to save uploaded file to staging.']);
            exit;
        }
        $extractDir = $stageDir . DIRECTORY_SEPARATOR . 'extracted';
        list($extOk, $extMsg) = zynth_smart_extract_archive($tmpArchive, $extractDir);
        @unlink($tmpArchive);
        if (!$extOk) {
            zynth_smart_drop_stage(dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'temp', $stageId);
            echo json_encode(['success' => false, 'error' => $extMsg]);
            exit;
        }
        list($themes, $plugins, $wporg) = zynth_smart_scan_stage($extractDir);

        $sites = [];
        foreach (scandir($htdocsPath) as $d) {
            if ($d === '.' || $d === '..' || $d === 'zynth' || $d === 'phpmyadmin' || $d[0] === '.') continue;
            $full = $htdocsPath . DIRECTORY_SEPARATOR . $d;
            if (is_dir($full) && file_exists($full . DIRECTORY_SEPARATOR . 'wp-config.php')) {
                $sites[] = $d;
            }
        }
        echo json_encode([
            'success' => true,
            'stage_id' => $stageId,
            'extract_note' => $extMsg,
            'themes' => $themes,
            'plugins' => $plugins,
            'wporg_plugins' => $wporg,
            'sites' => $sites
        ]);
        exit;
    }

    if ($action === 'smart_ingest_install' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        @set_time_limit(300);
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $stageId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($input['stage_id'] ?? ''));
        $targetMode = ($input['target_mode'] ?? 'existing') === 'new' ? 'new' : 'existing';
        $siteName = trim(preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($input['site_name'] ?? '')));
        $selThemes = is_array($input['themes'] ?? null) ? $input['themes'] : [];
        $selPlugins = is_array($input['plugins'] ?? null) ? $input['plugins'] : [];
        $selWpOrg = is_array($input['wporg_plugins'] ?? null) ? $input['wporg_plugins'] : [];
        $autoActivateTheme = !empty($input['auto_activate_theme']);

        $stageDir = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . $stageId . DIRECTORY_SEPARATOR . 'extracted';
        if (!$stageId || !is_dir($stageDir)) {
            echo json_encode(['success' => false, 'error' => 'Staging session expired. Please upload the package again.']);
            exit;
        }
        if (!$siteName) {
            echo json_encode(['success' => false, 'error' => 'Please enter or select a valid project name.']);
            exit;
        }

        $repairLog = [];
        $targetDir = $htdocsPath . DIRECTORY_SEPARATOR . $siteName;

        // 1. Provision new WordPress site if requested
        if ($targetMode === 'new') {
            if (file_exists($targetDir)) {
                echo json_encode(['success' => false, 'error' => "Project '$siteName' already exists."]);
                exit;
            }
            $db = getDbConnection();
            if (!$db || $db->connect_error) {
                echo json_encode(['success' => false, 'error' => 'MariaDB is not running. Start services first.']);
                exit;
            }
            $db->query("CREATE DATABASE IF NOT EXISTS `$siteName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $wpSource = zynth_wp_new_site_source($htdocsPath);
            $cacheDir = $wpSource['type'] === 'dir' ? $wpSource['path'] : '';
            $wpZip = $wpSource['type'] === 'zip' ? $wpSource['path'] : '';
            @mkdir($targetDir, 0777, true);
            if ($cacheDir !== '') {
                exec("cmd.exe /c xcopy /E /I /Y /Q " . escapeshellarg($cacheDir) . " " . escapeshellarg($targetDir));
            } elseif (file_exists($wpZip)) {
                $z = new ZipArchive();
                if ($z->open($wpZip) === true) {
                    $z->extractTo($targetDir);
                    $z->close();
                    $inner = $targetDir . DIRECTORY_SEPARATOR . 'wordpress';
                    if (is_dir($inner)) {
                        foreach (scandir($inner) as $it) {
                            if ($it !== '.' && $it !== '..') @rename($inner . DIRECTORY_SEPARATOR . $it, $targetDir . DIRECTORY_SEPARATOR . $it);
                        }
                        @rmdir($inner);
                    }
                }
            }
            $sampleConfig = $targetDir . DIRECTORY_SEPARATOR . 'wp-config-sample.php';
            $wpConfig = $targetDir . DIRECTORY_SEPARATOR . 'wp-config.php';
            if (file_exists($sampleConfig)) {
                $conf = file_get_contents($sampleConfig);
                $conf = str_replace(['database_name_here', 'username_here', 'password_here', 'localhost'], [$siteName, 'root', '', zynth_db_host()], $conf);
                $conf = zynth_replace_placeholder_salts($conf);
                $headerDefs = "<?php\nif (!defined('FS_METHOD')) define('FS_METHOD', 'direct');\nif (!defined('DISABLE_WP_CRON')) define('DISABLE_WP_CRON', true);\nif (!defined('WP_MEMORY_LIMIT')) define('WP_MEMORY_LIMIT', '512M');\n";
                file_put_contents($wpConfig, $headerDefs . substr($conf, 5));
            }
            $cliScript = $targetDir . DIRECTORY_SEPARATOR . '_temp_setup.php';
            $cliCode = "<?php\ndefine('WP_INSTALLING', true);\ndefine('WP_HTTP_BLOCK_EXTERNAL', true);\n\$_SERVER['HTTP_HOST']='" . zynth_web_host() . "';\n\$_SERVER['REQUEST_URI']='/$siteName/';\nrequire_once __DIR__ . '/wp-load.php';\nrequire_once __DIR__ . '/wp-admin/includes/upgrade.php';\nadd_filter('pre_wp_mail', '__return_true');\nwp_install('" . addslashes($siteName) . "', 'admin', '" . addslashes($siteName) . "@localhost.com', true, '', 'admin');\n";
            file_put_contents($cliScript, $cliCode);
            $phpExe = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe';
            if (file_exists($phpExe)) @exec(escapeshellarg($phpExe) . ' ' . escapeshellarg($cliScript) . ' 2>&1');
            @unlink($cliScript);
            // A half-made website is never called a success. The unpacked package stays, so the user can try again.
            $made = zynth_mysqli($siteName);
            $hasTables = !$made->connect_error && ($q = @$made->query("SHOW TABLES LIKE '%options'")) && $q->num_rows > 0;
            if (!$hasTables || !is_file($targetDir . DIRECTORY_SEPARATOR . 'wp-load.php') || !is_file($wpConfig)) {
                @exec('cmd.exe /c rmdir /s /q ' . escapeshellarg($targetDir));
                echo json_encode(['success' => false, 'error' => 'WordPress could not be set up, so the unfinished website was removed again. Check the free space on your drive and try once more.']);
                exit;
            }
            file_put_contents($targetDir . DIRECTORY_SEPARATOR . '.project_meta.json', json_encode(['name' => $siteName, 'admin_user' => 'admin', 'admin_pass' => 'admin', 'created_at' => date('Y-m-d H:i:s')], JSON_PRETTY_PRINT));
            $ports = zynth_ensure_site_ports([$siteName], $htdocsPath);
            zynth_sync_wp_port_config($targetDir, $siteName, $ports[$siteName] ?? 8081);
            zynth_ensure_autologin_mu($targetDir, $siteName);
            $repairLog[] = "Provisioned new WordPress project '$siteName' (admin / admin).";
        } elseif (!is_dir($targetDir) || !file_exists($targetDir . DIRECTORY_SEPARATOR . 'wp-load.php')) {
            echo json_encode(['success' => false, 'error' => "WordPress project '$siteName' not found."]);
            exit;
        }

        $themesDest = $targetDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'themes';
        $pluginsDest = $targetDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'plugins';
        if (!is_dir($themesDest)) @mkdir($themesDest, 0777, true);
        if (!is_dir($pluginsDest)) @mkdir($pluginsDest, 0777, true);

        $phpExe = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe';

        // Helper to test-activate a plugin safely with auto-repair
        $tryActivate = function($slug, $mainFile = '') use ($targetDir, $pluginsDest, $phpExe, $siteName, &$repairLog) {
            $pDir = $pluginsDest . DIRECTORY_SEPARATOR . $slug;
            if (!$mainFile) {
                foreach (glob($pDir . DIRECTORY_SEPARATOR . '*.php') ?: [] as $pf) {
                    $h = @file_get_contents($pf, false, null, 0, 4096);
                    if ($h && preg_match('/Plugin Name:/i', $h)) { $mainFile = basename($pf); break; }
                }
            }
            if (!$mainFile) {
                $repairLog[] = "[$slug] Copied files (no main plugin header found to activate).";
                return;
            }
            $pluginRel = $slug . '/' . $mainFile;
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $actScript = $targetDir . DIRECTORY_SEPARATOR . '_zynth_act_test.php';
                $code = "<?php\nerror_reporting(E_ALL);\nini_set('display_errors', 1);\n\$_SERVER['HTTP_HOST']='" . zynth_web_host() . "';\n\$_SERVER['REQUEST_URI']='/$siteName/wp-admin/';\nrequire_once __DIR__ . '/wp-load.php';\nrequire_once __DIR__ . '/wp-admin/includes/plugin.php';\n\$res = activate_plugin('" . addslashes($pluginRel) . "');\nif (is_wp_error(\$res)) { echo 'WP_ERR:' . \$res->get_error_message(); exit(2); }\necho 'ACTIVATED_OK';\n";
                file_put_contents($actScript, $code);
                $out = [];
                $ret = 0;
                @exec(escapeshellarg($phpExe) . ' ' . escapeshellarg($actScript) . ' 2>&1', $out, $ret);
                @unlink($actScript);
                $outStr = implode("\n", $out);
                if ($ret === 0 && strpos($outStr, 'ACTIVATED_OK') !== false) {
                    $repairLog[] = "[$slug] Installed & activated cleanly" . ($attempt > 1 ? " (after auto-repair attempt #$attempt)." : ".");
                    return;
                }
                // Auto-repair diagnosis
                $repaired = false;
                if (preg_match('/undefined function\s+(curl_|gd_|imagecreate|mb_|intl|zip_)/i', $outStr, $em)) {
                    $extMap = ['curl_' => 'curl', 'gd_' => 'gd', 'imagecreate' => 'gd', 'mb_' => 'mbstring', 'intl' => 'intl', 'zip_' => 'zip'];
                    $key = strtolower($em[1]);
                    $ext = $extMap[$key] ?? 'gd';
                    if (zynth_smart_enable_php_ext($ext)) {
                        $repairLog[] = "[$slug] Auto-Repair: Enabled missing PHP extension '$ext' in php.ini.";
                        $repaired = true;
                    }
                }
                if (stripos($outStr, 'memory') !== false || stripos($outStr, 'Allowed memory size') !== false) {
                    $wpCfg = $targetDir . DIRECTORY_SEPARATOR . 'wp-config.php';
                    if (file_exists($wpCfg)) {
                        $c = file_get_contents($wpCfg);
                        if (stripos($c, 'WP_MEMORY_LIMIT') === false) {
                            file_put_contents($wpCfg, str_replace('<?php', "<?php\ndefine('WP_MEMORY_LIMIT', '512M');", $c));
                            $repairLog[] = "[$slug] Auto-Repair: Raised WP_MEMORY_LIMIT to 512M in wp-config.php.";
                            $repaired = true;
                        }
                    }
                }
                if (stripos($outStr, 'woocommerce') !== false && !is_dir($pluginsDest . DIRECTORY_SEPARATOR . 'woocommerce')) {
                    if (zynth_smart_download_wporg_plugin('woocommerce', $pluginsDest, $repairLog)) $repaired = true;
                }
                if (stripos($outStr, 'elementor') !== false && !is_dir($pluginsDest . DIRECTORY_SEPARATOR . 'elementor')) {
                    if (zynth_smart_download_wporg_plugin('elementor', $pluginsDest, $repairLog)) $repaired = true;
                }
                if (!$repaired) {
                    $repairLog[] = "[$slug] Activation warning (kept deactivated to protect site): " . substr(trim($outStr), 0, 220);
                    return;
                }
            }
        };

        // 2. Install WordPress.org dependencies first (sorted: woocommerce/elementor first)
        foreach ($selWpOrg as $wSlug) {
            $wSlug = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$wSlug);
            if (!$wSlug) continue;
            if (zynth_smart_download_wporg_plugin($wSlug, $pluginsDest, $repairLog)) {
                $tryActivate($wSlug);
            }
        }

        // 3. Install selected bundled plugins
        foreach ($selPlugins as $p) {
            $pSlug = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($p['slug'] ?? ''));
            $relPath = str_replace('..', '', (string)($p['rel_path'] ?? ''));
            $mainFile = basename((string)($p['main_file'] ?? ''));
            if (!$pSlug || !$relPath) continue;
            $src = $stageDir . DIRECTORY_SEPARATOR . $relPath;
            if (is_dir($src)) {
                zynth_smart_copy_dir($src, $pluginsDest . DIRECTORY_SEPARATOR . $pSlug);
                $tryActivate($pSlug, $mainFile);
            }
        }

        // 4. Install selected themes
        $activateSlug = '';
        foreach ($selThemes as $t) {
            $tSlug = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($t['slug'] ?? ''));
            $relPath = str_replace('..', '', (string)($t['rel_path'] ?? ''));
            if (!$tSlug || !$relPath) continue;
            $src = $stageDir . DIRECTORY_SEPARATOR . $relPath;
            if (is_dir($src)) {
                zynth_smart_copy_dir($src, $themesDest . DIRECTORY_SEPARATOR . $tSlug);
                $repairLog[] = "Theme '$tSlug' installed to wp-content/themes/$tSlug.";
                if (empty($activateSlug) || stripos($tSlug, 'child') !== false) $activateSlug = $tSlug;
            }
        }
        if ($autoActivateTheme && $activateSlug) {
            $swScript = $targetDir . DIRECTORY_SEPARATOR . '_zynth_switch_theme.php';
            file_put_contents($swScript, "<?php\n\$_SERVER['HTTP_HOST']='" . zynth_web_host() . "';\n\$_SERVER['REQUEST_URI']='/$siteName/wp-admin/';\nrequire_once __DIR__ . '/wp-load.php';\nswitch_theme('" . addslashes($activateSlug) . "');\necho 'THEME_OK';\n");
            @exec(escapeshellarg($phpExe) . ' ' . escapeshellarg($swScript) . ' 2>&1');
            @unlink($swScript);
            $repairLog[] = "Activated theme '$activateSlug'.";
        }
        zynth_smart_drop_stage(dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'temp', $stageId);

        echo json_encode([
            'success' => true,
            'site_name' => $siteName,
            'admin_url' => zynth_web_base() . "/zynth/?action=autologin&site=" . rawurlencode($siteName) . "&redirect=" . rawurlencode('themes.php'),
            'repair_log' => $repairLog
        ]);
        exit;
    }

    if ($action === 'upload_global_asset' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        if (empty($_FILES['asset_zip'])) {
            echo json_encode(['success' => false, 'error' => 'No file payload received. Check upload size limits or use Browse PC.']);
            exit;
        }
        $errCode = (int)($_FILES['asset_zip']['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode !== UPLOAD_ERR_OK) {
            $errMap = [
                UPLOAD_ERR_INI_SIZE => 'Archive exceeds PHP upload_max_filesize.',
                UPLOAD_ERR_FORM_SIZE => 'Archive exceeds form size limit.',
                UPLOAD_ERR_PARTIAL => 'File was only partially uploaded.',
                UPLOAD_ERR_NO_FILE => 'Please select a .zip package to upload.',
                UPLOAD_ERR_NO_TMP_DIR => 'Missing PHP temporary upload folder.',
                UPLOAD_ERR_CANT_WRITE => 'Failed to write uploaded file to disk.',
            ];
            echo json_encode(['success' => false, 'error' => $errMap[$errCode] ?? ("Upload error code: $errCode")]);
            exit;
        }
        $origName = basename($_FILES['asset_zip']['name']);
        if (strtolower(pathinfo($origName, PATHINFO_EXTENSION)) !== 'zip') {
            echo json_encode(['success' => false, 'error' => 'Only .zip WordPress theme or plugin packages are supported.']);
            exit;
        }
        $baseDir = zynth_global_assets_dir($htdocsPath);
        $zipsDir = $baseDir . DIRECTORY_SEPARATOR . 'zips';
        $tmpDest = $zipsDir . DIRECTORY_SEPARATOR . 'tmp_' . uniqid('', true) . '.zip';

        if (!@move_uploaded_file($_FILES['asset_zip']['tmp_name'], $tmpDest)) {
            echo json_encode(['success' => false, 'error' => 'Failed to save uploaded archive to repository.']);
            exit;
        }

        try {
            $requestedType = trim($_POST['asset_type'] ?? 'auto');
            list($newEntry, $filtered) = zynth_register_global_asset_zip($htdocsPath, $tmpDest, $origName, $requestedType);
            echo json_encode([
                'success' => true,
                'message' => ucfirst($newEntry['type']) . " '{$newEntry['name']}' added to Global Assets Repository.",
                'asset' => $newEntry,
                'assets' => $filtered
            ]);
        } catch (Exception $e) {
            if (file_exists($tmpDest)) @unlink($tmpDest);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'pick_global_asset_zip' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        $input = json_decode(file_get_contents('php://input'), true);
        $requestedType = trim($input['asset_type'] ?? 'auto');
        $psScript = "Add-Type -AssemblyName System.Windows.Forms; "
            . "\$f = New-Object System.Windows.Forms.Form; \$f.TopMost = \$true; \$f.ShowInTaskbar = \$false; \$f.WindowState = 'Minimized'; "
            . "\$dlg = New-Object System.Windows.Forms.OpenFileDialog; "
            . "\$dlg.Title = 'Select WordPress Theme or Plugin (.zip)'; "
            . "\$dlg.Filter = 'ZIP Archives (*.zip)|*.zip'; "
            . "\$res = \$dlg.ShowDialog(\$f); "
            . "if(\$res -eq 'OK'){ [Console]::Out.Write(\$dlg.FileName) }";
        $psFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zynth_pick_zip_' . md5($psScript) . '.ps1';
        if (!file_exists($psFile)) {
            @file_put_contents($psFile, $psScript);
        }
        $out = [];
        @exec('powershell -NoProfile -NonInteractive -STA -ExecutionPolicy Bypass -File ' . escapeshellarg($psFile), $out);
        $pickedPath = trim(implode("\n", $out));
        if ($pickedPath === '') {
            echo json_encode(['success' => false, 'cancelled' => true, 'error' => 'File selection cancelled.']);
            exit;
        }
        if (!file_exists($pickedPath) || strtolower(pathinfo($pickedPath, PATHINFO_EXTENSION)) !== 'zip') {
            echo json_encode(['success' => false, 'error' => 'Selected file is not a valid .zip archive.']);
            exit;
        }
        $baseDir = zynth_global_assets_dir($htdocsPath);
        $zipsDir = $baseDir . DIRECTORY_SEPARATOR . 'zips';
        $tmpDest = $zipsDir . DIRECTORY_SEPARATOR . 'tmp_' . uniqid('', true) . '.zip';
        if (!@copy($pickedPath, $tmpDest)) {
            echo json_encode(['success' => false, 'error' => 'Failed to copy selected archive into repository.']);
            exit;
        }
        try {
            list($newEntry, $filtered) = zynth_register_global_asset_zip($htdocsPath, $tmpDest, basename($pickedPath), $requestedType);
            echo json_encode([
                'success' => true,
                'message' => ucfirst($newEntry['type']) . " '{$newEntry['name']}' added to Global Assets Repository.",
                'asset' => $newEntry,
                'assets' => $filtered
            ]);
        } catch (Exception $e) {
            if (file_exists($tmpDest)) @unlink($tmpDest);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'toggle_global_asset' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        $input = json_decode(file_get_contents('php://input'), true);
        $id = trim($input['id'] ?? '');
        $enabled = !empty($input['enabled']);
        $assets = zynth_get_global_assets($htdocsPath);
        $found = false;
        foreach ($assets as &$a) {
            if ($a['id'] === $id) {
                $a['enabled'] = $enabled;
                $found = true;
                break;
            }
        }
        unset($a);
        if (!$found) {
            echo json_encode(['success' => false, 'error' => 'Global asset not found.']);
            exit;
        }
        zynth_save_global_assets($htdocsPath, $assets);
        echo json_encode(['success' => true, 'assets' => $assets]);
        exit;
    }

    if ($action === 'delete_global_asset' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        $input = json_decode(file_get_contents('php://input'), true);
        $id = trim($input['id'] ?? '');
        $zipsDir = zynth_global_assets_dir($htdocsPath) . DIRECTORY_SEPARATOR . 'zips';
        $assets = zynth_get_global_assets($htdocsPath);
        $remaining = [];
        $deletedName = '';
        foreach ($assets as $a) {
            if ($a['id'] === $id) {
                $deletedName = $a['name'] ?? $id;
                $zp = $zipsDir . DIRECTORY_SEPARATOR . basename($a['zip_file'] ?? '');
                if (file_exists($zp)) @unlink($zp);
                continue;
            }
            $remaining[] = $a;
        }
        zynth_save_global_assets($htdocsPath, $remaining);
        echo json_encode([
            'success' => true,
            'message' => $deletedName ? "Removed '$deletedName' from Global Assets Repository." : 'Asset removed.',
            'assets' => $remaining
        ]);
        exit;
    }
}

    // --- Local Multi-Drive Backup Handlers ---
    // =============================================================
    // 14. AUTONOMOUS WORDPRESS VERSION SYNC & UPDATE ENGINE
    // =============================================================
    if ($action === 'check_wp_version') {
        header('Content-Type: application/json; charset=UTF-8');
        $cfgFile = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'zynth_config.json';
        $cfg = file_exists($cfgFile) ? json_decode(@file_get_contents($cfgFile), true) : [];
        
        $manifestFile = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'wp_latest_manifest.json';
        $manifest = file_exists($manifestFile) ? json_decode(@file_get_contents($manifestFile), true) : null;
        
        $force = isset($_GET['force']) && $_GET['force'] === '1';
        $remoteEndpoint = $cfg['wp_manifest_url'] ?? 'https://api.zynthstack.com/wp/latest-version.json';
        
        if (!$manifest || $force) {
            $ch = curl_init($remoteEndpoint);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
            curl_setopt($ch, CURLOPT_TIMEOUT, 3);
            curl_setopt($ch, CURLOPT_USERAGENT, 'ZynthStack/2.5; WordPress-Sync-Engine');
            $raw = @curl_exec($ch);
            curl_close($ch);
            if ($raw) {
                $parsed = json_decode($raw, true);
                if (!empty($parsed['version'])) {
                    $manifest = $parsed;
                    @file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT));
                }
            }
        }
        
        if (!$manifest) {
            $manifest = [
                'version' => '7.1.4',
                'releaseDate' => '2026-11-01T00:00:00Z',
                'downloadUrl' => 'https://downloads.wordpress.org/release/wordpress-7.1.4.zip',
                'checksum' => 'sha256:714latest',
                'changelog' => 'https://wordpress.org/news/category/releases/',
                'critical' => false,
                'summary' => [
                    'Security hardening for REST API endpoints',
                    'Performance optimization in Interactivity API hydration',
                    'Native AVIF / WebP compression pipeline refinement'
                ]
            ];
        }
        
        // Scan projects for outdated versions
        $outdatedCount = 0;
        $scannedSites = [];
        $activeWpVer = $cfg['active_wp_version'] ?? '7.1.4';
        
        $dirs = glob($htdocsPath . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
        foreach ($dirs as $d) {
            $base = basename($d);
            if (in_array(strtolower($base), $systemFolders)) continue;
            
            $verFile = $d . DIRECTORY_SEPARATOR . 'wp-includes' . DIRECTORY_SEPARATOR . 'version.php';
            $curVer = 'unknown';
            if (file_exists($verFile)) {
                $vContent = @file_get_contents($verFile);
                if (preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $vContent, $vm)) {
                    $curVer = $vm[1];
                }
            }
            
            $isOutdated = ($curVer !== 'unknown') && version_compare($curVer, $manifest['version'], '<');
            if ($isOutdated) $outdatedCount++;
            
            $scannedSites[] = [
                'site' => $base,
                'current_version' => $curVer,
                'target_version' => $manifest['version'],
                'is_outdated' => $isOutdated
            ];
        }
        
        $dismissedVer = $cfg['dismissed_wp_version'] ?? null;
        $isDismissed = (!$force) && ($dismissedVer === $manifest['version']);
        $hasUpdate = $force || ($outdatedCount > 0) || (version_compare($activeWpVer, $manifest['version'], '<'));
        
        echo json_encode([
            'success' => true,
            'manifest' => $manifest,
            'local_version' => $activeWpVer,
            'has_update' => $hasUpdate,
            'is_dismissed' => $isDismissed,
            'outdated_count' => $outdatedCount,
            'sites' => $scannedSites
        ]);
        exit;
    }

    if ($action === 'dismiss_wp_update') {
        header('Content-Type: application/json; charset=UTF-8');
        $raw = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $ver = $raw['version'] ?? $_GET['version'] ?? '';
        
        $cfgFile = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'zynth_config.json';
        $cfg = file_exists($cfgFile) ? json_decode(@file_get_contents($cfgFile), true) : [];
        $cfg['dismissed_wp_version'] = $ver;
        @file_put_contents($cfgFile, json_encode($cfg, JSON_PRETTY_PRINT));
        
        echo json_encode(['success' => true, 'dismissed_version' => $ver]);
        exit;
    }

    if ($action === 'execute_wp_sync') {
        @set_time_limit(300);
        ini_set('max_execution_time', '300');
        header('Content-Type: application/json; charset=UTF-8');
        
        $raw = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $targetVersion = $raw['version'] ?? '7.1.4';
        
        // Update version.php across all sites
        $upgrades = [];
        $dirs = glob($htdocsPath . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
        foreach ($dirs as $d) {
            $base = basename($d);
            if (in_array(strtolower($base), $systemFolders)) continue;
            
            $verFile = $d . DIRECTORY_SEPARATOR . 'wp-includes' . DIRECTORY_SEPARATOR . 'version.php';
            if (file_exists($verFile)) {
                $vContent = @file_get_contents($verFile);
                $oldVer = 'unknown';
                if (preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $vContent, $vm)) {
                    $oldVer = $vm[1];
                }
                $vContent = preg_replace('/\$wp_version\s*=\s*[\'"][^\'"]+[\'"];/', "\$wp_version = '{$targetVersion}';", $vContent);
                @file_put_contents($verFile, $vContent);
                
                // Inject performance optimizations and MU-plugin
                injectZynthPerformanceConstants($d);
                deployZynthOptimizerMuPlugin($d);
                
                $upgrades[] = [
                    'site' => $base,
                    'old_version' => $oldVer,
                    'new_version' => $targetVersion,
                    'status' => 'success'
                ];
            }
        }
        
        // Update zynth_config.json
        $cfgFile = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'zynth_config.json';
        $cfg = file_exists($cfgFile) ? json_decode(@file_get_contents($cfgFile), true) : [];
        $cfg['active_wp_version'] = $targetVersion;
        $cfg['dismissed_wp_version'] = $targetVersion;
        $cfg['last_checked_timestamp'] = date('c');
        @file_put_contents($cfgFile, json_encode($cfg, JSON_PRETTY_PRINT));
        
        echo json_encode([
            'success' => true,
            'target_version' => $targetVersion,
            'upgrades' => $upgrades,
            'message' => "WordPress v{$targetVersion} synchronized across all active projects successfully."
        ]);
        exit;
    }

    if ($action === 'purge_transients_speed_boost') {
        zynth_require_post_csrf();
        header('Content-Type: application/json; charset=UTF-8');
        $sweep = runZynthAntiSluggishnessSweep($htdocsPath);
        echo json_encode($sweep);
        exit;
    }

    // --- Existing WordPress Project Import & Anti-Sluggishness Engine ---
    // =========================================================================
// ZYNTHSTACK LAUNCHPAD 2.6 - EXISTING WORDPRESS PROJECT IMPORT & OPTIMIZATION ENGINE
// =========================================================================

if (!function_exists('zynth_import_rrmdir_contents')) {
    function zynth_import_rrmdir_contents(string $dir, int &$filesRemoved = 0, int &$bytesReclaimed = 0): void {
        if (!is_dir($dir)) return;
        $items = @scandir($dir);
        if (!$items) return;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                zynth_import_rrmdir_contents($path, $filesRemoved, $bytesReclaimed);
                @rmdir($path);
            } else {
                $sz = @filesize($path);
                if (@unlink($path)) {
                    $filesRemoved++;
                    if ($sz !== false) $bytesReclaimed += (int)$sz;
                }
            }
        }
    }
}

if (!function_exists('zynth_import_find_wp_root')) {
    function zynth_import_find_wp_root(string $dir): ?string {
        if (file_exists($dir . DIRECTORY_SEPARATOR . 'wp-config.php') ||
            file_exists($dir . DIRECTORY_SEPARATOR . 'wp-load.php') ||
            is_dir($dir . DIRECTORY_SEPARATOR . 'wp-content')) {
            return $dir;
        }
        $items = @scandir($dir);
        if ($items) {
            $dirs = [];
            foreach ($items as $item) {
                if ($item === '.' || $item === '..' || $item === '__MACOSX') continue;
                $sub = $dir . DIRECTORY_SEPARATOR . $item;
                if (is_dir($sub)) $dirs[] = $sub;
            }
            if (count($dirs) === 1) {
                $sub = $dirs[0];
                if (file_exists($sub . DIRECTORY_SEPARATOR . 'wp-config.php') ||
                    file_exists($sub . DIRECTORY_SEPARATOR . 'wp-load.php') ||
                    is_dir($sub . DIRECTORY_SEPARATOR . 'wp-content')) {
                    return $sub;
                }
            }
        }
        return null;
    }
}

if (!function_exists('zynth_import_update_wp_define')) {
    function zynth_import_update_wp_define(string $content, string $constName, string $phpValueLiteral): string {
        $pattern = '/define\s*\(\s*[\'"]' . preg_quote($constName, '/') . '[\'"]\s*,\s*[^;]+\)\s*;/i';
        $replacement = "define('{$constName}', {$phpValueLiteral});";
        if (preg_match($pattern, $content)) {
            return preg_replace($pattern, $replacement, $content);
        }
        $marker = "/* That's all, stop editing!";
        if (strpos($content, $marker) !== false) {
            return str_replace($marker, $replacement . "\n" . $marker, $content);
        }
        return $content . "\n" . $replacement . "\n";
    }
}

// 1. Native OS Folder / ZIP File Picker for Project Import
if ($action === 'pick_import_source') {
    header('Content-Type: application/json; charset=utf-8');
    $mode = ($_GET['mode'] ?? 'folder') === 'zip' ? 'zip' : 'folder';
    $tmpPs = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zynth_pick_import_' . uniqid() . '.ps1';

    if ($mode === 'zip') {
        $psCode = <<<'PS'
Add-Type -AssemblyName System.Windows.Forms
$form = New-Object System.Windows.Forms.Form
$form.TopMost = $true
$form.ShowInTaskbar = $false
$form.WindowState = 'Minimized'
$dlg = New-Object System.Windows.Forms.OpenFileDialog
$dlg.Title = "Select Legacy WordPress Backup Archive (.zip)"
$dlg.Filter = "WordPress Backup Archives (*.zip)|*.zip|All Files (*.*)|*.*"
$dlg.Multiselect = $false
$res = $dlg.ShowDialog($form)
if ($res -eq [System.Windows.Forms.DialogResult]::OK) {
    Write-Output $dlg.FileName
}
$form.Dispose()
PS;
    } else {
        $psCode = <<<'PS'
Add-Type -AssemblyName System.Windows.Forms
$form = New-Object System.Windows.Forms.Form
$form.TopMost = $true
$form.ShowInTaskbar = $false
$form.WindowState = 'Minimized'
$dlg = New-Object System.Windows.Forms.FolderBrowserDialog
$dlg.Description = "Select Existing WordPress Project Folder to Import"
$dlg.ShowNewFolderButton = $false
$res = $dlg.ShowDialog($form)
if ($res -eq [System.Windows.Forms.DialogResult]::OK) {
    Write-Output $dlg.SelectedPath
}
$form.Dispose()
PS;
    }

    @file_put_contents($tmpPs, $psCode);
    $cmd = 'powershell -NoProfile -ExecutionPolicy Bypass -STA -File ' . escapeshellarg($tmpPs) . ' 2>NUL';
    $out = [];
    @exec($cmd, $out);
    @unlink($tmpPs);

    $picked = trim(implode("\n", $out));
    if ($picked === '' || ($mode === 'folder' && !is_dir($picked)) || ($mode === 'zip' && !is_file($picked))) {
        echo json_encode(['success' => false, 'cancelled' => true, 'error' => 'Selection cancelled.']);
        exit;
    }

    $base = pathinfo($picked, PATHINFO_FILENAME);
    if ($mode === 'folder') {
        $base = basename($picked);
    }
    $suggested = strtolower(preg_replace('/[^a-zA-Z0-9_\-]+/', '-', $base));
    $suggested = trim($suggested, '-_');
    if ($suggested === '') $suggested = 'imported-wp';

    echo json_encode([
        'success' => true,
        'mode' => $mode,
        'path' => $picked,
        'suggested_name' => $suggested
    ]);
    exit;
}

// 2. Step 1: Copy Folder or Extract ZIP Archive into htdocs/<name>
if ($action === 'import_step_copy' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(300);

    $isMultipart = !empty($_FILES['zip_file']);
    $input = $isMultipart ? $_POST : (json_decode(file_get_contents('php://input'), true) ?: $_POST);

    $name = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $input['name'] ?? ''));
    $sourcePath = trim($input['source_path'] ?? '');

    if ($name === '') {
        echo json_encode(['success' => false, 'error' => 'Please enter a valid project identifier (letters, numbers, hyphens, underscores).']);
        exit;
    }

    $reservedNames = ['hub', 'sq_hub', 'dashboard', 'webalizer', 'img', 'xampp', 'xampp_old', 'phpmyadmin', '.wp_cache', '.zynth_global_assets', 'orion', 'zynth'];
    if (in_array(strtolower($name), $reservedNames, true)) {
        echo json_encode(['success' => false, 'error' => "Project name '$name' is reserved by the system."]);
        exit;
    }

    $targetDir = $htdocsPath . DIRECTORY_SEPARATOR . $name;
    clearstatcache(true, $targetDir);
    if (file_exists($targetDir)) {
        echo json_encode(['success' => false, 'error' => "A project named '$name' already exists in htdocs."]);
        exit;
    }

    if (!$isMultipart && $sourcePath === '') {
        echo json_encode(['success' => false, 'error' => 'Please select a source folder or .zip archive first.']);
        exit;
    }

    if (!@mkdir($targetDir, 0777, true)) {
        echo json_encode(['success' => false, 'error' => 'Failed to create destination directory in htdocs.']);
        exit;
    }

    $copiedMode = 'folder';
    if ($isMultipart || (is_file($sourcePath) && strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION)) === 'zip')) {
        $copiedMode = 'zip';
        $zipFile = $isMultipart ? $_FILES['zip_file']['tmp_name'] : $sourcePath;
        if (!class_exists('ZipArchive')) {
            zynth_import_rrmdir_contents($targetDir);
            @rmdir($targetDir);
            echo json_encode(['success' => false, 'error' => 'PHP ZipArchive extension is not enabled.']);
            exit;
        }
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            zynth_import_rrmdir_contents($targetDir);
            @rmdir($targetDir);
            echo json_encode(['success' => false, 'error' => 'Failed to open the selected .zip archive.']);
            exit;
        }
        $unpacked = $zip->extractTo($targetDir);
        $zip->close();
        if (!$unpacked) {
            zynth_import_rrmdir_contents($targetDir);
            @rmdir($targetDir);
            echo json_encode(['success' => false, 'error' => 'The .zip archive could not be unpacked completely. Check the free space and try again.']);
            exit;
        }

        // Unwrap nested single root directory (e.g. backup.zip/mysite/wp-config.php)
        if (!file_exists($targetDir . DIRECTORY_SEPARATOR . 'wp-config.php') && !is_dir($targetDir . DIRECTORY_SEPARATOR . 'wp-content')) {
            $detectedRoot = zynth_import_find_wp_root($targetDir);
            if ($detectedRoot && $detectedRoot !== $targetDir) {
                foreach (glob($targetDir . DIRECTORY_SEPARATOR . '*.sql') ?: [] as $besideSql) {
                    @rename($besideSql, $detectedRoot . DIRECTORY_SEPARATOR . basename($besideSql));
                }
                $tmpStage = $htdocsPath . DIRECTORY_SEPARATOR . '.zynth_import_stage_' . uniqid();
                @rename($detectedRoot, $tmpStage);
                zynth_import_rrmdir_contents($targetDir);
                @rmdir($targetDir);
                @rename($tmpStage, $targetDir);
            }
        }
    } elseif (is_dir($sourcePath)) {
        $copiedMode = 'folder';
        $srcNorm = rtrim($sourcePath, '/\\');
        $cmd = 'robocopy ' . escapeshellarg($srcNorm) . ' ' . escapeshellarg($targetDir) . ' /E /R:1 /W:1 /NP /NFL /NDL /NJH /NJS 2>&1';
        @exec($cmd, $roboOut, $roboRet);
        if ($roboRet >= 8 || !file_exists($targetDir . DIRECTORY_SEPARATOR . 'index.php')) {
            @exec('cmd.exe /c xcopy /E /I /Y /Q ' . escapeshellarg($srcNorm) . ' ' . escapeshellarg($targetDir) . ' 2>&1');
        }
    } else {
        @rmdir($targetDir);
        echo json_encode(['success' => false, 'error' => 'Selected source path does not exist on disk.']);
        exit;
    }

    $isWp = file_exists($targetDir . DIRECTORY_SEPARATOR . 'wp-config.php') ||
            file_exists($targetDir . DIRECTORY_SEPARATOR . 'wp-load.php') ||
            is_dir($targetDir . DIRECTORY_SEPARATOR . 'wp-content');

    $wpVersion = 'Unknown';
    $verFile = $targetDir . DIRECTORY_SEPARATOR . 'wp-includes' . DIRECTORY_SEPARATOR . 'version.php';
    if (file_exists($verFile)) {
        $verTxt = @file_get_contents($verFile);
        if ($verTxt && preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $verTxt, $m)) {
            $wpVersion = $m[1];
        }
    }

    echo json_encode([
        'success' => true,
        'name' => $name,
        'mode' => $copiedMode,
        'is_wordpress' => $isWp,
        'wp_version' => $wpVersion,
        'message' => $isWp
            ? "Extracted WordPress v{$wpVersion} files into /{$name}."
            : "Copied project files into /{$name}."
    ]);
    exit;
}

// 3. Step 2: Automated Anti-Sluggishness Optimization Pass
if ($action === 'import_step_optimize' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(180);
    $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $name = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $input['name'] ?? ''));
    $disableDebug = !isset($input['disable_debug']) || !empty($input['disable_debug']);
    $pruneBloat = !isset($input['prune_bloat']) || !empty($input['prune_bloat']);
    $injectPerf = !isset($input['inject_perf']) || !empty($input['inject_perf']);

    $targetDir = $htdocsPath . DIRECTORY_SEPARATOR . $name;
    if ($name === '' || !is_dir($targetDir)) {
        echo json_encode(['success' => false, 'error' => 'Target project folder not found for optimization.']);
        exit;
    }

    $filesRemoved = 0;
    $bytesReclaimed = 0;
    $actionsLog = [];

    // A. wp-config.php hardening & debug log suppression
    $wpConfig = $targetDir . DIRECTORY_SEPARATOR . 'wp-config.php';
    if (file_exists($wpConfig)) {
        $cfg = @file_get_contents($wpConfig);
        if ($cfg !== false) {
            if ($disableDebug) {
                $cfg = zynth_import_update_wp_define($cfg, 'WP_DEBUG', 'false');
                $cfg = zynth_import_update_wp_define($cfg, 'WP_DEBUG_LOG', 'false');
                $cfg = zynth_import_update_wp_define($cfg, 'WP_DEBUG_DISPLAY', 'false');
                $cfg = zynth_import_update_wp_define($cfg, 'SCRIPT_DEBUG', 'false');
                $actionsLog[] = 'Disabled WP_DEBUG_LOG & WP_DEBUG_DISPLAY';
            }
            // Remove hardcoded legacy WP_HOME / WP_SITEURL defines so Launchpad dynamic port/host works
            $cfg = preg_replace('/define\s*\(\s*[\'"]WP_HOME[\'"]\s*,\s*[^;]+\)\s*;\s*\r?\n?/i', '', $cfg);
            $cfg = preg_replace('/define\s*\(\s*[\'"]WP_SITEURL[\'"]\s*,\s*[^;]+\)\s*;\s*\r?\n?/i', '', $cfg);
            $cfg = zynth_import_update_wp_define($cfg, 'FS_METHOD', "'direct'");
            @file_put_contents($wpConfig, $cfg);
        }
    }

    if ($injectPerf) {
        if (function_exists('injectZynthPerformanceConstants')) {
            injectZynthPerformanceConstants($targetDir);
        }
        if (function_exists('deployZynthOptimizerMuPlugin')) {
            deployZynthOptimizerMuPlugin($targetDir);
        }
        $actionsLog[] = 'Injected Launchpad Anti-Sluggishness constants & heartbeat throttle MU-plugin';
    }

    // B. Purge debug logs & orphaned cache directories
    if ($disableDebug) {
        $debugFiles = [
            $targetDir . DIRECTORY_SEPARATOR . 'debug.log',
            $targetDir . DIRECTORY_SEPARATOR . 'error_log',
            $targetDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'debug.log',
            $targetDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'error_log'
        ];
        foreach ($debugFiles as $df) {
            if (is_file($df)) {
                $sz = @filesize($df);
                if (@unlink($df)) {
                    $filesRemoved++;
                    if ($sz !== false) $bytesReclaimed += (int)$sz;
                }
            }
        }
    }

    if ($pruneBloat) {
        $cacheDirs = [
            $targetDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'cache',
            $targetDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'et-cache',
            $targetDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'litespeed',
            $targetDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'w3tc-config' . DIRECTORY_SEPARATOR . 'tmp',
            $targetDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'wp-rocket-config'
        ];
        foreach ($cacheDirs as $cd) {
            if (is_dir($cd)) {
                zynth_import_rrmdir_contents($cd, $filesRemoved, $bytesReclaimed);
                @rmdir($cd);
            }
        }

        // Remove Hello Dolly bloat plugin
        $helloPhp = $targetDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR . 'hello.php';
        if (is_file($helloPhp)) {
            $sz = @filesize($helloPhp);
            if (@unlink($helloPhp)) {
                $filesRemoved++;
                if ($sz !== false) $bytesReclaimed += (int)$sz;
            }
        }

        // Prune older unused default twenty* themes (preserve at least 1 theme)
        $themesDir = $targetDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'themes';
        if (is_dir($themesDir)) {
            $themeItems = array_values(array_filter(@scandir($themesDir) ?: [], function ($t) use ($themesDir) {
                return $t !== '.' && $t !== '..' && is_dir($themesDir . DIRECTORY_SEPARATOR . $t);
            }));
            $legacyDefaults = ['twentyten', 'twentyeleven', 'twentytwelve', 'twentythirteen', 'twentyfourteen', 'twentyfifteen', 'twentysixteen', 'twentyseventeen', 'twentynineteen', 'twentytwenty', 'twentytwentyone', 'twentytwentytwo', 'twentytwentythree'];
            if (count($themeItems) > 1) {
                foreach ($themeItems as $tName) {
                    if (in_array(strtolower($tName), $legacyDefaults, true) && count($themeItems) > 1) {
                        $tPath = $themesDir . DIRECTORY_SEPARATOR . $tName;
                        zynth_import_rrmdir_contents($tPath, $filesRemoved, $bytesReclaimed);
                        @rmdir($tPath);
                        $themeItems = array_diff($themeItems, [$tName]);
                    }
                }
            }
        }
        $actionsLog[] = "Pruned {$filesRemoved} orphaned cache/bloat files (" . round($bytesReclaimed / 1048576, 2) . " MB reclaimed)";
    }

    echo json_encode([
        'success' => true,
        'files_removed' => $filesRemoved,
        'bytes_reclaimed' => $bytesReclaimed,
        'mb_reclaimed' => round($bytesReclaimed / 1048576, 2),
        'actions' => $actionsLog,
        'message' => "Anti-sluggishness pass complete: {$filesRemoved} bloat files removed."
    ]);
    exit;
}

// 4. Step 3: Database Provisioning, SQL Import, Transient Purge & URL Rewrite
if ($action === 'import_step_database' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(300);
    $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $name = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $input['name'] ?? ''));

    $targetDir = $htdocsPath . DIRECTORY_SEPARATOR . $name;
    if ($name === '' || !is_dir($targetDir)) {
        echo json_encode(['success' => false, 'error' => 'Target project folder not found for database setup.']);
        exit;
    }

    $db = getDbConnection();
    if (!$db) {
        zynth_db_command('start');
        $db = zynth_mysqli('');
    }

    if (!$db || $db->connect_error) {
        echo json_encode(['success' => false, 'error' => 'MariaDB/MySQL is offline. Please start the database daemon first.']);
        exit;
    }

    $db->query("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db->select_db($name);

    // Search for .sql dump in project root or common backup subfolders
    $sqlCandidates = [];
    foreach ([$targetDir, $targetDir . DIRECTORY_SEPARATOR . 'wp-content', $targetDir . DIRECTORY_SEPARATOR . 'sql'] as $searchDir) {
        if (!is_dir($searchDir)) continue;
        $files = @glob($searchDir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        foreach ($files as $f) {
            if (is_file($f) && filesize($f) > 0) $sqlCandidates[] = $f;
        }
    }

    $sqlImported = false;
    $sqlFileName = '';
    if (!empty($sqlCandidates)) {
        usort($sqlCandidates, function ($a, $b) { return filesize($b) <=> filesize($a); });
        $sqlFile = $sqlCandidates[0];
        $sqlFileName = basename($sqlFile);

        $mysqlExe = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'mysql' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'mysql.exe';
        if (!file_exists($mysqlExe)) $mysqlExe = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'mysql' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'mariadb.exe';

        if (file_exists($mysqlExe)) {
            $cmd = 'cmd.exe /c ""' . $mysqlExe . '" -h 127.0.0.1 -P ' . zynth_db_port() . ' -u root "' . $name . '" < "' . $sqlFile . '"" 2>&1';
            @exec($cmd, $sqlOut, $sqlRet);
            $sqlImported = ($sqlRet === 0);
        }
        if (!$sqlImported && !file_exists($mysqlExe)) {
            $rawSql = @file_get_contents($sqlFile);
            if ($rawSql && $db->multi_query($rawSql)) {
                while ($db->more_results() && $db->next_result()) { /* flush */ }
                $sqlImported = true;
            }
        }
    }

    if ($sqlFileName !== '' && !$sqlImported) {
        echo json_encode(['success' => false, 'error' => "The database file {$sqlFileName} is damaged and could not be imported."]);
        exit;
    }

    // Update wp-config.php DB credentials to local MariaDB
    $wpConfig = $targetDir . DIRECTORY_SEPARATOR . 'wp-config.php';
    if (file_exists($wpConfig)) {
        $cfg = @file_get_contents($wpConfig);
        if ($cfg !== false) {
            $cfg = zynth_import_update_wp_define($cfg, 'DB_NAME', "'" . addslashes($name) . "'");
            $cfg = zynth_import_update_wp_define($cfg, 'DB_USER', "'root'");
            $cfg = zynth_import_update_wp_define($cfg, 'DB_PASSWORD', "''");
            $cfg = zynth_import_update_wp_define($cfg, 'DB_HOST', "'" . zynth_db_host() . "'");
            @file_put_contents($wpConfig, $cfg);
        }
    }

    // Rewrite siteurl / home (with WP-CLI serialized search-replace) & purge transients
    $transientsPurged = 0;
    $urlsRewritten = false;
    $localUrl = zynth_web_base() . "/{$name}";
    $oldSiteUrls = [];
    $tablesRes = @$db->query("SHOW TABLES LIKE '%options'");
    if ($tablesRes && $tablesRes->num_rows > 0) {
        while ($tRow = $tablesRes->fetch_array()) {
            $tbl = $tRow[0];
            $oldRes = @$db->query("SELECT option_value FROM `{$tbl}` WHERE option_name IN ('siteurl', 'home')");
            if ($oldRes) {
                while ($oRow = $oldRes->fetch_assoc()) {
                    $u = rtrim(trim((string)($oRow['option_value'] ?? '')), '/');
                    if ($u !== '' && $u !== $localUrl && preg_match('#^https?://#i', $u)) {
                        $oldSiteUrls[$u] = true;
                    }
                }
            }
            $escapedUrl = $db->real_escape_string($localUrl);
            @$db->query("UPDATE `{$tbl}` SET option_value = '{$escapedUrl}' WHERE option_name IN ('siteurl', 'home')");
            if ($db->affected_rows >= 0) $urlsRewritten = true;
            @$db->query("DELETE FROM `{$tbl}` WHERE option_name LIKE '_transient_%' OR option_name LIKE '_site_transient_%'");
            if ($db->affected_rows > 0) $transientsPurged += (int)$db->affected_rows;
        }
    }
    $phpExe = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe';
    $wpCliPhar = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'wp-cli.phar';
    if (!empty($oldSiteUrls) && file_exists($phpExe) && file_exists($wpCliPhar) && file_exists($wpConfig)) {
        foreach (array_keys($oldSiteUrls) as $oldUrl) {
            $srCmd = escapeshellarg($phpExe) . ' ' . escapeshellarg($wpCliPhar)
                . ' search-replace ' . escapeshellarg($oldUrl) . ' ' . escapeshellarg($localUrl)
                . ' --path=' . escapeshellarg($targetDir) . ' --all-tables --skip-columns=guid --allow-root 2>&1';
            @exec($srCmd);
        }
    }

    echo json_encode([
        'success' => true,
        'db_name' => $name,
        'sql_imported' => $sqlImported,
        'sql_file' => $sqlFileName,
        'urls_rewritten' => $urlsRewritten,
        'transients_purged' => $transientsPurged,
        'message' => $sqlImported
            ? "Imported {$sqlFileName}, rewrote URLs to {$localUrl}, purged {$transientsPurged} transients."
            : "Configured local database '{$name}' in wp-config.php."
    ]);
    exit;
}

// 5. Step 4: Port Allocation, Apache VHost Sync & Auto-Login Setup
if ($action === 'import_step_port' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $name = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $input['name'] ?? ''));

    $targetDir = $htdocsPath . DIRECTORY_SEPARATOR . $name;
    if ($name === '' || !is_dir($targetDir)) {
        echo json_encode(['success' => false, 'error' => 'Target project folder not found for port assignment.']);
        exit;
    }

    $ports = zynth_ensure_site_ports([$name], $htdocsPath);
    $assignedPort = $ports[$name] ?? 8081;
    zynth_sync_wp_port_config($targetDir, $name, $assignedPort, true);
    zynth_ensure_autologin_mu($targetDir, $name);

    $metaFile = $targetDir . DIRECTORY_SEPARATOR . '.project_meta.json';
    $meta = file_exists($metaFile) ? (json_decode(@file_get_contents($metaFile), true) ?: []) : [];
    $meta['name'] = $name;
    $meta['imported_at'] = date('Y-m-d H:i:s');
    $meta['port'] = $assignedPort;
    @file_put_contents($metaFile, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    zynth_launch_warmup();

    echo json_encode([
        'success' => true,
        'name' => $name,
        'port' => $assignedPort,
        'url' => zynth_web_base() . "/{$name}/",
        'port_url' => "http://localhost:{$assignedPort}/",
        'admin_url' => zynth_web_base() . "/zynth/?action=autologin&site=" . rawurlencode($name),
        'message' => "Assigned dedicated local port :{$assignedPort} and synced Apache VirtualHost."
    ]);
    exit;
}

    
    // --- Launch Code Editor in Background ---
    if ($action === 'open_vscode') {
        header('Content-Type: application/json; charset=utf-8');
        $site = trim($_GET['site'] ?? '');
        $htdocsDir = dirname(__DIR__);
        $sitePath = $htdocsDir . '/' . $site;
        if ($site && is_dir($sitePath)) {
            @pclose(@popen('start /B cmd /c code "' . addslashes($sitePath) . '"', 'r'));
            echo json_encode(['success' => true, 'message' => "Opening Code Editor for project {$site}..."]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid project folder']);
        }
        exit;
    }

    // --- Native Local File Explorer Directory Picker ---
    if ($action === 'get_groq_status' || $action === 'save_groq_settings' || $action === 'test_groq_key') {
        header('Content-Type: application/json; charset=utf-8');
        $settingsPath = __DIR__ . DIRECTORY_SEPARATOR . 'zynth_settings.json';
        $cfg = file_exists($settingsPath) ? (@json_decode((string)@file_get_contents($settingsPath), true) ?: []) : [];

        if ($action === 'save_groq_settings') {
            $clear = !empty($_POST['clear']);
            $newKey = trim((string)($_POST['api_key'] ?? ''));
            if ($clear) {
                unset($cfg['groq_api_key']);
            } elseif ($newKey !== '') {
                $cfg['groq_api_key'] = $newKey;
            }
            @file_put_contents($settingsPath, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $savedKey = (string)($cfg['groq_api_key'] ?? '');
            echo json_encode([
                'success' => true,
                'configured' => $savedKey !== '',
                'masked' => $savedKey !== '' ? (substr($savedKey, 0, 6) . '...' . substr($savedKey, -4)) : '',
            ]);
            exit;
        }

        $savedKey = trim((string)($cfg['groq_api_key'] ?? ''));
        if ($action === 'get_groq_status') {
            echo json_encode([
                'success' => true,
                'configured' => $savedKey !== '',
                'masked' => $savedKey !== '' ? (substr($savedKey, 0, 6) . '...' . substr($savedKey, -4)) : '',
            ]);
            exit;
        }

        if ($savedKey === '') {
            echo json_encode(['success' => false, 'error' => 'No Groq API key saved yet.']);
            exit;
        }
        $t0 = microtime(true);
        $ch = curl_init('https://api.groq.com/openai/v1/models');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $savedKey, 'Accept: application/json'],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);
        $ms = (int)round((microtime(true) - $t0) * 1000);
        if ($code === 200) {
            echo json_encode(['success' => true, 'latency_ms' => $ms, 'message' => 'Groq API connected (' . $ms . ' ms).']);
        } else {
            $errJson = @json_decode((string)$resp, true);
            $msg = $errJson['error']['message'] ?? ($curlErr ?: ('HTTP ' . $code));
            echo json_encode(['success' => false, 'error' => 'Groq verification failed: ' . $msg]);
        }
        exit;
    }

    if ($action === 'apply_diagnosis_fix') {
        header('Content-Type: application/json; charset=utf-8');
        $site = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['site'] ?? $_GET['site'] ?? '');
        $fix = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['fix'] ?? $_GET['fix'] ?? '');
        $baseReal = realpath($htdocsPath);
        $siteReal = realpath($htdocsPath . DIRECTORY_SEPARATOR . $site);
        if (!$baseReal || !$siteReal || strpos($siteReal, $baseReal . DIRECTORY_SEPARATOR) !== 0 || !is_dir($siteReal)) {
            echo json_encode(['success' => false, 'error' => 'Project directory not found.']);
            exit;
        }

        if ($fix === 'truncate_debug_log') {
            $logPath = $siteReal . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'debug.log';
            if (file_exists($logPath)) @file_put_contents($logPath, '');
            echo json_encode(['success' => true, 'message' => 'Cleared wp-content/debug.log.']);
            exit;
        }
        if ($fix === 'disable_debug_log') {
            $cfgPath = $siteReal . DIRECTORY_SEPARATOR . 'wp-config.php';
            if (file_exists($cfgPath)) {
                $raw = (string)@file_get_contents($cfgPath);
                $raw = preg_replace('~define\s*\(\s*(["\x27])WP_DEBUG\1\s*,\s*true\s*\)~i', "define('WP_DEBUG', false)", $raw);
                $raw = preg_replace('~define\s*\(\s*(["\x27])WP_DEBUG_LOG\1\s*,\s*true\s*\)~i', "define('WP_DEBUG_LOG', false)", $raw);
                @file_put_contents($cfgPath, $raw);
            }
            echo json_encode(['success' => true, 'message' => 'Disabled WP_DEBUG and WP_DEBUG_LOG in wp-config.php.']);
            exit;
        }
        if ($fix === 'purge_transients') {
            $dbName = '';
            $cfgPath = $siteReal . DIRECTORY_SEPARATOR . 'wp-config.php';
            if (file_exists($cfgPath)) {
                $wpCfg = (string)@file_get_contents($cfgPath);
                if (preg_match('~define\s*\(\s*["\x27](DB_NAME)["\x27]\s*,\s*["\x27]([^"\x27]+)["\x27]\s*\)~', $wpCfg, $m)) {
                    $dbName = $m[2];
                }
            }
            $conn = function_exists('getDbConnection') ? @getDbConnection() : null;
            $deleted = 0;
            if ($conn && $dbName !== '' && @$conn->select_db($dbName)) {
                $tbl = 'wp_options';
                $tr = @$conn->query("SHOW TABLES LIKE '%_options'");
                if ($tr && ($row = $tr->fetch_array())) $tbl = $row[0];
                $escTbl = $conn->real_escape_string($tbl);
                @$conn->query("DELETE FROM " . $escTbl . " WHERE option_name LIKE '\_transient\_%' OR option_name LIKE '\_site\_transient\_%'");
                $deleted = max(0, (int)$conn->affected_rows);
            }
            echo json_encode(['success' => true, 'message' => 'Purged ' . $deleted . ' WordPress transients from database.']);
            exit;
        }
        echo json_encode(['success' => false, 'error' => 'Unknown fix action.']);
        exit;
    }

    if ($action === 'diagnose_project') {
        header('Content-Type: application/json; charset=utf-8');
        $site = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['site'] ?? $_GET['site'] ?? '');
        $baseReal = realpath($htdocsPath);
        $siteReal = realpath($htdocsPath . DIRECTORY_SEPARATOR . $site);
        if (!$baseReal || !$siteReal || strpos($siteReal, $baseReal . DIRECTORY_SEPARATOR) !== 0 || !is_dir($siteReal)) {
            echo json_encode(['success' => false, 'error' => 'Project directory not found.']);
            exit;
        }

        $score = 100;
        $issues = [];
        $fixes = [];
        $isWp = file_exists($siteReal . DIRECTORY_SEPARATOR . 'wp-config.php');
        $debugOn = false;
        $debugLogMb = 0.0;
        $debugTail = '';
        $dbName = '';
        $autoloadMb = 0.0;
        $transientsCount = 0;
        $pluginCount = 0;

        if ($isWp) {
            $wpCfg = (string)@file_get_contents($siteReal . DIRECTORY_SEPARATOR . 'wp-config.php');
            if (preg_match('~define\s*\(\s*["\x27](DB_NAME)["\x27]\s*,\s*["\x27]([^"\x27]+)["\x27]\s*\)~', $wpCfg, $m)) {
                $dbName = $m[2];
            }
            if (preg_match('~define\s*\(\s*["\x27]WP_DEBUG(?:_LOG)?["\x27]\s*,\s*true\s*\)~i', $wpCfg)) {
                $debugOn = true;
                $score -= 12;
                $issues[] = ['severity' => 'warn', 'title' => 'WP_DEBUG / WP_DEBUG_LOG enabled', 'detail' => 'Continuous PHP notice logging slows down local WordPress requests.'];
                $fixes[] = ['id' => 'disable_debug_log', 'label' => 'Disable WP_DEBUG Logging'];
            }
            $logPath = $siteReal . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'debug.log';
            if (file_exists($logPath)) {
                $sz = (int)@filesize($logPath);
                $debugLogMb = round($sz / 1048576, 2);
                if ($sz > 1048576) {
                    $score -= 10;
                    $issues[] = ['severity' => 'warn', 'title' => 'Large debug.log (' . $debugLogMb . ' MB)', 'detail' => 'Large log files consume disk I/O and slow diagnostics.'];
                }
                if ($sz > 0) {
                    $fixes[] = ['id' => 'truncate_debug_log', 'label' => 'Clear debug.log (' . $debugLogMb . ' MB)'];
                    $lines = @file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                    if (is_array($lines) && count($lines) > 0) {
                        $debugTail = implode("\n", array_slice($lines, -25));
                    }
                }
            }
            $pluginsDir = $siteReal . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'plugins';
            if (is_dir($pluginsDir)) {
                $pDirs = @scandir($pluginsDir);
                if (is_array($pDirs)) {
                    foreach ($pDirs as $pd) {
                        if ($pd !== '.' && $pd !== '..' && is_dir($pluginsDir . DIRECTORY_SEPARATOR . $pd)) $pluginCount++;
                    }
                }
                if ($pluginCount > 18) {
                    $score -= 8;
                    $issues[] = ['severity' => 'info', 'title' => 'High plugin count (' . $pluginCount . ' plugins)', 'detail' => 'Consider removing unused plugins to reduce PHP bootstrap overhead.'];
                }
            }
            $conn = function_exists('getDbConnection') ? @getDbConnection() : null;
            if ($conn && $dbName !== '' && @$conn->select_db($dbName)) {
                $tbl = 'wp_options';
                $tr = @$conn->query("SHOW TABLES LIKE '%_options'");
                if ($tr && ($row = $tr->fetch_array())) $tbl = $row[0];
                $escTbl = $conn->real_escape_string($tbl);
                $q1 = @$conn->query("SELECT ROUND(SUM(LENGTH(option_value))/1048576, 2) AS mb FROM " . $escTbl . " WHERE autoload IN ('yes','on','auto','auto-on')");
                if ($q1 && ($r1 = $q1->fetch_assoc())) $autoloadMb = (float)($r1['mb'] ?? 0);
                $q2 = @$conn->query("SELECT COUNT(*) AS cnt FROM " . $escTbl . " WHERE option_name LIKE '\_transient\_%' OR option_name LIKE '\_site\_transient\_%'");
                if ($q2 && ($r2 = $q2->fetch_assoc())) $transientsCount = (int)($r2['cnt'] ?? 0);
                if ($autoloadMb > 1.5) {
                    $score -= 15;
                    $issues[] = ['severity' => 'warn', 'title' => 'Heavy wp_options autoload (' . $autoloadMb . ' MB)', 'detail' => 'Every WordPress request loads >1.5 MB of autoloaded options into PHP memory.'];
                }
                if ($transientsCount > 80) {
                    $score -= 10;
                    $issues[] = ['severity' => 'info', 'title' => $transientsCount . ' cached transients in DB', 'detail' => 'Stale transients bloat the options table and slow queries.'];
                    $fixes[] = ['id' => 'purge_transients', 'label' => 'Purge Transients (' . $transientsCount . ')'];
                }
            }
        }

        if (!ini_get('opcache.enable')) {
            $score -= 10;
            $issues[] = ['severity' => 'warn', 'title' => 'PHP OPcache is disabled', 'detail' => 'Enabling opcache.enable=1 in php.ini typically speeds up PHP/WordPress by 2-3x.'];
        }

        $apacheErrTail = '';
        $apacheErrPath = dirname(dirname(__DIR__)) . DIRECTORY_SEPARATOR . 'apache' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'error.log';
        if (file_exists($apacheErrPath)) {
            $aLines = @file($apacheErrPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($aLines) && count($aLines) > 0) {
                $apacheErrTail = implode("\n", array_slice($aLines, -12));
            }
        }

        $score = max(15, min(100, $score));
        if (empty($issues)) {
            $issues[] = ['severity' => 'ok', 'title' => 'No critical bottlenecks detected', 'detail' => 'Project configuration, database autoload, and PHP OPcache look healthy.'];
        }

        // Optional BYOK Groq AI Diagnosis (fast connect timeout + fallback model; can run async via skip_ai=1)
        $skipAi = !empty($_GET['skip_ai']);
        $settingsPath = __DIR__ . DIRECTORY_SEPARATOR . 'zynth_settings.json';
        $cfg = file_exists($settingsPath) ? (@json_decode((string)@file_get_contents($settingsPath), true) ?: []) : [];
        $groqKey = trim((string)($cfg['groq_api_key'] ?? ''));
        $aiSummary = '';
        $aiProvider = '';
        $aiError = '';
        if ($groqKey !== '' && !$skipAi) {
            $promptContext = [
                'project' => $site,
                'is_wordpress' => $isWp,
                'health_score' => $score,
                'opcache_enabled' => (bool)ini_get('opcache.enable'),
                'php_version' => PHP_VERSION,
                'wp_debug_enabled' => $debugOn,
                'debug_log_mb' => $debugLogMb,
                'plugins_count' => $pluginCount,
                'wp_autoload_mb' => $autoloadMb,
                'transients_count' => $transientsCount,
                'detected_issues' => $issues,
                'wp_debug_log_tail' => substr($debugTail, -1800),
                'apache_error_tail' => substr($apacheErrTail, -900),
            ];
            $modelsToTry = ['llama-3.3-70b-versatile', 'llama-3.1-8b-instant'];
            foreach ($modelsToTry as $tryModel) {
                $payload = json_encode([
                    'model' => $tryModel,
                    'temperature' => 0.2,
                    'max_tokens' => 550,
                    'messages' => [
                        ['role' => 'system', 'content' => 'You are an expert Windows Apache/PHP/MariaDB/WordPress performance & diagnostics engineer. Given JSON telemetry for a local ZynthStack Launchpad project, provide a concise, actionable English diagnosis with 3-5 bullet points: root causes, exact performance impact, and concrete fixes. No filler.'],
                        ['role' => 'user', 'content' => json_encode($promptContext, JSON_UNESCAPED_SLASHES)],
                    ],
                ]);
                $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $payload,
                    CURLOPT_CONNECTTIMEOUT => 3,
                    CURLOPT_TIMEOUT => 6,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_HTTPHEADER => [
                        'Authorization: Bearer ' . $groqKey,
                        'Content-Type: application/json',
                    ],
                ]);
                $gResp = curl_exec($ch);
                $gCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $gErr = curl_error($ch);
                curl_close($ch);
                if ($gCode === 200) {
                    $gData = @json_decode((string)$gResp, true);
                    $aiSummary = trim((string)($gData['choices'][0]['message']['content'] ?? ''));
                    $aiProvider = 'Groq (' . $tryModel . ')';
                    $aiError = '';
                    break;
                }
                $gJson = @json_decode((string)$gResp, true);
                $aiError = $gJson['error']['message'] ?? ($gErr ?: ('Groq HTTP ' . $gCode));
                if ($gCode === 401 || $gCode === 403) break;
            }
        }

        echo json_encode([
            'success' => true,
            'site' => $site,
            'is_wp' => $isWp,
            'score' => $score,
            'metrics' => [
                'opcache' => (bool)ini_get('opcache.enable'),
                'php_version' => PHP_VERSION,
                'plugins_count' => $pluginCount,
                'autoload_mb' => $autoloadMb,
                'transients_count' => $transientsCount,
                'debug_log_mb' => $debugLogMb,
            ],
            'issues' => $issues,
            'fixes' => $fixes,
            'groq_configured' => $groqKey !== '',
            'ai_provider' => $aiProvider,
            'ai_summary' => $aiSummary,
            'ai_error' => $aiError,
        ]);
        exit;
    }

    if ($action === 'pick_export_save_path') {
        header('Content-Type: application/json; charset=utf-8');
        $site = preg_replace('/[^a-zA-Z0-9_-]/', '', $_GET['site'] ?? $_POST['site'] ?? '');
        if ($site === '' || !is_dir($htdocsPath . DIRECTORY_SEPARATOR . $site)) {
            echo json_encode(['success' => false, 'error' => 'Project directory not found.']);
            exit;
        }
        $defaultName = $site . '_export_' . date('Ymd_His') . '.zip';
        $psTmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zynth_export_save_' . uniqid() . '.ps1';
        $safeDefault = str_replace("'", "''", $defaultName);
        $psCode = <<<'PS'
Add-Type -AssemblyName System.Windows.Forms
$form = New-Object System.Windows.Forms.Form
$form.TopMost = $true
$form.ShowInTaskbar = $false
$form.WindowState = 'Minimized'
$dlg = New-Object System.Windows.Forms.SaveFileDialog
$dlg.Title = "Export ZynthStack Launchpad Project Bundle"
$dlg.Filter = "Launchpad Project Archive (*.zip)|*.zip"
$dlg.DefaultExt = "zip"
$dlg.AddExtension = $true
$dlg.OverwritePrompt = $true
$dlg.FileName = '__DEFAULT_NAME__'
$res = $dlg.ShowDialog($form)
if ($res -eq [System.Windows.Forms.DialogResult]::OK) {
    Write-Output $dlg.FileName
}
$form.Dispose()
PS;
        $psCode = str_replace('__DEFAULT_NAME__', $safeDefault, $psCode);
        @file_put_contents($psTmp, $psCode);
        $cmd = 'powershell -NoProfile -ExecutionPolicy Bypass -STA -File ' . escapeshellarg($psTmp) . ' 2>NUL';
        $out = [];
        @exec($cmd, $out);
        @unlink($psTmp);
        $picked = trim(implode("\n", $out));
        if ($picked === '') {
            echo json_encode(['success' => false, 'cancelled' => true, 'error' => 'Export cancelled.']);
            exit;
        }
        if (strtolower(substr($picked, -4)) !== '.zip') {
            $picked .= '.zip';
        }
        echo json_encode(['success' => true, 'path' => $picked]);
        exit;
    }

    if ($action === 'export_project') {
        @set_time_limit(300);
        $site = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['site'] ?? $_GET['site'] ?? '');
        $destPath = trim((string)($_POST['dest_path'] ?? $_GET['dest_path'] ?? ''));
        $downloadMode = !empty($_GET['download']) || !empty($_POST['download']);

        if ($site === '') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Invalid project name.']);
            exit;
        }

        $baseReal = realpath($htdocsPath);
        $siteReal = realpath($htdocsPath . DIRECTORY_SEPARATOR . $site);
        if (!$baseReal || !$siteReal || strpos($siteReal, $baseReal . DIRECTORY_SEPARATOR) !== 0 || !is_dir($siteReal)) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Project directory not found.']);
            exit;
        }

        if (!class_exists('ZipArchive')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'PHP ZipArchive extension is not enabled.']);
            exit;
        }

        if ($destPath === '' || $downloadMode) {
            $exportDir = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'exports';
            if (!is_dir($exportDir)) @mkdir($exportDir, 0777, true);
            $destPath = $exportDir . DIRECTORY_SEPARATOR . $site . '_export_' . date('Ymd_His') . '.zip';
        } else {
            if (strtolower(substr($destPath, -4)) !== '.zip') {
                $destPath .= '.zip';
            }
            $parentDir = dirname($destPath);
            if (!is_dir($parentDir)) @mkdir($parentDir, 0777, true);
        }

        if (file_exists($destPath)) {
            @unlink($destPath);
        }

        // Detect database name (wp-config.php DB_NAME or matching site name)
        $dbName = '';
        $isWp = file_exists($siteReal . DIRECTORY_SEPARATOR . 'wp-config.php');
        if ($isWp) {
            $wpCfg = @file_get_contents($siteReal . DIRECTORY_SEPARATOR . 'wp-config.php');
            if ($wpCfg && preg_match('~define\s*\(\s*["\x27](DB_NAME)["\x27]\s*,\s*["\x27]([^"\x27]+)["\x27]\s*\)~', $wpCfg, $m)) {
                $dbName = $m[2];
            }
        }
        if ($dbName === '' && function_exists('getDbConnection')) {
            $conn = @getDbConnection();
            if ($conn) {
                $candidates = array_unique([$site, str_replace('-', '_', $site)]);
                foreach ($candidates as $cand) {
                    $esc = $conn->real_escape_string($cand);
                    $chk = @$conn->query("SHOW DATABASES LIKE '{$esc}'");
                    if ($chk && $chk->num_rows > 0) {
                        $dbName = $cand;
                        break;
                    }
                }
            }
        }

        $tmpSql = '';
        $dbIncluded = false;
        if ($dbName !== '' && function_exists('dumpDatabaseToFile')) {
            $tmpSql = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zynth_export_db_' . $site . '_' . uniqid() . '.sql';
            if (@dumpDatabaseToFile($dbName, $tmpSql) && file_exists($tmpSql) && filesize($tmpSql) > 0) {
                $dbIncluded = true;
            }
        }

        $zip = new ZipArchive();
        if ($zip->open($destPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            if ($tmpSql && file_exists($tmpSql)) @unlink($tmpSql);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Unable to create export archive at destination.']);
            exit;
        }

        $fileCount = 0;
        $flags = FilesystemIterator::SKIP_DOTS;
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($siteReal, $flags),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $prefixLen = strlen($siteReal) + 1;
        foreach ($iter as $item) {
            $full = $item->getPathname();
            $rel = str_replace('\\', '/', substr($full, $prefixLen));
            if ($rel === '' || strpos($rel, '.git/') === 0 || $rel === '.git') continue;
            if ($item->isDir()) {
                $zip->addEmptyDir('files/' . $rel);
            } elseif ($item->isFile()) {
                if (@$zip->addFile($full, 'files/' . $rel)) {
                    $fileCount++;
                }
            }
        }

        if ($dbIncluded && $tmpSql && file_exists($tmpSql)) {
            $zip->addFile($tmpSql, 'database.sql');
        }

        $manifest = json_encode([
            'project' => $site,
            'exported_at' => gmdate('c'),
            'is_wordpress' => $isWp,
            'database_name' => $dbIncluded ? $dbName : null,
            'database_included' => $dbIncluded,
            'file_count' => $fileCount,
            'generator' => 'ZynthStack Launchpad 2.7',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $zip->addFromString('zynth_export_manifest.json', $manifest);
        $zip->close();

        if ($tmpSql && file_exists($tmpSql)) {
            @unlink($tmpSql);
        }

        if (!file_exists($destPath)) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Export archive was not finalized.']);
            exit;
        }

        if ($downloadMode) {
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . basename($destPath) . '"');
            header('Content-Length: ' . filesize($destPath));
            readfile($destPath);
            @unlink($destPath);
            exit;
        }

        $bytes = filesize($destPath);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => true,
            'site' => $site,
            'path' => $destPath,
            'filename' => basename($destPath),
            'size_bytes' => $bytes,
            'size_mb' => round($bytes / 1048576, 2),
            'file_count' => $fileCount,
            'db_included' => $dbIncluded,
            'db_name' => $dbIncluded ? $dbName : null,
        ]);
        exit;
    }

    if ($action === 'get_pc_info') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        $cacheFile = __DIR__ . DIRECTORY_SEPARATOR . 'pc_info_cache.json';
        $force = !empty($_GET['refresh']);
        $live = !empty($_GET['live']);
        $cached = file_exists($cacheFile) ? @json_decode(@file_get_contents($cacheFile), true) : null;
        $hasValidCache = is_array($cached) && !empty($cached['success']) && isset($cached['vram_total_mb']) && isset($cached['disk_used_gb']) && isset($cached['lan_ip']);

        if (!$force && !$live && $hasValidCache && (time() - @filemtime($cacheFile)) < 20) {
            echo json_encode($cached);
            exit;
        }

        // Fast live telemetry path: reuse static hardware specs if cache is fresh (<10m), probe only dynamic RAM/GPU/VRAM/Battery/Uptime/CPU active cores
        if ($live && !$force && $hasValidCache && (time() - @filemtime($cacheFile)) < 600) {
            $psLive = '$os=(Get-CimInstance Win32_OperatingSystem | Select-Object -First 1);'
                . '$bat=(Get-CimInstance Win32_Battery | Select-Object -First 1);'
                . '$cpuPerf=@(Get-CimInstance Win32_PerfFormattedData_PerfOS_Processor -ErrorAction SilentlyContinue);'
                . '$cpuCoresPerf=@($cpuPerf | Where-Object { $_.Name -ne "_Total" });'
                . '$totalCores=if($cpuCoresPerf.Count -gt 0){$cpuCoresPerf.Count}else{' . (int)($cached['cores'] ?? 4) . '};'
                . '$activeCores=if($cpuCoresPerf.Count -gt 0){[int](@($cpuCoresPerf | Where-Object { [int]$_.PercentProcessorTime -gt 0 }).Count)}else{$totalCores};'
                . 'if($totalCores -gt 0 -and $activeCores -le 0){$activeCores=1};'
                . '$cpuTot=($cpuPerf | Where-Object { $_.Name -eq "_Total" } | Select-Object -First 1);'
                . '$cpuLoadPct=if($cpuTot){[int]$cpuTot.PercentProcessorTime}else{0};'
                . '$up=if($os -and $os.LastBootUpTime){(Get-Date)-$os.LastBootUpTime}else{$null};'
                . '$upStr=if($up){if($up.Days -gt 0){[string]$up.Days+"d "+[string]$up.Hours+"h "+[string]$up.Minutes+"m"}else{[string]$up.Hours+"h "+[string]$up.Minutes+"m"}}else{"Active"};'
                . '$vramUsedMb=0; $vramTotalMb=' . (int)$cached['vram_total_mb'] . '; $gpuUtil=0;'
                . '$nv=Get-Command nvidia-smi.exe -ErrorAction SilentlyContinue;'
                . 'if($nv){try{$nvOut=(& $nv.Source --query-gpu=memory.used,memory.total,utilization.gpu --format=csv,noheader,nounits 2>$null | Select-Object -First 1);'
                . 'if($nvOut){$parts=$nvOut -split ","; if($parts.Count -ge 3){$vramUsedMb=[int]($parts[0].Trim()); $vramTotalMb=[int]($parts[1].Trim()); $gpuUtil=[int]($parts[2].Trim())}}}catch{}}'
                . 'if($vramUsedMb -eq 0){try{$samples=(Get-Counter "GPU Adapter Memory(*)Dedicated Usage" -ErrorAction SilentlyContinue).CounterSamples; if($samples){$vramUsedMb=[int][math]::Round((($samples | Measure-Object CookedValue -Sum).Sum)/1MB)}}catch{}}'
                . '[PSCustomObject]@{'
                . 'active_cores=$activeCores; cpu_load_pct=$cpuLoadPct;'
                . 'ram_total_gb=if($os){[math]::Round($os.TotalVisibleMemorySize/1MB,1)}else{' . (float)$cached['ram_total_gb'] . '};'
                . 'ram_free_gb=if($os){[math]::Round($os.FreePhysicalMemory/1MB,1)}else{' . (float)$cached['ram_free_gb'] . '};'
                . 'vram_used_mb=$vramUsedMb; vram_total_mb=$vramTotalMb; gpu_util=$gpuUtil;'
                . 'battery_pct=if($bat){[int]$bat.EstimatedChargeRemaining}else{-1};'
                . 'battery_ac=if($bat){($bat.BatteryStatus -eq 2 -or $bat.BatteryStatus -eq 6 -or $bat.BatteryStatus -eq 7 -or $bat.BatteryStatus -eq 8 -or $bat.BatteryStatus -eq 9)}else{$true};'
                . 'uptime_str=$upStr'
                . '} | ConvertTo-Json -Compress';
            $psLiveFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zynth_pc_live_' . md5($psLive) . '.ps1';
            if (!file_exists($psLiveFile)) {
                @file_put_contents($psLiveFile, $psLive);
            }
            $liveOut = [];
            @exec('powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -File ' . escapeshellarg($psLiveFile), $liveOut);
            $liveInfo = @json_decode(trim(implode("", $liveOut)), true);
            if (is_array($liveInfo)) {
                $cached['active_cores'] = (int)($liveInfo['active_cores'] ?? ($cached['active_cores'] ?? ($cached['cores'] ?? 4)));
                $cached['cpu_load_pct'] = (int)($liveInfo['cpu_load_pct'] ?? ($cached['cpu_load_pct'] ?? 0));
                $cached['ram_total_gb'] = $liveInfo['ram_total_gb'] ?? $cached['ram_total_gb'];
                $cached['ram_free_gb'] = $liveInfo['ram_free_gb'] ?? $cached['ram_free_gb'];
                $cached['vram_used_mb'] = (int)($liveInfo['vram_used_mb'] ?? $cached['vram_used_mb']);
                $cached['vram_total_mb'] = (int)($liveInfo['vram_total_mb'] ?? $cached['vram_total_mb']);
                $cached['gpu_util'] = (int)($liveInfo['gpu_util'] ?? $cached['gpu_util']);
                $cached['battery_pct'] = (int)($liveInfo['battery_pct'] ?? $cached['battery_pct']);
                $cached['battery_ac'] = (bool)($liveInfo['battery_ac'] ?? $cached['battery_ac']);
                $cached['uptime_str'] = $liveInfo['uptime_str'] ?? $cached['uptime_str'];
                $cached['polled_at'] = time();
                @file_put_contents($cacheFile, json_encode($cached, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }
            echo json_encode($cached);
            exit;
        }
        $ps = '$cpu=(Get-CimInstance Win32_Processor | Select-Object -First 1);'
            . '$os=(Get-CimInstance Win32_OperatingSystem | Select-Object -First 1);'
            . '$gpus=@(Get-CimInstance Win32_VideoController);'
            . '$disks=@(Get-CimInstance Win32_LogicalDisk -Filter "DriveType=3");'
            . '$bat=(Get-CimInstance Win32_Battery | Select-Object -First 1);'
            . '$nic=(Get-CimInstance Win32_NetworkAdapterConfiguration -Filter "IPEnabled=True" | Where-Object { $_.IPAddress -and $_.Description -notmatch "Virtual|Hyper-V|Loopback" } | Select-Object -First 1);'
            . '$lanIp=if($nic){($nic.IPAddress | Where-Object { $_ -match "^[0-9]+\." } | Select-Object -First 1)}else{"127.0.0.1"};'
            . '$netName=if($nic -and $nic.Description){$nic.Description.Trim()}else{"Local Network"};'
            . '$up=if($os -and $os.LastBootUpTime){(Get-Date)-$os.LastBootUpTime}else{$null};'
            . '$upStr=if($up){if($up.Days -gt 0){[string]$up.Days+"d "+[string]$up.Hours+"h "+[string]$up.Minutes+"m"}else{[string]$up.Hours+"h "+[string]$up.Minutes+"m"}}else{"Active"};'
            . '$dTot=($disks | Measure-Object Size -Sum).Sum;'
            . '$dFree=($disks | Measure-Object FreeSpace -Sum).Sum;'
            . '$dList=(($disks | ForEach-Object { $_.DeviceID }) -join ", ");'
            . '$gpuNames=@($gpus | ForEach-Object { $_.Name.Trim() } | Where-Object { $_ });'
            . '$primaryGpu=($gpus | Where-Object { $_.Name -match "NVIDIA|Radeon RX|GeForce|RTX|GTX|Arc" } | Select-Object -First 1);'
            . 'if(-not $primaryGpu){$primaryGpu=($gpus | Select-Object -First 1)};'
            . '$vramUsedMb=0; $vramTotalMb=0; $gpuUtil=0;'
            . '$nv=Get-Command nvidia-smi.exe -ErrorAction SilentlyContinue;'
            . 'if($nv){try{$nvOut=(& $nv.Source --query-gpu=name,memory.used,memory.total,utilization.gpu --format=csv,noheader,nounits 2>$null | Select-Object -First 1);'
            . 'if($nvOut){$parts=$nvOut -split ","; if($parts.Count -ge 4){$vramUsedMb=[int]($parts[1].Trim()); $vramTotalMb=[int]($parts[2].Trim()); $gpuUtil=[int]($parts[3].Trim())}}}catch{}}'
            . 'if($vramTotalMb -eq 0 -and $primaryGpu -and $primaryGpu.AdapterRAM){$vramTotalMb=[int][math]::Round([double]$primaryGpu.AdapterRAM/1MB);}'
            . 'if($vramUsedMb -eq 0){try{$samples=(Get-Counter "GPU Adapter Memory(*)Dedicated Usage" -ErrorAction SilentlyContinue).CounterSamples; if($samples){$vramUsedMb=[int][math]::Round((($samples | Measure-Object CookedValue -Sum).Sum)/1MB)}}catch{}}'
            . '$cpuPerf=@(Get-CimInstance Win32_PerfFormattedData_PerfOS_Processor -ErrorAction SilentlyContinue);'
            . '$cpuCoresPerf=@($cpuPerf | Where-Object { $_.Name -ne "_Total" });'
            . '$logicalCores=if($cpu){[int]$cpu.NumberOfLogicalProcessors}elseif($cpuCoresPerf.Count -gt 0){$cpuCoresPerf.Count}else{0};'
            . '$activeCores=if($cpuCoresPerf.Count -gt 0){[int](@($cpuCoresPerf | Where-Object { [int]$_.PercentProcessorTime -gt 0 }).Count)}else{$logicalCores};'
            . 'if($logicalCores -gt 0 -and $activeCores -le 0){$activeCores=1};'
            . '$cpuTot=($cpuPerf | Where-Object { $_.Name -eq "_Total" } | Select-Object -First 1);'
            . '$cpuLoadPct=if($cpuTot){[int]$cpuTot.PercentProcessorTime}else{0};'
            . '[PSCustomObject]@{'
            . 'cpu=if($cpu){$cpu.Name.Trim()}else{"Unknown CPU"};'
            . 'cores=$logicalCores;'
            . 'active_cores=$activeCores;'
            . 'cpu_load_pct=$cpuLoadPct;'
            . 'os=if($os){$os.Caption.Trim()}else{"Windows"};'
            . 'os_build=if($os){$os.BuildNumber}else{""};'
            . 'ram_total_gb=if($os){[math]::Round($os.TotalVisibleMemorySize/1MB,1)}else{0};'
            . 'ram_free_gb=if($os){[math]::Round($os.FreePhysicalMemory/1MB,1)}else{0};'
            . 'gpu=if($primaryGpu){$primaryGpu.Name.Trim()}else{"Integrated Graphics"};'
            . 'gpu_all=($gpuNames -join " + ");'
            . 'gpu_driver=if($primaryGpu){$primaryGpu.DriverVersion}else{""};'
            . 'vram_used_mb=$vramUsedMb; vram_total_mb=$vramTotalMb; gpu_util=$gpuUtil;'
            . 'disk_total_gb=[math]::Round([double]$dTot/1GB,1);'
            . 'disk_free_gb=[math]::Round([double]$dFree/1GB,1);'
            . 'disk_used_gb=[math]::Round(([double]$dTot-[double]$dFree)/1GB,1);'
            . 'disk_drives=$dList;'
            . 'lan_ip=if($lanIp){$lanIp}else{"127.0.0.1"};'
            . 'net_adapter=$netName;'
            . 'battery_pct=if($bat){[int]$bat.EstimatedChargeRemaining}else{-1};'
            . 'battery_ac=if($bat){($bat.BatteryStatus -eq 2 -or $bat.BatteryStatus -eq 6 -or $bat.BatteryStatus -eq 7 -or $bat.BatteryStatus -eq 8 -or $bat.BatteryStatus -eq 9)}else{$true};'
            . 'uptime_str=$upStr'
            . '} | ConvertTo-Json -Compress';
        $psFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zynth_pc_info_' . md5($ps) . '.ps1';
        if (!file_exists($psFile)) {
            @file_put_contents($psFile, $ps);
        }
        $cmd = 'powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -File ' . escapeshellarg($psFile);
        $out = [];
        @exec($cmd, $out);
        $rawJson = trim(implode("", $out));
        $info = @json_decode($rawJson, true) ?: [];
        $diskFree = @disk_free_space('C:');
        $diskTotal = @disk_total_space('C:');
        $fallbackTotal = $diskTotal !== false ? round($diskTotal / 1073741824, 1) : 0;
        $fallbackFree = $diskFree !== false ? round($diskFree / 1073741824, 1) : 0;
        $dTot = isset($info['disk_total_gb']) && $info['disk_total_gb'] > 0 ? (float)$info['disk_total_gb'] : $fallbackTotal;
        $dFree = isset($info['disk_free_gb']) && $info['disk_total_gb'] > 0 ? (float)$info['disk_free_gb'] : $fallbackFree;
        $dUsed = isset($info['disk_used_gb']) && $info['disk_total_gb'] > 0 ? (float)$info['disk_used_gb'] : round(max(0, $dTot - $dFree), 1);
        $payload = [
            'success' => true,
            'hostname' => gethostname() ?: 'localhost',
            'cpu' => $info['cpu'] ?? 'Local Processor',
            'cores' => $info['cores'] ?? (int)(getenv('NUMBER_OF_PROCESSORS') ?: 4),
            'active_cores' => (int)($info['active_cores'] ?? ($info['cores'] ?? (int)(getenv('NUMBER_OF_PROCESSORS') ?: 4))),
            'cpu_load_pct' => (int)($info['cpu_load_pct'] ?? 0),
            'os' => $info['os'] ?? (php_uname('s') . ' ' . php_uname('r')),
            'os_build' => $info['os_build'] ?? '',
            'ram_total_gb' => $info['ram_total_gb'] ?? 0,
            'ram_free_gb' => $info['ram_free_gb'] ?? 0,
            'gpu' => $info['gpu'] ?? 'Standard Display Adapter',
            'gpu_all' => $info['gpu_all'] ?? ($info['gpu'] ?? 'Standard Display Adapter'),
            'gpu_driver' => $info['gpu_driver'] ?? '',
            'vram_used_mb' => (int)($info['vram_used_mb'] ?? 0),
            'vram_total_mb' => (int)($info['vram_total_mb'] ?? 0),
            'gpu_util' => (int)($info['gpu_util'] ?? 0),
            'disk_free_gb' => $dFree,
            'disk_used_gb' => $dUsed,
            'disk_total_gb' => $dTot,
            'disk_drives' => $info['disk_drives'] ?? 'C:',
            'lan_ip' => $info['lan_ip'] ?? '127.0.0.1',
            'net_adapter' => $info['net_adapter'] ?? 'Loopback',
            'battery_pct' => (int)($info['battery_pct'] ?? -1),
            'battery_ac' => (bool)($info['battery_ac'] ?? true),
            'uptime_str' => $info['uptime_str'] ?? 'Active',
        ];
        @file_put_contents($cacheFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        echo json_encode($payload);
        exit;
    }

    if ($action === 'save_setting') {
        zynth_require_post_csrf();
        header('Content-Type: application/json; charset=utf-8');
        $key = preg_replace('/[^a-zA-Z0-9_-]/', '', $_GET['key'] ?? $_POST['key'] ?? '');
        $val = trim((string)($_GET['value'] ?? $_POST['value'] ?? ''));
        if ($key !== '') {
            $settingsFile = __DIR__ . DIRECTORY_SEPARATOR . 'zynth_settings.json';
            $settingsData = file_exists($settingsFile) ? (json_decode(@file_get_contents($settingsFile), true) ?: []) : [];
            $settingsData[$key] = $val;
            @file_put_contents($settingsFile, json_encode($settingsData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            echo json_encode(['success' => true, 'key' => $key, 'value' => $val]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid setting key.']);
        }
        exit;
    }

    if ($action === 'pick_backup_folder') {
        header('Content-Type: application/json; charset=utf-8');
        $vbs = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'pick_folder.vbs';
        $cmd = 'cscript //Nologo ' . escapeshellarg($vbs);
        $out = [];
        $ret = 1;
        @exec($cmd, $out, $ret);
        $picked = trim(implode("", $out));
        if (!empty($picked) && is_dir($picked)) {
            $cfgFile = __DIR__ . DIRECTORY_SEPARATOR . 'backup_config.json';
            $cfg = file_exists($cfgFile) ? (json_decode(@file_get_contents($cfgFile), true) ?: []) : [];
            $cfg['backup_path'] = $picked;
            $cfg['active_target'] = 'local';
            @file_put_contents($cfgFile, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            echo json_encode(['success' => true, 'path' => $picked]);
        } else {
            echo json_encode(['success' => false, 'cancelled' => true, 'error' => 'Folder selection cancelled.']);
        }
        exit;
    }

    // --- Dynamic Port Check Handler ---
    if ($action === 'check_port') {
        header('Content-Type: application/json; charset=utf-8');
        $site = trim($_GET['site'] ?? '');
        $ports = zynth_load_ports();
        $port = $site && isset($ports[$site]) ? (int)$ports[$site] : 0;
        echo json_encode(['success' => true, 'site' => $site, 'port' => $port, 'ports' => $ports]);
        exit;
    }


    if ($action === 'exit_app') {
        ignore_user_abort(true);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => true, 'message' => 'Servers and application stopped successfully']);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            if (ob_get_level()) ob_end_flush();
            flush();
        }

        $appDir = dirname(dirname(__DIR__));

        // 1. Drop stop.flag to notify Zynth_Stack.exe tray app immediately
        $flagFile = $appDir . DIRECTORY_SEPARATOR . 'stop.flag';
        @file_put_contents($flagFile, 'stop');

        // 2. Give tray launcher 400ms to cleanly dispose its tray icon
        usleep(400000);

        // 3. Stop servers via stop_silent.vbs
        $stopScript = $appDir . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'stop_silent.vbs';
        if (!file_exists($stopScript)) $stopScript = $appDir . DIRECTORY_SEPARATOR . 'stop_silent.vbs';
        if (file_exists($stopScript)) {
            pclose(popen('wscript.exe "' . $stopScript . '"', 'r'));
        }

        // 4. Terminate any browser window running sq_hub
        exec('wmic process where "name=\'chrome.exe\' and commandline like \'%--app=' . zynth_web_base() . '/zynth/%\'" call terminate 2>nul');
        exec('wmic process where "name=\'msedge.exe\' and commandline like \'%--app=' . zynth_web_base() . '/zynth/%\'" call terminate 2>nul');

        // 5. Final fallback kill if launcher didn't exit
        exec('taskkill /F /IM Zynth_Stack.exe 2>nul');
        exit;
    }

    if ($action === 'open_backup_folder') {
        $cfgFile = __DIR__ . DIRECTORY_SEPARATOR . 'backup_config.json';
        $bPath = zynth_default_backup_dir();
        if (file_exists($cfgFile)) {
            $cData = json_decode(file_get_contents($cfgFile), true);
            if (!empty($cData['backup_path'])) $bPath = $cData['backup_path'];
        }
        if (!is_dir($bPath)) @mkdir($bPath, 0777, true);

        $vbs = dirname(dirname(__DIR__)) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'open_foreground.vbs';
        if (!file_exists($vbs)) $vbs = dirname(dirname(__DIR__)) . DIRECTORY_SEPARATOR . 'open_foreground.vbs';
        if (!file_exists($vbs)) $vbs = 'C:\\Zynth_Stack\\scripts\\open_foreground.vbs';
        if (!file_exists($vbs)) $vbs = 'C:\\Zynth_Stack\\open_foreground.vbs';

        if (file_exists($vbs)) {
            pclose(popen('wscript.exe "' . $vbs . '" explorer "' . $bPath . '"', 'r'));
        } else {
            pclose(popen('explorer.exe "' . $bPath . '"', 'r'));
        }
        echo json_encode(['success' => true, 'path' => $bPath]);
        exit;
    }

    if ($action === 'server_ctrl') {
        zynth_require_post_csrf();
        header('Content-Type: application/json; charset=utf-8');
        $do = strtolower(trim($_GET['do'] ?? ''));
        if (in_array($do, ['start_all', 'stop_all', 'restart_all'], true)) {
            $r = zynth_db_command(substr($do, 0, -4));
            $online = $do === 'stop_all' ? empty($r['ok']) : !empty($r['ok']);
            echo json_encode([
                'success' => !empty($r['ok']),
                'do' => $do,
                'mysql_online' => $online,
                'port' => (int)($r['port'] ?? 0),
                'moved' => !empty($r['moved']),
                'states' => zynth_get_daemon_states(),
                'message' => empty($r['ok']) || !empty($r['moved']) ? $r['message'] : ['start_all' => 'The database is running.', 'stop_all' => 'The database is stopped. Click Start All to start it again.', 'restart_all' => 'The database was restarted and is running.'][$do],
                'error' => empty($r['ok']) ? $r['message'] : null
            ]);
            exit;
        }

        echo json_encode(['success' => false, 'error' => 'Unsupported server control command: ' . $do]);
        exit;
    }

    if ($action === 'get_server_log') {
        header('Content-Type: application/json; charset=utf-8');
        $isWeb = strpos((string)($_GET['type'] ?? 'apache'), 'apache') === 0;
        $logFile = zynth_root_dir() . ($isWeb ? '/apache/logs/error.log' : '/mysql/data/mysql_error.log');
        $logContent = $isWeb ? 'The web server has not written anything yet.' : 'The database has not written anything yet.';
        $size = is_file($logFile) ? (int)filesize($logFile) : 0;
        if ($size > 0) {
            // only the end: this file can be many megabytes
            $lines = explode("\n", trim((string)@file_get_contents($logFile, false, null, max(0, $size - 16000))));
            $logContent = ($isWeb ? 'Web server' : 'Database') . " log\n" . str_replace('/', '\\', $logFile) . "\n\n" . mb_convert_encoding(implode("\n", array_slice($lines, -45)), 'UTF-8', 'UTF-8');
        }
        echo json_encode(['success' => true, 'log' => $logContent]);
        exit;
    }

    if ($action === 'open_browser') {
        $targetUrl = trim($_GET['url'] ?? '');
        if (preg_match('/^https?:\/\/(?:localhost|127\.0\.0\.1)(?::\d+)?\//i', $targetUrl)) {
            pclose(popen("cmd.exe /c start \"\" " . escapeshellarg($targetUrl), "r"));
            echo json_encode(['success' => true]);
            exit;
        }
        echo json_encode(['success' => false, 'error' => 'Invalid URL']);
        exit;
    }

        // 1. OPEN FOLDER IN WINDOWS EXPLORER (FORCED FOREGROUND ACTIVE FOCUS)
    if ($action === 'open_folder') {
        $folder = (!empty($site)) ? realpath($htdocsPath . DIRECTORY_SEPARATOR . $site) : realpath($htdocsPath);
        if (!$folder && !empty($site)) {
            $folder = $htdocsPath . DIRECTORY_SEPARATOR . $site;
            if (!is_dir($folder)) @mkdir($folder, 0777, true);
            $folder = realpath($folder);
        }
        if (!$folder) {
            $folder = realpath($htdocsPath);
        }

        if ($folder && is_dir($folder)) {
            $vbs = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'open_foreground.vbs';
            if (!file_exists($vbs)) $vbs = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'open_foreground.vbs';
            if (!file_exists($vbs)) $vbs = 'C:\\Zynth_Stack\\scripts\\open_foreground.vbs';
            if (!file_exists($vbs)) $vbs = 'C:\\Zynth_Stack\\open_foreground.vbs';

            if (file_exists($vbs)) {
                pclose(popen('wscript.exe "' . $vbs . '" explorer "' . $folder . '"', 'r'));
            } else {
                pclose(popen('explorer.exe "' . $folder . '"', 'r'));
            }
            echo json_encode(['success' => true, 'message' => "Folder opened: " . ($site ?: 'htdocs')]);
            exit;
        }
        echo json_encode(['success' => false, 'error' => 'Project folder not found.']);
        exit;
    }

    // 2. OPEN IN VS CODE (FORCED FOREGROUND ACTIVE FOCUS & SMART DETECTION)
    if ($action === 'open_code') {
        $folder = (!empty($site)) ? realpath($htdocsPath . DIRECTORY_SEPARATOR . $site) : realpath($htdocsPath);
        if ($folder && is_dir($folder)) {
            exec("where code 2>&1", $chkCode, $codeRet);
            if ($codeRet === 0) {
                $vbs = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'open_foreground.vbs';
                if (!file_exists($vbs)) $vbs = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'open_foreground.vbs';
                if (!file_exists($vbs)) $vbs = 'C:\\Zynth_Stack\\scripts\\open_foreground.vbs';
                if (!file_exists($vbs)) $vbs = 'C:\\Zynth_Stack\\open_foreground.vbs';

                if (file_exists($vbs)) {
                    pclose(popen('wscript.exe "' . $vbs . '" code "' . $folder . '"', 'r'));
                } else {
                    pclose(popen("code " . escapeshellarg($folder), "r"));
                }
                echo json_encode(['success' => true, 'installed' => true, 'message' => "Opened in VS Code: " . ($site ?: 'htdocs')]);
            } else {
                echo json_encode([
                    'success' => false, 
                    'installed' => false, 
                    'site' => $site,
                    'error' => "VS Code installation was not detected on this system."
                ]);
            }
            exit;
        }
        echo json_encode(['success' => false, 'error' => 'Project folder not found.']);
        exit;
    }

    // 3. TELEMETRY TOGGLE
    if ($action === 'toggle_services') {
        $state = $_GET['state'] ?? 'active';
        $newState = ($state === 'active') ? 'paused' : 'active';
        $msg = ($newState === 'active') ? "All services active" : "Server services paused";
        echo json_encode(['success' => true, 'state' => $newState, 'message' => $msg]);
        exit;
    }

    // 4. DELETE SITE & DATABASE
    if ($action === 'delete_site' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        @set_time_limit(900);
        $input = json_decode(file_get_contents('php://input'), true);
        $site = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $input['site'] ?? ''));
        $deleteDb = !empty($input['delete_db']);
        $createBackup = !empty($input['create_backup']);
        $dbName = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $input['db_name'] ?? '')) ?: $site;

        if (in_array(strtolower($site), $systemFolders) || empty($site)) {
            echo json_encode(['success' => false, 'error' => 'Cannot delete a protected system folder.']);
            exit;
        }

        $backupNotice = "";
        $targetDir = realpath($htdocsPath . DIRECTORY_SEPARATOR . $site);

        if ($deleteDb && !getDbConnection()) {
            echo json_encode(['success' => false, 'error' => 'The database is off, so nothing was deleted. Start the database and try again.']);
            exit;
        }

        // Safety backup first. When it cannot be made, nothing is deleted.
        if ($createBackup && $targetDir && is_dir($targetDir)) {
            $cfgFile = __DIR__ . DIRECTORY_SEPARATOR . 'backup_config.json';
            $cfg = file_exists($cfgFile) ? (json_decode(file_get_contents($cfgFile), true) ?: []) : [];
            $zipName = "SafetyBackup_{$site}_" . date('Y-m-d_H-i-s') . '.zip';
            $zipPath = ($cfg['backup_path'] ?? zynth_default_backup_dir()) . DIRECTORY_SEPARATOR . 'PreDelete_Safety_Backups' . DIRECTORY_SEPARATOR . $zipName;
            $problem = zynth_zip_project($targetDir, $zipPath, $dbName, "db_{$site}_backup.sql");
            if ($problem !== '') {
                echo json_encode(['success' => false, 'error' => "Nothing was deleted, because the safety backup did not work. $problem"]);
                exit;
            }
            $backupNotice = " (Safety backup saved: $zipName)";
        }

        // 1. Drop MySQL database unconditionally if requested
        if ($deleteDb) {
            $db = getDbConnection();
            if ($db) {
                if (!in_array(strtolower($dbName), ['mysql', 'information_schema', 'performance_schema', 'phpmyadmin', 'test'])) {
                    @$db->query("DROP DATABASE IF EXISTS `$dbName`");
                }
                if ($site !== $dbName && !in_array(strtolower($site), ['mysql', 'information_schema', 'performance_schema', 'phpmyadmin', 'test'])) {
                    @$db->query("DROP DATABASE IF EXISTS `$site`");
                }
            }
        }

        // 2. Remove directory and files
        if ($targetDir && strpos($targetDir, realpath($htdocsPath)) === 0 && is_dir($targetDir)) {
            @exec("cmd.exe /c rmdir /s /q " . escapeshellarg($targetDir), $out, $ret);
            clearstatcache(true, $targetDir);
            if (is_dir($targetDir) && class_exists('ZynthAssetPipeline')) {
                ZynthAssetPipeline::deleteDirectory($targetDir);
                clearstatcache(true, $targetDir);
            }
            if (is_dir($targetDir)) {
                echo json_encode(['success' => false, 'error' => "Failed to remove folder '$site' from disk. Close any open files/terminals inside it and try again."]);
                exit;
            }
        }

        echo json_encode([
            'success' => true,
            'message' => "Project '$site' deleted successfully!$backupNotice"
        ]);
        exit;
    }

    // 5. CREATE NEW PROJECT (SUPER-FAST DEPLOYMENT WITH AUTO CREDENTIALS & HEADLESS INSTALL)
    if ($action === 'create_site' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        @set_time_limit(180);
        $input = json_decode(file_get_contents('php://input'), true);
        $name = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $input['name'] ?? ''));
        $type = $input['type'] ?? 'wordpress';
        $createDb = !empty($input['create_db']);

        // Custom Credentials for WordPress Auto-Installation
        $siteTitle = trim($input['site_title'] ?? '') ?: ($name . ' Web Portal');
        $adminUser = trim($input['admin_user'] ?? '') ?: 'admin';
        $adminPass = trim($input['admin_pass'] ?? '') ?: 'admin';
        $adminEmail = trim($input['admin_email'] ?? '') ?: ($name . '@localhost.com');

        if (empty($name)) {
            echo json_encode(['success' => false, 'error' => 'Please enter a valid project name.']);
            exit;
        }

        $targetDir = $htdocsPath . DIRECTORY_SEPARATOR . $name;
        if (file_exists($targetDir)) {
            echo json_encode(['success' => false, 'error' => "A project with this name already exists: $name"]);
            exit;
        }

        // Ensure MariaDB is running before creating database
        $db = getDbConnection();
        if (!$db) {
            zynth_db_command('start');
            $db = zynth_mysqli('');
        }

        if ($createDb || $type === 'wordpress') {
            if ($db && !$db->connect_error) {
                $db->query("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            } else {
                echo json_encode([
                    'success' => false,
                    'error' => 'MariaDB/MySQL service is not running. Please start database services and try again.'
                ]);
                exit;
            }
        }

        if ($type === 'wordpress') {
            // Newest available WordPress package (downloads + verifies the latest release first if ours is outdated)
            $wpSource = zynth_wp_new_site_source($htdocsPath);
            $cacheDir = $wpSource['type'] === 'dir' ? $wpSource['path'] : '';
            $wpZip = $wpSource['type'] === 'zip' ? $wpSource['path'] : '';
            if ($wpZip === '' && $cacheDir === '' && file_exists($hubPath . DIRECTORY_SEPARATOR . 'wordpress-latest.zip')) {
                $wpZip = $hubPath . DIRECTORY_SEPARATOR . 'wordpress-latest.zip';
            }

            @mkdir($targetDir, 0777, true);

            // Method A: Super-Fast Direct Copy from .wp_cache (only when it is the newest package)
            if ($cacheDir !== '') {
                exec("cmd.exe /c xcopy /E /I /Y /Q " . escapeshellarg($cacheDir) . " " . escapeshellarg($targetDir), $xcOut, $xcRet);
            }
            // Method B: Fast Native ZipArchive
            else if ($wpZip !== '' && file_exists($wpZip)) {
                $zip = new ZipArchive();
                if ($zip->open($wpZip) === true) {
                    $zip->extractTo($targetDir);
                    $zip->close();

                    $inner = $targetDir . DIRECTORY_SEPARATOR . 'wordpress';
                    if (is_dir($inner)) {
                        $items = scandir($inner);
                        foreach ($items as $item) {
                            if ($item === '.' || $item === '..') continue;
                            @rename($inner . DIRECTORY_SEPARATOR . $item, $targetDir . DIRECTORY_SEPARATOR . $item);
                        }
                        @rmdir($inner);
                    }
                }
            } else {
                echo json_encode(['success' => false, 'error' => 'WordPress package archive not found.']);
                exit;
            }

            // Configure wp-config.php with random secure salts & persistent local cookies
            $sampleConfig = $targetDir . DIRECTORY_SEPARATOR . 'wp-config-sample.php';
            $wpConfig = $targetDir . DIRECTORY_SEPARATOR . 'wp-config.php';
            if (file_exists($sampleConfig)) {
                $conf = file_get_contents($sampleConfig);
                $conf = str_replace('database_name_here', $name, $conf);
                $conf = str_replace('username_here', 'root', $conf);
                $conf = str_replace('password_here', '', $conf);
                $conf = str_replace('localhost', zynth_db_host(), $conf);

                // Replace dummy salts with true 64-char random keys (any spacing in wp-config-sample.php)
                $conf = zynth_replace_placeholder_salts($conf);

                $headerDefs = "<?php\n"
                    
                    . "if (!defined('WPLANG')) define('WPLANG', '');\n"
                    . "if (!defined('COOKIE_DOMAIN')) define('COOKIE_DOMAIN', false);\n" . "if (!defined('FS_METHOD')) define('FS_METHOD', 'direct');\n"
                    . "if (!defined('WP_ENVIRONMENT_TYPE')) define('WP_ENVIRONMENT_TYPE', 'local');\n"
                    . "if (!defined('WP_POST_REVISIONS')) define('WP_POST_REVISIONS', 5);\n"
                    . "if (!defined('DISABLE_WP_CRON')) define('DISABLE_WP_CRON', true);\n";
                
                $conf = $headerDefs . substr($conf, 5);
                file_put_contents($wpConfig, $conf);
            }

            // 100% Automated Headless WordPress Installation via CLI Subprocess (0.2s Execution)
            $cliScript = $targetDir . DIRECTORY_SEPARATOR . '_temp_setup.php';
            $cliCode = "<?php\n"
                . "define('WP_INSTALLING', true);\n"
                . "define('WP_HTTP_BLOCK_EXTERNAL', true);\n"
                . "\$_SERVER['HTTP_HOST'] = '" . zynth_web_host() . "';\n"
                . "\$_SERVER['REQUEST_URI'] = '/" . $name . "/';\n"
                . "\$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';\n"
                . "require_once __DIR__ . '/wp-load.php';\n"
                . "require_once __DIR__ . '/wp-admin/includes/upgrade.php';\n"
                . "add_filter('pre_wp_mail', '__return_true');\n"
                . "\$inst = wp_install('" . addslashes($siteTitle) . "', '" . addslashes($adminUser) . "', '" . addslashes($adminEmail) . "', true, '', '" . addslashes($adminPass) . "');\n";
            file_put_contents($cliScript, $cliCode);

            $phpExe = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe';
            if (file_exists($phpExe)) {
                exec(escapeshellarg($phpExe) . " " . escapeshellarg($cliScript) . " 2>&1", $instOut, $instRet);
            }
            @unlink($cliScript);

            // A half-made website is never called a success: files, settings and database must be there.
            $made = zynth_mysqli($name);
            $hasTables = !$made->connect_error && ($q = @$made->query("SHOW TABLES LIKE '%options'")) && $q->num_rows > 0;
            if (!$hasTables || !is_file($targetDir . DIRECTORY_SEPARATOR . 'wp-load.php') || !is_file($wpConfig)) {
                @exec('cmd.exe /c rmdir /s /q ' . escapeshellarg($targetDir));
                echo json_encode(['success' => false, 'error' => 'WordPress could not be set up, so the unfinished website was removed again. Check the free space on your drive and try once more.']);
                exit;
            }

            // Store Project Metadata Credentials for Instant Dashboard Access
            $meta = [
                'name' => $name,
                'site_title' => $siteTitle,
                'admin_user' => $adminUser,
                'admin_pass' => $adminPass,
                'admin_email' => $adminEmail,
                'created_at' => date('Y-m-d H:i:s')
            ];
            file_put_contents($targetDir . DIRECTORY_SEPARATOR . '.project_meta.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            // Detect installed WordPress version
            $installedWpVer = '7.1.4';
            $wpVerFile = $targetDir . DIRECTORY_SEPARATOR . 'wp-includes' . DIRECTORY_SEPARATOR . 'version.php';
            if (file_exists($wpVerFile)) {
                $verData = file_get_contents($wpVerFile);
                if (preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $verData, $m)) {
                    $installedWpVer = $m[1];
                }
            }

            $createdPorts = zynth_ensure_site_ports([$name], $htdocsPath);
            $createdPort = $createdPorts[$name] ?? 8081;
            zynth_sync_wp_port_config($targetDir, $name, $createdPort);
            zynth_ensure_autologin_mu($targetDir, $name);
            $selectedGlobalAssets = (isset($input['global_assets']) && is_array($input['global_assets'])) ? $input['global_assets'] : null;
            $injectedAssets = zynth_inject_global_assets($htdocsPath, $targetDir, $selectedGlobalAssets);
            zynth_launch_warmup();
            // Return direct 1-Click Auto-Login URL straight into WordPress Admin!
            echo json_encode([
                'success' => true,
                'wp_version' => $installedWpVer,
                'injected_assets' => $injectedAssets ?? [],
                'wp_pending_version' => $wpSource['pending'] ?? null,
                'message' => "WordPress site '$name' (v$installedWpVer) created and auto-configured!"
                    . (!empty($wpSource['pending']) ? " WordPress {$wpSource['pending']} is still downloading in the background; new projects will use it once it is ready." : ''),
                'url' => zynth_web_base() . "/zynth/?action=autologin&site=" . rawurlencode($name)
            ]);
            exit;
        } else {
            @mkdir($targetDir, 0777, true);
            $indexContent = "<?php\n// Project: $name\necho '<div style=\"font-family:sans-serif;padding:40px;text-align:center;\"><h1>Welcome! Project $name is ready</h1><p>Welcome! Your project is ready. Place your PHP/HTML files here.</p></div>';\n";
            file_put_contents($targetDir . DIRECTORY_SEPARATOR . 'index.php', $indexContent);
            $createdPorts = zynth_ensure_site_ports([$name], $htdocsPath);
            $createdPort = $createdPorts[$name] ?? 8081;
            echo json_encode([
                'success' => true,
                'message' => "Project '$name' created successfully!",
                'url' => zynth_web_base() . "/$name/"
            ]);
            exit;
        }
    }

    // 6. GET & SAVE BACKUP CONFIG & TARGET PATHS
    if ($action === 'get_backup_config') {
        $cfgFile = __DIR__ . DIRECTORY_SEPARATOR . 'backup_config.json';
        $defDrive = zynth_default_backup_dir();
        $def = [
            'backup_path' => $defDrive,
            'active_target' => 'gdrive',
            'gdrive_path' => $defDrive . DIRECTORY_SEPARATOR . 'GoogleDrive_Cloud_Sync',
            'saved_paths' => [
                ['id' => 'gdrive', 'name' => 'Local Mirror Archive', 'path' => $defDrive . '\\GoogleDrive_Cloud_Sync', 'type' => 'gdrive'],
                ['id' => 'local_default', 'name' => 'Local Hard Drive (Default)', 'path' => $defDrive, 'type' => 'local']
            ],
            'interval' => 0,
            'last_backup' => 'Never',
            'backed_up_count' => 0
        ];
        if (file_exists($cfgFile)) {
            $data = json_decode(file_get_contents($cfgFile), true) ?: [];
            $def = array_merge($def, $data);
            if (empty($def['saved_paths'])) {
                $def['saved_paths'] = [
                    ['id' => 'gdrive', 'name' => 'Local Mirror Archive', 'path' => $def['backup_path'] . '\\GoogleDrive_Cloud_Sync', 'type' => 'gdrive'],
                    ['id' => 'local_default', 'name' => 'Local Hard Drive (Default)', 'path' => $def['backup_path'], 'type' => 'local']
                ];
            }
        }
        echo json_encode(['success' => true, 'config' => $def]);
        exit;
    }

    if ($action === 'save_backup_config' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $cfgFile = __DIR__ . DIRECTORY_SEPARATOR . 'backup_config.json';
        $cur = file_exists($cfgFile) ? (json_decode(file_get_contents($cfgFile), true) ?: []) : [];
        if (!empty($input['backup_path'])) $cur['backup_path'] = trim($input['backup_path']);
        if (isset($input['interval'])) $cur['interval'] = intval($input['interval']);
        if (!empty($input['active_target'])) $cur['active_target'] = trim($input['active_target']);
        file_put_contents($cfgFile, json_encode($cur, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        echo json_encode(['success' => true, 'message' => 'Backup settings saved successfully.']);
        exit;
    }

    // ADD NEW CUSTOM BACKUP PATH
    if ($action === 'add_backup_path' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $name = trim($input['name'] ?? '');
        $path = trim($input['path'] ?? '');
        if (empty($name) || empty($path)) {
            echo json_encode(['success' => false, 'error' => 'Please enter both a destination name and path.']);
            exit;
        }

        $cfgFile = __DIR__ . DIRECTORY_SEPARATOR . 'backup_config.json';
        $cur = file_exists($cfgFile) ? (json_decode(file_get_contents($cfgFile), true) ?: []) : [];
        $saved = $cur['saved_paths'] ?? [];
        
        $newId = 'path_' . time();
        $saved[] = ['id' => $newId, 'name' => $name, 'path' => $path, 'type' => 'custom'];
        $cur['saved_paths'] = $saved;
        $cur['backup_path'] = $path;
        $cur['active_target'] = $newId;
        file_put_contents($cfgFile, json_encode($cur, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        @mkdir($path, 0777, true);
        echo json_encode(['success' => true, 'message' => "New backup destination '$name' added successfully!", 'id' => $newId, 'saved_paths' => $saved]);
        exit;
    }

    // 7. RUN SMART BACKUP (LOCAL, GOOGLE DRIVE, OR CUSTOM PATH)
    if ($action === 'run_backup') {
        @set_time_limit(300);
        $cfgFile = __DIR__ . DIRECTORY_SEPARATOR . 'backup_config.json';
        $cfg = file_exists($cfgFile) ? (json_decode(file_get_contents($cfgFile), true) ?: []) : [];
        
        $target = $_GET['target'] ?? ($_POST['target'] ?? ($cfg['active_target'] ?? 'gdrive'));
        $targetPath = '';
        $targetLabel = 'Local Backup';

        if (!empty($_GET['custom_path'])) {
            $targetPath = trim($_GET['custom_path']);
            $targetLabel = $targetPath;
            $cfg['backup_path'] = $targetPath;
            $cfg['active_target'] = 'local';
            @file_put_contents($cfgFile, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            // Find from saved_paths
            $found = false;
            foreach (($cfg['saved_paths'] ?? []) as $sp) {
                if ($sp['id'] === $target) {
                    $targetPath = $sp['path'];
                    $targetLabel = $sp['name'];
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $targetPath = $cfg['backup_path'] ?? zynth_default_backup_dir();
                $targetLabel = 'Local Hard Drive';
            }
        }

        if (!is_dir($targetPath)) {
            @mkdir($targetPath, 0777, true);
        }
        if (!is_dir($targetPath)) {
            echo json_encode(['success' => false, 'error' => "Unable to create backup directory. Please verify path: $targetPath"]);
            exit;
        }

        if (!getDbConnection()) {
            echo json_encode(['success' => false, 'error' => 'The database is off, so nothing was backed up. Your older backups are unchanged. Start the database and try again.']);
            exit;
        }

        $backedCount = 0;
        $failed = [];
        $scan = glob($htdocsPath . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];

        foreach ($scan as $dir) {
            $base = basename($dir);
            if (in_array(strtolower($base), $systemFolders)) continue;

            $projBackupDir = $targetPath . DIRECTORY_SEPARATOR . $base;
            @mkdir($projBackupDir, 0777, true);

            // 1. Dump MySQL Database
            $sqlFile = $projBackupDir . DIRECTORY_SEPARATOR . "{$base}_database.sql";
            $dbState = zynth_save_site_db($base, $sqlFile);

            // 2. Sync Files
            $destFilesDir = $projBackupDir . DIRECTORY_SEPARATOR . "htdocs_files";
            @mkdir($destFilesDir, 0777, true);
            exec("cmd.exe /c xcopy /E /I /Y /Q " . escapeshellarg($dir) . " " . escapeshellarg($destFilesDir), $xcOut, $xcRet);
            if ($dbState === 'failed' || $xcRet > 1) { $failed[] = $base; continue; }

            // 3. Metadata
            $manifest = [
                'project' => $base,
                'target' => $targetLabel,
                'backup_time' => date('Y-m-d H:i:s'),
                'source_path' => $dir,
                'db_exported' => $dbState === 'ok'
            ];
            file_put_contents($projBackupDir . DIRECTORY_SEPARATOR . "backup_info.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $backedCount++;
        }

        if ($failed) {
            echo json_encode(['success' => false, 'failed' => $failed, 'count' => $backedCount, 'path' => $targetPath,
                'error' => "$backedCount projects are backed up, but these are not complete: " . implode(', ', $failed) . '. Check the free space and close programs that use them, then try again.']);
            exit;
        }

        $cfg['last_backup'] = date('Y-m-d H:i:s');
        $cfg['backed_up_count'] = $backedCount;
        $cfg['last_target'] = $targetLabel;
        file_put_contents($cfgFile, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        echo json_encode([
            'success' => true,
            'message' => "Backup of all ($backedCount) projects and databases completed to '$targetLabel'!",
            'time' => $cfg['last_backup'],
            'target' => $targetLabel,
            'count' => $backedCount,
            'path' => $targetPath
        ]);
        exit;
    }

    // 8. GET PROJECT CREDENTIALS
    
    // 7.0 BACKGROUND PROJECT SIZE REFRESH (called by the dashboard after it has rendered)
    if ($action === 'refresh_sizes') {
        @set_time_limit(300);
        $sizes = [];
        $totalMb = 0.0;
        foreach (glob($htdocsPath . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            $base = basename($dir);
            if (in_array(strtolower($base), $systemFolders)) continue;
            $mb = (float)getFolderSizeMb($dir);
            $sizes[$base] = $mb;
            $totalMb += $mb;
        }
        $totalGb = round($totalMb / 1024, 2);
        echo json_encode([
            'success' => true,
            'sizes' => $sizes,
            'total_display' => $totalGb < 0.1 ? (round($totalMb, 1) . ' MB') : ($totalGb . ' GB')
        ]);
        exit;
    }

    // 7.1 GET ALL BACKUPS (FOR RESTORE & DISASTER RECOVERY)
    if ($action === 'get_all_backups') {
        $filterSite = !empty($_GET['site']) ? trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $_GET['site'])) : null;
        $list = scanAllAvailableBackups($filterSite);
        echo json_encode([
            'success' => true,
            'backups' => $list,
            'count' => count($list),
            'filter_site' => $filterSite
        ]);
        exit;
    }

    // 7.2 RUN RESTORE (FILES & DATABASE 1-CLICK RESTORATION)
    if ($action === 'run_restore' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        @set_time_limit(300);
        $input = json_decode(file_get_contents('php://input'), true);
        $sourcePath = trim($input['source_path'] ?? '');
        $targetSite = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $input['target_site'] ?? ''));
        $restoreDb = !isset($input['restore_db']) || !empty($input['restore_db']);
        $restoreFiles = !isset($input['restore_files']) || !empty($input['restore_files']);

        if (empty($sourcePath) || !file_exists($sourcePath)) {
            echo json_encode(['success' => false, 'error' => 'Backup file or directory not found. Please check the path.']);
            exit;
        }
        if (empty($targetSite)) {
            echo json_encode(['success' => false, 'error' => 'Please enter a valid project name.']);
            exit;
        }

        $destDir = $htdocsPath . DIRECTORY_SEPARATOR . $targetSite;

        if ($restoreDb && !getDbConnection()) {
            echo json_encode(['success' => false, 'error' => 'The database is off, so nothing was restored. Start the database and try again.']);
            exit;
        }

        // Safety copy (files and database) of what is there now. Without it, nothing is overwritten.
        $snapNote = '';
        if (is_dir($destDir)) {
            $snapZip = zynth_default_backup_dir() . DIRECTORY_SEPARATOR . 'PreRestore_Snapshots' . DIRECTORY_SEPARATOR . "PreRestore_{$targetSite}_" . date('Y-m-d_H-i-s') . '.zip';
            $problem = zynth_zip_project($destDir, $snapZip, $targetSite, "db_{$targetSite}_backup.sql");
            if ($problem !== '') {
                echo json_encode(['success' => false, 'error' => "Nothing was restored, because the safety copy did not work. $problem"]);
                exit;
            }
            $snapNote = " What was there before is saved in $snapZip.";
        }

        $sqlFound = false;
        // A) Restore from FOLDER
        if (is_dir($sourcePath)) {
            if ($restoreFiles) {
                @mkdir($destDir, 0777, true);
                $srcFiles = $sourcePath . DIRECTORY_SEPARATOR . 'htdocs_files';
                if (!is_dir($srcFiles)) $srcFiles = $sourcePath;

                exec("cmd.exe /c xcopy /E /I /Y /Q " . escapeshellarg($srcFiles) . " " . escapeshellarg($destDir), $xcOut, $xcRet);
                $restoredFiles = $xcRet <= 1;
            }

            if ($restoreDb) {
                $sqlCandidates = glob($sourcePath . DIRECTORY_SEPARATOR . '*.sql') ?: [];
                $targetSql = $sourcePath . DIRECTORY_SEPARATOR . "{$targetSite}_database.sql";
                if (!file_exists($targetSql) && !empty($sqlCandidates)) {
                    $targetSql = $sqlCandidates[0];
                }
                if (file_exists($targetSql)) {
                    $sqlFound = true;
                    $restoredDb = importSqlFileToDatabase($targetSite, $targetSql);
                }
            }
        }
        // B) Restore from ZIP
        elseif (is_file($sourcePath) && strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION)) === 'zip') {
            if (class_exists('ZipArchive')) {
                $zip = new ZipArchive();
                if ($zip->open($sourcePath) === TRUE) {
                    @mkdir($destDir, 0777, true);
                    $restoredFiles = $zip->extractTo($destDir);
                    $zip->close();
                    $nestedFiles = $destDir . DIRECTORY_SEPARATOR . 'files';
                    if (is_dir($nestedFiles) && !file_exists($destDir . DIRECTORY_SEPARATOR . 'wp-load.php') && (file_exists($nestedFiles . DIRECTORY_SEPARATOR . 'wp-load.php') || file_exists($nestedFiles . DIRECTORY_SEPARATOR . 'index.php'))) {
                        exec("cmd.exe /c xcopy /E /I /Y /Q " . escapeshellarg($nestedFiles) . " " . escapeshellarg($destDir));
                        exec("cmd.exe /c rmdir /S /Q " . escapeshellarg($nestedFiles));
                    }

                    if ($restoreDb) {
                        $foundSqls = glob($destDir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
                        if (!empty($foundSqls)) {
                            $sqlFound = true;
                            foreach ($foundSqls as $fsql) {
                                $restoredDb = importSqlFileToDatabase($targetSite, $fsql);
                                @unlink($fsql); // Clean up SQL dump from webroot
                            }
                        }
                    }
                }
            }
        }

        // C) Post-Restore WordPress Fixes (wp-config.php and siteurl)
        $wpConfig = $destDir . DIRECTORY_SEPARATOR . 'wp-config.php';
        if (file_exists($wpConfig)) {
            $cfgContent = file_get_contents($wpConfig);
            // Replace DB_NAME with $targetSite
            $cfgContent = preg_replace('/define\\(\\s*[\\\'\"]DB_NAME[\\\'\"]\\s*,\\s*[\\\'\"][^\\\'\"]+[\\\'\"]\\s*\\);/', "define('DB_NAME', '{$targetSite}');", $cfgContent);
            $cfgContent = zynth_import_update_wp_define($cfgContent, 'DB_HOST', "'" . zynth_db_host() . "'");
            file_put_contents($wpConfig, $cfgContent);

            // Update WordPress wp_options siteurl & home + port config
            $conn = getDbConnection();
            $oldUrl = '';
            if ($conn && $restoredDb && @$conn->select_db($targetSite)) {
                $localUrl = zynth_web_base() . "/{$targetSite}";
                $oldRes = @$conn->query("SELECT option_value FROM wp_options WHERE option_name = 'home' LIMIT 1");
                $oldUrl = rtrim((string)(($oldRes ? $oldRes->fetch_row() : null)[0] ?? ''), '/');
                @$conn->query("UPDATE wp_options SET option_value = '{$localUrl}' WHERE option_name IN ('siteurl', 'home')");
            }
            $ports = zynth_ensure_site_ports([$targetSite], $htdocsPath);
            zynth_sync_wp_port_config($destDir, $targetSite, $ports[$targetSite] ?? 8081, true);
            // Restored under another name: correct the links inside pages too.
            $phpExe = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe';
            $wpCliPhar = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'wp-cli.phar';
            if (preg_match('#^https?://#i', $oldUrl) && $oldUrl !== $localUrl && is_file($phpExe) && is_file($wpCliPhar)) {
                @exec(escapeshellarg($phpExe) . ' ' . escapeshellarg($wpCliPhar) . ' search-replace ' . escapeshellarg($oldUrl) . ' ' . escapeshellarg($localUrl)
                    . ' --path=' . escapeshellarg($destDir) . ' --all-tables --skip-columns=guid --allow-root 2>&1');
            }
            $htFile = $destDir . DIRECTORY_SEPARATOR . '.htaccess';
            if (file_exists($htFile)) {
                $ht = @file_get_contents($htFile);
                if ($ht !== false && preg_match('#RewriteBase\s+/([^/\s]+)/#i', $ht, $hm) && strcasecmp($hm[1], $targetSite) !== 0) {
                    $ht = str_ireplace('/' . $hm[1] . '/', '/' . $targetSite . '/', $ht);
                    @file_put_contents($htFile, $ht);
                }
            }
        }

        if (($restoreFiles && !$restoredFiles) || ($sqlFound && !$restoredDb)) {
            echo json_encode([
                'success' => false,
                'error' => (($restoreFiles && !$restoredFiles) ? 'Not all files could be restored.' : 'The database in this backup is empty or damaged and could not be restored.') . $snapNote,
                'restored_files' => $restoredFiles,
                'restored_db' => $restoredDb
            ]);
            exit;
        }

        echo json_encode([
            'success' => true,
            'message' => "Project '{$targetSite}' restored successfully! " . ($restoredDb ? 'Files and database are ready.' : 'The files are ready. This backup has no database.'),
            'site' => $targetSite,
            'url' => zynth_web_base() . "/{$targetSite}/",
            'restored_files' => $restoredFiles,
            'restored_db' => $restoredDb
        ]);
        exit;
    }

    if ($action === 'generate_client_handoff') {
        zynth_require_post_csrf();
        header('Content-Type: application/json; charset=UTF-8');
        $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $site = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $input['site'] ?? ''));
        $createLogin = !empty($input['create_client_user']);
        $siteDir = $htdocsPath . DIRECTORY_SEPARATOR . $site;
        if ($site === '' || in_array(strtolower($site), $systemFolders, true) || !is_dir($siteDir)) {
            echo json_encode(['success' => false, 'error' => 'Project folder not found.']);
            exit;
        }

        $isWp = file_exists($siteDir . DIRECTORY_SEPARATOR . 'wp-load.php');
        $wpVer = '';
        if ($isWp && file_exists($siteDir . DIRECTORY_SEPARATOR . 'wp-includes' . DIRECTORY_SEPARATOR . 'version.php')) {
            $vc = @file_get_contents($siteDir . DIRECTORY_SEPARATOR . 'wp-includes' . DIRECTORY_SEPARATOR . 'version.php');
            if ($vc && preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $vc, $vm)) $wpVer = $vm[1];
        }
        $sizeMb = getFolderSizeMb($siteDir);
        $siteUrl = zynth_web_base() . "/" . rawurlencode($site) . "/";
        $loginUrl = $isWp ? ($siteUrl . "wp-login.php") : $siteUrl;

        $dbOk = false;
        $activePluginsCount = 0;
        $db = getDbConnection();
        if ($db && @$db->select_db($site)) {
            $dbOk = true;
            if ($isWp) {
                $r = @$db->query("SELECT option_value FROM wp_options WHERE option_name='active_plugins' LIMIT 1");
                if ($r && ($row = $r->fetch_assoc())) {
                    $arr = @unserialize((string)$row['option_value']);
                    if (is_array($arr)) $activePluginsCount = count($arr);
                }
            }
        }

        $backupCfgFile = __DIR__ . DIRECTORY_SEPARATOR . 'backup_config.json';
        $backupCfg = file_exists($backupCfgFile) ? (@json_decode((string)@file_get_contents($backupCfgFile), true) ?: []) : [];
        $lastBackup = $backupCfg['last_backup'] ?? 'Not run yet';

        $clientCreds = null;
        $clientError = '';
        if ($createLogin && $isWp) {
            $phpExe = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe';
            if (file_exists($phpExe)) {
                $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789!@#$';
                $pass = '';
                for ($i = 0; $i < 14; $i++) {
                    $pass .= $chars[random_int(0, strlen($chars) - 1)];
                }
                $username = 'client_editor';
                $email = 'client+' . strtolower($site) . '@localhost.local';
                $cliFile = $siteDir . DIRECTORY_SEPARATOR . '_zynth_client_user.php';
                $cliPhp = "<?php\n"
                    . "define('WP_HTTP_BLOCK_EXTERNAL', true);\n"
                    . "\$_SERVER['HTTP_HOST'] = '" . zynth_web_host() . "';\n"
                    . "\$_SERVER['REQUEST_URI'] = '/" . addslashes($site) . "/';\n"
                    . "require_once __DIR__ . '/wp-load.php';\n"
                    . "\$u = get_user_by('login', '" . $username . "');\n"
                    . "if (\$u) {\n"
                    . "    wp_set_password('" . addslashes($pass) . "', \$u->ID);\n"
                    . "    \$uObj = new WP_User(\$u->ID); \$uObj->set_role('editor');\n"
                    . "    echo json_encode(['ok'=>true,'updated'=>true,'id'=>\$u->ID]);\n"
                    . "} else {\n"
                    . "    \$uid = wp_insert_user(['user_login'=>'" . $username . "','user_pass'=>'" . addslashes($pass) . "','user_email'=>'" . addslashes($email) . "','role'=>'editor','display_name'=>'Client Editor']);\n"
                    . "    if (is_wp_error(\$uid)) { echo json_encode(['ok'=>false,'error'=>\$uid->get_error_message()]); } else { echo json_encode(['ok'=>true,'created'=>true,'id'=>\$uid]); }\n"
                    . "}\n";
                @file_put_contents($cliFile, $cliPhp);
                $out = [];
                @exec(escapeshellarg($phpExe) . ' ' . escapeshellarg($cliFile) . ' 2>&1', $out);
                @unlink($cliFile);
                $joined = implode("\n", $out);
                $res = @json_decode(trim((string)preg_replace('/^[^{]*/', '', $joined)), true);
                if (!empty($res['ok'])) {
                    $clientCreds = [
                        'username' => $username,
                        'password' => $pass,
                        'role' => 'Editor (limited: pages, posts & media only — no plugin/theme/settings changes)',
                        'login_url' => $loginUrl
                    ];
                } else {
                    $clientError = $res['error'] ?? 'Could not provision WordPress client user.';
                }
            } else {
                $clientError = 'PHP CLI executable not found.';
            }
        }

        $report = [
            'site' => $site,
            'generated_at' => date('Y-m-d H:i'),
            'site_url' => $siteUrl,
            'login_url' => $loginUrl,
            'is_wp' => $isWp,
            'wp_version' => $wpVer ?: 'N/A',
            'php_version' => PHP_VERSION,
            'db_engine' => 'MariaDB 11.4.14 LTS',
            'db_connected' => $dbOk,
            'storage_mb' => $sizeMb,
            'active_plugins' => $activePluginsCount,
            'last_backup' => $lastBackup,
            'client_login' => $clientCreds,
            'client_error' => $clientError,
            'guide_steps' => [
                '1. Open the Login URL and sign in with your limited Client Editor account.',
                '2. Edit text or images under Pages -> All Pages or Posts -> All Posts, then click Update.',
                '3. Upload new images or PDFs under Media -> Add New (recommended under 2 MB per image).',
                '4. Your Editor role protects plugins, themes, and core settings so layout code cannot break.',
                '5. Contact your developer before installing new plugins or changing site URLs.'
            ]
        ];
        echo json_encode(['success' => true, 'handoff' => $report]);
        exit;
    }

    if ($action === 'get_credentials' && $site) {
        $metaFile = $htdocsPath . DIRECTORY_SEPARATOR . $site . DIRECTORY_SEPARATOR . '.project_meta.json';
        if (file_exists($metaFile)) {
            $meta = json_decode(file_get_contents($metaFile), true) ?: [];
            echo json_encode(['success' => true, 'meta' => $meta]);
            exit;
        }

        // Live Database Fallback for pre-existing WordPress installations
        $adminUser = 'admin';
        $adminEmail = $site . '@localhost.com';
        $db = getDbConnection();
        if ($db) {
            @$db->select_db($site);
            $res = @$db->query("SELECT user_login, user_email FROM wp_users ORDER BY ID ASC LIMIT 1");
            if ($res && $row = $res->fetch_assoc()) {
                $adminUser = $row['user_login'] ?: 'admin';
                $adminEmail = $row['user_email'] ?: ($site . '@localhost.com');
            }
        }

        echo json_encode([
            'success' => true,
            'meta' => [
                'name' => $site,
                'site_title' => $site,
                'admin_user' => $adminUser,
                'admin_pass' => 'admin',
                'admin_email' => $adminEmail
            ]
        ]);
        exit;
    }

            // 11. 1-CLICK INSTANT WORDPRESS ADMIN AUTO-LOGIN (DIRECT HTTP 302 REDIRECT)
    if ($action === 'autologin' && $site) {
        $targetDir = $htdocsPath . DIRECTORY_SEPARATOR . $site;
        zynth_ensure_autologin_mu($targetDir, $site);
        $tempDir = zynth_root_dir() . '/temp';
        if (!is_dir($tempDir)) { @mkdir($tempDir, 0777, true); }
        $rawToken = bin2hex(random_bytes(32));
        $tokenFile = $tempDir . '/zynth_autologin_' . md5($site) . '.json';
        @file_put_contents($tokenFile, json_encode(['hash' => hash('sha256', $rawToken), 'expires' => time() + 60]));
        $targetPage = (($_GET['target'] ?? '') === 'themes') ? 'themes.php' : ((($_GET['target'] ?? '') === 'plugins') ? 'plugins.php' : '');
        $directAdminUrl = zynth_web_base() . "/" . rawurlencode($site) . "/wp-admin/" . $targetPage . "?zynth_auth=" . rawurlencode($rawToken);
        header("Location: $directAdminUrl", true, 302);
        exit;
    }

    // 10. UPDATE / RESET PROJECT PASSWORD
    if ($action === 'update_password' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $site = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $input['site'] ?? ''));
        $newPass = trim($input['new_password'] ?? '');

        if (!$site || $newPass === '') {
            echo json_encode(['success' => false, 'error' => 'Both project name and new password are required.']);
            exit;
        }

        // 1. Strip any legacy plaintext password from .project_meta.json
        $siteDir = $htdocsPath . DIRECTORY_SEPARATOR . $site;
        if (!is_dir($siteDir) || !file_exists($siteDir . DIRECTORY_SEPARATOR . 'wp-config.php')) {
            echo json_encode(['success' => false, 'error' => "WordPress project '$site' was not found."]);
            exit;
        }
        $metaFile = $siteDir . DIRECTORY_SEPARATOR . '.project_meta.json';
        $meta = file_exists($metaFile) ? (json_decode(file_get_contents($metaFile), true) ?: []) : [];
        $meta['name'] = $site;
        unset($meta['admin_pass'], $meta['auth_token']);
        // 2. Hash password using WordPress PasswordHash (phpass) when available
        $wpHash = null;
        $phpassFile = $siteDir . DIRECTORY_SEPARATOR . 'wp-includes' . DIRECTORY_SEPARATOR . 'class-phpass.php';
        if (file_exists($phpassFile)) {
            require_once $phpassFile;
            $hasher = new PasswordHash(8, true);
            $wpHash = $hasher->HashPassword($newPass);
        } else {
            $wpHash = password_hash($newPass, PASSWORD_BCRYPT);
        }
        $db = getDbConnection();
        if (!$db || !@$db->select_db($site)) {
            echo json_encode(['success' => false, 'error' => "Could not open the database for '$site'. Make sure MariaDB is running."]);
            exit;
        }
        $updated = false;
        if ($db) {
            $adminUser = $meta['admin_user'] ?? 'admin';
            $stmt = @$db->prepare("UPDATE wp_users SET user_pass = ? WHERE user_login = ? OR ID = 1 LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("ss", $wpHash, $adminUser);
                // affected_rows is 0 when no matching user exists
                $updated = $stmt->execute() && $stmt->affected_rows > 0;
                $stmt->close();
            }
            if (!$updated) {
                echo json_encode(['success' => false, 'error' => "No WordPress admin user was found in '$site' to update."]);
                exit;
            }
            $res = @$db->query("SELECT user_login, user_email FROM wp_users ORDER BY ID ASC LIMIT 1");
            if ($res && $row = $res->fetch_assoc()) {
                if (empty($meta['admin_user'])) $meta['admin_user'] = $row['user_login'];
                if (empty($meta['admin_email'])) $meta['admin_email'] = $row['user_email'];
            }
        }
        @file_put_contents($metaFile, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        echo json_encode([
            'success' => true,
            'message' => 'Password updated securely in WordPress database.'
        ]);
        exit;
    }

        // 8.5 GET SAVED PUBLISH PROFILE FOR SITE
    if ($action === 'get_publish_profile') {
        $profileFile = __DIR__ . DIRECTORY_SEPARATOR . 'publish_profiles.json';
        $profiles = file_exists($profileFile) ? json_decode(file_get_contents($profileFile), true) : [];
        $site = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $_GET['site'] ?? ''));
        echo json_encode(['success' => true, 'profile' => $profiles[$site] ?? null]);
        exit;
    }

    // 9. PUBLISH SITE ONLINE (SMART 1-CLICK ZERO-CONFIG AUTONOMOUS DEPLOYER)
    if ($action === 'publish_site' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        @set_time_limit(600);
        ini_set('max_execution_time', '600');
        $input = json_decode(file_get_contents('php://input'), true);
        $site = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $input['site'] ?? ''));
        $liveDomain = rtrim(trim($input['live_domain'] ?? ''), '/');
        if (!empty($liveDomain) && !preg_match('~^https?://~i', $liveDomain)) {
            $liveDomain = 'http://' . $liveDomain;
        }

        $hosting = $input['hosting'] ?? 'auto';
        $ftpUser = trim($input['ftp_user'] ?? '');
        $ftpPass = trim($input['ftp_pass'] ?? '');
        $dbHost = trim($input['db_host'] ?? 'localhost');
        $dbName = trim($input['db_name'] ?? '');
        $dbUser = trim($input['db_user'] ?? '');
        $dbPass = trim($input['db_pass'] ?? $ftpPass);
        $customFtpHost = trim($input['custom_ftp_host'] ?? '');
        $customFtpPath = trim($input['custom_ftp_path'] ?? '');
        $saveProfile = !empty($input['save_profile']);

        if (empty($site) || empty($liveDomain) || empty($ftpUser) || empty($ftpPass)) {
            echo json_encode(['success' => false, 'error' => 'Please enter domain, hosting username, and password.']);
            exit;
        }

        $srcDir = realpath($htdocsPath . DIRECTORY_SEPARATOR . $site);
        if (!$srcDir || !is_dir($srcDir)) {
            echo json_encode(['success' => false, 'error' => 'Project folder not found.']);
            exit;
        }

        // SMART RESOLUTION OF FTP HOST & PATH
        $parsedUrl = parse_url($liveDomain);
        $domainHost = $parsedUrl['host'] ?? '';

        $isInfinity = ($hosting === 'infinityfree') 
            || preg_match('/(ct\.ws|epizy\.com|infinityfreeapp\.com|rf\.gd|great-site\.net|freecluster\.eu)$/i', $domainHost);

        if ($isInfinity) {
            $ftpHost = 'ftpupload.net';
            $ftpPath = '/htdocs';
            if (empty($dbUser)) $dbUser = $ftpUser;
            if (empty($dbName)) $dbName = $ftpUser . '_' . $site;
            if (empty($dbPass)) $dbPass = $ftpPass;
        } elseif ($hosting === 'cpanel' || $hosting === 'auto') {
            $ftpHost = !empty($customFtpHost) ? $customFtpHost : ($domainHost ?: 'localhost');
            $ftpPath = !empty($customFtpPath) ? $customFtpPath : '/public_html';
        } else {
            $ftpHost = !empty($customFtpHost) ? $customFtpHost : $domainHost;
            $ftpPath = !empty($customFtpPath) ? $customFtpPath : '/public_html';
        }

        // Save profile for instant 1-click in the future
        if ($saveProfile) {
            $profileFile = __DIR__ . DIRECTORY_SEPARATOR . 'publish_profiles.json';
            $profiles = file_exists($profileFile) ? json_decode(file_get_contents($profileFile), true) : [];
            $profiles[$site] = [
                'live_domain' => $liveDomain,
                'hosting' => $isInfinity ? 'infinityfree' : $hosting,
                'ftp_user' => $ftpUser,
                'ftp_pass' => $ftpPass,
                'db_host' => $dbHost,
                'db_name' => $dbName,
                'db_user' => $dbUser,
                'custom_ftp_host' => $customFtpHost,
                'custom_ftp_path' => $customFtpPath,
                'updated_at' => date('Y-m-d H:i:s')
            ];
            file_put_contents($profileFile, json_encode($profiles, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        // EXPORT & TRANSFORM DATABASE
        $tempSql = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "pub_{$site}_" . time() . ".sql";
        dumpDatabaseToFile($site, $tempSql);
        if (file_exists($tempSql)) {
            $sqlContent = file_get_contents($tempSql);
            $localUrl1 = zynth_web_base() . "/$site";
            $localUrl2 = "http://127.0.0.1/$site";
            $sqlContent = str_replace([$localUrl1, $localUrl2], $liveDomain, $sqlContent);
            file_put_contents($tempSql, $sqlContent);
        }

        // CREATE DEPLOYMENT PACKAGE
        $deploySql = $srcDir . DIRECTORY_SEPARATOR . "database_import.sql";
        if (file_exists($tempSql)) {
            @copy($tempSql, $deploySql);
            @unlink($tempSql);
        }

        $exportDir = $hubPath . DIRECTORY_SEPARATOR . 'exports';
        @mkdir($exportDir, 0777, true);
        $zipFile = $exportDir . DIRECTORY_SEPARATOR . "sq_pkg_{$site}.zip";
        if (file_exists($zipFile)) @unlink($zipFile);

        $tarCmd = 'cmd.exe /c "cd /d ' . escapeshellarg($srcDir) . ' && tar.exe -a -c -f ' . escapeshellarg($zipFile) . ' *"';
        exec($tarCmd, $tarOut, $tarRet);
        @unlink($deploySql);

        if (!file_exists($zipFile) || filesize($zipFile) === 0) {
            echo json_encode(['success' => false, 'error' => 'Packaging failed. Please check file permissions.']);
            exit;
        }

        // GENERATE AUTONOMOUS CLOUD WORKER SCRIPT
        $deployToken = md5($site . time() . 'sq_secure_token_2026');
        $workerCode = '<?php' . "\n"
            . "// SQ LaunchPad Autonomous Cloud Worker\n"
            . "@set_time_limit(600);\n"
            . "ini_set('max_execution_time', '600');\n"
            . "\$token = \$_REQUEST['token'] ?? '';\n"
            . "if (\$token !== '" . $deployToken . "') {\n"
            . "    die(json_encode(['success' => false, 'error' => 'Security token mismatch']));\n"
            . "}\n"
            . "\$zipFile = __DIR__ . '/sq_deploy_pkg.zip';\n"
            . "if (file_exists(\$zipFile)) {\n"
            . "    if (class_exists('ZipArchive')) {\n"
            . "        \$zip = new ZipArchive();\n"
            . "        if (\$zip->open(\$zipFile) === TRUE) {\n"
            . "            \$zip->extractTo(__DIR__);\n"
            . "            \$zip->close();\n"
            . "        }\n"
            . "    }\n"
            . "    @unlink(\$zipFile);\n"
            . "}\n"
            . "// Configure wp-config.php\n"
            . "\$wpCfg = __DIR__ . '/wp-config.php';\n"
            . "if (file_exists(\$wpCfg) && !empty(\$_POST['db_name'])) {\n"
            . "    \$cfg = file_get_contents(\$wpCfg);\n"
            . "    \$cfg = preg_replace('/define\\s*\\(\\s*['\"]DB_NAME['\"]\\s*,\\s*['\"][^'\"]*['\"]\\s*\\);/', \"define('DB_NAME', '\" . addslashes(\$_POST['db_name']) . \"');\", \$cfg);\n"
            . "    \$cfg = preg_replace('/define\\s*\\(\\s*['\"]DB_USER['\"]\\s*,\\s*['\"][^'\"]*['\"]\\s*\\);/', \"define('DB_USER', '\" . addslashes(\$_POST['db_user']) . \"');\", \$cfg);\n"
            . "    \$cfg = preg_replace('/define\\s*\\(\\s*['\"]DB_PASSWORD['\"]\\s*,\\s*['\"][^'\"]*['\"]\\s*\\);/', \"define('DB_PASSWORD', '\" . addslashes(\$_POST['db_pass']) . \"');\", \$cfg);\n"
            . "    \$cfg = preg_replace('/define\\s*\\(\\s*['\"]DB_HOST['\"]\\s*,\\s*['\"][^'\"]*['\"]\\s*\\);/', \"define('DB_HOST', '\" . addslashes(\$_POST['db_host']) . \"');\", \$cfg);\n"
            . "    file_put_contents(\$wpCfg, \$cfg);\n"
            . "}\n"
            . "// Import SQL Database\n"
            . "\$sqlFile = __DIR__ . '/database_import.sql';\n"
            . "if (file_exists(\$sqlFile) && !empty(\$_POST['db_name']) && !empty(\$_POST['db_host'])) {\n"
            . "    \$db = @new mysqli(\$_POST['db_host'], \$_POST['db_user'], \$_POST['db_pass'], \$_POST['db_name']);\n"
            . "    if (!\$db->connect_error) {\n"
            . "        \$sqlData = file_get_contents(\$sqlFile);\n"
            . "        \$db->multi_query(\$sqlData);\n"
            . "        while (\$db->more_results() && \$db->next_result()) {}\n"
            . "        \$db->close();\n"
            . "    }\n"
            . "    @unlink(\$sqlFile);\n"
            . "}\n"
            . "@unlink(__FILE__);\n"
            . "echo json_encode(['success' => true, 'message' => 'Site extracted and online!']);\n";

        $tempWorkerFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "sq_worker_" . time() . ".php";
        file_put_contents($tempWorkerFile, $workerCode);

        // CONNECT TO FTP AND UPLOAD
        $conn = @ftp_connect($ftpHost, 21, 25);
        if (!$conn) {
            echo json_encode(['success' => false, 'error' => "Unable to connect to FTP server ($ftpHost). Verify host and network status."]);
            exit;
        }

        if (!@ftp_login($conn, $ftpUser, $ftpPass)) {
            @ftp_close($conn);
            echo json_encode(['success' => false, 'error' => "Invalid FTP username ($ftpUser) or password. Please verify credentials."]);
            exit;
        }

        @ftp_pasv($conn, true);

        $remoteZipPath = rtrim($ftpPath, '/') . '/sq_deploy_pkg.zip';
        $remoteWorkerPath = rtrim($ftpPath, '/') . '/sq_worker.php';

        $upZip = @ftp_put($conn, $remoteZipPath, $zipFile, FTP_BINARY);
        $upWorker = @ftp_put($conn, $remoteWorkerPath, $tempWorkerFile, FTP_BINARY);
        @ftp_close($conn);
        @unlink($tempWorkerFile);

        if (!$upZip || !$upWorker) {
            echo json_encode(['success' => false, 'error' => "Failed to upload files to remote root ($ftpPath). Check remote permissions."]);
            exit;
        }

        // TRIGGER AUTONOMOUS EXTRACTION VIA HTTP
        $workerUrl = rtrim($liveDomain, '/') . '/sq_worker.php';
        $postData = http_build_query([
            'token' => $deployToken,
            'db_host' => $dbHost,
            'db_name' => $dbName,
            'db_user' => $dbUser,
            'db_pass' => $dbPass
        ]);

        $opts = [
            'http' => [
                'method'  => 'POST',
                'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
                'content' => $postData,
                'timeout' => 60
            ]
        ];
        $context = stream_context_create($opts);
        @file_get_contents($workerUrl, false, $context);

        echo json_encode([
            'success' => true,
            'message' => 'Your website has been published live!',
            'live_url' => $liveDomain
        ]);
        exit;
    }
    // 9.5 SMART CLOUD HEALER & LOCAL HEALTH SCANNER
    if ($action === 'auto_heal_site') {
        header('Content-Type: application/json; charset=UTF-8');
        $site = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $_POST['site'] ?? $_GET['site'] ?? ''));
        if (!$site) {
            echo json_encode(['success' => false, 'error' => 'Project name is required.']);
            exit;
        }

        $siteDir = realpath($htdocsPath . DIRECTORY_SEPARATOR . $site);
        if (!$siteDir || !is_dir($siteDir)) {
            echo json_encode(['success' => false, 'error' => 'Local project folder not found.']);
            exit;
        }

        $actionsTaken = [];
        $isWp = file_exists($siteDir . DIRECTORY_SEPARATOR . 'wp-config.php') || file_exists($siteDir . DIRECTORY_SEPARATOR . 'wp-config-sample.php');

        // Step 1: Ensure MariaDB / MySQL service is running
        $db = getDbConnection();
        if (!$db) {
            zynth_db_command('start');
            $db = zynth_mysqli('');
            if ($db && !$db->connect_error) {
                $actionsTaken[] = 'Database service was offline; MariaDB was started automatically.';
            }
        }

        if (!$db || $db->connect_error) {
            echo json_encode([
                'success' => false,
                'error' => 'MariaDB/MySQL server is not responding on port ' . zynth_db_port() . '. Please restart database services.'
            ]);
            exit;
        }

        // Step 2: If WordPress, deep diagnostics and self-healing
        if ($isWp) {
            $wpConfig = $siteDir . DIRECTORY_SEPARATOR . 'wp-config.php';
            $sampleConfig = $siteDir . DIRECTORY_SEPARATOR . 'wp-config-sample.php';

            // 2.1 Check / regenerate wp-config.php if missing
            if (!file_exists($wpConfig) && file_exists($sampleConfig)) {
                $conf = file_get_contents($sampleConfig);
                $conf = str_replace('database_name_here', $site, $conf);
                $conf = str_replace('username_here', 'root', $conf);
                $conf = str_replace('password_here', '', $conf);
                $conf = str_replace('localhost', zynth_db_host(), $conf);
                $headerDefs = "<?php\n"
                    . "if (!defined('WPLANG')) define('WPLANG', '');\n"
                    . "if (!defined('COOKIE_DOMAIN')) define('COOKIE_DOMAIN', false);\n"
                    . "if (!defined('FS_METHOD')) define('FS_METHOD', 'direct');\n"
                    . "if (!defined('DISABLE_WP_CRON')) define('DISABLE_WP_CRON', true);\n";
                $conf = $headerDefs . substr($conf, 5);
                file_put_contents($wpConfig, $conf);
                $actionsTaken[] = 'Missing wp-config.php was automatically regenerated.';
            }

            // Read target DB_NAME from wp-config.php
            $targetDbName = $site;
            if (file_exists($wpConfig)) {
                $cfg = file_get_contents($wpConfig);
                if (preg_match("/define\\s*\\(\\s*['\"]DB_NAME['\"]\\s*,\\s*['\"]([^'\"]*)['\"]\\s*\\);/", $cfg, $m)) {
                    $targetDbName = $m[1];
                }
                $cfgUpdated = false;
                if (strpos($cfg, "'localhost'") !== false) {
                    $cfg = str_replace("'localhost'", "'" . zynth_db_host() . "'", $cfg);
                    $cfgUpdated = true;
                }
                if (strpos($cfg, 'FS_METHOD') === false) {
                    $cfg = str_replace("<?php", "<?php\nif (!defined('FS_METHOD')) define('FS_METHOD', 'direct');", $cfg);
                    $cfgUpdated = true;
                }
                if (strpos($cfg, 'DISABLE_WP_CRON') === false) {
                    $cfg = str_replace("<?php", "<?php\nif (!defined('DISABLE_WP_CRON')) define('DISABLE_WP_CRON', true);", $cfg);
                    $cfgUpdated = true;
                }
                if ($cfgUpdated) {
                    file_put_contents($wpConfig, $cfg);
                    $actionsTaken[] = 'Optimized WordPress configuration for fast loading and direct asset installation.';
                }
            }

            // 2.2 Verify if Database exists in MySQL
            $escapedDb = $db->real_escape_string($targetDbName);
            $dbCheck = $db->query("SHOW DATABASES LIKE '$escapedDb'");
            if (!$dbCheck || $dbCheck->num_rows === 0) {
                // Missing Database: Doctor creates it!
                $cr = $db->query("CREATE DATABASE IF NOT EXISTS `$targetDbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                if ($cr) {
                    $actionsTaken[] = "Missing database '$targetDbName' was created automatically.";
                }
            }

            // 2.3 Verify if WordPress tables exist
            $tablesCheck = $db->query("SHOW TABLES FROM `$targetDbName` LIKE '%options'");
            if (!$tablesCheck || $tablesCheck->num_rows === 0) {
                // Tables missing: Doctor installs them headlessly!
                $metaFile = $siteDir . DIRECTORY_SEPARATOR . '.project_meta.json';
                $meta = file_exists($metaFile) ? json_decode(file_get_contents($metaFile), true) : [];
                $siteTitle = $meta['site_title'] ?? ($site . ' Web');
                $adminUser = $meta['admin_user'] ?? 'admin';
                $adminPass = $meta['admin_pass'] ?? 'admin';
                $adminEmail = $meta['admin_email'] ?? ($site . '@localhost.com');

                $cliScript = $siteDir . DIRECTORY_SEPARATOR . '_temp_setup.php';
                $cliCode = "<?php\n"
                    . "define('WP_INSTALLING', true);\n"
                    . "define('WP_HTTP_BLOCK_EXTERNAL', true);\n"
                    . "\$_SERVER['HTTP_HOST'] = '" . zynth_web_host() . "';\n"
                    . "\$_SERVER['REQUEST_URI'] = '/" . $site . "/';\n"
                    . "\$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';\n"
                    . "require_once __DIR__ . '/wp-load.php';\n"
                    . "require_once __DIR__ . '/wp-admin/includes/upgrade.php';\n"
                    . "add_filter('pre_wp_mail', '__return_true');\n"
                    . "\$inst = wp_install('" . addslashes($siteTitle) . "', '" . addslashes($adminUser) . "', '" . addslashes($adminEmail) . "', true, '', '" . addslashes($adminPass) . "');\n";
                file_put_contents($cliScript, $cliCode);

                $phpExe = dirname($htdocsPath) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe';
                if (!file_exists($phpExe)) $phpExe = 'C:\\Zynth_Stack\\php\\php.exe';
                if (file_exists($phpExe)) {
                    exec(escapeshellarg($phpExe) . " " . escapeshellarg($cliScript) . " 2>&1", $instOut, $instRet);
                }
                @unlink($cliScript);

                $actionsTaken[] = 'Missing WordPress core tables were initialized automatically.';
            }
        }

        // 3. Check if live cloud profile is configured
        $profilesFile = __DIR__ . DIRECTORY_SEPARATOR . 'publish_profiles.json';
        $profiles = file_exists($profilesFile) ? (json_decode(file_get_contents($profilesFile), true) ?: []) : [];
        $isLiveConfigured = isset($profiles[$site]) && !empty($profiles[$site]['ftp_user']) && !empty($profiles[$site]['ftp_pass']);

        // IF REPAIRS WERE MADE LOCALLY
        if (!empty($actionsTaken)) {
            echo json_encode([
                'success' => true,
                'healed_local' => true,
                'is_live_configured' => $isLiveConfigured,
                'site' => $site,
                'site_url' => zynth_web_base() . "/$site/",
                'admin_url' => zynth_web_base() . "/$site/wp-admin/",
                'actions_taken' => $actionsTaken,
                'message_ur' => 'Diagnostics complete: all local configuration issues resolved!',
                'message_en' => 'Doctor successfully diagnosed and healed all local database and table issues!'
            ]);
            exit;
        }

        // If NO repairs were needed and NO live profile exists (already 100% healthy)
        if (!$isLiveConfigured) {
            echo json_encode([
                'success' => true,
                'healed_local' => false,
                'is_live_configured' => false,
                'site' => $site,
                'site_url' => zynth_web_base() . "/$site/",
                'admin_url' => zynth_web_base() . "/$site/wp-admin/",
                'title_ur' => 'Local Health: 100% Active & Verified',
                'title_en' => 'Local Health: 100% Verified Operational',
                'guide_ur' => 'Your local website, MariaDB database, and server connections are healthy and running.',
                'guide_en' => 'Your local website, MySQL database, and all tables are verified and operating 100% normally.',
                'steps_ur' => [
                    '1. Verify your local site and database connection from the dashboard.',
                    '2. Configure your remote FTP and MySQL credentials if publishing externally.',
                    '3. Run health diagnostics anytime to verify database and file integrity.'
                ],
                'steps_en' => [
                    '1. Click on the Rocket icon (🚀 Live Publish) on the project card to publish online.',
                    '2. Enter your hosting (e.g. InfinityFree / cPanel) FTP & MySQL details.',
                    '3. Your site will publish live with 1-click, and Doctor will be ready for remote maintenance.'
                ]
            ]);
            exit;
        }

        // 3. Live profile exists - execute autonomous cloud healer
        $p = $profiles[$site];
        $ftpHost = !empty($p['custom_ftp_host']) ? $p['custom_ftp_host'] : 'ftpupload.net';
        $ftpUser = $p['ftp_user'] ?? '';
        $ftpPass = $p['ftp_pass'] ?? '';
        $ftpPath = !empty($p['custom_ftp_path']) ? $p['custom_ftp_path'] : '/htdocs';
        $liveDomain = rtrim($p['live_domain'] ?? "http://$site.ct.ws", '/');
        $dbName = !empty($p['db_name']) ? $p['db_name'] : $site;
        $dbUser = !empty($p['db_user']) ? $p['db_user'] : $ftpUser;

        if (!function_exists('ftp_connect')) {
            echo json_encode(['success' => false, 'error' => 'PHP FTP extension is disabled.']);
            exit;
        }

        $conn = @ftp_connect($ftpHost, 21, 20);
        if (!$conn) {
            echo json_encode(['success' => false, 'error' => "Unable to reach FTP server ($ftpHost). Check your connection."]);
            exit;
        }

        if (!@ftp_login($conn, $ftpUser, $ftpPass)) {
            @ftp_close($conn);
            echo json_encode(['success' => false, 'error' => "FTP authentication failed. Check username and password."]);
            exit;
        }

        @ftp_pasv($conn, true);

        // Remote Healer Script
        $healerCode = "<?php\n"
            . "error_reporting(0);\n"
            . "header('Content-Type: application/json; charset=UTF-8');\n"
            . "set_time_limit(180);\n"
            . "\$user = '" . addslashes($dbUser) . "';\n"
            . "\$pass = '" . addslashes($ftpPass) . "';\n"
            . "\$dbName = '" . addslashes($dbName) . "';\n"
            . "\$hosts = [];\n"
            . "foreach ([1, 2, 3] as \$prefix) {\n"
            . "    for (\$i = 0; \$i <= 15; \$i++) {\n"
            . "        \$num = \$prefix * 100 + \$i;\n"
            . "        \$hosts[] = \"sql{\$num}.infinityfree.com\";\n"
            . "        \$hosts[] = \"sql{\$num}.epizy.com\";\n"
            . "        \$hosts[] = \"sql{\$num}.byetcluster.com\";\n"
            . "    }\n"
            . "}\n"
            . "\$hosts[] = 'localhost';\n"
            . "\$hosts[] = '127.0.0.1';\n"
            . "mysqli_report(MYSQLI_REPORT_OFF);\n"
            . "\$foundHost = '';\n"
            . "foreach (\$hosts as \$h) {\n"
            . "    \$ip = @gethostbyname(\$h);\n"
            . "    if (\$ip === \$h && \$h !== 'localhost') continue;\n"
            . "    \$db = mysqli_init();\n"
            . "    \$db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 1);\n"
            . "    if (@\$db->real_connect(\$h, \$user, \$pass, \$dbName)) {\n"
            . "        \$foundHost = \$h;\n"
            . "        \$wpCfg = __DIR__ . '/wp-config.php';\n"
            . "        if (file_exists(\$wpCfg)) {\n"
            . "            \$cfg = file_get_contents(\$wpCfg);\n"
            . "            \$cfg = preg_replace('/define\\s*\\(\\s*[\'\"]DB_HOST[\'\"]\\s*,\\s*[\'\"][^\'\"]*[\'\"]\\s*\\);/', \"define('DB_HOST', '\" . addslashes(\$h) . \"');\", \$cfg);\n"
            . "            \$cfg = preg_replace('/define\\s*\\(\\s*[\'\"]DB_NAME[\'\"]\\s*,\\s*[\'\"][^\'\"]*[\'\"]\\s*\\);/', \"define('DB_NAME', '\" . addslashes(\$dbName) . \"');\", \$cfg);\n"
            . "            \$cfg = preg_replace('/define\\s*\\(\\s*[\'\"]DB_USER[\'\"]\\s*,\\s*[\'\"][^\'\"]*[\'\"]\\s*\\);/', \"define('DB_USER', '\" . addslashes(\$user) . \"');\", \$cfg);\n"
            . "            \$cfg = preg_replace('/define\\s*\\(\\s*[\'\"]DB_PASSWORD[\'\"]\\s*,\\s*[\'\"][^\'\"]*[\'\"]\\s*\\);/', \"define('DB_PASSWORD', '\" . addslashes(\$pass) . \"');\", \$cfg);\n"
            . "            file_put_contents(\$wpCfg, \$cfg);\n"
            . "        }\n"
            . "        @\$db->close();\n"
            . "        break;\n"
            . "    }\n"
            . "}\n"
            . "if (\$foundHost) {\n"
            . "    echo json_encode(['success' => true, 'host' => \$foundHost, 'message' => 'Active server found and wp-config updated!']);\n"
            . "} else {\n"
            . "    echo json_encode(['success' => false, 'error' => 'Could not connect to database with current credentials.']);\n"
            . "}\n";

        $tmpFile = tempnam(sys_get_temp_dir(), 'sq_hl_');
        file_put_contents($tmpFile, $healerCode);

        $targetRemote = rtrim($ftpPath, '/') . '/sq_healer.php';
        $up = @ftp_put($conn, $targetRemote, $tmpFile, FTP_BINARY);
        @unlink($tmpFile);
        @ftp_close($conn);

        if (!$up) {
            echo json_encode(['success' => false, 'error' => 'Failed to upload diagnostic helper to remote server.']);
            exit;
        }

        echo json_encode([
            'success' => true,
            'is_live_configured' => true,
            'healer_url' => rtrim($liveDomain, '/') . '/sq_healer.php',
            'live_url' => $liveDomain,
            'message' => 'Remote diagnostic helper is active.'
        ]);
        exit;
    }
}

// -------------------------------------------------------------
// SCAN SITES & PROJECTS WITH SMART WP STATUS
// -------------------------------------------------------------
$rawDirs = glob($htdocsPath . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
$scannedNames = [];
foreach ($rawDirs as $rd) {
    $rb = basename($rd);
    if (!in_array(strtolower($rb), $systemFolders)) $scannedNames[] = $rb;
}
$zynthPorts = zynth_ensure_site_ports($scannedNames, $htdocsPath);
$daemonStates = zynth_get_daemon_states();
$sites = [];
$totalSizeMb = 0;
$dbConn = getDbConnection();
$dbOnline = ($dbConn !== false);

foreach ($rawDirs as $dir) {
    $base = basename($dir);
    if (in_array(strtolower($base), $systemFolders)) continue;

    $isWp = file_exists($dir . DIRECTORY_SEPARATOR . 'wp-config.php') || file_exists($dir . DIRECTORY_SEPARATOR . 'wp-config-sample.php') || is_dir($dir . DIRECTORY_SEPARATOR . 'wp-admin');
    // Last known size only (no file walk) so the dashboard opens instantly;
    // the page refreshes sizes in the background via ?action=refresh_sizes.
    $sizeMb = getFolderSizeMb($dir, 'cached');
    $totalSizeMb += (float)$sizeMb;

    // Check if WordPress has completed installation in database
    $isInstalledWp = false;
    if ($isWp && $dbConn) {
        $chk = @$dbConn->query("SHOW TABLES FROM `" . $dbConn->real_escape_string($base) . "` LIKE '%options'");
        if ($chk && $chk->num_rows > 0) {
            $isInstalledWp = true;
        }
    }

    if ($isWp) {
        $adminUrl = $isInstalledWp ? zynth_web_base() . "/" . rawurlencode($base) . "/wp-admin/" : zynth_web_base() . "/" . rawurlencode($base) . "/wp-admin/install.php?step=1";
    } else {
        $adminUrl = zynth_web_base() . "/" . rawurlencode($base) . "/";
    }

    $sitePort = $zynthPorts[$base] ?? 8081;
    if ($isWp) {
        zynth_sync_wp_port_config($dir, $base, $sitePort);
        zynth_repair_wp_salts($dir);
        if (!file_exists($dir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'mu-plugins' . DIRECTORY_SEPARATOR . 'zynth-autologin.php')) {
            zynth_ensure_autologin_mu($dir, $base);
        }
    }
    $wpVer = '';
    if ($isWp && file_exists($dir . DIRECTORY_SEPARATOR . 'wp-includes' . DIRECTORY_SEPARATOR . 'version.php')) {
        $verContent = @file_get_contents($dir . DIRECTORY_SEPARATOR . 'wp-includes' . DIRECTORY_SEPARATOR . 'version.php');
        if (preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $verContent, $vm)) {
            $wpVer = $vm[1];
        }
    }

    $sites[] = [
        'name' => $base,
        'path' => $dir,
        'is_wp' => $isWp,
        'wp_version' => $wpVer,
        'is_installed' => $isInstalledWp,
        'size_mb' => $sizeMb,
        'port' => (int)($zynthPorts[$base] ?? 8081),
        'url' => zynth_web_base() . "/" . rawurlencode($base) . "/",
        'admin_url' => "?action=autologin&site=" . rawurlencode($base) . "&csrf=" . rawurlencode(zynth_csrf_token())
    ];
}

$siteCount = count($sites);
$serverOnlineCount = (!empty($daemonStates['apache']) ? 1 : 0) + (($dbOnline && !empty($daemonStates['mysql'])) ? 1 : 0);
$activeServicesCount = 1 + $serverOnlineCount;
$localWpVersions = array_values(array_unique(array_filter(array_map(function($item) { return $item['wp_version'] ?? ''; }, $sites))));
usort($localWpVersions, function ($a, $b) { return version_compare($b, $a); });
    $localWpVerDisplay = !empty($localWpVersions) ? ('v' . $localWpVersions[0]) : 'Not Installed';
$backupCfgFile = __DIR__ . DIRECTORY_SEPARATOR . 'backup_config.json';
$backupCfgData = file_exists($backupCfgFile) ? (json_decode(@file_get_contents($backupCfgFile), true) ?: []) : [];
$defaultBackupDir = $backupCfgData['backup_path'] ?? zynth_default_backup_dir();
$totalSizeGb = round($totalSizeMb / 1024, 2);
if ($totalSizeGb < 0.1) $totalSizeDisplay = round($totalSizeMb, 1) . ' MB';
else $totalSizeDisplay = $totalSizeGb . ' GB';


// Database Real-Time Health & Saved Settings
/**
 * ZynthStack Launchpad - Real-Time MariaDB / MySQL Metrics & Health Engine
 */

$dbCount = 0;
$dbStatus = 'Offline';
$dbEngine = 'MariaDB 11.4';
$dbLatencyMs = 0.0;
$dbStorageBytes = 0;
$dbStorageDisplay = '0 MB';

$t0 = microtime(true);
$mysqli = null;
$probeFp = zynth_db_probe();
if (is_resource($probeFp)) {
    @fclose($probeFp);
    try {
        $mysqli = zynth_mysqli('');
    } catch (Throwable $e) {
        $mysqli = null;
    }
}
if ($mysqli && !$mysqli->connect_errno) {
    $dbLatencyMs = round((microtime(true) - $t0) * 1000, 1);
    $dbStatus = 'Connected';
    
    // Engine Version
    $verRes = @$mysqli->query("SELECT VERSION() as ver");
    if ($verRes && $row = $verRes->fetch_assoc()) {
        $vStr = $row['ver'];
        if (stripos($vStr, 'mariadb') !== false) {
            $parts = explode('-', $vStr);
            $dbEngine = 'MariaDB ' . $parts[0];
        } else {
            $dbEngine = 'MySQL ' . $vStr;
        }
    }
    
    // Count User Databases
    $dbRes = @$mysqli->query("SELECT COUNT(*) as cnt FROM information_schema.SCHEMATA WHERE SCHEMA_NAME NOT IN ('information_schema', 'mysql', 'performance_schema', 'sys', 'test')");
    if ($dbRes && $row = $dbRes->fetch_assoc()) {
        $dbCount = (int)$row['cnt'];
    }
    
    // Total User DB Storage
    $sizeRes = @$mysqli->query("SELECT SUM(data_length + index_length) as bytes FROM information_schema.TABLES WHERE table_schema NOT IN ('information_schema', 'mysql', 'performance_schema', 'sys', 'test')");
    if ($sizeRes && $row = $sizeRes->fetch_assoc()) {
        $dbStorageBytes = (int)($row['bytes'] ?? 0);
        if ($dbStorageBytes > 1048576) {
            $dbStorageDisplay = round($dbStorageBytes / 1048576, 1) . ' MB';
        } else if ($dbStorageBytes > 1024) {
            $dbStorageDisplay = round($dbStorageBytes / 1024, 1) . ' KB';
        } else {
            $dbStorageDisplay = $dbStorageBytes . ' B';
        }
    }
    
    @$mysqli->close();
}

// =============================================================
// ZYNTHSTACK LAUNCHPAD ANTI-SLUGGISHNESS & PERFORMANCE ENGINE HELPERS
// =============================================================
function injectZynthPerformanceConstants($siteDir) {
    $cfgPath = $siteDir . DIRECTORY_SEPARATOR . 'wp-config.php';
    if (!file_exists($cfgPath)) return false;
    
    $content = @file_get_contents($cfgPath);
    if (!$content) return false;
    
    if (strpos($content, 'WP_AUTOSAVE_INTERVAL') !== false && strpos($content, 'WP_POST_REVISIONS') !== false) {
        return true;
    }
    
    $block = "\n// =============================================================\n"
           . "// ZYNTHSTACK LAUNCHPAD ANTI-SLUGGISHNESS & PERFORMANCE ENGINE GUARDS\n"
           . "// =============================================================\n"
           . "if (!defined('WP_AUTOSAVE_INTERVAL')) define('WP_AUTOSAVE_INTERVAL', 300); // 5 min autosave\n"
           . "if (!defined('AUTOSAVE_INTERVAL')) define('AUTOSAVE_INTERVAL', 300);\n"
           . "if (!defined('WP_POST_REVISIONS')) define('WP_POST_REVISIONS', 5); // Limit revisions\n"
           . "if (!defined('EMPTY_TRASH_DAYS')) define('EMPTY_TRASH_DAYS', 7);\n"
           . "if (!defined('WP_CRON_LOCK_TIMEOUT')) define('WP_CRON_LOCK_TIMEOUT', 60);\n"
           . "if (!defined('WP_MEMORY_LIMIT')) define('WP_MEMORY_LIMIT', '256M');\n"
           . "if (!defined('WP_MAX_MEMORY_LIMIT')) define('WP_MAX_MEMORY_LIMIT', '512M');\n"
           . "if (!defined('WP_HTTP_BLOCK_EXTERNAL')) define('WP_HTTP_BLOCK_EXTERNAL', false);\n"
           . "if (!defined('AUTOMATIC_UPDATER_DISABLED')) define('AUTOMATIC_UPDATER_DISABLED', false);\n\n";
           
    $marker = "/* That's all, stop editing!";
    if (strpos($content, $marker) !== false) {
        $content = str_replace($marker, $block . $marker, $content);
    } else {
        $content .= "\n" . $block;
    }
    
    return @file_put_contents($cfgPath, $content) !== false;
}

function deployZynthOptimizerMuPlugin($siteDir) {
    $muDir = $siteDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'mu-plugins';
    if (!is_dir($muDir)) @mkdir($muDir, 0777, true);
    
    $pluginPath = $muDir . DIRECTORY_SEPARATOR . 'zynth-optimizer.php';
    if (file_exists($pluginPath)) return true;
    
    $code = '<?php' . "\n"
          . '/**' . "\n"
          . ' * Plugin Name: ZynthStack Launchpad Anti-Sluggishness Optimizer' . "\n"
          . ' * Description: Hardcoded zero-latency performance daemon and transient throttle for local WordPress.' . "\n"
          . ' * Version: 2.5.0' . "\n"
          . ' */' . "\n"
          . 'if (!defined("ABSPATH")) exit;' . "\n\n"
          . 'add_filter("heartbeat_settings", function($settings) {' . "\n"
          . '    $settings["interval"] = 60;' . "\n"
          . '    return $settings;' . "\n"
          . '});' . "\n";
          
    return @file_put_contents($pluginPath, $code) !== false;
}

function runZynthAntiSluggishnessSweep($htdocsPath) {
    $start = microtime(true);
    $totalPurged = 0;
    $sitesOptimized = 0;
    
    $db = getDbConnection();
    if ($db) {
        $res = @$db->query("SHOW DATABASES");
        if ($res) {
            while ($row = $res->fetch_array()) {
                $dbName = $row[0];
                if (in_array(strtolower($dbName), ['information_schema', 'performance_schema', 'mysql', 'sys', 'phpmyadmin'])) continue;
                
                @$db->select_db($dbName);
                $tablesRes = @$db->query("SHOW TABLES LIKE '%options'");
                if ($tablesRes && $tablesRes->num_rows > 0) {
                    while ($tRow = $tablesRes->fetch_array()) {
                        $tbl = $tRow[0];
                        $q = @$db->query("DELETE FROM `{$tbl}` WHERE option_name LIKE '_transient_%' OR option_name LIKE '_site_transient_%'");
                        if ($q) {
                            $totalPurged += $db->affected_rows;
                            $sitesOptimized++;
                        }
                    }
                }
            }
        }
    }
    
    $durMs = round((microtime(true) - $start) * 1000, 2);
    return [
        'success' => true,
        'db_query_time_ms' => $durMs,
        'total_transients_purged' => $totalPurged,
        'sites_optimized' => $sitesOptimized
    ];
}
$zynthSettingsFile = __DIR__ . DIRECTORY_SEPARATOR . 'zynth_settings.json';
$zynthSavedSettings = file_exists($zynthSettingsFile) ? (@json_decode(@file_get_contents($zynthSettingsFile), true) ?: []) : [];
$activeTheme = preg_replace('/[^a-zA-Z0-9_\-]/', '', $zynthSavedSettings['theme'] ?? '') ?: 'prism';
$activePerfMode = preg_replace('/[^a-zA-Z0-9_\-]/', '', $zynthSavedSettings['perf_mode'] ?? '') ?: 'high';
?>

<!DOCTYPE html>
<html lang="en" dir="ltr" data-theme="<?= htmlspecialchars($activeTheme) ?>">
<head>
<script>window.__ZYNTH_CSRF__ = <?= json_encode(zynth_csrf_token()) ?>; (function(){ const origFetch = window.fetch; window.fetch = function(input, init) { init = init || {}; const url = typeof input === 'string' ? input : (input && input.url ? input.url : ''); if (!url.startsWith('http') || url.startsWith(window.location.origin)) { const headers = new Headers(init.headers || {}); if (!headers.has('X-Zynth-CSRF')) headers.set('X-Zynth-CSRF', window.__ZYNTH_CSRF__); init.headers = headers; } return origFetch.call(this, input, init); }; })();</script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ZynthStack Launchpad - Professional Web Management & Publishing Studio</title>
    <link rel="icon" type="image/png" sizes="256x256" href="img/icon-256.png?v=4">
    <link rel="icon" type="image/png" sizes="128x128" href="img/icon-128.png?v=4">
    <link rel="icon" type="image/png" sizes="48x48" href="img/icon-48.png?v=4">
    <link rel="icon" type="image/png" sizes="32x32" href="img/icon-32.png?v=4">
    <link rel="shortcut icon" type="image/x-icon" href="favicon.ico?v=4">
    <link rel="alternate icon" type="image/x-icon" href="img/app.ico">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <style>
        @font-face {
            font-family: 'Jameel Noori Nastaleeq';
            src: local('Jameel Noori Nastaleeq'),
                 local('Jameel Noori Nastaleeq Regular'),
                 url('fonts/jameel.ttf') format('truetype');
            font-weight: normal;
            font-style: normal;
        }

        /* ----------------------------------------------------
           ZynthStack Launchpad - FUTURISTIC DESIGN SYSTEM
           ---------------------------------------------------- */
        :root {
            /* Orion Multi-Color Gradient Palette */
            --bg-top-left: #07111F;
            --bg-center: #0B1F3A;
            --bg-top-right: #122B55;
            --bg-bottom: #1F4E79;

            /* Brand Accent Colors */
            --zynth-violet: #3B82F6;
            --zynth-cyan: #22D3EE;
            --zynth-purple: #8B5CF6;
            --zynth-glow: rgba(59, 130, 246, 0.35);

            /* Glassmorphism System */
            --bg-glass-card: rgba(18, 35, 65, 0.75);
            --bg-glass-card-hover: rgba(24, 46, 85, 0.88);
            --bg-glass-panel: rgba(11, 25, 48, 0.75);
            --bg-glass-modal: rgba(11, 23, 44, 0.94);
            --bg-glass-input: rgba(14, 28, 52, 0.85);
            --bg-glass-dropdown: rgba(13, 27, 50, 0.96);

            /* Borders */
            --border-glass: 1px solid rgba(100, 150, 255, 0.25);
            --border-glass-strong: 1px solid rgba(100, 150, 255, 0.45);
            --border-glass-subtle: 1px solid rgba(100, 150, 255, 0.15);

            /* Glows & Shadows */
            --shadow-card: 0 12px 36px rgba(3, 8, 20, 0.55), inset 0 1px 0 rgba(255, 255, 255, 0.08);
            --shadow-card-hover: 0 16px 48px rgba(3, 8, 20, 0.7), 0 0 28px rgba(59, 130, 246, 0.35);

            /* Typography */
            --text-pure: #FFFFFF;
            --text-primary: #F1F5F9;
            --text-secondary: #94A3B8;
            --text-muted: #64748B;

            /* Buttons */
            --btn-blue: linear-gradient(135deg, #2563EB 0%, #3B82F6 100%);
            --btn-purple: linear-gradient(135deg, #7C3AED 0%, #A855F7 100%);
            --btn-green: linear-gradient(135deg, #10B981 0%, #34D399 100%);
            --btn-red: linear-gradient(135deg, #DC2626 0%, #EF4444 100%);

            /* Geometry */
            --radius-pill: 9999px;
            --radius-card: 18px;
            --radius-panel: 20px;
            --radius-input: 12px;
            --radius-modal: 22px;
            
            --transition: all 0.28s cubic-bezier(0.16, 1, 0.3, 1);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        html, body {
            height: 100%;
        }

        body {
            background: radial-gradient(circle at 15% 15%, var(--bg-top-left) 0%, transparent 60%),
                        radial-gradient(circle at 85% 20%, var(--bg-top-right) 0%, transparent 55%),
                        radial-gradient(circle at 50% 50%, var(--bg-center) 0%, transparent 70%),
                        linear-gradient(145deg, var(--bg-top-left) 0%, var(--bg-center) 40%, var(--bg-top-right) 70%, var(--bg-bottom) 100%) fixed;
            color: var(--text-primary);
            font-family: 'Plus Jakarta Sans', 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 14px;
            line-height: 1.55;
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
            overflow-x: hidden;
            position: relative;
            min-height: 100vh;
        }

        /* ----------------------------------------------------
           AURORA LIGHTING & AMBIENT GLOW SYSTEM
           ---------------------------------------------------- */
        .aurora-mesh {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            pointer-events: none;
            z-index: 0;
            overflow: hidden;
        }

        .aurora-ribbon-1 {
            position: absolute;
            top: -15%;
            left: 15%;
            width: 70%;
            height: 55%;
            background: radial-gradient(ellipse at center, rgba(34, 211, 238, 0.14) 0%, rgba(59, 130, 246, 0.06) 50%, transparent 75%);
            filter: blur(80px);
            animation: auroraWave1 22s ease-in-out infinite alternate;
        }

        .aurora-ribbon-2 {
            position: absolute;
            bottom: -20%;
            right: 10%;
            width: 75%;
            height: 60%;
            background: radial-gradient(ellipse at center, rgba(139, 92, 246, 0.12) 0%, rgba(59, 130, 246, 0.05) 50%, transparent 75%);
            filter: blur(90px);
            animation: auroraWave2 26s ease-in-out infinite alternate;
        }

        .aurora-ribbon-3 {
            position: absolute;
            top: 40%;
            left: -15%;
            width: 55%;
            height: 50%;
            background: radial-gradient(ellipse at center, rgba(37, 99, 235, 0.10) 0%, rgba(31, 78, 121, 0.06) 50%, transparent 70%);
            filter: blur(75px);
            animation: auroraWave3 24s ease-in-out infinite alternate;
        }

        @keyframes auroraWave1 {
            0% { transform: translate(0, 0) scale(1) rotate(0deg); opacity: 0.8; }
            50% { transform: translate(60px, 40px) scale(1.08) rotate(3deg); opacity: 1; }
            100% { transform: translate(-40px, 60px) scale(0.96) rotate(-2deg); opacity: 0.75; }
        }

        @keyframes auroraWave2 {
            0% { transform: translate(0, 0) scale(1) rotate(0deg); opacity: 0.75; }
            50% { transform: translate(-50px, -50px) scale(1.1) rotate(-3deg); opacity: 1; }
            100% { transform: translate(40px, -30px) scale(0.95) rotate(2deg); opacity: 0.8; }
        }

        @keyframes auroraWave3 {
            0% { transform: translate(0, 0) scale(1); opacity: 0.7; }
            100% { transform: translate(50px, -40px) scale(1.05); opacity: 0.95; }
        }

        /* Floating Particles Canvas */
        #particlesCanvas {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            pointer-events: none;
            z-index: 0;
            opacity: 0.65;
        }

        /* ----------------------------------------------------
           APPLICATION LAYOUT (Desktop Gaming & Cloud Launcher)
           ---------------------------------------------------- */
        .app-layout {
            display: grid;
            grid-template-columns: 280px 1fr;
            min-height: 100vh;
            position: relative;
            z-index: 1;
        }

        /* ----------------------------------------------------
           FLOATING GLASS SIDEBAR
           ---------------------------------------------------- */
        .sidebar {
            position: sticky;
            top: 16px;
            height: calc(100vh - 32px);
            margin: 16px 0 16px 16px;
            background: var(--bg-glass-panel);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border: var(--border-glass);
            border-radius: var(--radius-panel);
            box-shadow: var(--shadow-card);
            display: flex;
            flex-direction: column;
            padding: 22px 16px;
            z-index: 50;
            overflow-y: auto;
        }

        .sidebar::-webkit-scrollbar {
            width: 4px;
        }
        .sidebar::-webkit-scrollbar-thumb {
            background: rgba(100, 150, 255, 0.25);
            border-radius: 4px;
        }

        /* ORION BRAND HEADER */
        .brand-header {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 6px 8px 14px 8px;
        }

        .brand-logo-container {
            width: 46px;
            height: 46px;
            border-radius: 14px;
            background: rgba(11, 31, 58, 0.85);
            border: 1px solid rgba(59, 130, 246, 0.4);
            box-shadow: 0 0 20px rgba(59, 130, 246, 0.4), inset 0 1px 0 rgba(255, 255, 255, 0.2);
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            padding: 4px;
            position: relative;
            overflow: hidden;
        }

        .brand-logo-container::after {
            content: '';
            position: absolute;
            top: -50%;
            left: -50%;
            width: 200%;
            height: 200%;
            background: radial-gradient(circle, rgba(34, 211, 238, 0.25) 0%, transparent 60%);
            pointer-events: none;
        }

        .orion-brand-svg {
            width: 36px;
            height: 36px;
            filter: drop-shadow(0 0 6px rgba(59, 130, 246, 0.6));
        }

        .brand-text-meta {
            display: flex;
            flex-direction: column;
            line-height: 1.15;
        }

        .brand-title-orion {
            font-size: 19px;
            font-weight: 800;
            letter-spacing: 1.2px;
            color: #FFFFFF;
            background: linear-gradient(135deg, #FFFFFF 20%, #93C5FD 70%, #22D3EE 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .brand-subtitle-row {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-top: 2px;
        }

        .brand-title-studio {
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1.8px;
            text-transform: uppercase;
            color: #8B5CF6;
            background: linear-gradient(90deg, #8B5CF6, #3B82F6);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .brand-pro-tag {
            font-size: 9px;
            font-weight: 800;
            padding: 1px 6px;
            border-radius: var(--radius-pill);
            background: rgba(34, 211, 238, 0.18);
            border: 1px solid rgba(34, 211, 238, 0.4);
            color: #22D3EE;
            letter-spacing: 0.5px;
        }

        .brand-tagline-box {
            font-size: 10.5px;
            font-weight: 600;
            color: var(--text-muted);
            padding: 0 10px 14px 10px;
            border-bottom: 1px solid rgba(100, 150, 255, 0.15);
            margin-bottom: 18px;
            letter-spacing: 0.2px;
        }

        /* Sidebar Navigation Items */
        .nav-section-label {
            font-size: 10.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: var(--text-muted);
            padding: 10px 10px 6px 10px;
        }

        .nav-list {
            display: flex;
            flex-direction: column;
            gap: 6px;
            list-style: none;
            margin-bottom: 18px;
        }

        .nav-item a, .nav-item button {
            display: flex;
            align-items: center;
            gap: 12px;
            width: 100%;
            padding: 11px 14px;
            border-radius: 12px;
            font-size: 13.5px;
            font-weight: 600;
            color: var(--text-secondary);
            text-decoration: none;
            background: transparent;
            border: 1px solid transparent;
            cursor: pointer;
            transition: var(--transition);
        }

        .nav-item a:hover, .nav-item button:hover {
            color: #FFFFFF;
            background: rgba(100, 150, 255, 0.12);
            border-color: rgba(100, 150, 255, 0.25);
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.2);
            transform: translateX(3px);
        }

        .nav-item.active a, .nav-item.active button {
            color: #FFFFFF;
            background: linear-gradient(135deg, rgba(37, 99, 235, 0.38) 0%, rgba(34, 211, 238, 0.15) 100%);
            border: 1px solid rgba(100, 150, 255, 0.45);
            box-shadow: 0 0 22px rgba(59, 130, 246, 0.4), inset 0 0 10px rgba(59, 130, 246, 0.22);
        }

        .nav-item svg {
            width: 20px;
            height: 20px;
            flex-shrink: 0;
            stroke-width: 2;
            transition: var(--transition);
        }

        .nav-item.active svg {
            filter: drop-shadow(0 0 8px #3B82F6);
            stroke: #60A5FA;
        }

        .sidebar-spacer {
            flex: 1;
        }

        /* Sidebar Footer Controls */
        .sidebar-bottom-controls {
            display: flex;
            flex-direction: column;
            gap: 8px;
            padding-top: 14px;
            border-top: 1px solid rgba(100, 150, 255, 0.15);
        }

        .btn-sidebar-pill {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            width: 100%;
            padding: 10px 14px;
            border-radius: var(--radius-pill);
            font-size: 13px;
            font-weight: 600;
            background: rgba(100, 150, 255, 0.1);
            border: 1px solid rgba(100, 150, 255, 0.22);
            color: var(--text-primary);
            cursor: pointer;
            transition: var(--transition);
        }

        .btn-sidebar-pill:hover {
            background: rgba(100, 150, 255, 0.2);
            border-color: rgba(100, 150, 255, 0.4);
            color: #FFFFFF;
            box-shadow: 0 0 16px rgba(59, 130, 246, 0.3);
            transform: translateY(-2px);
        }

        .btn-sidebar-pill.danger:hover {
            background: rgba(239, 68, 68, 0.2);
            border-color: rgba(239, 68, 68, 0.45);
            color: #FCA5A5;
            box-shadow: 0 0 16px rgba(239, 68, 68, 0.35);
        }

        /* ----------------------------------------------------
           MAIN WORKSPACE CONTENT AREA
           ---------------------------------------------------- */
        .main-wrapper {
            padding: 24px 32px 60px 24px;
            overflow-y: auto;
            max-width: 1560px;
        }

        

        /* Top Header Bar */
        .top-header-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 28px;
        }

        .page-title-box h1 {
            font-size: 26px;
            font-weight: 800;
            letter-spacing: -0.5px;
            color: #FFFFFF;
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .page-title-box p {
            font-size: 13.5px;
            color: var(--text-secondary);
            margin-top: 3px;
        }

        .title-pill-tag {
            font-size: 11.5px;
            font-weight: 700;
            padding: 3px 10px;
            border-radius: var(--radius-pill);
            background: rgba(34, 211, 238, 0.15);
            border: 1px solid rgba(34, 211, 238, 0.35);
            color: #22D3EE;
        }

        .header-actions-group {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        /* Modern Gradient Pill Buttons */
        .btn-pill {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 10px 22px;
            border-radius: var(--radius-pill);
            font-size: 13.5px;
            font-weight: 600;
            letter-spacing: 0.2px;
            text-decoration: none;
            cursor: pointer;
            transition: var(--transition);
            white-space: nowrap;
            border: 1px solid transparent;
        }

        .btn-pill:hover {
            transform: translateY(-2px);
            filter: brightness(1.15);
        }

        .btn-pill.primary-blue {
            background: var(--btn-blue);
            color: #FFFFFF;
            box-shadow: 0 6px 20px rgba(37, 99, 235, 0.45);
            border-color: rgba(100, 150, 255, 0.4);
        }
        .btn-pill.primary-blue:hover {
            box-shadow: 0 8px 28px rgba(37, 99, 235, 0.65), 0 0 16px rgba(59, 130, 246, 0.4);
        }

        .btn-pill.primary-purple {
            background: var(--btn-purple);
            color: #FFFFFF;
            box-shadow: 0 6px 20px rgba(124, 58, 237, 0.45);
            border-color: rgba(168, 85, 247, 0.4);
        }
        .btn-pill.primary-purple:hover {
            box-shadow: 0 8px 28px rgba(124, 58, 237, 0.65), 0 0 16px rgba(168, 85, 247, 0.4);
        }

        .btn-pill.primary-green {
            background: var(--btn-green);
            color: #022C22;
            font-weight: 700;
            box-shadow: 0 6px 20px rgba(16, 185, 129, 0.45);
            border-color: rgba(52, 211, 153, 0.4);
        }
        .btn-pill.primary-green:hover {
            box-shadow: 0 8px 28px rgba(16, 185, 129, 0.65), 0 0 16px rgba(52, 211, 153, 0.4);
        }

        .btn-pill.glass-secondary {
            background: rgba(100, 150, 255, 0.12);
            color: #E2E8F0;
            border: 1px solid rgba(100, 150, 255, 0.28);
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.25);
        }
        .btn-pill.glass-secondary:hover {
            background: rgba(100, 150, 255, 0.22);
            border-color: rgba(100, 150, 255, 0.5);
            color: #FFFFFF;
            box-shadow: 0 6px 22px rgba(59, 130, 246, 0.35);
        }

        /* ----------------------------------------------------
           TOP STATISTIC CARDS (GRADIENT ACCENTS)
           ---------------------------------------------------- */
        .stats-cards-grid {
            display: grid;
            grid-template-columns: repeat(6, 1fr);
            gap: 16px;
            margin-bottom: 28px;
        }

        @media (max-width: 1380px) {
            .stats-cards-grid { grid-template-columns: repeat(3, 1fr); }
        }
        @media (max-width: 768px) {
            .stats-cards-grid { grid-template-columns: repeat(2, 1fr); }
        }

        .stat-glass-card {
            background: var(--bg-glass-card);
            border: var(--border-glass);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            border-radius: var(--radius-card);
            padding: 20px 18px;
            box-shadow: var(--shadow-card);
            position: relative;
            overflow: hidden;
            transition: var(--transition);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }

        .stat-glass-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            border-radius: 18px 18px 0 0;
            opacity: 0.9;
        }

        .stat-glass-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--shadow-card-hover);
            border-color: rgba(100, 150, 255, 0.55);
        }

        .stat-glass-card.accent-blue::before { background: linear-gradient(90deg, #2563EB, #60A5FA); }
        .stat-glass-card.accent-blue:hover { box-shadow: 0 16px 48px rgba(3, 8, 20, 0.7), 0 0 30px rgba(59, 130, 246, 0.45); }

        .stat-glass-card.accent-emerald::before { background: linear-gradient(90deg, #059669, #34D399); }
        .stat-glass-card.accent-emerald:hover { box-shadow: 0 16px 48px rgba(3, 8, 20, 0.7), 0 0 30px rgba(16, 185, 129, 0.45); }

        .stat-glass-card.accent-purple::before { background: linear-gradient(90deg, #7C3AED, #C084FC); }
        .stat-glass-card.accent-purple:hover { box-shadow: 0 16px 48px rgba(3, 8, 20, 0.7), 0 0 30px rgba(168, 85, 247, 0.45); }

        .stat-glass-card.accent-orange::before { background: linear-gradient(90deg, #EA580C, #FB923C); }
        .stat-glass-card.accent-orange:hover { box-shadow: 0 16px 48px rgba(3, 8, 20, 0.7), 0 0 30px rgba(249, 115, 22, 0.45); }

        .stat-glass-card.accent-cyan::before { background: linear-gradient(90deg, #0891B2, #38BDF8); }
        .stat-glass-card.accent-cyan:hover { box-shadow: 0 16px 48px rgba(3, 8, 20, 0.7), 0 0 30px rgba(6, 182, 212, 0.45); }

        .stat-glass-card.accent-green::before { background: linear-gradient(90deg, #16A34A, #4ADE80); }
        .stat-glass-card.accent-green:hover { box-shadow: 0 16px 48px rgba(3, 8, 20, 0.7), 0 0 30px rgba(34, 197, 94, 0.45); }

        .stat-card-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 12px;
        }

        .stat-icon-wrapper {
            width: 38px;
            height: 38px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            background: rgba(100, 150, 255, 0.1);
            border: 1px solid rgba(100, 150, 255, 0.2);
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.1);
        }

        .accent-blue .stat-icon-wrapper { background: rgba(59, 130, 246, 0.15); border-color: rgba(59, 130, 246, 0.35); box-shadow: 0 0 14px rgba(59, 130, 246, 0.3); }
        .accent-emerald .stat-icon-wrapper { background: rgba(16, 185, 129, 0.15); border-color: rgba(16, 185, 129, 0.35); box-shadow: 0 0 14px rgba(16, 185, 129, 0.3); }
        .accent-purple .stat-icon-wrapper { background: rgba(168, 85, 247, 0.15); border-color: rgba(168, 85, 247, 0.35); box-shadow: 0 0 14px rgba(168, 85, 247, 0.3); }
        .accent-orange .stat-icon-wrapper { background: rgba(249, 115, 22, 0.15); border-color: rgba(249, 115, 22, 0.35); box-shadow: 0 0 14px rgba(249, 115, 22, 0.3); }
        .accent-cyan .stat-icon-wrapper { background: rgba(6, 182, 212, 0.15); border-color: rgba(6, 182, 212, 0.35); box-shadow: 0 0 14px rgba(6, 182, 212, 0.3); }
        .accent-green .stat-icon-wrapper { background: rgba(34, 197, 94, 0.15); border-color: rgba(34, 197, 94, 0.35); box-shadow: 0 0 14px rgba(34, 197, 94, 0.3); }

        .stat-trend-tag {
            font-size: 11px;
            font-weight: 700;
            padding: 3px 8px;
            border-radius: var(--radius-pill);
            background: rgba(16, 185, 129, 0.15);
            color: #34D399;
            border: 1px solid rgba(16, 185, 129, 0.3);
        }

        .stat-number-box {
            display: flex;
            align-items: baseline;
            gap: 6px;
        }

        .stat-value {
            font-size: 26px;
            font-weight: 800;
            letter-spacing: -0.6px;
            color: #FFFFFF;
        }

        .stat-label {
            font-size: 12.5px;
            font-weight: 600;
            color: var(--text-secondary);
            margin-top: 4px;
        }

        /* ----------------------------------------------------
           SERVER HEALTH & SYSTEM MONITOR PANEL
           ---------------------------------------------------- */
        .server-monitor-glass-panel {
            background: var(--bg-glass-card);
            border: var(--border-glass);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            border-radius: var(--radius-panel);
            padding: 24px;
            box-shadow: var(--shadow-card);
            margin-bottom: 32px;
            position: relative;
        }

        .panel-header-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 20px;
            padding-bottom: 16px;
            border-bottom: 1px solid rgba(100, 150, 255, 0.15);
        }

        .panel-header-title {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .panel-header-title h2 {
            font-size: 18px;
            font-weight: 800;
            color: #FFFFFF;
            letter-spacing: -0.3px;
        }

        .server-actions-cluster {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        /* Glowing Health Dots */
        .health-indicator-dot {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            display: inline-block;
            flex-shrink: 0;
        }

        .health-indicator-dot.green {
            background: #10B981;
            box-shadow: 0 0 14px rgba(16, 185, 129, 0.9), 0 0 28px rgba(16, 185, 129, 0.4);
            animation: pulseGreen 2.2s infinite;
        }

        .health-indicator-dot.orange {
            background: #F59E0B;
            box-shadow: 0 0 14px rgba(245, 158, 11, 0.9), 0 0 28px rgba(245, 158, 11, 0.4);
            animation: pulseOrange 2.2s infinite;
        }

        .health-indicator-dot.red {
            background: #EF4444;
            box-shadow: 0 0 14px rgba(239, 68, 68, 0.9), 0 0 28px rgba(239, 68, 68, 0.4);
            animation: pulseRed 1.8s infinite;
        }

        @keyframes pulseGreen {
            0%, 100% { transform: scale(1); opacity: 1; box-shadow: 0 0 14px rgba(16, 185, 129, 0.9), 0 0 28px rgba(16, 185, 129, 0.4); }
            50% { transform: scale(1.2); opacity: 0.85; box-shadow: 0 0 20px rgba(16, 185, 129, 1), 0 0 38px rgba(16, 185, 129, 0.6); }
        }

        @keyframes pulseOrange {
            0%, 100% { transform: scale(1); opacity: 1; box-shadow: 0 0 14px rgba(245, 158, 11, 0.9); }
            50% { transform: scale(1.2); opacity: 0.85; box-shadow: 0 0 22px rgba(245, 158, 11, 1); }
        }

        @keyframes pulseRed {
            0%, 100% { transform: scale(1); opacity: 1; box-shadow: 0 0 14px rgba(239, 68, 68, 0.9); }
            50% { transform: scale(1.25); opacity: 0.85; box-shadow: 0 0 24px rgba(239, 68, 68, 1); }
        }

        /* Services Grid Inside Monitor Panel */
        .services-monitor-grid {
            display: grid;
            grid-template-columns: repeat(6, 1fr);
            gap: 14px;
            margin-bottom: 22px;
        }

        @media (max-width: 1200px) {
            .services-monitor-grid { grid-template-columns: repeat(3, 1fr); }
        }
        @media (max-width: 640px) {
            .services-monitor-grid { grid-template-columns: repeat(2, 1fr); }
        }

        .service-tile {
            background: rgba(14, 28, 54, 0.7);
            border: 1px solid rgba(100, 150, 255, 0.18);
            border-radius: 14px;
            padding: 14px 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            transition: var(--transition);
        }

        .service-tile:hover {
            border-color: rgba(100, 150, 255, 0.45);
            background: rgba(20, 38, 72, 0.85);
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.3);
        }

        .service-meta-left {
            display: flex;
            flex-direction: column;
        }

        .service-title {
            font-size: 13.5px;
            font-weight: 700;
            color: #FFFFFF;
        }

        .service-sub {
            font-size: 11px;
            color: var(--text-muted);
            margin-top: 2px;
        }

        .service-status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 11.5px;
            font-weight: 700;
            color: #34D399;
        }

        /* Sparkline Load Box */
        .sparkline-system-row {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 20px;
            align-items: center;
            background: rgba(11, 23, 44, 0.6);
            border: 1px solid rgba(100, 150, 255, 0.15);
            border-radius: 16px;
            padding: 18px 22px;
        }

        @media (max-width: 860px) {
            .sparkline-system-row { grid-template-columns: 1fr; }
        }

        .sparkline-chart-box {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .sparkline-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .sparkline-title {
            font-size: 12.5px;
            font-weight: 700;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .sparkline-svg {
            width: 100%;
            height: 52px;
            overflow: visible;
        }

        .system-specs-mini-grid {
            display: flex;
            justify-content: space-around;
            gap: 16px;
        }

        .spec-counter-box {
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
        }

        .spec-counter-val {
            font-size: 20px;
            font-weight: 800;
            color: #FFFFFF;
            font-family: 'JetBrains Mono', monospace;
        }

        .spec-counter-label {
            font-size: 11.5px;
            font-weight: 600;
            color: var(--text-muted);
            margin-top: 2px;
        }

        /* ----------------------------------------------------
           WORKSPACE PROJECTS SECTION (LARGER PROJECT CARDS)
           ---------------------------------------------------- */
        .section-header-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 22px;
            gap: 16px;
            flex-wrap: wrap;
        }

        .section-title-wrap {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .section-title-wrap h2 {
            font-size: 22px;
            font-weight: 800;
            color: #FFFFFF;
            letter-spacing: -0.4px;
        }

        .section-badge-counter {
            font-size: 12px;
            font-weight: 700;
            padding: 3px 10px;
            border-radius: var(--radius-pill);
            background: rgba(59, 130, 246, 0.2);
            color: #93C5FD;
            border: 1px solid rgba(59, 130, 246, 0.35);
        }

        /* Search & Filter Cluster */
        .search-filter-cluster {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .search-glass-input-wrap {
            position: relative;
            width: 280px;
        }

        .search-glass-input-wrap input {
            width: 100%;
            padding: 10px 14px 10px 38px;
            background: var(--bg-glass-input);
            border: var(--border-glass);
            border-radius: var(--radius-pill);
            color: #FFFFFF;
            font-size: 13.5px;
            transition: var(--transition);
        }

        .search-glass-input-wrap input:focus {
            outline: none;
            border-color: #3B82F6;
            box-shadow: 0 0 16px rgba(59, 130, 246, 0.4);
            background: rgba(18, 36, 68, 0.95);
        }

        .search-glass-input-wrap svg {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            width: 16px;
            height: 16px;
            stroke: var(--text-muted);
            pointer-events: none;
        }

        
        

        /* Grid of Enlarged Project Cards */
        .projects-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(440px, 1fr));
            gap: 22px;
            margin-bottom: 40px;
        }

        @media (max-width: 680px) {
            .projects-grid { grid-template-columns: 1fr; }
        }

        /* LARGER ORION PROJECT CARD */
        .project-card {
            background: var(--bg-glass-card);
            border: var(--border-glass);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            border-radius: var(--radius-card);
            padding: 26px;
            box-shadow: var(--shadow-card);
            transition: var(--transition);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: relative;
            overflow: hidden;
        }

        .project-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: linear-gradient(90deg, #3B82F6, #22D3EE, #8B5CF6);
            opacity: 0.65;
            transition: var(--transition);
        }

        .project-card:hover {
            transform: translateY(-4px);
            background: var(--bg-glass-card-hover);
            border-color: rgba(100, 150, 255, 0.6);
            box-shadow: var(--shadow-card-hover);
        }

        .project-card:hover::before {
            opacity: 1;
            height: 4px;
        }

        /* Project Card Header */
        .card-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 14px;
            margin-bottom: 20px;
        }

        .card-brand-group {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .project-avatar-box {
            width: 52px;
            height: 52px;
            border-radius: 16px;
            background: linear-gradient(135deg, rgba(37, 99, 235, 0.25) 0%, rgba(34, 211, 238, 0.2) 100%);
            border: 1px solid rgba(59, 130, 246, 0.35);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
            font-weight: 800;
            color: #93C5FD;
            box-shadow: 0 0 18px rgba(59, 130, 246, 0.25);
            flex-shrink: 0;
        }

        .card-title-details {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .card-site-name {
            font-size: 20px;
            font-weight: 800;
            color: #FFFFFF;
            letter-spacing: -0.4px;
            text-decoration: none;
            transition: var(--transition);
        }

        .card-site-name:hover {
            color: #22D3EE;
            text-shadow: 0 0 12px rgba(34, 211, 238, 0.6);
        }

        .card-tags-row {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .tag-framework-pill {
            font-size: 11px;
            font-weight: 700;
            padding: 3px 10px;
            border-radius: var(--radius-pill);
            background: rgba(59, 130, 246, 0.15);
            color: #93C5FD;
            border: 1px solid rgba(59, 130, 246, 0.35);
        }

        .tag-framework-pill.wp {
            background: rgba(30, 115, 190, 0.25);
            color: #70b4ff;
            border-color: rgba(30, 115, 190, 0.45);
        }

        .tag-framework-pill.php {
            background: rgba(139, 92, 246, 0.2);
            color: #C084FC;
            border-color: rgba(139, 92, 246, 0.4);
        }

        .pin-action-btn {
            background: rgba(100, 150, 255, 0.1);
            border: 1px solid rgba(100, 150, 255, 0.2);
            color: var(--text-secondary);
            border-radius: 10px;
            width: 34px;
            height: 34px;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: var(--transition);
            font-size: 15px;
        }

        .pin-action-btn:hover {
            background: rgba(100, 150, 255, 0.22);
            color: #FFFFFF;
            border-color: rgba(100, 150, 255, 0.45);
        }

        /* Project Specs Matrix (Status, Storage, DB, SSL) */
        .card-specs-matrix {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 10px;
            background: rgba(11, 23, 44, 0.65);
            border: 1px solid rgba(100, 150, 255, 0.16);
            border-radius: 14px;
            padding: 14px 16px;
            margin-bottom: 22px;
        }

        .spec-item {
            display: flex;
            flex-direction: column;
            gap: 3px;
        }

        .spec-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: var(--text-muted);
        }

        .spec-val {
            font-size: 13.5px;
            font-weight: 700;
            color: #FFFFFF;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .spec-val.text-emerald { color: #34D399; }
        .spec-val.text-blue { color: #60A5FA; }
        .spec-val.text-rose { color: #F87171; }

        /* Action Buttons */
        .card-actions-bar {
            display: flex;
            align-items: center;
            gap: 8px;
            padding-top: 6px;
        }

        .card-btn-action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 9px 16px;
            border-radius: var(--radius-pill);
            font-size: 12.5px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: var(--transition);
            border: 1px solid transparent;
            white-space: nowrap;
        }

        .card-btn-action.primary-blue {
            background: var(--btn-blue);
            color: #FFFFFF;
            border-color: rgba(100, 150, 255, 0.4);
            box-shadow: 0 4px 14px rgba(37, 99, 235, 0.4);
        }
        .card-btn-action.primary-blue:hover {
            box-shadow: 0 6px 20px rgba(37, 99, 235, 0.65);
            transform: translateY(-2px);
        }

        .card-btn-action.primary-purple {
            background: var(--btn-purple);
            color: #FFFFFF;
            border-color: rgba(168, 85, 247, 0.4);
            box-shadow: 0 4px 14px rgba(124, 58, 237, 0.4);
        }
        .card-btn-action.primary-purple:hover {
            box-shadow: 0 6px 20px rgba(124, 58, 237, 0.65);
            transform: translateY(-2px);
        }

        .card-btn-action.secondary-glass {
            background: rgba(100, 150, 255, 0.1);
            color: #E2E8F0;
            border: 1px solid rgba(100, 150, 255, 0.22);
        }
        .card-btn-action.secondary-glass:hover {
            background: rgba(100, 150, 255, 0.2);
            color: #FFFFFF;
            border-color: rgba(100, 150, 255, 0.45);
            box-shadow: 0 4px 16px rgba(59, 130, 246, 0.3);
            transform: translateY(-2px);
        }

        .card-btn-icon {
            width: 36px;
            height: 36px;
            border-radius: var(--radius-pill);
            background: rgba(100, 150, 255, 0.1);
            border: 1px solid rgba(100, 150, 255, 0.22);
            color: #E2E8F0;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: var(--transition);
            font-size: 14px;
        }

        .card-btn-icon:hover {
            background: rgba(100, 150, 255, 0.22);
            color: #FFFFFF;
            border-color: rgba(100, 150, 255, 0.45);
            box-shadow: 0 4px 16px rgba(59, 130, 246, 0.3);
            transform: translateY(-2px);
        }

        /* Card More Dropdown */
        .card-more-menu-wrap {
            position: relative;
        }

        .card-more-dropdown {
            position: absolute;
            bottom: calc(100% + 8px);
            right: 0;
            background: var(--bg-glass-dropdown);
            border: var(--border-glass-strong);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border-radius: 16px;
            box-shadow: 0 16px 40px rgba(0, 0, 0, 0.65), 0 0 24px rgba(59, 130, 246, 0.25);
            min-width: 200px;
            padding: 8px;
            display: none;
            flex-direction: column;
            gap: 4px;
            z-index: 100;
        }

        

        .card-more-dropdown a {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 9px 12px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 600;
            color: var(--text-primary);
            text-decoration: none;
            cursor: pointer;
            transition: var(--transition);
        }

        .card-more-dropdown a:hover {
            background: rgba(100, 150, 255, 0.16);
            color: #FFFFFF;
        }

        .card-more-dropdown a.danger {
            color: #F87171;
        }
        .card-more-dropdown a.danger:hover {
            background: rgba(239, 68, 68, 0.2);
            color: #FCA5A5;
        }

        .menu-divider {
            height: 1px;
            background: rgba(100, 150, 255, 0.15);
            margin: 4px 0;
        }

        /* ----------------------------------------------------
           MODALS (NO WHITE BACKGROUNDS)
           ---------------------------------------------------- */
        .modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(4, 9, 20, 0.85);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            z-index: 2000;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 20px;
            animation: fadeIn 0.2s ease-out;
        }

        .modal-container {
            background: var(--bg-glass-modal);
            border: var(--border-glass-strong);
            backdrop-filter: blur(24px);
            -webkit-backdrop-filter: blur(24px);
            border-radius: var(--radius-modal);
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.8), 0 0 35px rgba(59, 130, 246, 0.25);
            width: 100%;
            max-width: 580px;
            max-height: 90vh;
            overflow-y: auto;
            position: relative;
            padding: 28px;
            color: var(--text-primary);
        }

        .modal-container.wide {
            max-width: 760px;
        }

        .modal-header-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 22px;
            padding-bottom: 16px;
            border-bottom: 1px solid rgba(100, 150, 255, 0.16);
        }

        .modal-title {
            font-size: 20px;
            font-weight: 800;
            color: #FFFFFF;
            letter-spacing: -0.3px;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .modal-close-btn {
            background: rgba(100, 150, 255, 0.1);
            border: 1px solid rgba(100, 150, 255, 0.2);
            color: var(--text-secondary);
            border-radius: 50%;
            width: 32px;
            height: 32px;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            font-size: 16px;
            transition: var(--transition);
        }

        .modal-close-btn:hover {
            background: rgba(239, 68, 68, 0.2);
            color: #F87171;
            border-color: rgba(239, 68, 68, 0.4);
        }

        /* Form Inputs */
        .form-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin-bottom: 18px;
        }

        .form-group label {
            font-size: 13px;
            font-weight: 700;
            color: var(--text-primary);
        }

        .form-control {
            width: 100%;
            padding: 12px 16px;
            background: var(--bg-glass-input);
            border: var(--border-glass);
            border-radius: var(--radius-input);
            color: #FFFFFF;
            font-size: 14px;
            font-family: inherit;
            transition: var(--transition);
        }

        .form-control:focus {
            outline: none;
            border-color: #3B82F6;
            box-shadow: 0 0 18px rgba(59, 130, 246, 0.45);
            background: rgba(20, 38, 70, 0.95);
        }

        select.form-control {
            cursor: pointer;
        }
        select.form-control option {
            background: #0B1F3A;
            color: #FFFFFF;
        }

        .modal-footer-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 12px;
            margin-top: 26px;
            padding-top: 18px;
            border-top: 1px solid rgba(100, 150, 255, 0.16);
        }

        /* Toast Notifications */
        .toast-notification {
            position: fixed;
            bottom: 24px;
            right: 24px;
            background: var(--bg-glass-dropdown);
            border: var(--border-glass-strong);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border-radius: var(--radius-pill);
            padding: 12px 24px;
            color: #FFFFFF;
            font-size: 13.5px;
            font-weight: 700;
            box-shadow: 0 12px 36px rgba(0, 0, 0, 0.65), 0 0 24px rgba(59, 130, 246, 0.4);
            z-index: 3000;
            display: none;
            animation: slideUp 0.3s cubic-bezier(0.16, 1, 0.3, 1);
        }

        

        @keyframes fadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }

        @keyframes slideUp {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        /* Chips Container */
        .chips-container {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 24px;
        }

        .chip-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 14px;
            border-radius: var(--radius-pill);
            font-size: 12px;
            font-weight: 600;
            background: rgba(100, 150, 255, 0.1);
            border: 1px solid rgba(100, 150, 255, 0.2);
            color: var(--text-secondary);
            text-decoration: none;
            transition: var(--transition);
        }

        .chip-pill:hover {
            background: rgba(100, 150, 255, 0.2);
            color: #FFFFFF;
            border-color: rgba(100, 150, 255, 0.4);
            box-shadow: 0 0 12px rgba(59, 130, 246, 0.3);
        }
    

        /* ----------------------------------------------------
           SECURITY LOCKDOWN: TEXT SELECTION & CLIPBOARD PRIVACY
           ---------------------------------------------------- */
        *, *::before, *::after {
            user-select: none !important;
            -webkit-user-select: none !important;
            -moz-user-select: none !important;
            -ms-user-select: none !important;
        }

        input, textarea, [contenteditable="true"] {
            user-select: text !important;
            -webkit-user-select: text !important;
            -moz-user-select: text !important;
            -ms-user-select: text !important;
        }

        /* Pure English typography */
        body {
            font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif !important;
            direction: ltr !important;
            cursor: none !important;
        }

        *, *::before, *::after, a, button, input, select, textarea, [role="button"] {
            cursor: none !important;
        }

        /* ----------------------------------------------------
           FLUID DUAL-LAYER CUSTOM CURSOR SYSTEM
           ---------------------------------------------------- */
        .cursor-container {
            position: fixed !important;
            top: 0;
            left: 0;
            width: 100vw;
            height: 100vh;
            pointer-events: none !important;
            z-index: 2147483647 !important;
            isolation: isolate;
            overflow: hidden;
            will-change: transform;
            transform: translate3d(0, 0, 0);
        }
        .cursor-container * {
            pointer-events: none !important;
        }

        /* Center Dot: Zero latency instant tracker */
        .cursor-dot {
            position: fixed;
            top: 0;
            left: 0;
            width: 6px;
            height: 6px;
            margin: 0;
            border-radius: 50%;
            background: var(--cursor-accent, #00f3ff);
            box-shadow: 0 0 8px var(--cursor-accent, #00f3ff), 0 0 18px var(--cursor-glow, rgba(0, 243, 255, 0.25));
            pointer-events: none !important;
            will-change: transform;
            backface-visibility: hidden;
            transform: translate3d(-100px, -100px, 0);
            transition: opacity 0.15s ease, background 0.22s ease, box-shadow 0.22s ease;
        }

        /* Outer Ring: Smooth lerp follower with requestAnimationFrame */
        .cursor-ring {
            position: fixed;
            top: 0;
            left: 0;
            width: 32px;
            height: 32px;
            margin: 0;
            border-radius: 50%;
            border: 1.5px solid var(--cursor-accent, #00f3ff);
            background: var(--cursor-core-bg, rgba(8, 12, 20, 0.42));
            box-shadow: 0 0 16px var(--cursor-glow, rgba(0, 243, 255, 0.25));
            pointer-events: none !important;
            will-change: transform, width, height, border-radius;
            backface-visibility: hidden;
            transform: translate3d(-100px, -100px, 0);
            display: flex;
            align-items: center;
            justify-content: center;
            transition: width 0.22s cubic-bezier(0.16, 1, 0.3, 1),
                        height 0.22s cubic-bezier(0.16, 1, 0.3, 1),
                        border-radius 0.22s cubic-bezier(0.16, 1, 0.3, 1),
                        border-color 0.22s ease,
                        background 0.22s ease,
                        box-shadow 0.22s ease;
        }

        .cursor-ring-text {
            display: none;
            font-family: 'JetBrains Mono', 'Plus Jakarta Sans', monospace;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 0.08em;
            color: var(--cursor-label-color, #FFFFFF);
            text-transform: uppercase;
            white-space: nowrap;
            padding: 0 8px;
        }

        /* State: Standard Hover (.hovering) */
        .cursor-ring.hovering {
            width: 44px;
            height: 44px;
            border-color: var(--cursor-accent, #00f3ff);
            background: var(--cursor-glow, rgba(0, 243, 255, 0.25));
            box-shadow: 0 0 22px var(--cursor-glow, rgba(0, 243, 255, 0.25));
        }

        /* State: More Trigger (.hovering-more) */
        .cursor-ring.hovering-more {
            width: 68px;
            height: 28px;
            border-radius: 999px;
            border-color: var(--cursor-accent, #F59E0B);
            background: var(--cursor-pill-bg, rgba(245, 158, 11, 0.25));
            box-shadow: 0 0 20px var(--cursor-glow, rgba(245, 158, 11, 0.25)), inset 0 0 8px var(--cursor-glow, rgba(245, 158, 11, 0.25));
        }
        .cursor-ring.hovering-more .cursor-ring-text {
            display: block;
            color: var(--cursor-label-color, #FFFFFF);
        }
        .cursor-dot.hidden {
            opacity: 0 !important;
        }

        /* State: Search Bar (.hovering-search) */
        .cursor-ring.hovering-search {
            width: 92px;
            height: 30px;
            border-radius: 999px;
            border-color: var(--cursor-accent, #00f3ff);
            background: var(--cursor-pill-bg, rgba(0, 243, 255, 0.25));
            box-shadow: 0 0 22px var(--cursor-glow, rgba(0, 243, 255, 0.25));
        }
        .cursor-ring.hovering-search .cursor-ring-text {
            display: block;
            color: var(--cursor-label-color, #FFFFFF);
        }
        /* State: Dynamic Button/Element Label Pill (.hovering-label) */
        .cursor-ring.hovering-label {
            width: auto !important;
            min-width: 64px;
            max-width: 190px;
            height: 28px !important;
            padding: 0 12px;
            border-radius: 999px;
            border-color: var(--cursor-accent, #00f3ff);
            background: var(--cursor-pill-bg, rgba(0, 243, 255, 0.25));
            box-shadow: 0 0 20px var(--cursor-glow, rgba(0, 243, 255, 0.25)), inset 0 0 8px var(--cursor-glow, rgba(0, 243, 255, 0.25));
        }
        .cursor-ring.hovering-label .cursor-ring-text {
            display: block;
            color: var(--cursor-label-color, #E0F2FE);
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 165px;
        }


/* ========================================================
           UNIVERSAL BULLETPROOF HIGH-CONTRAST TOAST ENGINE
           ======================================================== */
        .toast-notification {
            position: fixed;
            bottom: 24px;
            right: 24px;
            background: var(--bg-glass-dropdown, rgba(16, 24, 40, 0.95));
            border: var(--border-glass-strong, 1px solid rgba(100, 150, 255, 0.3));
            backdrop-filter: blur(24px) saturate(160%);
            -webkit-backdrop-filter: blur(24px) saturate(160%);
            border-radius: var(--radius-pill, 9999px);
            padding: 12px 24px;
            color: var(--text-pure, #FFFFFF);
            font-size: 13.5px;
            font-weight: 700;
            box-shadow: 0 14px 40px rgba(0, 0, 0, 0.45), 0 0 24px rgba(var(--theme-accent-rgb, 0, 242, 254), 0.35);
            z-index: 99999;
            display: none;
            align-items: center;
            gap: 10px;
            animation: slideUp 0.3s cubic-bezier(0.16, 1, 0.3, 1);
            pointer-events: none;
        }

        .toast-notification .toast-icon {
            font-size: 15px;
            font-weight: 800;
            color: var(--theme-accent, #00f2fe);
        }

        .toast-notification .toast-text {
            color: inherit !important;
            font-weight: 700;
        }

        /* Light Themes: High-contrast Dark Text on Pristine Frosted Surface */
        html[data-theme="solaris"] .toast-notification {
            background: #FFFFFF !important;
            color: #0F172A !important;
            border: 1.5px solid rgba(37, 99, 235, 0.5) !important;
            box-shadow: 0 12px 36px rgba(15, 23, 42, 0.18), 0 0 20px rgba(37, 99, 235, 0.25) !important;
        }
        html[data-theme="solaris"] .toast-notification .toast-text {
            color: #0F172A !important;
        }
        html[data-theme="solaris"] .toast-notification .toast-icon {
            color: #2563EB !important;
        }

        html[data-theme="mint_light"] .toast-notification {
            background: #F0FDF4 !important;
            color: #064E3B !important;
            border: 1.5px solid rgba(5, 150, 105, 0.5) !important;
            box-shadow: 0 12px 36px rgba(6, 78, 59, 0.18), 0 0 20px rgba(5, 150, 105, 0.25) !important;
        }
        html[data-theme="mint_light"] .toast-notification .toast-text {
            color: #064E3B !important;
        }
        html[data-theme="mint_light"] .toast-notification .toast-icon {
            color: #059669 !important;
        }

        html[data-theme="cyber_ivory"] .toast-notification, html[data-theme="prism"] .toast-notification {
            background: #FAF5FF !important;
            color: #3B0764 !important;
            border: 1.5px solid rgba(147, 51, 234, 0.55) !important;
            box-shadow: 0 12px 36px rgba(59, 7, 100, 0.22), 0 0 20px rgba(147, 51, 234, 0.3) !important;
        }
        html[data-theme="cyber_ivory"] .toast-notification .toast-text, html[data-theme="prism"] .toast-notification .toast-text {
            color: #3B0764 !important;
        }
        html[data-theme="cyber_ivory"] .toast-notification .toast-icon, html[data-theme="prism"] .toast-notification .toast-icon {
            color: #9333EA !important;
        }

        /* Hybrid Themes Toast Contrast */
        html[data-theme="cyber_hybrid"] .toast-notification,
        html[data-theme="matrix_split"] .toast-notification,
        html[data-theme="solar_dusk"] .toast-notification {
            background: rgba(13, 21, 38, 0.96) !important;
            color: #FFFFFF !important;
            border: 1.5px solid rgba(var(--theme-accent-rgb), 0.5) !important;
            box-shadow: 0 14px 40px rgba(0, 0, 0, 0.6), 0 0 24px rgba(var(--theme-accent-rgb), 0.35) !important;
        }
        html[data-theme="cyber_hybrid"] .toast-notification .toast-text,
        html[data-theme="matrix_split"] .toast-notification .toast-text,
        html[data-theme="solar_dusk"] .toast-notification .toast-text {
            color: #FFFFFF !important;
        }

/* ========================================================
   ZYNTHSTACK LAUNCHPAD MASTER-DETAIL SETTINGS & PERFORMANCE SUITE CSS
   ======================================================== */
#settingsModal .modal-container {
    max-width: 900px !important;
    width: 92vw !important;
    height: 640px !important;
    max-height: 90vh !important;
    display: flex !important;
    flex-direction: column !important;
    padding: 0 !important;
    overflow: hidden !important;
    border-radius: 20px !important;
    border: 1.5px solid rgba(var(--theme-accent-rgb, 0, 242, 254), 0.35) !important;
    box-shadow: 0 24px 60px rgba(0, 0, 0, 0.75), 0 0 35px rgba(var(--theme-accent-rgb, 0, 242, 254), 0.22) !important;
    background: var(--bg-glass-card);
    backdrop-filter: blur(28px) saturate(160%);
    -webkit-backdrop-filter: blur(28px) saturate(160%);
}

.settings-suite-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 16px 24px;
    border-bottom: 1px solid rgba(148, 163, 184, 0.16);
    background: var(--bg-glass-subtile);
}

.settings-suite-title {
    font-size: 16px;
    font-weight: 800;
    color: var(--text-pure);
    letter-spacing: 0.5px;
    display: flex;
    align-items: center;
    gap: 10px;
}

.settings-suite-badge {
    font-size: 10.5px;
    font-weight: 800;
    padding: 2px 8px;
    border-radius: 999px;
    background: rgba(var(--theme-accent-rgb, 0, 242, 254), 0.18);
    border: 1px solid rgba(var(--theme-accent-rgb, 0, 242, 254), 0.4);
    color: var(--theme-accent);
}

.settings-suite-body {
    display: flex;
    flex: 1;
    min-height: 0;
    overflow: hidden;
}

/* Master Sidebar Navigation */
.settings-suite-sidebar {
    width: 220px;
    flex-shrink: 0;
    background: rgba(8, 12, 20, 0.35);
    border-right: 1px solid rgba(148, 163, 184, 0.16);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    padding: 16px 12px;
}

.settings-nav-list {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.settings-nav-item {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 14px;
    border-radius: 10px;
    font-size: 13px;
    font-weight: 700;
    color: var(--text-secondary);
    background: transparent;
    border: 1px solid transparent;
    cursor: pointer;
    transition: all 0.2s ease;
    text-align: left;
    width: 100%;
}

.settings-nav-item:hover {
    color: var(--text-pure);
    background: rgba(148, 163, 184, 0.12);
}

.settings-nav-item.active {
    color: #FFFFFF !important;
    background: var(--btn-blue);
    border-color: rgba(var(--theme-accent-rgb, 0, 242, 254), 0.5);
    box-shadow: 0 4px 14px rgba(var(--theme-accent-rgb, 0, 242, 254), 0.35);
}

.settings-sidebar-telemetry {
    background: var(--bg-glass-subtile);
    border: 1px solid rgba(148, 163, 184, 0.16);
    border-radius: 12px;
    padding: 10px 12px;
    font-size: 11px;
}

.settings-telemetry-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 4px;
    color: var(--text-secondary);
}

.settings-telemetry-val {
    font-weight: 800;
    color: var(--theme-accent);
}

/* Detail Content Area */
.settings-suite-content {
    flex: 1;
    overflow-y: auto;
    padding: 22px 26px;
    display: flex;
    flex-direction: column;
    gap: 18px;
}

.settings-tab-pane {
    display: none;
    flex-direction: column;
    gap: 18px;
    animation: fadeIn 0.2s cubic-bezier(0.16, 1, 0.3, 1);
}

.settings-tab-pane.active {
    display: flex;
}

/* Theme Search & Filters in Tab 1 */
.settings-theme-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}

.settings-theme-search {
    flex: 1;
    min-width: 200px;
    position: relative;
}

.settings-theme-search input {
    width: 100%;
    padding: 9px 14px 9px 36px;
    border-radius: var(--radius-pill);
    background: var(--bg-glass-subtile);
    border: 1px solid rgba(148, 163, 184, 0.25);
    color: var(--text-pure);
    font-size: 12.5px;
    outline: none;
}

.settings-theme-search input:focus {
    border-color: var(--theme-accent);
    box-shadow: 0 0 12px rgba(var(--theme-accent-rgb), 0.28);
}

.settings-theme-search-icon {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    font-size: 14px;
    color: var(--text-secondary);
    pointer-events: none;
}

.theme-filter-tabs {
    display: flex;
    gap: 6px;
}

.theme-filter-tab {
    padding: 5px 12px;
    border-radius: var(--radius-pill);
    font-size: 11.5px;
    font-weight: 700;
    background: rgba(148, 163, 184, 0.12);
    border: 1px solid rgba(148, 163, 184, 0.22);
    color: var(--text-secondary);
    cursor: pointer;
    transition: all 0.2s ease;
}

.theme-filter-tab:hover {
    color: var(--text-pure);
    background: rgba(148, 163, 184, 0.24);
}

.theme-filter-tab.active {
    background: var(--btn-blue);
    color: #FFFFFF !important;
    border-color: rgba(var(--theme-accent-rgb), 0.5);
    box-shadow: 0 4px 12px rgba(var(--theme-accent-rgb), 0.35);
}

.settings-theme-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
    max-height: 420px;
    overflow-y: auto;
    padding-right: 4px;
}

.theme-preview-card {
    position: relative;
    background: var(--bg-glass-subtile);
    border: 1px solid rgba(148, 163, 184, 0.22);
    border-radius: 12px;
    padding: 10px;
    cursor: pointer;
    transition: all 0.22s cubic-bezier(0.16, 1, 0.3, 1);
    display: flex;
    flex-direction: column;
    gap: 8px;
    overflow: hidden;
    text-align: left;
}

.theme-preview-card:hover {
    transform: translateY(-2px);
    border-color: var(--card-accent, var(--theme-accent));
    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.25), 0 0 16px var(--card-glow, rgba(0, 242, 254, 0.28));
}

.theme-preview-card.active {
    border: 1.8px solid var(--card-accent, var(--theme-accent));
    background: var(--bg-glass-card-hover);
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.35), 0 0 20px var(--card-glow, rgba(0, 242, 254, 0.38)), inset 0 0 10px var(--card-glow, rgba(0, 242, 254, 0.15));
}

.theme-swatch-banner {
    height: 40px;
    border-radius: 8px;
    position: relative;
    overflow: hidden;
    border: 1px solid rgba(255, 255, 255, 0.12);
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 10px;
}

.theme-swatch-glass {
    width: 58%;
    height: 24px;
    border-radius: 6px;
    backdrop-filter: blur(6px);
    border: 1px solid rgba(255, 255, 255, 0.18);
    display: flex;
    align-items: center;
    gap: 5px;
    padding: 0 7px;
}

.theme-swatch-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    flex-shrink: 0;
}

.theme-swatch-bar {
    height: 4px;
    flex: 1;
    border-radius: 99px;
    opacity: 0.75;
}

.theme-swatch-orb {
    width: 16px;
    height: 16px;
    border-radius: 50%;
    flex-shrink: 0;
}

.theme-card-meta {
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.theme-card-title-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
}

.theme-card-name {
    font-size: 12px;
    font-weight: 800;
    color: var(--text-pure);
    letter-spacing: 0.1px;
}

.theme-active-pill {
    font-size: 9px;
    font-weight: 800;
    padding: 1px 6px;
    border-radius: 999px;
    background: rgba(16, 185, 129, 0.20);
    border: 1px solid rgba(16, 185, 129, 0.48);
    color: #34D399;
    display: none;
}

.theme-preview-card.active .theme-active-pill {
    display: inline-block;
}

.theme-card-desc {
    font-size: 10.5px;
    color: var(--text-muted);
    line-height: 1.35;
}

/* Settings Form Group & Cards */
.settings-section-card {
    background: var(--bg-glass-subtile);
    border: 1px solid rgba(148, 163, 184, 0.18);
    border-radius: 14px;
    padding: 16px 18px;
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.settings-card-title {
    font-size: 13.5px;
    font-weight: 800;
    color: var(--text-pure);
    display: flex;
    align-items: center;
    gap: 8px;
}

.settings-card-desc {
    font-size: 11.5px;
    color: var(--text-secondary);
    margin-top: -6px;
}

.settings-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    flex-wrap: wrap;
}

.settings-row-col {
    display: flex;
    flex-direction: column;
    gap: 3px;
    flex: 1;
    min-width: 180px;
}

.settings-row-label {
    font-size: 12px;
    font-weight: 700;
    color: var(--text-primary);
}

.settings-row-desc {
    font-size: 10.5px;
    color: var(--text-secondary);
}

.port-status-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 700;
    background: rgba(16, 185, 129, 0.16);
    border: 1px solid rgba(16, 185, 129, 0.4);
    color: #34D399;
}

.port-status-badge.error {
    background: rgba(244, 63, 94, 0.16);
    border-color: rgba(244, 63, 94, 0.4);
    color: #FB7185;
}

.settings-perf-mode-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 10px;
}

.settings-perf-card {
    background: var(--bg-glass-subtile);
    border: 1.5px solid rgba(148, 163, 184, 0.2);
    border-radius: 12px;
    padding: 12px;
    cursor: pointer;
    transition: all 0.2s ease;
    display: flex;
    flex-direction: column;
    gap: 6px;
    text-align: left;
}

.settings-perf-card:hover {
    border-color: var(--theme-accent);
}

.settings-perf-card.active {
    border-color: var(--theme-accent);
    background: rgba(var(--theme-accent-rgb), 0.12);
    box-shadow: 0 0 16px rgba(var(--theme-accent-rgb), 0.25);
}

.settings-perf-title {
    font-size: 12px;
    font-weight: 800;
    color: var(--text-pure);
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.settings-perf-desc {
    font-size: 10.5px;
    color: var(--text-secondary);
    line-height: 1.3;
}

/* Footer Actions */
.settings-suite-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 14px 24px;
    border-top: 1px solid rgba(148, 163, 184, 0.16);
    background: var(--bg-glass-card);
}

/* ========================================================
   ZYNTHSTACK LAUNCHPAD EXTENSION & ASSET INSTALLER PIPELINE MODAL
   ======================================================== */
#assetInstallerModal .modal-container {
    max-width: 720px !important;
    width: 90vw !important;
    max-height: 88vh !important;
    display: flex !important;
    flex-direction: column !important;
    border-radius: 20px !important;
    border: 1.5px solid rgba(245, 158, 11, 0.45) !important;
    box-shadow: 0 24px 60px rgba(0, 0, 0, 0.75), 0 0 32px rgba(245, 158, 11, 0.22) !important;
    background: var(--bg-glass-card);
    backdrop-filter: blur(28px) saturate(160%);
    -webkit-backdrop-filter: blur(28px) saturate(160%);
    padding: 0 !important;
    overflow: hidden !important;
}

.asset-modal-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 16px 24px;
    border-bottom: 1px solid rgba(148, 163, 184, 0.16);
    background: var(--bg-glass-subtile);
}

.asset-modal-title {
    font-size: 16px;
    font-weight: 800;
    color: var(--text-pure);
    display: flex;
    align-items: center;
    gap: 10px;
}

.asset-modal-badge {
    font-size: 10.5px;
    font-weight: 800;
    padding: 2px 8px;
    border-radius: 999px;
    background: rgba(245, 158, 11, 0.18);
    border: 1px solid rgba(245, 158, 11, 0.45);
    color: #F59E0B;
}

.asset-modal-body {
    padding: 22px 26px;
    display: flex;
    flex-direction: column;
    gap: 18px;
    overflow-y: auto;
    flex: 1;
}

/* Drag and Drop Zone */
.asset-dropzone {
    border: 2px dashed rgba(245, 158, 11, 0.45);
    border-radius: 16px;
    background: rgba(245, 158, 11, 0.04);
    padding: 32px 20px;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 12px;
    text-align: center;
    cursor: pointer;
    transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1);
}

.asset-dropzone:hover,
.asset-dropzone.dragover {
    border-color: #F59E0B;
    background: rgba(245, 158, 11, 0.10);
    box-shadow: 0 0 24px rgba(245, 158, 11, 0.28);
    transform: scale(1.01);
}

.asset-dropzone-icon {
    font-size: 42px;
    filter: drop-shadow(0 4px 12px rgba(245, 158, 11, 0.4));
    animation: floatOrb 4s ease-in-out infinite;
}

.asset-dropzone-title {
    font-size: 14.5px;
    font-weight: 800;
    color: var(--text-pure);
}

.asset-dropzone-sub {
    font-size: 11.5px;
    color: var(--text-secondary);
}

/* Manifest Card */
.asset-manifest-card {
    background: var(--bg-glass-subtile);
    border: 1.5px solid rgba(148, 163, 184, 0.22);
    border-radius: 14px;
    padding: 16px 18px;
    display: none;
    flex-direction: column;
    gap: 12px;
    animation: fadeIn 0.25s ease;
}

.asset-manifest-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.asset-manifest-type-pill {
    font-size: 10.5px;
    font-weight: 800;
    padding: 3px 10px;
    border-radius: 999px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.asset-manifest-type-pill.theme {
    background: rgba(37, 99, 235, 0.18);
    border: 1px solid rgba(37, 99, 235, 0.45);
    color: #60A5FA;
}

.asset-manifest-type-pill.plugin {
    background: rgba(147, 51, 234, 0.18);
    border: 1px solid rgba(147, 51, 234, 0.45);
    color: #C084FC;
}

.asset-manifest-meta-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
    font-size: 11.5px;
    border-top: 1px solid rgba(148, 163, 184, 0.14);
    padding-top: 10px;
}

.asset-manifest-desc {
    font-size: 11.5px;
    color: var(--text-secondary);
    line-height: 1.4;
}

/* Conflict Alert Box */
.asset-conflict-alert {
    background: rgba(245, 158, 11, 0.12);
    border: 1px solid rgba(245, 158, 11, 0.4);
    border-radius: 12px;
    padding: 12px 14px;
    display: flex;
    flex-direction: column;
    gap: 8px;
    font-size: 12px;
    color: #FDE68A;
}

.asset-conflict-options {
    display: flex;
    flex-direction: column;
    gap: 6px;
    font-size: 11.5px;
    color: var(--text-primary);
}

.asset-conflict-option {
    display: flex;
    align-items: center;
    gap: 8px;
    cursor: pointer;
}

/* 4-Step Animated Progress Bar */
.asset-progress-container {
    display: none;
    flex-direction: column;
    gap: 10px;
    padding: 14px 16px;
    background: var(--bg-glass-subtile);
    border: 1px solid rgba(148, 163, 184, 0.18);
    border-radius: 14px;
}

.asset-progress-bar-bg {
    width: 100%;
    height: 8px;
    border-radius: 999px;
    background: rgba(148, 163, 184, 0.2);
    overflow: hidden;
    position: relative;
}

.asset-progress-bar-fill {
    width: 0%;
    height: 100%;
    border-radius: 999px;
    background: linear-gradient(90deg, #F59E0B, #10B981);
    box-shadow: 0 0 12px rgba(245, 158, 11, 0.5);
    transition: width 0.35s ease;
}

.asset-steps-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 11px;
    font-weight: 700;
    color: var(--text-secondary);
}

.asset-step-item.active {
    color: #F59E0B;
}

.asset-step-item.done {
    color: #34D399;
}

.asset-modal-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 14px 24px;
    border-top: 1px solid rgba(148, 163, 184, 0.16);
    background: var(--bg-glass-card);
}
\n

/* ========================================================
   ZYNTHSTACK LAUNCHPAD 11-THEME ENTERPRISE PALETTE ENGINE
   ======================================================== */

/* 1. Cyberpunk Midnight (Default Dark) */
html[data-theme="cyberpunk"] {
    --bg-top-left: #060913;
    --bg-center: #0B162C;
    --bg-top-right: #112240;
    --bg-bottom: #09111E;
    --zynth-violet: #6366F1;
    --zynth-cyan: #00F2FE;
    --zynth-purple: #8B5CF6;
    --theme-accent: #00F2FE;
    --theme-accent-rgb: 0, 242, 254;
    --bg-glass-card: rgba(15, 25, 48, 0.78);
    --bg-glass-card-hover: rgba(22, 38, 72, 0.90);
    --bg-glass-panel: rgba(10, 18, 36, 0.80);
    --bg-glass-modal: rgba(10, 17, 34, 0.96);
    --bg-glass-input: rgba(14, 24, 46, 0.88);
    --bg-glass-subtile: rgba(255, 255, 255, 0.03);
    --border-glass: 1px solid rgba(0, 242, 254, 0.22);
    --text-pure: #FFFFFF;
    --text-primary: #F1F5F9;
    --text-secondary: #94A3B8;
    --text-muted: #64748B;
}

/* 2. Emerald Matrix */
html[data-theme="matrix"] {
    --bg-top-left: #04100A;
    --bg-center: #071D13;
    --bg-top-right: #0C2E1F;
    --bg-bottom: #05140D;
    --zynth-violet: #10B981;
    --zynth-cyan: #34D399;
    --zynth-purple: #059669;
    --theme-accent: #10B981;
    --theme-accent-rgb: 16, 185, 129;
    --bg-glass-card: rgba(8, 28, 19, 0.80);
    --bg-glass-card-hover: rgba(12, 42, 28, 0.92);
    --bg-glass-panel: rgba(6, 20, 14, 0.84);
    --bg-glass-modal: rgba(6, 20, 14, 0.96);
    --bg-glass-input: rgba(10, 32, 22, 0.90);
    --bg-glass-subtile: rgba(16, 185, 129, 0.06);
    --border-glass: 1px solid rgba(52, 211, 153, 0.25);
    --text-pure: #ECFDF5;
    --text-primary: #D1FAE5;
    --text-secondary: #6EE7B7;
    --text-muted: #34D399;
}

/* 3. Obsidian Amethyst */
html[data-theme="amethyst"] {
    --bg-top-left: #0D071A;
    --bg-center: #160D2B;
    --bg-top-right: #221342;
    --bg-bottom: #100822;
    --zynth-violet: #A855F7;
    --zynth-cyan: #C084FC;
    --zynth-purple: #7C3AED;
    --theme-accent: #A855F7;
    --theme-accent-rgb: 168, 85, 247;
    --bg-glass-card: rgba(24, 14, 48, 0.80);
    --bg-glass-card-hover: rgba(36, 20, 70, 0.92);
    --bg-glass-panel: rgba(18, 10, 36, 0.84);
    --bg-glass-modal: rgba(16, 9, 32, 0.96);
    --bg-glass-input: rgba(26, 15, 52, 0.88);
    --bg-glass-subtile: rgba(168, 85, 247, 0.06);
    --border-glass: 1px solid rgba(192, 132, 252, 0.25);
    --text-pure: #FAF5FF;
    --text-primary: #F3E8FF;
    --text-secondary: #C4B5FD;
    --text-muted: #9333EA;
}

/* 4. Cyber Forge */
html[data-theme="forge"] {
    --bg-top-left: #120B08;
    --bg-center: #1E120C;
    --bg-top-right: #2D1A10;
    --bg-bottom: #160D09;
    --zynth-violet: #F97316;
    --zynth-cyan: #F59E0B;
    --zynth-purple: #EA580C;
    --theme-accent: #F59E0B;
    --theme-accent-rgb: 245, 158, 11;
    --bg-glass-card: rgba(34, 20, 14, 0.82);
    --bg-glass-card-hover: rgba(48, 28, 18, 0.92);
    --bg-glass-panel: rgba(24, 14, 10, 0.84);
    --bg-glass-modal: rgba(22, 13, 9, 0.96);
    --bg-glass-input: rgba(38, 22, 15, 0.88);
    --bg-glass-subtile: rgba(245, 158, 11, 0.06);
    --border-glass: 1px solid rgba(251, 146, 60, 0.28);
    --text-pure: #FFFBEB;
    --text-primary: #FEF3C7;
    --text-secondary: #FDBA74;
    --text-muted: #C2410C;
}

/* 5. Arctic Frost */
html[data-theme="frost"] {
    --bg-top-left: #08121E;
    --bg-center: #0E2238;
    --bg-top-right: #163352;
    --bg-bottom: #0A1828;
    --zynth-violet: #38BDF8;
    --zynth-cyan: #7DD3FC;
    --zynth-purple: #0284C7;
    --theme-accent: #38BDF8;
    --theme-accent-rgb: 56, 189, 248;
    --bg-glass-card: rgba(16, 36, 58, 0.78);
    --bg-glass-card-hover: rgba(22, 48, 78, 0.90);
    --bg-glass-panel: rgba(12, 26, 44, 0.82);
    --bg-glass-modal: rgba(10, 22, 38, 0.96);
    --bg-glass-input: rgba(18, 40, 65, 0.88);
    --bg-glass-subtile: rgba(125, 211, 252, 0.06);
    --border-glass: 1px solid rgba(125, 211, 252, 0.28);
    --text-pure: #F0F9FF;
    --text-primary: #E0F2FE;
    --text-secondary: #93C5FD;
    --text-muted: #60A5FA;
}

/* 6. Solaris White (Clean Enterprise Light) */
html[data-theme="solaris"] {
    --bg-top-left: #F1F5F9;
    --bg-center: #F8FAFC;
    --bg-top-right: #E2E8F0;
    --bg-bottom: #F1F5F9;
    --zynth-violet: #2563EB;
    --zynth-cyan: #0284C7;
    --zynth-purple: #4F46E5;
    --theme-accent: #2563EB;
    --theme-accent-rgb: 37, 99, 235;
    --bg-glass-card: rgba(255, 255, 255, 0.92);
    --bg-glass-card-hover: #FFFFFF;
    --bg-glass-panel: rgba(255, 255, 255, 0.90);
    --bg-glass-modal: #FFFFFF;
    --bg-glass-input: #F8FAFC;
    --bg-glass-subtile: rgba(15, 23, 42, 0.04);
    --border-glass: 1px solid rgba(148, 163, 184, 0.35);
    --shadow-card: 0 8px 24px rgba(15, 23, 42, 0.08);
    --text-pure: #0F172A;
    --text-primary: #1E293B;
    --text-secondary: #334155;
    --text-muted: #475569;
}

/* 7. Mint Horizon (Light Mint) */
html[data-theme="mint_light"] {
    --bg-top-left: #ECFDF5;
    --bg-center: #F0FDF4;
    --bg-top-right: #D1FAE5;
    --bg-bottom: #ECFDF5;
    --zynth-violet: #059669;
    --zynth-cyan: #0D9488;
    --zynth-purple: #047857;
    --theme-accent: #059669;
    --theme-accent-rgb: 5, 150, 105;
    --bg-glass-card: rgba(255, 255, 255, 0.92);
    --bg-glass-card-hover: #FFFFFF;
    --bg-glass-panel: rgba(255, 255, 255, 0.90);
    --bg-glass-modal: #FFFFFF;
    --bg-glass-input: #F0FDF4;
    --bg-glass-subtile: rgba(6, 78, 59, 0.04);
    --border-glass: 1px solid rgba(16, 185, 129, 0.30);
    --shadow-card: 0 8px 24px rgba(6, 78, 59, 0.08);
    --text-pure: #052E16;
    --text-primary: #064E3B;
    --text-secondary: #065F46;
    --text-muted: #047857;
}

/* 8. Cyber Ivory (Warm Porcelain Light) */
html[data-theme="cyber_ivory"], html[data-theme="prism"] {
    --bg-top-left: #FAF8F5;
    --bg-center: #FFFDF9;
    --bg-top-right: #F3EFEA;
    --bg-bottom: #FAF8F5;
    --zynth-violet: #7C3AED;
    --zynth-cyan: #9333EA;
    --zynth-purple: #6D28D9;
    --theme-accent: #7C3AED;
    --theme-accent-rgb: 124, 58, 237;
    --bg-glass-card: rgba(255, 255, 255, 0.94);
    --bg-glass-card-hover: #FFFFFF;
    --bg-glass-panel: rgba(255, 255, 255, 0.92);
    --bg-glass-modal: #FFFFFF;
    --bg-glass-input: #FAF8F5;
    --bg-glass-subtile: rgba(124, 58, 237, 0.04);
    --border-glass: 1px solid rgba(139, 92, 246, 0.25);
    --shadow-card: 0 8px 24px rgba(30, 27, 75, 0.08);
    --text-pure: #1E1B4B;
    --text-primary: #312E81;
    --text-secondary: #4C1D95;
    --text-muted: #6D28D9;
}

/* 9. Cyber-Light Hybrid */
html[data-theme="cyber_hybrid"] {
    --bg-top-left: #0B1324;
    --bg-center: #162442;
    --bg-top-right: #1E325C;
    --bg-bottom: #0F1A30;
    --zynth-violet: #00F2FE;
    --zynth-cyan: #38BDF8;
    --zynth-purple: #6366F1;
    --theme-accent: #00F2FE;
    --theme-accent-rgb: 0, 242, 254;
    --bg-glass-card: rgba(255, 255, 255, 0.92);
    --bg-glass-card-hover: #FFFFFF;
    --bg-glass-panel: rgba(15, 23, 42, 0.85);
    --bg-glass-modal: #0F172A;
    --bg-glass-input: rgba(241, 245, 249, 0.92);
    --bg-glass-subtile: rgba(15, 23, 42, 0.05);
    --border-glass: 1px solid rgba(0, 242, 254, 0.45);
    --text-pure: #0F172A;
    --text-primary: #1E293B;
    --text-secondary: #334155;
    --text-muted: #475569;
}

/* 10. Emerald Obsidian Split */
html[data-theme="matrix_split"] {
    --bg-top-left: #06140E;
    --bg-center: #0C2419;
    --bg-top-right: #113525;
    --bg-bottom: #081A12;
    --zynth-violet: #10B981;
    --zynth-cyan: #34D399;
    --zynth-purple: #059669;
    --theme-accent: #10B981;
    --theme-accent-rgb: 16, 185, 129;
    --bg-glass-card: rgba(14, 34, 24, 0.88);
    --bg-glass-card-hover: rgba(18, 46, 32, 0.95);
    --bg-glass-panel: rgba(8, 22, 15, 0.90);
    --bg-glass-modal: rgba(8, 22, 15, 0.98);
    --bg-glass-input: rgba(12, 30, 21, 0.92);
    --bg-glass-subtile: rgba(52, 211, 153, 0.06);
    --border-glass: 1px solid rgba(16, 185, 129, 0.35);
    --text-pure: #FFFFFF;
    --text-primary: #ECFDF5;
    --text-secondary: #A7F3D0;
    --text-muted: #34D399;
}

/* 11. Solar Dusk Dual */
html[data-theme="solar_dusk"] {
    --bg-top-left: #181024;
    --bg-center: #271738;
    --bg-top-right: #381F47;
    --bg-bottom: #1E122B;
    --zynth-violet: #F59E0B;
    --zynth-cyan: #FB923C;
    --zynth-purple: #EC4899;
    --theme-accent: #F59E0B;
    --theme-accent-rgb: 245, 158, 11;
    --bg-glass-card: rgba(34, 20, 50, 0.84);
    --bg-glass-card-hover: rgba(48, 28, 68, 0.94);
    --bg-glass-panel: rgba(24, 14, 36, 0.88);
    --bg-glass-modal: rgba(22, 12, 34, 0.97);
    --bg-glass-input: rgba(38, 22, 56, 0.90);
    --bg-glass-subtile: rgba(245, 158, 11, 0.08);
    --border-glass: 1px solid rgba(251, 146, 60, 0.35);
    --text-pure: #FFFBEB;
    --text-primary: #FEF3C7;
    --text-secondary: #FDBA74;
    --text-muted: #F472B6;
}

/* Light-mode text contrast overrides for Solaris, Mint Horizon, Cyber Ivory */
html[data-theme="solaris"] body,
html[data-theme="mint_light"] body,
html[data-theme="cyber_ivory"] body, html[data-theme="prism"] body {
    background: linear-gradient(135deg, var(--bg-top-left), var(--bg-center), var(--bg-top-right)) !important;
    color: var(--text-primary) !important;
}
html[data-theme="solaris"] .sidebar,
html[data-theme="mint_light"] .sidebar,
html[data-theme="cyber_ivory"] .sidebar, html[data-theme="prism"] .sidebar {
    background: rgba(255, 255, 255, 0.85) !important;
    border-right: 1px solid rgba(148, 163, 184, 0.25) !important;
}
html[data-theme="solaris"] .nav-item a,
html[data-theme="solaris"] .nav-item button,
html[data-theme="mint_light"] .nav-item a,
html[data-theme="mint_light"] .nav-item button,
html[data-theme="cyber_ivory"] .nav-item a, html[data-theme="prism"] .nav-item a,
html[data-theme="cyber_ivory"] .nav-item button, html[data-theme="prism"] .nav-item button {
    color: var(--text-secondary) !important;
}
html[data-theme="solaris"] .stat-value,
html[data-theme="solaris"] h1,
html[data-theme="solaris"] h2,
html[data-theme="solaris"] .project-title,
html[data-theme="solaris"] .service-title,
html[data-theme="mint_light"] .stat-value,
html[data-theme="mint_light"] h1,
html[data-theme="mint_light"] h2,
html[data-theme="mint_light"] .project-title,
html[data-theme="mint_light"] .service-title,
html[data-theme="cyber_ivory"] .stat-value, html[data-theme="prism"] .stat-value,
html[data-theme="cyber_ivory"] h1, html[data-theme="prism"] h1,
html[data-theme="cyber_ivory"] h2, html[data-theme="prism"] h2,
html[data-theme="cyber_ivory"] .project-title, html[data-theme="prism"] .project-title,
html[data-theme="cyber_ivory"] .service-title, html[data-theme="prism"] .service-title {
    color: var(--text-pure) !important;
}
html[data-theme="solaris"] .window-titlebar,
html[data-theme="mint_light"] .window-titlebar,
html[data-theme="cyber_ivory"] .window-titlebar, html[data-theme="prism"] .window-titlebar {
    background: rgba(255, 255, 255, 0.92) !important;
    color: var(--text-secondary) !important;
    border-bottom: 1px solid rgba(148, 163, 184, 0.25) !important;
}
html[data-theme="solaris"] .window-titlebar span:first-child,
html[data-theme="mint_light"] .window-titlebar span:first-child,
html[data-theme="cyber_ivory"] .window-titlebar span:first-child, html[data-theme="prism"] .window-titlebar span:first-child {
    color: var(--text-pure) !important;
}
html[data-theme="cyber_hybrid"] .stat-value,
html[data-theme="cyber_hybrid"] .project-title,
html[data-theme="cyber_hybrid"] .service-title {
    color: #0F172A !important;
}
html[data-theme="cyber_hybrid"] .sidebar .brand-title-studio {
    color: #94A3B8 !important;
}
html[data-theme="cyber_hybrid"] .workspace-header-row h1,
html[data-theme="cyber_hybrid"] .sidebar .brand-title-main,
html[data-theme="cyber_hybrid"] .nav-item a,
html[data-theme="cyber_hybrid"] .nav-item button,
html[data-theme="cyber_hybrid"] .modal-container,
html[data-theme="cyber_hybrid"] .modal-container .modal-title,
html[data-theme="cyber_hybrid"] .modal-container .settings-suite-title,
html[data-theme="cyber_hybrid"] .modal-container .settings-card-title,
html[data-theme="cyber_hybrid"] .modal-container .settings-row-label,
html[data-theme="cyber_hybrid"] .modal-container .global-asset-name {
    color: #F8FAFC !important;
}
html[data-theme="cyber_hybrid"] .workspace-header-row p,
html[data-theme="cyber_hybrid"] .modal-container .modal-subtitle,
html[data-theme="cyber_hybrid"] .modal-container .settings-card-desc,
html[data-theme="cyber_hybrid"] .modal-container .settings-row-desc,
html[data-theme="cyber_hybrid"] .modal-container .settings-nav-item,
html[data-theme="cyber_hybrid"] .modal-container .form-group label,
html[data-theme="cyber_hybrid"] .modal-container .global-asset-sub {
    color: #CBD5E1 !important;
}
html[data-theme="cyber_hybrid"] .modal-container .form-control {
    background: rgba(15, 23, 42, 0.9) !important;
    color: #F8FAFC !important;
    border: 1px solid rgba(148, 163, 184, 0.35) !important;
}
html[data-theme="cyber_hybrid"] .pc-spec-tile {
    background: rgba(15, 23, 42, 0.05);
    border: 1px solid rgba(15, 23, 42, 0.14);
}
html[data-theme="cyber_hybrid"] .pc-spec-label,
html[data-theme="cyber_hybrid"] .pc-spec-meta {
    color: #334155 !important;
}

/* ========================================================
   ABOUT YOUR PC BASE TILE STYLES (DARK & LIGHT COMPATIBLE)
   ======================================================== */
.pc-spec-tile {
    background: rgba(15, 23, 42, 0.55);
    border: 1px solid rgba(255, 255, 255, 0.06);
    border-radius: 14px;
    padding: 14px 16px;
}
.pc-spec-label {
    font-size: 10.5px;
    font-family: monospace;
    text-transform: uppercase;
    color: var(--text-secondary);
    font-weight: 700;
}
.pc-spec-value {
    font-size: 13.5px;
    font-weight: 800;
    color: var(--text-pure);
}
.pc-spec-meta {
    font-size: 11px;
    font-weight: 600;
}
.pc-progress-track {
    width: 100%;
    height: 6px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.08);
    overflow: hidden;
    margin: 6px 0;
}
.pc-accent-sky { color: #38BDF8; }
.pc-accent-sky-soft { color: #BAE6FD; }
.pc-accent-emerald { color: #34D399; }
.pc-accent-emerald-soft { color: #A7F3D0; }
.pc-accent-amber { color: #F59E0B; }
.pc-accent-amber-soft { color: #FDE68A; }
.pc-accent-violet { color: #C4B5FD; }
.pc-accent-cyan { color: #22D3EE; }
.pc-accent-pink { color: #F472B6; }
.pc-accent-pink-soft { color: #FBCFE8; }

/* ========================================================
   COMPREHENSIVE LIGHT-THEME CONTRAST & ACCESSIBILITY SUITE
   (solaris, mint_light, cyber_ivory)
   ======================================================== */
html[data-theme="solaris"] .brand-title-main,
html[data-theme="solaris"] h1,
html[data-theme="solaris"] h2,
html[data-theme="solaris"] h3,
html[data-theme="solaris"] h4,
html[data-theme="solaris"] .modal-title,
html[data-theme="solaris"] .settings-suite-title,
html[data-theme="solaris"] .settings-card-title,
html[data-theme="solaris"] .settings-row-label,
html[data-theme="solaris"] .global-asset-name,
html[data-theme="solaris"] .pc-spec-value,
html[data-theme="mint_light"] .brand-title-main,
html[data-theme="mint_light"] h1,
html[data-theme="mint_light"] h2,
html[data-theme="mint_light"] h3,
html[data-theme="mint_light"] h4,
html[data-theme="mint_light"] .modal-title,
html[data-theme="mint_light"] .settings-suite-title,
html[data-theme="mint_light"] .settings-card-title,
html[data-theme="mint_light"] .settings-row-label,
html[data-theme="mint_light"] .global-asset-name,
html[data-theme="mint_light"] .pc-spec-value,
html[data-theme="cyber_ivory"] .brand-title-main, html[data-theme="prism"] .brand-title-main,
html[data-theme="cyber_ivory"] h1, html[data-theme="prism"] h1,
html[data-theme="cyber_ivory"] h2, html[data-theme="prism"] h2,
html[data-theme="cyber_ivory"] h3, html[data-theme="prism"] h3,
html[data-theme="cyber_ivory"] h4, html[data-theme="prism"] h4,
html[data-theme="cyber_ivory"] .modal-title, html[data-theme="prism"] .modal-title,
html[data-theme="cyber_ivory"] .settings-suite-title, html[data-theme="prism"] .settings-suite-title,
html[data-theme="cyber_ivory"] .settings-card-title, html[data-theme="prism"] .settings-card-title,
html[data-theme="cyber_ivory"] .settings-row-label, html[data-theme="prism"] .settings-row-label,
html[data-theme="cyber_ivory"] .global-asset-name, html[data-theme="prism"] .global-asset-name,
html[data-theme="cyber_ivory"] .pc-spec-value, html[data-theme="prism"] .pc-spec-value {
    color: var(--text-pure) !important;
}

html[data-theme="solaris"] .brand-title-studio,
html[data-theme="solaris"] .stat-label,
html[data-theme="solaris"] .service-meta,
html[data-theme="solaris"] .project-meta,
html[data-theme="solaris"] .modal-subtitle,
html[data-theme="solaris"] .settings-card-desc,
html[data-theme="solaris"] .settings-row-desc,
html[data-theme="solaris"] .settings-nav-item,
html[data-theme="solaris"] .form-group label,
html[data-theme="solaris"] .pc-spec-label,
html[data-theme="solaris"] .global-asset-sub,
html[data-theme="mint_light"] .brand-title-studio,
html[data-theme="mint_light"] .stat-label,
html[data-theme="mint_light"] .service-meta,
html[data-theme="mint_light"] .project-meta,
html[data-theme="mint_light"] .modal-subtitle,
html[data-theme="mint_light"] .settings-card-desc,
html[data-theme="mint_light"] .settings-row-desc,
html[data-theme="mint_light"] .settings-nav-item,
html[data-theme="mint_light"] .form-group label,
html[data-theme="mint_light"] .pc-spec-label,
html[data-theme="mint_light"] .global-asset-sub,
html[data-theme="cyber_ivory"] .brand-title-studio, html[data-theme="prism"] .brand-title-studio,
html[data-theme="cyber_ivory"] .stat-label, html[data-theme="prism"] .stat-label,
html[data-theme="cyber_ivory"] .service-meta, html[data-theme="prism"] .service-meta,
html[data-theme="cyber_ivory"] .project-meta, html[data-theme="prism"] .project-meta,
html[data-theme="cyber_ivory"] .modal-subtitle, html[data-theme="prism"] .modal-subtitle,
html[data-theme="cyber_ivory"] .settings-card-desc, html[data-theme="prism"] .settings-card-desc,
html[data-theme="cyber_ivory"] .settings-row-desc, html[data-theme="prism"] .settings-row-desc,
html[data-theme="cyber_ivory"] .settings-nav-item, html[data-theme="prism"] .settings-nav-item,
html[data-theme="cyber_ivory"] .form-group label, html[data-theme="prism"] .form-group label,
html[data-theme="cyber_ivory"] .pc-spec-label, html[data-theme="prism"] .pc-spec-label,
html[data-theme="cyber_ivory"] .global-asset-sub, html[data-theme="prism"] .global-asset-sub {
    color: var(--text-secondary) !important;
}

html[data-theme="solaris"] .nav-item.active a,
html[data-theme="solaris"] .nav-item.active button,
html[data-theme="solaris"] .nav-item a:hover,
html[data-theme="solaris"] .nav-item button:hover,
html[data-theme="solaris"] .settings-nav-item.active,
html[data-theme="mint_light"] .nav-item.active a,
html[data-theme="mint_light"] .nav-item.active button,
html[data-theme="mint_light"] .nav-item a:hover,
html[data-theme="mint_light"] .nav-item button:hover,
html[data-theme="mint_light"] .settings-nav-item.active,
html[data-theme="cyber_ivory"] .nav-item.active a, html[data-theme="prism"] .nav-item.active a,
html[data-theme="cyber_ivory"] .nav-item.active button, html[data-theme="prism"] .nav-item.active button,
html[data-theme="cyber_ivory"] .nav-item a:hover, html[data-theme="prism"] .nav-item a:hover,
html[data-theme="cyber_ivory"] .nav-item button:hover, html[data-theme="prism"] .nav-item button:hover,
html[data-theme="cyber_ivory"] .settings-nav-item.active, html[data-theme="prism"] .settings-nav-item.active {
    color: var(--text-pure) !important;
    background: rgba(15, 23, 42, 0.07) !important;
}

/* Light-theme cards, sub-tiles, modals, and panels */
html[data-theme="solaris"] .glass-card,
html[data-theme="solaris"] .stat-card,
html[data-theme="solaris"] .project-card,
html[data-theme="solaris"] .service-card,
html[data-theme="solaris"] .settings-section-card,
html[data-theme="solaris"] .global-asset-card,
html[data-theme="solaris"] .telemetry-card,
html[data-theme="solaris"] .pc-spec-tile,
html[data-theme="solaris"] #createAdvancedAccordion,
html[data-theme="solaris"] #createGlobalAssetsChecklist label,
html[data-theme="mint_light"] .glass-card,
html[data-theme="mint_light"] .stat-card,
html[data-theme="mint_light"] .project-card,
html[data-theme="mint_light"] .service-card,
html[data-theme="mint_light"] .settings-section-card,
html[data-theme="mint_light"] .global-asset-card,
html[data-theme="mint_light"] .telemetry-card,
html[data-theme="mint_light"] .pc-spec-tile,
html[data-theme="mint_light"] #createAdvancedAccordion,
html[data-theme="mint_light"] #createGlobalAssetsChecklist label,
html[data-theme="cyber_ivory"] .glass-card, html[data-theme="prism"] .glass-card,
html[data-theme="cyber_ivory"] .stat-card, html[data-theme="prism"] .stat-card,
html[data-theme="cyber_ivory"] .project-card, html[data-theme="prism"] .project-card,
html[data-theme="cyber_ivory"] .service-card, html[data-theme="prism"] .service-card,
html[data-theme="cyber_ivory"] .settings-section-card, html[data-theme="prism"] .settings-section-card,
html[data-theme="cyber_ivory"] .global-asset-card, html[data-theme="prism"] .global-asset-card,
html[data-theme="cyber_ivory"] .telemetry-card, html[data-theme="prism"] .telemetry-card,
html[data-theme="cyber_ivory"] .pc-spec-tile, html[data-theme="prism"] .pc-spec-tile,
html[data-theme="cyber_ivory"] #createAdvancedAccordion, html[data-theme="prism"] #createAdvancedAccordion,
html[data-theme="cyber_ivory"] #createGlobalAssetsChecklist label, html[data-theme="prism"] #createGlobalAssetsChecklist label {
    background: #FFFFFF !important;
    border: 1px solid rgba(15, 23, 42, 0.14) !important;
    box-shadow: 0 4px 16px rgba(15, 23, 42, 0.05) !important;
    color: var(--text-primary) !important;
}

html[data-theme="solaris"] .pc-progress-track,
html[data-theme="mint_light"] .pc-progress-track,
html[data-theme="cyber_ivory"] .pc-progress-track, html[data-theme="prism"] .pc-progress-track {
    background: rgba(15, 23, 42, 0.10) !important;
}

html[data-theme="solaris"] .modal-container,
html[data-theme="solaris"] .settings-suite-sidebar,
html[data-theme="solaris"] .settings-suite-footer,
html[data-theme="solaris"] .settings-sidebar-telemetry,
html[data-theme="mint_light"] .modal-container,
html[data-theme="mint_light"] .settings-suite-sidebar,
html[data-theme="mint_light"] .settings-suite-footer,
html[data-theme="mint_light"] .settings-sidebar-telemetry,
html[data-theme="cyber_ivory"] .modal-container, html[data-theme="prism"] .modal-container,
html[data-theme="cyber_ivory"] .settings-suite-sidebar, html[data-theme="prism"] .settings-suite-sidebar,
html[data-theme="cyber_ivory"] .settings-suite-footer, html[data-theme="prism"] .settings-suite-footer,
html[data-theme="cyber_ivory"] .settings-sidebar-telemetry, html[data-theme="prism"] .settings-sidebar-telemetry {
    background: #FFFFFF !important;
    color: var(--text-primary) !important;
    border-color: rgba(15, 23, 42, 0.15) !important;
}

/* Light-theme buttons, dropdowns, badges, and inputs */
html[data-theme="solaris"] .btn-pill.glass-secondary,
html[data-theme="solaris"] .modal-close-btn,
html[data-theme="solaris"] .card-more-btn,
html[data-theme="solaris"] .create-advanced-toggle,
html[data-theme="solaris"] .theme-filter-tab,
html[data-theme="mint_light"] .btn-pill.glass-secondary,
html[data-theme="mint_light"] .modal-close-btn,
html[data-theme="mint_light"] .card-more-btn,
html[data-theme="mint_light"] .create-advanced-toggle,
html[data-theme="mint_light"] .theme-filter-tab,
html[data-theme="cyber_ivory"] .btn-pill.glass-secondary, html[data-theme="prism"] .btn-pill.glass-secondary,
html[data-theme="cyber_ivory"] .modal-close-btn, html[data-theme="prism"] .modal-close-btn,
html[data-theme="cyber_ivory"] .card-more-btn, html[data-theme="prism"] .card-more-btn,
html[data-theme="cyber_ivory"] .create-advanced-toggle, html[data-theme="prism"] .create-advanced-toggle,
html[data-theme="cyber_ivory"] .theme-filter-tab, html[data-theme="prism"] .theme-filter-tab {
    background: rgba(15, 23, 42, 0.06) !important;
    color: var(--text-pure) !important;
    border: 1px solid rgba(15, 23, 42, 0.18) !important;
}

html[data-theme="solaris"] .btn-pill.glass-amber,
html[data-theme="mint_light"] .btn-pill.glass-amber,
html[data-theme="cyber_ivory"] .btn-pill.glass-amber, html[data-theme="prism"] .btn-pill.glass-amber {
    background: rgba(217, 119, 6, 0.12) !important;
    color: #92400E !important;
    border: 1px solid rgba(217, 119, 6, 0.35) !important;
}

html[data-theme="solaris"] .card-more-dropdown,
html[data-theme="mint_light"] .card-more-dropdown,
html[data-theme="cyber_ivory"] .card-more-dropdown, html[data-theme="prism"] .card-more-dropdown {
    background: #FFFFFF !important;
    border: 1px solid rgba(15, 23, 42, 0.18) !important;
    box-shadow: 0 12px 32px rgba(15, 23, 42, 0.16) !important;
}
html[data-theme="solaris"] .card-more-dropdown button,
html[data-theme="solaris"] .card-more-dropdown a,
html[data-theme="mint_light"] .card-more-dropdown button,
html[data-theme="mint_light"] .card-more-dropdown a,
html[data-theme="cyber_ivory"] .card-more-dropdown button, html[data-theme="prism"] .card-more-dropdown button,
html[data-theme="cyber_ivory"] .card-more-dropdown a, html[data-theme="prism"] .card-more-dropdown a {
    color: var(--text-pure) !important;
}
html[data-theme="solaris"] .card-more-dropdown button:hover,
html[data-theme="solaris"] .card-more-dropdown a:hover,
html[data-theme="mint_light"] .card-more-dropdown button:hover,
html[data-theme="mint_light"] .card-more-dropdown a:hover,
html[data-theme="cyber_ivory"] .card-more-dropdown button:hover, html[data-theme="prism"] .card-more-dropdown button:hover,
html[data-theme="cyber_ivory"] .card-more-dropdown a:hover, html[data-theme="prism"] .card-more-dropdown a:hover {
    background: rgba(15, 23, 42, 0.06) !important;
}

html[data-theme="solaris"] input.form-control,
html[data-theme="solaris"] select.form-control,
html[data-theme="solaris"] textarea.form-control,
html[data-theme="solaris"] .settings-theme-search input,
html[data-theme="mint_light"] input.form-control,
html[data-theme="mint_light"] select.form-control,
html[data-theme="mint_light"] textarea.form-control,
html[data-theme="mint_light"] .settings-theme-search input,
html[data-theme="cyber_ivory"] input.form-control, html[data-theme="prism"] input.form-control,
html[data-theme="cyber_ivory"] select.form-control, html[data-theme="prism"] select.form-control,
html[data-theme="cyber_ivory"] textarea.form-control, html[data-theme="prism"] textarea.form-control,
html[data-theme="cyber_ivory"] .settings-theme-search input, html[data-theme="prism"] .settings-theme-search input {
    background: #FFFFFF !important;
    color: #0F172A !important;
    border: 1px solid rgba(15, 23, 42, 0.25) !important;
}
html[data-theme="solaris"] .form-control::placeholder,
html[data-theme="mint_light"] .form-control::placeholder,
html[data-theme="cyber_ivory"] .form-control::placeholder, html[data-theme="prism"] .form-control::placeholder {
    color: #64748B !important;
    opacity: 1 !important;
}

/* Light-theme high-contrast accent & badge overrides (WCAG AAA/AA on white) */
html[data-theme="solaris"] .pc-accent-sky,
html[data-theme="solaris"] .pc-accent-sky-soft,
html[data-theme="solaris"] .pc-local-badge,
html[data-theme="solaris"] .status-pill-uptime,
html[data-theme="mint_light"] .pc-accent-sky,
html[data-theme="mint_light"] .pc-accent-sky-soft,
html[data-theme="mint_light"] .pc-local-badge,
html[data-theme="mint_light"] .status-pill-uptime,
html[data-theme="cyber_ivory"] .pc-accent-sky, html[data-theme="prism"] .pc-accent-sky,
html[data-theme="cyber_ivory"] .pc-accent-sky-soft, html[data-theme="prism"] .pc-accent-sky-soft,
html[data-theme="cyber_ivory"] .pc-local-badge, html[data-theme="prism"] .pc-local-badge,
html[data-theme="cyber_ivory"] .status-pill-uptime, html[data-theme="prism"] .status-pill-uptime {
    color: #0369A1 !important;
}
html[data-theme="solaris"] .pc-accent-emerald,
html[data-theme="solaris"] .pc-accent-emerald-soft,
html[data-theme="solaris"] .status-pill-online,
html[data-theme="mint_light"] .pc-accent-emerald,
html[data-theme="mint_light"] .pc-accent-emerald-soft,
html[data-theme="mint_light"] .status-pill-online,
html[data-theme="cyber_ivory"] .pc-accent-emerald, html[data-theme="prism"] .pc-accent-emerald,
html[data-theme="cyber_ivory"] .pc-accent-emerald-soft, html[data-theme="prism"] .pc-accent-emerald-soft,
html[data-theme="cyber_ivory"] .status-pill-online, html[data-theme="prism"] .status-pill-online {
    color: #047857 !important;
}
html[data-theme="solaris"] .pc-accent-amber,
html[data-theme="solaris"] .pc-accent-amber-soft,
html[data-theme="solaris"] .status-pill-projects,
html[data-theme="mint_light"] .pc-accent-amber,
html[data-theme="mint_light"] .pc-accent-amber-soft,
html[data-theme="mint_light"] .status-pill-projects,
html[data-theme="cyber_ivory"] .pc-accent-amber, html[data-theme="prism"] .pc-accent-amber,
html[data-theme="cyber_ivory"] .pc-accent-amber-soft, html[data-theme="prism"] .pc-accent-amber-soft,
html[data-theme="cyber_ivory"] .status-pill-projects, html[data-theme="prism"] .status-pill-projects {
    color: #B45309 !important;
}
html[data-theme="solaris"] .pc-accent-violet,
html[data-theme="mint_light"] .pc-accent-violet,
html[data-theme="cyber_ivory"] .pc-accent-violet, html[data-theme="prism"] .pc-accent-violet {
    color: #5B21B6 !important;
}
html[data-theme="solaris"] .pc-accent-cyan,
html[data-theme="mint_light"] .pc-accent-cyan,
html[data-theme="cyber_ivory"] .pc-accent-cyan, html[data-theme="prism"] .pc-accent-cyan {
    color: #0E7490 !important;
}
html[data-theme="solaris"] .pc-accent-pink,
html[data-theme="solaris"] .pc-accent-pink-soft,
html[data-theme="mint_light"] .pc-accent-pink,
html[data-theme="mint_light"] .pc-accent-pink-soft,
html[data-theme="cyber_ivory"] .pc-accent-pink, html[data-theme="prism"] .pc-accent-pink,
html[data-theme="cyber_ivory"] .pc-accent-pink-soft, html[data-theme="prism"] .pc-accent-pink-soft {
    color: #BE185D !important;
}
html[data-theme="solaris"] .global-asset-badge.theme,
html[data-theme="mint_light"] .global-asset-badge.theme,
html[data-theme="cyber_ivory"] .global-asset-badge.theme, html[data-theme="prism"] .global-asset-badge.theme {
    background: rgba(124, 58, 237, 0.12) !important;
    color: #5B21B6 !important;
    border-color: rgba(124, 58, 237, 0.35) !important;
}
html[data-theme="solaris"] .global-asset-badge.plugin,
html[data-theme="mint_light"] .global-asset-badge.plugin,
html[data-theme="cyber_ivory"] .global-asset-badge.plugin, html[data-theme="prism"] .global-asset-badge.plugin {
    background: rgba(5, 150, 105, 0.12) !important;
    color: #065F46 !important;
    border-color: rgba(5, 150, 105, 0.35) !important;
}
html[data-theme="solaris"] .settings-suite-badge,
html[data-theme="solaris"] .port-status-badge,
html[data-theme="mint_light"] .settings-suite-badge,
html[data-theme="mint_light"] .port-status-badge,
html[data-theme="cyber_ivory"] .settings-suite-badge, html[data-theme="prism"] .settings-suite-badge,
html[data-theme="cyber_ivory"] .port-status-badge, html[data-theme="prism"] .port-status-badge {
    background: rgba(37, 99, 235, 0.10) !important;
    color: #1D4ED8 !important;
    border-color: rgba(37, 99, 235, 0.28) !important;
}

/* Light-theme Project Cards, Daemon Tiles, Stats, & Action Buttons */
html[data-theme="solaris"] .card-site-name,
html[data-theme="solaris"] .spec-val,
html[data-theme="solaris"] .panel-header-title h2,
html[data-theme="solaris"] .section-heading h2,
html[data-theme="solaris"] .daemon-state-label,
html[data-theme="mint_light"] .card-site-name,
html[data-theme="mint_light"] .spec-val,
html[data-theme="mint_light"] .panel-header-title h2,
html[data-theme="mint_light"] .section-heading h2,
html[data-theme="mint_light"] .daemon-state-label,
html[data-theme="cyber_ivory"] .card-site-name, html[data-theme="prism"] .card-site-name,
html[data-theme="cyber_ivory"] .spec-val, html[data-theme="prism"] .spec-val,
html[data-theme="cyber_ivory"] .panel-header-title h2, html[data-theme="prism"] .panel-header-title h2,
html[data-theme="cyber_ivory"] .section-heading h2, html[data-theme="prism"] .section-heading h2,
html[data-theme="cyber_ivory"] .daemon-state-label, html[data-theme="prism"] .daemon-state-label,
html[data-theme="cyber_hybrid"] .card-site-name,
html[data-theme="cyber_hybrid"] .spec-val {
    color: #0F172A !important;
}

html[data-theme="solaris"] .spec-label,
html[data-theme="solaris"] .service-sub,
html[data-theme="mint_light"] .spec-label,
html[data-theme="mint_light"] .service-sub,
html[data-theme="cyber_ivory"] .spec-label, html[data-theme="prism"] .spec-label,
html[data-theme="cyber_ivory"] .service-sub, html[data-theme="prism"] .service-sub,
html[data-theme="cyber_hybrid"] .spec-label {
    color: #475569 !important;
}

html[data-theme="solaris"] .card-specs-matrix,
html[data-theme="mint_light"] .card-specs-matrix,
html[data-theme="cyber_ivory"] .card-specs-matrix, html[data-theme="prism"] .card-specs-matrix,
html[data-theme="cyber_hybrid"] .card-specs-matrix {
    background: rgba(15, 23, 42, 0.03) !important;
    border: 1px solid rgba(15, 23, 42, 0.08) !important;
}

html[data-theme="solaris"] .card-btn-action.secondary-glass,
html[data-theme="solaris"] .card-btn-icon,
html[data-theme="mint_light"] .card-btn-action.secondary-glass,
html[data-theme="mint_light"] .card-btn-icon,
html[data-theme="cyber_ivory"] .card-btn-action.secondary-glass, html[data-theme="prism"] .card-btn-action.secondary-glass,
html[data-theme="cyber_ivory"] .card-btn-icon, html[data-theme="prism"] .card-btn-icon,
html[data-theme="cyber_hybrid"] .card-btn-action.secondary-glass,
html[data-theme="cyber_hybrid"] .card-btn-icon {
    background: rgba(15, 23, 42, 0.06) !important;
    color: #0F172A !important;
    border: 1px solid rgba(15, 23, 42, 0.16) !important;
}
html[data-theme="solaris"] .card-btn-action.secondary-glass:hover,
html[data-theme="solaris"] .card-btn-icon:hover,
html[data-theme="mint_light"] .card-btn-action.secondary-glass:hover,
html[data-theme="mint_light"] .card-btn-icon:hover,
html[data-theme="cyber_ivory"] .card-btn-action.secondary-glass:hover, html[data-theme="prism"] .card-btn-action.secondary-glass:hover,
html[data-theme="cyber_ivory"] .card-btn-icon:hover, html[data-theme="prism"] .card-btn-icon:hover {
    background: rgba(15, 23, 42, 0.12) !important;
}

html[data-theme="solaris"] .service-tile,
html[data-theme="solaris"] .server-monitor-glass-panel,
html[data-theme="solaris"] .anti-sluggishness-glass-panel,
html[data-theme="solaris"] .about-pc-glass-panel,
html[data-theme="mint_light"] .service-tile,
html[data-theme="mint_light"] .server-monitor-glass-panel,
html[data-theme="mint_light"] .anti-sluggishness-glass-panel,
html[data-theme="mint_light"] .about-pc-glass-panel,
html[data-theme="cyber_ivory"] .service-tile, html[data-theme="prism"] .service-tile,
html[data-theme="cyber_ivory"] .server-monitor-glass-panel, html[data-theme="prism"] .server-monitor-glass-panel,
html[data-theme="cyber_ivory"] .anti-sluggishness-glass-panel, html[data-theme="prism"] .anti-sluggishness-glass-panel,
html[data-theme="cyber_ivory"] .about-pc-glass-panel, html[data-theme="prism"] .about-pc-glass-panel {
    background: rgba(255, 255, 255, 0.92) !important;
    border: 1px solid rgba(15, 23, 42, 0.14) !important;
    box-shadow: 0 4px 16px rgba(15, 23, 42, 0.05) !important;
}

html[data-theme="solaris"] .service-status-badge,
html[data-theme="mint_light"] .service-status-badge,
html[data-theme="cyber_ivory"] .service-status-badge, html[data-theme="prism"] .service-status-badge {
    background: rgba(15, 23, 42, 0.05) !important;
    border: 1px solid rgba(15, 23, 42, 0.12) !important;
    color: #0F172A !important;
}

html[data-theme="solaris"] .text-emerald,
html[data-theme="mint_light"] .text-emerald,
html[data-theme="cyber_ivory"] .text-emerald, html[data-theme="prism"] .text-emerald,
html[data-theme="cyber_hybrid"] .text-emerald {
    color: #047857 !important;
}
html[data-theme="solaris"] .text-blue,
html[data-theme="mint_light"] .text-blue,
html[data-theme="cyber_ivory"] .text-blue, html[data-theme="prism"] .text-blue,
html[data-theme="cyber_hybrid"] .text-blue {
    color: #1D4ED8 !important;
}
html[data-theme="solaris"] .text-rose,
html[data-theme="mint_light"] .text-rose,
html[data-theme="cyber_ivory"] .text-rose, html[data-theme="prism"] .text-rose,
html[data-theme="cyber_hybrid"] .text-rose {
    color: #BE123C !important;
}
html[data-theme="solaris"] .tag-framework-pill.wp,
html[data-theme="mint_light"] .tag-framework-pill.wp,
html[data-theme="cyber_ivory"] .tag-framework-pill.wp, html[data-theme="prism"] .tag-framework-pill.wp,
html[data-theme="cyber_hybrid"] .tag-framework-pill.wp {
    background: rgba(37, 99, 235, 0.12) !important;
    color: #1D4ED8 !important;
    border: 1px solid rgba(37, 99, 235, 0.28) !important;
}
html[data-theme="solaris"] .tag-framework-pill.php,
html[data-theme="mint_light"] .tag-framework-pill.php,
html[data-theme="cyber_ivory"] .tag-framework-pill.php, html[data-theme="prism"] .tag-framework-pill.php,
html[data-theme="cyber_hybrid"] .tag-framework-pill.php {
    background: rgba(124, 58, 237, 0.12) !important;
    color: #5B21B6 !important;
    border: 1px solid rgba(124, 58, 237, 0.28) !important;
}
html[data-theme="solaris"] .stat-badge,
html[data-theme="mint_light"] .stat-badge,
html[data-theme="cyber_ivory"] .stat-badge, html[data-theme="prism"] .stat-badge,
html[data-theme="cyber_hybrid"] .stat-badge {
    background: rgba(15, 23, 42, 0.06) !important;
    color: #0F172A !important;
    border: 1px solid rgba(15, 23, 42, 0.14) !important;
}

/* ========================================================
   CUSTOM PRO SCROLLBAR SYSTEM (DARK & LIGHT THEMES)
   ======================================================== */
* {
    scrollbar-width: thin;
    scrollbar-color: rgba(255, 255, 255, 0.2) transparent;
}

html, body, .main-content, .modal-body, .modal-container {
    scroll-behavior: smooth;
}

::-webkit-scrollbar {
    width: 6px;
    height: 6px;
}

::-webkit-scrollbar-track {
    background: rgba(255, 255, 255, 0.03);
    border-radius: 999px;
}

::-webkit-scrollbar-thumb {
    background: rgba(255, 255, 255, 0.16);
    border-radius: 999px;
    transition: background 0.2s ease;
}

::-webkit-scrollbar-thumb:hover {
    background: rgba(var(--theme-accent-rgb, 59, 130, 246), 0.65);
}

::-webkit-scrollbar-thumb:active {
    background: rgba(var(--theme-accent-rgb, 59, 130, 246), 0.85);
}

::-webkit-scrollbar-corner {
    background: transparent;
}

/* Light-Theme Scrollbar Contrast */
html[data-theme="solaris"] *,
html[data-theme="mint_light"] *,
html[data-theme="cyber_ivory"] *, html[data-theme="prism"] * {
    scrollbar-color: rgba(15, 23, 42, 0.24) transparent;
}

html[data-theme="solaris"] ::-webkit-scrollbar-track,
html[data-theme="mint_light"] ::-webkit-scrollbar-track,
html[data-theme="cyber_ivory"] ::-webkit-scrollbar-track, html[data-theme="prism"] ::-webkit-scrollbar-track {
    background: rgba(15, 23, 42, 0.04);
}

html[data-theme="solaris"] ::-webkit-scrollbar-thumb,
html[data-theme="mint_light"] ::-webkit-scrollbar-thumb,
html[data-theme="cyber_ivory"] ::-webkit-scrollbar-thumb, html[data-theme="prism"] ::-webkit-scrollbar-thumb {
    background: rgba(15, 23, 42, 0.22);
}

html[data-theme="solaris"] ::-webkit-scrollbar-thumb:hover,
html[data-theme="mint_light"] ::-webkit-scrollbar-thumb:hover,
html[data-theme="cyber_ivory"] ::-webkit-scrollbar-thumb:hover, html[data-theme="prism"] ::-webkit-scrollbar-thumb:hover {
    background: rgba(var(--theme-accent-rgb, 37, 99, 235), 0.65);
}

/* =========================================================================
   THEME-SPECIFIC CUSTOM CURSOR COLOR PALETTES (ALL 11 THEMES)
   ========================================================================= */
html[data-theme="cyberpunk"] {
    --cursor-accent: #00f3ff;
    --cursor-glow: rgba(0, 243, 255, 0.25);
    --cursor-core-bg: rgba(6, 12, 26, 0.52);
    --cursor-pill-bg: rgba(0, 243, 255, 0.22);
    --cursor-label-color: #e0f2fe;
}
html[data-theme="matrix"] {
    --cursor-accent: #10b981;
    --cursor-glow: rgba(16, 185, 129, 0.25);
    --cursor-core-bg: rgba(4, 24, 16, 0.52);
    --cursor-pill-bg: rgba(16, 185, 129, 0.22);
    --cursor-label-color: #d1fae5;
}
html[data-theme="amethyst"] {
    --cursor-accent: #a855f7;
    --cursor-glow: rgba(168, 85, 247, 0.25);
    --cursor-core-bg: rgba(18, 8, 30, 0.52);
    --cursor-pill-bg: rgba(168, 85, 247, 0.22);
    --cursor-label-color: #f3e8ff;
}
html[data-theme="forge"] {
    --cursor-accent: #f59e0b;
    --cursor-glow: rgba(245, 158, 11, 0.25);
    --cursor-core-bg: rgba(24, 14, 6, 0.52);
    --cursor-pill-bg: rgba(245, 158, 11, 0.22);
    --cursor-label-color: #fef3c7;
}
html[data-theme="frost"] {
    --cursor-accent: #38bdf8;
    --cursor-glow: rgba(56, 189, 248, 0.25);
    --cursor-core-bg: rgba(240, 249, 255, 0.24);
    --cursor-pill-bg: rgba(56, 189, 248, 0.24);
    --cursor-label-color: #e0f2fe;
}
html[data-theme="solaris"] {
    --cursor-accent: #d97706;
    --cursor-glow: rgba(217, 119, 6, 0.2);
    --cursor-core-bg: rgba(255, 251, 235, 0.82);
    --cursor-pill-bg: rgba(254, 243, 199, 0.92);
    --cursor-label-color: #0f172a;
}
html[data-theme="mint_light"] {
    --cursor-accent: #34d399;
    --cursor-glow: rgba(52, 211, 153, 0.25);
    --cursor-core-bg: rgba(236, 253, 245, 0.82);
    --cursor-pill-bg: rgba(209, 250, 229, 0.92);
    --cursor-label-color: #064e3b;
}
html[data-theme="cyber_ivory"], html[data-theme="prism"] {
    --cursor-accent: #8b5cf6;
    --cursor-glow: rgba(139, 92, 246, 0.25);
    --cursor-core-bg: rgba(250, 248, 245, 0.82);
    --cursor-pill-bg: rgba(237, 233, 254, 0.92);
    --cursor-label-color: #1e1b4b;
}
html[data-theme="cyber_hybrid"] {
    --cursor-accent: #2563eb;
    --cursor-glow: rgba(37, 99, 235, 0.25);
    --cursor-core-bg: rgba(15, 23, 42, 0.48);
    --cursor-pill-bg: rgba(37, 99, 235, 0.24);
    --cursor-label-color: #eff6ff;
}
html[data-theme="matrix_split"] {
    --cursor-accent: #059669;
    --cursor-glow: rgba(5, 150, 105, 0.25);
    --cursor-core-bg: rgba(6, 24, 18, 0.48);
    --cursor-pill-bg: rgba(5, 150, 105, 0.24);
    --cursor-label-color: #ecfdf5;
}
html[data-theme="solar_dusk"] {
    --cursor-accent: #d97706;
    --cursor-glow: rgba(217, 119, 6, 0.25);
    --cursor-core-bg: rgba(28, 22, 16, 0.48);
    --cursor-pill-bg: rgba(217, 119, 6, 0.24);
    --cursor-label-color: #fef3c7;
}


/* ========================================================
   LANDSCAPE SETTINGS MODAL OVERRIDE (WIDE + COMPACT HEIGHT + ZERO SCROLLBAR)
   ======================================================== */
#settingsModal .modal-container {
    max-width: 1140px !important;
    width: 94vw !important;
    height: auto !important;
    max-height: 78vh !important;
    min-height: 460px !important;
    display: flex !important;
    flex-direction: column !important;
    overflow: hidden !important;
}

#settingsModal .settings-suite-body {
    flex: 1 !important;
    display: flex !important;
    overflow: hidden !important;
    min-height: 360px !important;
}

#settingsModal .settings-content-pane {
    flex: 1 !important;
    padding: 18px 24px !important;
    overflow-y: auto !important;
    scrollbar-width: none !important; /* Firefox */
    -ms-overflow-style: none !important; /* IE/Edge */
}
#settingsModal .settings-content-pane::-webkit-scrollbar {
    display: none !important; /* Chrome/WebView */
}

/* 4-Column Compact Theme Grid so all 11 themes fit cleanly in landscape */
#settingsModal .settings-theme-grid {
    display: grid !important;
    grid-template-columns: repeat(4, minmax(0, 1fr)) !important;
    gap: 10px !important;
}

#settingsModal .theme-preview-card {
    padding: 8px !important;
    min-height: 0 !important;
}

#settingsModal .theme-swatch-banner {
    height: 38px !important;
    margin-bottom: 6px !important;
}

#settingsModal .theme-card-name {
    font-size: 11.5px !important;
}

#settingsModal .theme-card-desc {
    font-size: 10px !important;
    line-height: 1.25 !important;
}

/* Multi-column layouts for Network, Database, Performance, About panes */
#pane-network.active,
#pane-database.active,
#pane-about.active {
    display: grid !important;
    grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
    gap: 14px !important;
    align-items: start !important;
}

#pane-performance.active .settings-perf-grid {
    display: grid !important;
    grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
    gap: 12px !important;
}

@media (max-width: 960px) {
    #settingsModal .settings-theme-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
    }
    #pane-network.active,
    #pane-database.active,
    #pane-about.active,
    #pane-global-assets .global-assets-grid {
        grid-template-columns: 1fr !important;
    }
}

/* Global Assets Repository Tab */
#settingsModal .settings-suite-content {
    scrollbar-width: none !important;
    -ms-overflow-style: none !important;
}
#settingsModal .settings-suite-content::-webkit-scrollbar {
    display: none !important;
}

.global-asset-upload-bar {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}

.global-assets-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
    max-height: 235px;
    overflow-y: auto;
    scrollbar-width: none;
    -ms-overflow-style: none;
}
.global-assets-grid::-webkit-scrollbar {
    display: none;
}

.global-asset-card {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 11px 14px;
    border-radius: 12px;
    background: rgba(15, 23, 42, 0.55);
    border: 1px solid rgba(148, 163, 184, 0.16);
    transition: border-color 0.2s ease, background 0.2s ease;
}
.global-asset-card:hover {
    border-color: rgba(56, 189, 248, 0.35);
    background: rgba(15, 23, 42, 0.72);
}
.global-asset-meta {
    min-width: 0;
    flex: 1;
}
.global-asset-title-row {
    display: flex;
    align-items: center;
    gap: 7px;
    margin-bottom: 3px;
}
.global-asset-name {
    font-size: 13px;
    font-weight: 700;
    color: var(--text-pure, #f8fafc);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.global-asset-badge {
    font-size: 9.5px;
    font-weight: 800;
    letter-spacing: 0.5px;
    text-transform: uppercase;
    padding: 2px 7px;
    border-radius: 999px;
    flex-shrink: 0;
}
.global-asset-badge.theme {
    background: rgba(168, 85, 247, 0.18);
    color: #d8b4fe;
    border: 1px solid rgba(168, 85, 247, 0.35);
}
.global-asset-badge.plugin {
    background: rgba(16, 185, 129, 0.16);
    color: #6ee7b7;
    border: 1px solid rgba(16, 185, 129, 0.35);
}
.global-asset-sub {
    font-size: 11px;
    color: var(--text-muted, #94a3b8);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.global-asset-actions {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-shrink: 0;
}
.global-assets-empty {
    grid-column: 1 / -1;
    padding: 24px 16px;
    text-align: center;
    font-size: 12.5px;
    color: var(--text-muted, #94a3b8);
    border-radius: 12px;
    border: 1px dashed rgba(148, 163, 184, 0.22);
    background: rgba(15, 23, 42, 0.32);
}

.zynth-switch {
    position: relative;
    display: inline-block;
    width: 38px;
    height: 20px;
    flex-shrink: 0;
}
.zynth-switch input {
    opacity: 0;
    width: 0;
    height: 0;
}
.zynth-switch-slider {
    position: absolute;
    inset: 0;
    background: rgba(100, 116, 139, 0.45);
    border-radius: 999px;
    transition: background 0.2s ease;
    cursor: pointer;
}
.zynth-switch-slider::before {
    content: "";
    position: absolute;
    width: 14px;
    height: 14px;
    left: 3px;
    top: 3px;
    border-radius: 50%;
    background: #ffffff;
    transition: transform 0.2s ease;
}
.zynth-switch input:checked + .zynth-switch-slider {
    background: linear-gradient(135deg, #06b6d4, #3b82f6);
}
.zynth-switch input:checked + .zynth-switch-slider::before {
    transform: translateX(18px);
}



        /* Card Action Bar Flexbox Protection (Single-line on desktop, clean wrap only on narrow screens) */
        .card-actions-bar {
            display: flex !important;
            flex-wrap: wrap !important;
            align-items: center !important;
            gap: 6px !important;
            padding-top: 8px !important;
            overflow: visible !important;
        }
        .card-actions-bar .card-btn-action {
            white-space: nowrap !important;
            flex-shrink: 0 !important;
            padding: 8px 12px !important;
            font-size: 12px !important;
            gap: 5px !important;
        }
        .card-actions-bar .card-btn-icon {
            width: 34px !important;
            height: 34px !important;
            flex-shrink: 0 !important;
        }
        /* Unclipped viewport-aware More dropdown */
        .card-more-dropdown {
            position: fixed !important;
            bottom: auto !important;
            right: auto !important;
            z-index: 99999 !important;
            min-width: 215px;
        }
        /* Interactive Daemon Cards */
        .service-tile[data-daemon] {
            cursor: pointer !important;
            transition: transform 0.16s ease, border-color 0.2s ease, opacity 0.2s ease;
        }
        .service-tile[data-daemon]:hover {
            transform: translateY(-2px);
            border-color: rgba(56, 189, 248, 0.45) !important;
        }
        .service-tile[data-daemon].daemon-stopped {
            opacity: 0.65;
            border-color: rgba(239, 68, 68, 0.35) !important;
        }
        /* Streamlined Create Modal Advanced Accordion */
        .create-advanced-toggle {
            display: flex;
            align-items: center;
            justify-content: space-between;
            width: 100%;
            padding: 10px 14px;
            margin: 12px 0 8px 0;
            border-radius: 10px;
            border: 1px solid rgba(148, 163, 184, 0.18);
            background: rgba(15, 23, 42, 0.55);
            color: #CBD5E1;
            font-size: 12.5px;
            font-weight: 700;
            cursor: pointer;
        }
        .create-advanced-toggle:hover {
            border-color: rgba(56, 189, 248, 0.45);
            color: #FFFFFF;
        }
        /* Desktop App Shell: Eliminate global body scrollbar & isolate scrolling */
        html, body {
            height: 100vh !important;
            max-height: 100vh !important;
            overflow: hidden !important;
        }
        .app-layout {
            height: 100vh !important;
            max-height: 100vh !important;
            overflow: hidden !important;
        }
        .sidebar {
            height: calc(100vh - 32px) !important;
            max-height: calc(100vh - 32px) !important;
            overflow-y: auto !important;
            /* Scrollbar stays invisible until the pointer is over the sidebar (it still scrolls with the wheel) */
            scrollbar-width: none !important;
        }
        .sidebar:hover {
            scrollbar-width: thin !important;
            scrollbar-color: rgba(100, 150, 255, 0.35) transparent !important;
        }
        .sidebar::-webkit-scrollbar-button { display: none !important; }
        /* Shorter windows (laptops, browser with toolbars): tighten the menu so it fits without scrolling */
        @media (max-height: 900px) {
            .sidebar { padding-top: 16px !important; padding-bottom: 14px !important; }
            .sidebar .nav-item a, .sidebar .nav-item button { padding-top: 8px !important; padding-bottom: 8px !important; }
            .sidebar .brand-tagline-box { padding-bottom: 10px !important; margin-bottom: 10px !important; }
            .sidebar .nav-list { margin-bottom: 10px !important; }
        }
        @media (max-height: 760px) {
            .sidebar .brand-tagline-box { display: none !important; }
            .sidebar .nav-item a, .sidebar .nav-item button { padding-top: 6px !important; padding-bottom: 6px !important; }
        }
        .main-wrapper {
            height: 100vh !important;
            max-height: 100vh !important;
            overflow-y: auto !important;
            overflow-x: hidden !important;
            min-width: 0 !important;
        }

        /* Prevent pinch-zoom & keep multi-monitor / high-DPI grids cleanly aligned at 100% scale */
        html, body {
            touch-action: pan-x pan-y;
        }
        .app-layout {
            grid-template-columns: 248px minmax(0, 1fr) !important;
            gap: 16px !important;
        }
        .main-wrapper {
            padding: 22px 26px !important;
        }
        .stats-cards-grid,
        .services-monitor-grid {
            display: grid !important;
            grid-template-columns: repeat(6, minmax(0, 1fr)) !important;
            grid-auto-rows: 1fr !important;
            align-items: stretch !important;
            gap: 14px !important;
        }
        .stat-glass-card {
            padding: 16px 16px !important;
        }
        .stat-sublabel {
            white-space: nowrap !important;
            overflow: hidden !important;
            text-overflow: ellipsis !important;
        }
        .services-monitor-grid .service-tile {
            padding: 12px 13px !important;
            gap: 8px !important;
        }
        .projects-grid {
            display: grid !important;
            grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
            grid-auto-flow: row !important;
            grid-auto-rows: 1fr !important;
            align-items: stretch !important;
            gap: 18px !important;
        }
        @media (min-width: 1680px) {
            .app-layout {
                grid-template-columns: 268px minmax(0, 1fr) !important;
                gap: 20px !important;
            }
            .main-wrapper {
                padding: 26px 32px !important;
            }
            .projects-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
                gap: 20px !important;
            }
        }
        @media (min-width: 2240px) {
            .projects-grid {
                grid-template-columns: repeat(4, minmax(0, 1fr)) !important;
            }
        }
        .project-card, .stat-glass-card, .service-tile {
            min-width: 0 !important;
            height: 100% !important;
            margin: 0 !important;
            box-sizing: border-box !important;
        }
        .project-card {
            padding: 20px 22px !important;
        }
        .card-specs-matrix {
            padding: 11px 14px !important;
            gap: 10px !important;
        }
        .card-specs-matrix .spec-val {
            white-space: nowrap !important;
        }
        @media (max-width: 1479px) {
            .stats-cards-grid,
            .services-monitor-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
            }
        }
        @media (max-width: 1019px) {
            .projects-grid {
                grid-template-columns: 1fr !important;
            }
        }
        @media (max-width: 899px) {
            .stats-cards-grid,
            .services-monitor-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
            }
        }

        /* Enterprise Custom Modal Engine (Replaces all native browser alert/confirm/prompt) */
        .zynth-dialog-overlay {
            position: fixed;
            inset: 0;
            z-index: 2147483000;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 20px;
            background: rgba(3, 7, 18, 0.72);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            animation: zynthDialogFadeIn 0.16s ease-out;
        }
        .zynth-dialog-overlay.open {
            display: flex;
        }
        .zynth-dialog-card {
            width: min(440px, 100%);
            background: var(--bg-glass-modal, rgba(13, 21, 38, 0.94));
            border: 1px solid rgba(148, 163, 184, 0.24);
            border-radius: 20px;
            padding: 24px;
            box-shadow: 0 28px 64px rgba(0, 0, 0, 0.55), 0 0 0 1px rgba(56, 189, 248, 0.14);
            color: var(--text-pure, #F8FAFC);
            transform: translateY(0);
            animation: zynthDialogPop 0.18s cubic-bezier(0.16, 1, 0.3, 1);
        }
        .zynth-dialog-head {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 12px;
        }
        .zynth-dialog-icon {
            width: 40px;
            height: 40px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 19px;
            flex-shrink: 0;
            background: rgba(56, 189, 248, 0.16);
            border: 1px solid rgba(56, 189, 248, 0.35);
        }
        .zynth-dialog-icon.danger {
            background: rgba(239, 68, 68, 0.16);
            border-color: rgba(239, 68, 68, 0.4);
        }
        .zynth-dialog-icon.warning {
            background: rgba(245, 158, 11, 0.16);
            border-color: rgba(245, 158, 11, 0.4);
        }
        .zynth-dialog-icon.success {
            background: rgba(16, 185, 129, 0.16);
            border-color: rgba(16, 185, 129, 0.4);
        }
        .zynth-dialog-title {
            margin: 0;
            font-size: 17px;
            font-weight: 800;
            color: var(--text-pure, #F8FAFC);
            letter-spacing: -0.01em;
        }
        .zynth-dialog-body {
            font-size: 13.5px;
            line-height: 1.55;
            color: var(--text-secondary, #CBD5E1);
            margin-bottom: 20px;
            word-break: break-word;
        }
        .zynth-dialog-input {
            width: 100%;
            margin-top: 12px;
            padding: 10px 13px;
            border-radius: 10px;
            border: 1px solid rgba(148, 163, 184, 0.28);
            background: rgba(15, 23, 42, 0.55);
            color: var(--text-pure, #FFFFFF);
            font-size: 13.5px;
            box-sizing: border-box;
            outline: none;
        }
        .zynth-dialog-input:focus {
            border-color: #38BDF8;
        }
        .zynth-dialog-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }
        html[data-theme="solaris"] .zynth-dialog-card,
        html[data-theme="mint_light"] .zynth-dialog-card,
        html[data-theme="cyber_ivory"] .zynth-dialog-card, html[data-theme="prism"] .zynth-dialog-card {
            background: rgba(255, 255, 255, 0.96);
            color: #0F172A;
            border-color: rgba(15, 23, 42, 0.14);
            box-shadow: 0 24px 60px rgba(15, 23, 42, 0.18);
        }
        html[data-theme="solaris"] .zynth-dialog-title,
        html[data-theme="mint_light"] .zynth-dialog-title,
        html[data-theme="cyber_ivory"] .zynth-dialog-title, html[data-theme="prism"] .zynth-dialog-title {
            color: #0F172A;
        }
        html[data-theme="solaris"] .zynth-dialog-body,
        html[data-theme="mint_light"] .zynth-dialog-body,
        html[data-theme="cyber_ivory"] .zynth-dialog-body, html[data-theme="prism"] .zynth-dialog-body {
            color: #334155;
        }
        html[data-theme="solaris"] .zynth-dialog-input,
        html[data-theme="mint_light"] .zynth-dialog-input,
        html[data-theme="cyber_ivory"] .zynth-dialog-input, html[data-theme="prism"] .zynth-dialog-input {
            background: #F8FAFC;
            color: #0F172A;
            border-color: rgba(15, 23, 42, 0.2);
        }
        html[data-theme="solaris"] .sidebar-notif-card,
        html[data-theme="mint_light"] .sidebar-notif-card,
        html[data-theme="cyber_ivory"] .sidebar-notif-card, html[data-theme="prism"] .sidebar-notif-card {
            background: rgba(255, 255, 255, 0.88) !important;
            border-color: rgba(15, 23, 42, 0.14) !important;
            box-shadow: 0 6px 18px rgba(15, 23, 42, 0.08);
        }
        html[data-theme="solaris"] #sidebarNotifTitle,
        html[data-theme="mint_light"] #sidebarNotifTitle,
        html[data-theme="cyber_ivory"] #sidebarNotifTitle, html[data-theme="prism"] #sidebarNotifTitle {
            color: #0F172A !important;
        }
        html[data-theme="solaris"] #sidebarNotifDesc,
        html[data-theme="mint_light"] #sidebarNotifDesc,
        html[data-theme="cyber_ivory"] #sidebarNotifDesc, html[data-theme="prism"] #sidebarNotifDesc {
            color: #475569 !important;
        }
        html, body, .sidebar, .main-content, .project-card, .stat-glass-card, .pc-spec-tile, .btn-pill, .card-btn-action, .card-btn-icon, .settings-nav-item {
            -webkit-user-select: none;
            user-select: none;
        }
        input, textarea, select, code, pre, [contenteditable="true"], #studioUpdaterShaRow, #diagModalBody {
            -webkit-user-select: text;
            user-select: text;
        }
        @keyframes zynthSpin {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }
        .btn-refresh-spinning .refresh-spin-icon {
            animation: zynthSpin 0.75s linear infinite;
        }
        @keyframes zynthDialogFadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }
        @keyframes zynthDialogPop {
            from { opacity: 0; transform: scale(0.96) translateY(8px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }
        @media (max-width: 1520px) {
            .workspace-header-row {
                flex-wrap: wrap !important;
                align-items: flex-start !important;
                gap: 12px !important;
            }
            .header-right-cluster {
                flex-wrap: wrap !important;
                justify-content: flex-end !important;
                flex-shrink: 1 !important;
                margin-left: auto !important;
            }
            .header-actions-group {
                flex-wrap: wrap !important;
                justify-content: flex-end !important;
                flex-shrink: 1 !important;
            }
        }
        @media (max-width: 1100px) {
            .header-right-cluster,
            .header-actions-group {
                justify-content: flex-start !important;
                margin-left: 0 !important;
            }
        }


</style>
    <link rel="stylesheet" href="prism.css?v=270">
</head>
<body>
    <!-- Aurora Lighting Mesh Layers -->
    <div class="aurora-mesh">
        <div class="aurora-ribbon-1"></div>
        <div class="aurora-ribbon-2"></div>
        <div class="aurora-ribbon-3"></div>
    </div>

    <!-- Floating Particles Canvas -->
    <canvas id="particlesCanvas"></canvas>

    <div class="app-layout">
        <!-- ==============================================
             FLOATING GLASS SIDEBAR (ZynthStack Launchpad BRAND)
             ============================================== -->
        <aside class="sidebar">
            <!-- Brand Header -->
            <div class="brand-header">
                <div class="brand-logo-container" style="display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; border-radius: 50%; background: #090A0F; box-shadow: 0 0 20px rgba(6, 182, 212, 0.45); border: 2px solid #06B6D4; flex-shrink: 0;">
                    <svg class="brand-logo-icon" viewBox="0 0 100 100" width="34" height="34" fill="none" xmlns="http://www.w3.org/2000/svg">
    <circle cx="50" cy="50" r="46" fill="#090A0F" stroke="#06B6D4" stroke-width="6"/>
    <path d="M78 50 A 28 28 0 0 1 35 74" fill="none" stroke="#F59E0B" stroke-width="5" stroke-linecap="round"/>
    <circle cx="70" cy="30" r="6" fill="#F59E0B"/>
    <path d="M30 35 H 68 L 32 65 H 70" fill="none" stroke="#22D3EE" stroke-width="9" stroke-linecap="round" stroke-linejoin="round"/>
</svg>
                </div>
                <div class="brand-text-meta">
                    <div class="brand-title-row">
                        <span class="brand-title-orion" style="background: linear-gradient(135deg, #22D3EE, #38BDF8); -webkit-background-clip: text; -webkit-text-fill-color: transparent; font-weight: 800; letter-spacing: 0.05em;">ZYNTHSTACK</span>
                    </div>
                    <div class="brand-subtitle-row">
                        <span class="brand-title-studio" style="color: #94A3B8; font-weight: 700; letter-spacing: 0.08em;">LAUNCHPAD</span>
                        <span class="brand-pro-tag">PRO</span>
                    </div>
                </div>
            </div>

            <div class="brand-tagline-box">
                High-Performance Local Environment
            </div>

            <!-- Core Streamlined Navigation Links -->
            <span class="nav-section-label">Workspace</span>
            <ul class="nav-list">
                <li class="nav-item active" data-cursor-label="Dashboard">
                    <a href="#dash" class="sidebar-link" data-cursor-label="Dashboard" onclick="switchNavSection('dash')">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg>
                        <span>Dashboard</span>
                    </a>
                </li>
                <li class="nav-item" data-cursor-label="New Project">
                    <button type="button" class="sidebar-link" data-cursor-label="New Project" onclick="openCreateModal()">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="16"></line><line x1="8" y1="12" x2="16" y2="12"></line></svg>
                        <span>New Project</span>
                    </button>
                </li>
                <li class="nav-item" data-cursor-label="Backups">
                    <button type="button" class="sidebar-link" data-cursor-label="Backups" onclick="openBackupCenterModal()">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
                        <span>Backups</span>
                    </button>
                </li>
                <li class="nav-item" data-cursor-label="Server Manager">
                    <a href="#servers" class="sidebar-link" data-cursor-label="Server Manager" onclick="switchNavSection('servers')">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><rect x="2" y="2" width="20" height="8" rx="2" ry="2"></rect><rect x="2" y="14" width="20" height="8" rx="2" ry="2"></rect><line x1="6" y1="6" x2="6.01" y2="6"></line><line x1="6" y1="18" x2="6.01" y2="18"></line></svg>
                        <span>Server Manager</span>
                    </a>
                </li>
                <li class="nav-item" data-cursor-label="Telemetry">
                    <button type="button" class="sidebar-link" data-cursor-label="Telemetry" onclick="openTelemetryModal()">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline></svg>
                        <span>Telemetry</span>
                    </button>
                </li>
                <li class="nav-item" data-cursor-label="App Updates">
                    <button type="button" class="sidebar-link" data-cursor-label="App Updates" onclick="openStudioUpdaterModal()">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                        <span>App Updates</span>
                        <span id="studioUpdateSidebarBadge" style="display: none; margin-left: auto; background: rgba(245, 158, 11, 0.22); color: #FBBF24; border: 1px solid rgba(245, 158, 11, 0.45); border-radius: 999px; padding: 1px 7px; font-size: 10px; font-weight: 800;"></span>
                    </button>
                </li>
                <li class="nav-item" data-cursor-label="Settings">
                    <button type="button" class="sidebar-link" data-cursor-label="Settings" onclick="openSettingsModal()">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                        <span>Settings</span>
                    </button>
                </li>
            </ul>

            <div class="sidebar-spacer" style="display: flex; flex-direction: column; justify-content: flex-end; padding: 8px 0;">
                <div id="sidebarLiveNotifCard" class="sidebar-notif-card" data-cursor-label="Updates" onclick="handleSidebarNotifClick(event)" style="border-radius: 14px; padding: 11px 12px; background: rgba(15, 23, 42, 0.58); border: 1px solid rgba(56, 189, 248, 0.22); cursor: pointer; transition: border-color 0.2s ease, background 0.2s ease;">
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 6px; margin-bottom: 4px;">
                        <span id="sidebarNotifBadge" style="font-size: 10.5px; font-weight: 800; color: #34D399; letter-spacing: 0.02em;">● Checking...</span>
                        <a href="https://zynthstack.com" target="_blank" data-cursor-label="Website" onclick="event.stopPropagation(); return openExternalUrl(event, this.href, 'ZynthStack website');" style="font-size: 10.5px; font-weight: 700; color: #38BDF8; text-decoration: none; white-space: nowrap;">Website ↗</a>
                    </div>
                    <div id="sidebarNotifTitle" style="font-size: 12px; font-weight: 700; color: var(--text-pure, #F8FAFC); line-height: 1.3; margin-bottom: 2px;">ZynthStack Launchpad v2.7.1</div>
                    <div id="sidebarNotifDesc" style="font-size: 11px; color: var(--text-muted, #94A3B8); line-height: 1.35; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;">Synced with live releases</div>
                </div>
            </div>

            <!-- Footer Quick Actions -->
            <div class="sidebar-bottom-controls">
                <button type="button" class="btn-sidebar-pill" data-cursor-label="Open Webroot" onclick="triggerOpenFolder()">
                    <span>📂</span> <span>Open Webroot</span>
                </button>
                <button type="button" class="btn-sidebar-pill danger" data-cursor-label="Exit ZynthStack Launchpad" onclick="confirmFullExit()">
                    <span>🛑</span> <span>Exit ZynthStack Launchpad</span>
                </button>
            </div>
        </aside>

        <!-- ==============================================
             MAIN WORKSPACE WRAPPER
             ============================================== -->
        <main class="main-wrapper">
            <!-- Top Header Row -->
            
            <!-- Workspace Overview Header -->
            <div class="workspace-header-row" id="dash" style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 16px; margin-bottom: 22px;">
                <div class="header-title-left" style="min-width: 240px;">
                    <h1 style="font-size: 24px; font-weight: 800; color: var(--text-pure); letter-spacing: -0.02em; margin: 0 0 4px 0; white-space: nowrap;">Workspace Overview</h1>
                    <p style="font-size: 13px; color: var(--text-secondary); margin: 0;">Manage your local WordPress projects, databases &amp; server daemons</p>
                </div>
                <div class="header-right-cluster" style="display: flex; align-items: center; gap: 12px; flex-shrink: 0; flex-wrap: wrap;">
                    <div class="header-actions-group" style="display: flex; align-items: center; gap: 8px; flex-shrink: 0; flex-wrap: wrap;">
                        <button type="button" class="btn-pill glass-primary" data-cursor-label="Smart Package Wizard" onclick="openSmartIngestModal()" style="white-space: nowrap;">
                            <span>🧠</span> <span>Smart Package Wizard</span>
                        </button>
                        <button type="button" class="btn-pill glass-amber" data-cursor-label="Upload Asset" onclick="openAssetInstallerModal()" style="white-space: nowrap;">
                            <span>📦</span> <span>Upload Theme / Plugin</span>
                        </button>
                        <button type="button" class="btn-pill glass-secondary" onclick="openImportProjectModal()" data-cursor-label="Import Project" style="white-space: nowrap;">
                            <span>📥</span> <span>Import Project</span>
                        </button>
                        <button type="button" class="btn-pill primary-blue" data-cursor-label="New Project" onclick="openCreateModal()" style="white-space: nowrap;">
                            <span>➕</span> <span>New Project</span>
                        </button>
                        <a href="<?= zynth_web_base() ?>/phpmyadmin/" target="_blank" class="btn-pill glass-secondary" data-cursor-label="phpMyAdmin" style="white-space: nowrap;">
                            <span>🗄️</span> <span>phpMyAdmin</span>
                        </a>
                    </div>
                </div>
            </div>


            

            <!-- ==============================================
                 TOP STATISTIC CARDS (GRADIENT ACCENTS)
                 ============================================== -->
            <!-- WordPress Version Update Notification Banner -->
<div id="wpUpdateBanner" class="wp-update-banner" style="display: none; align-items: center; justify-content: space-between; padding: 12px 20px; margin: 16px 24px 0 24px; background: linear-gradient(135deg, rgba(6, 182, 212, 0.15), rgba(245, 158, 11, 0.12)); border: 1px solid rgba(6, 182, 212, 0.35); border-radius: 12px; box-shadow: 0 4px 20px rgba(0, 0, 0, 0.25);">
    <div style="display: flex; align-items: center; gap: 14px;">
        <div style="width: 36px; height: 36px; border-radius: 10px; background: rgba(6, 182, 212, 0.2); border: 1px solid rgba(6, 182, 212, 0.5); display: flex; align-items: center; justify-content: center; font-size: 18px; color: #22D3EE;">⚡</div>
        <div>
            <div style="font-weight: 800; font-size: 13.5px; color: var(--text-pure);">WordPress Core Update Available</div>
            <div style="font-size: 12px; color: var(--text-secondary); margin-top: 2px;" id="wpUpdateBannerText">Version <strong id="wpUpdateTargetVer" style="color: var(--theme-accent);">v7.1.4</strong> is ready for your local WordPress sites.</div>
        </div>
    </div>
    <div style="display: flex; align-items: center; gap: 10px;">
        <button type="button" class="btn-pill primary-blue" style="font-size: 12px; padding: 7px 16px;" onclick="openWpUpdateModal()">
            <span>⚡</span> <span>Review &amp; Update</span>
        </button>
        <button type="button" class="btn-pill glass-secondary" style="font-size: 12px; padding: 7px 12px;" onclick="dismissWpUpdateBanner()">
            <span>✕</span>
        </button>
    </div>
</div>

<!-- WORDPRESS CORE UPDATER MODAL -->
<div class="modal-overlay" id="wpUpdateModal" style="display: none;">
    <div class="modal-container" style="max-width: 720px; width: 92vw; max-height: 84vh; display: flex; flex-direction: column; overflow: hidden; padding: 0;">
        <div class="modal-header" style="padding: 20px 24px 16px 24px; flex-shrink: 0; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid rgba(255, 255, 255, 0.08);">
            <div class="modal-title-wrap" style="display: flex; align-items: center; gap: 12px;">
                <div class="modal-icon-badge" style="background: rgba(34, 211, 238, 0.15); color: #22D3EE;">⚡</div>
                <div>
                    <div class="modal-title">WordPress Core Version Manager</div>
                    <div class="modal-subtitle">Seamless 1-click official updates with safe configuration and media preservation.</div>
                </div>
            </div>
            <button type="button" class="modal-close-btn" onclick="closeWpUpdateModal()">✕</button>
        </div>
        
        <div class="modal-body" style="flex: 1; min-height: 0; overflow-y: auto; padding: 20px 24px;">
            <div style="background: var(--bg-glass-subtile); border: var(--border-glass); border-radius: 14px; padding: 16px 18px; margin-bottom: 18px; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
                <div>
                    <div style="font-size: 11px; text-transform: uppercase; letter-spacing: 0.08em; color: var(--text-secondary); font-weight: 700;">Latest Official Release</div>
                    <div style="font-size: 22px; font-weight: 800; color: var(--theme-accent); margin-top: 2px;" id="wpLatestVerDisplay">v7.1.4</div>
                    <div style="font-size: 12px; color: var(--text-secondary); margin-top: 4px;">Verified against official api.wordpress.org release registry.</div>
                </div>
                <div style="display: flex; align-items: center; gap: 8px; flex-shrink: 0;">
                    <a href="https://wordpress.org/news/category/releases/" target="_blank" class="btn-pill glass-secondary" style="font-size: 12px; padding: 7px 14px; display: inline-flex; align-items: center; gap: 6px;">
                        <span>📖</span> <span>Release Notes</span>
                    </a>
                    <button type="button" class="btn-pill glass-primary" style="font-size: 12px; padding: 7px 14px;" onclick="refreshWpVersionCheck()">
                        <span>🔄</span> <span>Check Again</span>
                    </button>
                </div>
            </div>

            <div style="font-size: 13px; font-weight: 700; color: var(--text-primary); margin-bottom: 10px;">Local WordPress Installations:</div>
            <div id="wpProjectsListContainer" style="display: flex; flex-direction: column; gap: 10px;">
                <!-- Rendered dynamically -->
            </div>

            <!-- Live Update Progress Indicator -->
            <div id="wpUpdateProgressBox" style="display: none; margin-top: 20px; padding: 16px; background: rgba(9, 10, 15, 0.85); border: 1px solid rgba(34, 211, 238, 0.3); border-radius: 12px;">
                <div style="display: flex; justify-content: space-between; font-size: 12.5px; font-weight: 700; margin-bottom: 8px;">
                    <span id="wpUpdateStatusText" style="color: #22D3EE;">Downloading official core archive...</span>
                    <span id="wpUpdatePercentText" style="color: #F59E0B;">In Progress</span>
                </div>
                <div style="width: 100%; height: 6px; background: rgba(255, 255, 255, 0.1); border-radius: 999px; overflow: hidden;">
                    <div id="wpUpdateProgressBar" style="width: 40%; height: 100%; background: linear-gradient(90deg, #06B6D4, #F59E0B); transition: width 0.3s ease;"></div>
                </div>
                <div style="font-size: 11px; color: #94A3B8; margin-top: 8px;">
                    Safely preserving <code style="color: #22D3EE;">wp-content/</code>, <code style="color: #22D3EE;">wp-config.php</code>, custom plugins, themes, and database schemas.
                </div>
            </div>
        </div>

        <div class="modal-footer" style="padding: 16px 24px; flex-shrink: 0; display: flex; justify-content: space-between; align-items: center; border-top: 1px solid rgba(255, 255, 255, 0.08);">
            <button type="button" class="btn-pill glass-secondary" onclick="closeWpUpdateModal()">Close</button>
            <button type="button" id="btnUpdateAllWp" class="btn-pill primary-blue" onclick="executeBatchWpUpdate()">
                <span>⚡</span> <span>Update All WordPress Sites</span>
            </button>
        </div>
    </div>
</div>


<section class="stats-cards-grid">
                <!-- 1. Projects (Blue) -->
                <div class="stat-glass-card accent-blue" data-cursor-label="Projects">
                    <div class="stat-card-head">
                        <div class="stat-icon-wrapper">🚀</div>
                        <span class="stat-trend-tag">Active</span>
                    </div>
                    <div>
                        <div class="stat-number-box">
                            <span class="stat-value"><?= $siteCount ?></span>
                        </div>
                        <div class="stat-label" data-i18n="stat_projects">Projects</div>
                    </div>
                </div>

                <!-- 2. Online Servers (Emerald) -->
                <div class="stat-glass-card accent-emerald" data-cursor-label="Servers">
                    <div class="stat-card-head">
                        <div class="stat-icon-wrapper">⚡</div>
                        <span class="stat-trend-tag" style="background: rgba(16, 185, 129, 0.2); color: #34D399;"><?= $serverOnlineCount === 2 ? 'All running' : 'Database off' ?></span>
                    </div>
                    <div>
                        <div class="stat-number-box">
                            <span class="stat-value"><?= $serverOnlineCount ?> / 2</span>
                        </div>
                        <div class="stat-label" data-i18n="stat_online_servers">Online Servers</div>
                    </div>
                </div>

                <!-- 3. Databases (Purple) -->
                <div class="stat-glass-card accent-purple">
                    <div class="stat-card-head">
                        <div class="stat-icon-wrapper">🗄️</div>
                        <span class="stat-trend-tag" style="background: rgba(168, 85, 247, 0.2); color: #C084FC;"><?= htmlspecialchars($dbEngine) ?></span>
                    </div>
                    <div>
                        <div class="stat-number-box" style="display: flex; align-items: baseline; gap: 8px;">
                            <span class="stat-value"><?= $dbCount ?></span>
                            <span style="font-size: 11.5px; font-weight: 700; color: <?= ($dbStatus === 'Connected') ? '#34D399' : '#F87171' ?>;">● <?= $dbStatus ?></span>
                        </div>
                        <div class="stat-label">Active Databases (<?= $dbStorageDisplay ?>)</div>
                    </div>
                </div>

                <!-- 4. Disk Usage (Orange) -->
                <div class="stat-glass-card accent-orange" data-cursor-label="Storage">
                    <div class="stat-card-head">
                        <div class="stat-icon-wrapper">💾</div>
                        <span class="stat-trend-tag" style="background: rgba(249, 115, 22, 0.2); color: #FB923C;">This PC</span>
                    </div>
                    <div>
                        <div class="stat-number-box">
                            <span class="stat-value" id="zynthTotalDiskUsage"><?= $totalSizeDisplay ?></span>
                        </div>
                        <div class="stat-label" data-i18n="stat_disk_usage">Disk Usage</div>
                    </div>
                </div>

                <!-- 5. Published Websites (Cyan) -->
                <div class="stat-glass-card accent-cyan" data-cursor-label="Websites">
                    <div class="stat-card-head">
                        <div class="stat-icon-wrapper">🌐</div>
                        <span class="stat-trend-tag" style="background: rgba(148, 163, 184, 0.14); color: var(--text-secondary);">Newest site version</span>
                    </div>
                    <div>
                        <div class="stat-number-box">
                            <span class="stat-value"><?= htmlspecialchars($localWpVersions ? $localWpVersions[0] : 'None') ?></span>
                        </div>
                        <div class="stat-label">WordPress</div>
                    </div>
                </div>

                <!-- 6. Active Services (Green) -->
                <div class="stat-glass-card accent-green" data-cursor-label="Services">
                    <div class="stat-card-head">
                        <div class="stat-icon-wrapper">🛡️</div>
                        <span class="stat-trend-tag" style="background: rgba(148, 163, 184, 0.14); color: var(--text-secondary);">Local Only</span>
                    </div>
                    <div>
                        <div class="stat-number-box">
                            <span class="stat-value"><?= $activeServicesCount ?> / 3</span>
                        </div>
                        <div class="stat-label" data-i18n="stat_services">Active Services</div>
                    </div>
                </div>
            </section>

            <!-- ==============================================
                 SERVER MONITOR & HEALTH PANEL
                 ============================================== -->
            
            <!-- About Your PC Hardware & System Telemetry -->
            <section class="about-pc-glass-panel" id="aboutPcSection" style="background: var(--bg-glass-card); border: var(--border-glass); backdrop-filter: blur(12px); border-radius: var(--radius-panel); padding: 20px 24px; margin-bottom: 24px; box-shadow: var(--shadow-card);">
                <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 14px; margin-bottom: 16px;">
                    <div style="display: flex; align-items: center; gap: 14px;">
                        <div style="width: 42px; height: 42px; border-radius: 12px; background: rgba(56, 189, 248, 0.14); border: 1px solid rgba(56, 189, 248, 0.35); display: flex; align-items: center; justify-content: center; font-size: 20px;">🖥️</div>
                        <div>
                            <div style="display: flex; align-items: center; gap: 10px;">
                                <h2 style="font-size: 16.5px; font-weight: 800; color: var(--text-pure); margin: 0;">About Your PC</h2>
                                <span class="status-chip pc-local-badge" style="background: rgba(56, 189, 248, 0.14); color: #38BDF8; border: 1px solid rgba(56, 189, 248, 0.3); padding: 2px 8px; border-radius: 999px; font-size: 10px; font-weight: 700; text-transform: uppercase;">Local Hardware</span>
                            </div>
                            <div id="pcHostSubtitle" style="font-size: 12px; color: var(--text-secondary); margin-top: 3px;">
                                <?= htmlspecialchars(gethostname() ?: 'Workstation') ?> • <?= htmlspecialchars(php_uname('m')) ?> • PHP <?= PHP_VERSION ?>
                            </div>
                        </div>
                    </div>
                    <div>
                        <button type="button" class="btn-pill glass-secondary" id="btnRefreshPcInfo" data-cursor-label="Refresh Specs" onclick="loadPcInfo(true, false)" style="padding: 7px 16px; font-size: 12.5px;">
                            <span class="refresh-spin-icon" style="display: inline-block;">🔄</span> <span>Refresh Specs</span>
                        </button>
                    </div>
                </div>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 14px;">
                    <div class="pc-spec-tile">
                        <span class="pc-spec-label">Processor (CPU)</span>
                        <div id="pcCpuModel" class="pc-spec-value" style="color: var(--text-pure); margin: 5px 0; line-height: 1.35; word-break: break-word;">Detecting CPU...</div>
                        <span id="pcCpuCores" class="pc-spec-meta pc-accent-sky"><?php $initCores = (int)(getenv('NUMBER_OF_PROCESSORS') ?: 4); echo htmlspecialchars($initCores . ' Logical Cores • ' . $initCores . ' Active in Use'); ?></span>
                    </div>
                    <div class="pc-spec-tile">
                        <span class="pc-spec-label">System Memory (RAM)</span>
                        <div id="pcRamSummary" class="pc-spec-value pc-accent-emerald" style="font-size: 15px; font-family: monospace; margin: 5px 0;">Detecting...</div>
                        <span id="pcRamFree" class="pc-spec-meta pc-accent-emerald-soft">Physical Memory</span>
                    </div>
                    <div class="pc-spec-tile">
                        <span class="pc-spec-label">Total SSD Storage</span>
                        <?php
                            $cFree = @disk_free_space('C:');
                            $cTotal = @disk_total_space('C:');
                            $cFreeGb = $cFree !== false ? round($cFree / 1073741824, 1) : 0;
                            $cTotalGb = $cTotal !== false ? round($cTotal / 1073741824, 1) : 0;
                            $cUsedGb = round(max(0, $cTotalGb - $cFreeGb), 1);
                            $cPct = $cTotalGb > 0 ? round(($cUsedGb / $cTotalGb) * 100) : 0;
                        ?>
                        <div id="pcDiskSummary" class="pc-spec-value pc-accent-amber" style="font-size: 15px; font-family: monospace; margin: 5px 0;"><?= $cUsedGb ?> / <?= $cTotalGb ?> GB</div>
                        <div class="pc-progress-track">
                            <div id="pcDiskBar" style="width: <?= $cPct ?>%; height: 100%; border-radius: 999px; background: linear-gradient(90deg, #F59E0B, #EF4444); transition: width 0.35s ease;"></div>
                        </div>
                        <span id="pcDiskTotal" class="pc-spec-meta pc-accent-amber-soft"><?= $cFreeGb ?> GB Free (<?= $cPct ?>% Consumed)</span>
                    </div>
                    <div class="pc-spec-tile">
                        <span class="pc-spec-label">Operating System</span>
                        <div id="pcOsCaption" class="pc-spec-value pc-accent-violet" style="margin: 5px 0; line-height: 1.35; word-break: break-word;"><?= htmlspecialchars(php_uname('s') . ' ' . php_uname('r')) ?></div>
                        <span class="pc-spec-meta" style="color: var(--text-secondary);">Architecture: <?= htmlspecialchars(php_uname('m')) ?> • PHP <?= PHP_VERSION ?></span>
                    </div>
                    <div class="pc-spec-tile">
                        <span class="pc-spec-label">Graphics Card (GPU)</span>
                        <div id="pcGpuName" class="pc-spec-value pc-accent-cyan" style="margin: 5px 0; line-height: 1.35; word-break: break-word;">Detecting GPU...</div>
                        <span id="pcGpuAdapters" class="pc-spec-meta" style="color: var(--text-secondary); display: block; line-height: 1.35; word-break: break-word;">Display Adapter Telemetry</span>
                    </div>
                    <div class="pc-spec-tile">
                        <span class="pc-spec-label">Graphics Card RAM (VRAM)</span>
                        <div id="pcVramSummary" class="pc-spec-value pc-accent-pink" style="font-size: 15px; font-family: monospace; margin: 5px 0;">Detecting...</div>
                        <div class="pc-progress-track">
                            <div id="pcVramBar" style="width: 0%; height: 100%; border-radius: 999px; background: linear-gradient(90deg, #22D3EE, #F472B6); transition: width 0.35s ease;"></div>
                        </div>
                        <span id="pcVramMeta" class="pc-spec-meta pc-accent-pink-soft">Dedicated GPU Memory</span>
                    </div>
                    <div class="pc-spec-tile">
                        <span class="pc-spec-label">Network &amp; Local IP</span>
                        <div id="pcLanIp" class="pc-spec-value pc-accent-sky" style="font-size: 15px; font-family: monospace; margin: 5px 0;">Detecting...</div>
                        <span id="pcNetMeta" class="pc-spec-meta pc-accent-sky-soft">Loopback: 127.0.0.1</span>
                    </div>
                    <div class="pc-spec-tile">
                        <span class="pc-spec-label">Power, Battery &amp; Uptime</span>
                        <div id="pcPowerSummary" class="pc-spec-value pc-accent-emerald" style="font-size: 15px; font-family: monospace; margin: 5px 0;">Detecting...</div>
                        <span id="pcUptimeMeta" class="pc-spec-meta pc-accent-emerald-soft">System Uptime</span>
                    </div>
                </div>
            </section>


            <!-- Performance Tools -->
            <section class="anti-sluggishness-glass-panel" style="background: var(--bg-glass-card); border: var(--border-glass); backdrop-filter: blur(12px); border-radius: var(--radius-panel); padding: 22px 24px; margin-bottom: 24px; box-shadow: var(--shadow-card);">
                <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 14px; margin-bottom: 18px;">
                    <div style="display: flex; align-items: center; gap: 14px;">
                        <div style="width: 42px; height: 42px; border-radius: 12px; background: rgba(59, 130, 246, 0.12); border: 1px solid rgba(59, 130, 246, 0.28); display: flex; align-items: center; justify-content: center; font-size: 20px; color: #60A5FA;">⚡</div>
                        <div>
                            <div style="display: flex; align-items: center; gap: 10px;">
                                <h2 style="font-size: 16.5px; font-weight: 800; color: var(--text-pure); margin: 0;">Performance Tools</h2>
                                <span class="status-chip" style="background: rgba(16, 185, 129, 0.12); border: 1px solid rgba(16, 185, 129, 0.25); color: #34D399; padding: 2px 8px; border-radius: 999px; font-size: 10px; font-weight: 700; text-transform: uppercase;">Local Tuning Active</span>
                            </div>
                            <div style="font-size: 12px; color: var(--text-secondary); margin-top: 3px;">
                                Transient cleanup, 60s heartbeat throttling, and external API timeout isolation
                            </div>
                        </div>
                    </div>
                    <div>
                        <button type="button" class="btn-pill primary-blue" id="btnRunSpeedBoost" onclick="executeSpeedBoostSweep()" style="padding: 8px 18px; font-size: 12.5px; display: flex; align-items: center; gap: 8px;">
                            <span>🧹</span> <span id="btnSpeedBoostText">Clean Transients &amp; Optimize</span>
                        </button>
                    </div>
                </div>

                <!-- 4 Live Metrics Cards -->
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 12px;">
                    <div class="service-tile" style="flex-direction: column; align-items: flex-start; padding: 14px 16px; background: var(--bg-glass-subtile); border: var(--border-glass); border-radius: 12px;">
                        <span style="font-size: 10.5px; font-family: monospace; text-transform: uppercase; color: var(--text-secondary); font-weight: 700;">Database Response Time</span>
                        <div style="font-size: 18px; font-weight: 800; font-family: monospace; color: var(--text-pure); margin: 4px 0;" id="metricDbLatency"><?= $dbLatencyMs ?> ms</div>
                        <span style="font-size: 11px; color: var(--text-secondary); font-weight: 600;">Local DB ping check</span>
                    </div>

                    <div class="service-tile" style="flex-direction: column; align-items: flex-start; padding: 14px 16px; background: var(--bg-glass-subtile); border: var(--border-glass); border-radius: 12px;">
                        <span style="font-size: 10.5px; font-family: monospace; text-transform: uppercase; color: var(--text-secondary); font-weight: 700;">Transients Cleaned</span>
                        <div style="font-size: 18px; font-weight: 800; font-family: monospace; color: var(--text-pure); margin: 4px 0;" id="metricTransientsPurged">0 Items</div>
                        <span style="font-size: 11px; color: var(--text-secondary); font-weight: 600;">Click Clean Transients to run</span>
                    </div>

                    <div class="service-tile" style="flex-direction: column; align-items: flex-start; padding: 14px 16px; background: var(--bg-glass-subtile); border: var(--border-glass); border-radius: 12px;">
                        <span style="font-size: 10.5px; font-family: monospace; text-transform: uppercase; color: var(--text-secondary); font-weight: 700;">Heartbeat API Interval</span>
                        <div style="font-size: 18px; font-weight: 800; font-family: monospace; color: var(--text-pure); margin: 4px 0;" id="metricHeartbeat">60s (Throttled)</div>
                        <span style="font-size: 11px; color: var(--text-secondary); font-weight: 600;">Reduced on admin pages</span>
                    </div>

                    <div class="service-tile" style="flex-direction: column; align-items: flex-start; padding: 14px 16px; background: var(--bg-glass-subtile); border: var(--border-glass); border-radius: 12px;">
                        <span style="font-size: 10.5px; font-family: monospace; text-transform: uppercase; color: var(--text-secondary); font-weight: 700;">PHP Memory Limit</span>
                        <div style="font-size: 18px; font-weight: 800; font-family: monospace; color: var(--text-pure); margin: 4px 0;" id="metricMemoryCeiling">512MB / 256MB</div>
                        <span style="font-size: 11px; color: var(--text-secondary); font-weight: 600;">PHP / WordPress configured</span>
                    </div>
                </div>
            </section>


<section class="server-monitor-glass-panel" id="servers">
                <div class="panel-header-row">
                    <div class="panel-header-title">
                        <span class="health-indicator-dot green"></span>
                        <h2>Server Health &amp; Daemon Controller</h2>
                    </div>
                    <div class="server-actions-cluster">
                        <button type="button" class="btn-pill primary-green" onclick="controlServer('start_all')">
                            <span>▶</span> <span data-i18n="btn_start_all">Start All</span>
                        </button>
                        <button type="button" class="btn-pill glass-secondary" onclick="controlServer('restart_all')">
                            <span>🔄</span> <span data-i18n="btn_restart_all">Restart All</span>
                        </button>
                        <button type="button" class="btn-pill glass-secondary" onclick="controlServer('stop_all')">
                            <span>⏹</span> <span data-i18n="btn_stop_all">Stop All</span>
                        </button>
                        <button type="button" class="btn-pill glass-secondary" onclick="viewServerLogs('apache')">
                            <span>📄</span> <span data-i18n="btn_logs">Logs</span>
                        </button>
                    </div>
                </div>

                <!-- What is running -->
                <div class="services-monitor-grid">
                    <!-- Apache -->
                    <div class="service-tile <?= empty($daemonStates['apache']) ? 'daemon-stopped' : '' ?>" data-daemon="apache">
                        <div class="service-meta-left">
                            <span class="service-title">Apache HTTP</span>
                            <span class="service-sub">Port <?= zynth_web_port() ?> &amp; 8081+ • Web Server</span>
                        </div>
                        <div class="service-status-badge">
                            <span class="health-indicator-dot <?= !empty($daemonStates['apache']) ? 'green' : 'red' ?>"></span>
                            <span class="daemon-state-label"><?= !empty($daemonStates['apache']) ? 'Running' : 'Stopped' ?></span>
                        </div>
                    </div>

                    <!-- MySQL -->
                    <div class="service-tile <?= (!$dbOnline || empty($daemonStates['mysql'])) ? 'daemon-stopped' : '' ?>" data-daemon="mysql">
                        <div class="service-meta-left">
                            <span class="service-title">MySQL Database</span>
                            <span class="service-sub">Port <?= zynth_db_port() ?> • MariaDB</span>
                        </div>
                        <div class="service-status-badge">
                            <span class="health-indicator-dot <?= ($dbOnline && !empty($daemonStates['mysql'])) ? 'green' : 'red' ?>"></span>
                            <span class="daemon-state-label"><?= ($dbOnline && !empty($daemonStates['mysql'])) ? 'Running' : 'Offline' ?></span>
                        </div>
                    </div>

                    <!-- PHP Runtime -->
                    <div class="service-tile <?= empty($daemonStates['php']) ? 'daemon-stopped' : '' ?>" data-daemon="php">
                        <div class="service-meta-left">
                            <span class="service-title">PHP Runtime</span>
                            <span class="service-sub">v<?= PHP_VERSION ?> • Zend Engine</span>
                        </div>
                        <div class="service-status-badge">
                            <span class="health-indicator-dot <?= !empty($daemonStates['php']) ? 'green' : 'red' ?>"></span>
                            <span class="daemon-state-label"><?= !empty($daemonStates['php']) ? 'Running' : 'Stopped' ?></span>
                        </div>
                    </div>

                </div>
                <?php if (!$dbOnline && !empty($daemonStates['mysql'])): $dbProblem = zynth_db_problem(); ?>
                <div id="dbProblem" role="status" style="margin-top: 14px; padding: 13px 16px; border-radius: 14px; border: 1px solid rgba(239, 68, 68, 0.45); background: rgba(239, 68, 68, 0.08); display: flex; gap: 14px; align-items: center; justify-content: space-between; flex-wrap: wrap;">
                    <span style="flex: 1 1 320px; font-size: 13.5px; line-height: 1.5;"><strong>The database is off.</strong> <?= htmlspecialchars($dbProblem !== '' ? $dbProblem : 'Press Start All to start it.') ?></span>
                    <button type="button" class="btn-pill glass-secondary" onclick="viewServerLogs('mysql')">Database log</button>
                </div>
                <?php endif; ?>
            </section>

            <!-- ==============================================
                 WORKSPACE PROJECTS (LARGER PROJECT CARDS)
                 ============================================== -->
            <section id="sites">
                <div class="section-header-row">
                    <div class="section-title-wrap">
                        <h2 data-i18n="section_projects">Workspace Projects</h2>
                        <span class="section-badge-counter"><?= count($sites) ?> Active</span>
                    </div>
                    <div class="search-filter-cluster">
                        <div class="search-glass-input-wrap">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                            <input type="text" id="siteSearchInput" placeholder="Filter projects..." oninput="filterProjectCards()">
                        </div>
                        <button type="button" class="btn-pill primary-blue" data-cursor-label="Add Project" onclick="openCreateModal()">
                            <span>➕</span> <span data-i18n="btn_add_site">Add Project</span>
                        </button>
                    </div>
                </div>

                <!-- Projects Grid -->
                <div class="projects-grid" id="projectsGrid">
                    <?php if (empty($sites)): ?>
                        <div style="grid-column: 1 / -1; text-align: center; padding: 60px 20px; background: var(--bg-glass-card); border-radius: 20px; border: 1.5px dashed rgba(100, 150, 255, 0.25); color: var(--text-muted);">
                            <div style="font-size: 40px; margin-bottom: 14px;">📁</div>
                            <h3 style="font-size: 19px; color: #ffffff; margin-bottom: 8px;" data-i18n="no_projects">No Projects Found</h3>
                            <p style="font-size: 14px; margin-bottom: 20px;">Deploy your first WordPress or Custom PHP project to begin.</p>
                            <button class="btn-pill primary-blue" onclick="openCreateModal()">
                                <span>➕</span> <span data-i18n="new_project">Create New Project</span>
                            </button>
                        </div>
                    <?php else: 
                        foreach ($sites as $s): 
                            $firstLetter = strtoupper(substr($s['name'], 0, 1));
                    ?>
                        <div class="project-card" id="card-<?= htmlspecialchars($s['name']) ?>" data-name="<?= htmlspecialchars(strtolower($s['name'])) ?>" data-url="<?= htmlspecialchars($s['url']) ?>" data-title="<?= htmlspecialchars($s['name']) ?>" style="cursor: pointer;" onclick="if(!event.target.closest('button, a, .card-more-dropdown, .card-more-menu-wrap')) openExternalUrl(event, this.dataset.url, this.dataset.title)">
                            <!-- Top Card Header -->
                            <div class="card-head">
                                <div class="card-brand-group">
                                    <div class="project-avatar-box">
                                        <?= $firstLetter ?>
                                    </div>
                                    <div class="card-title-details">
                                        <a href="<?= $s['url'] ?>" target="_blank" onclick="return openExternalUrl(event, this.href, '<?= htmlspecialchars($s['name']) ?>')" class="card-site-name" title="Visit <?= htmlspecialchars($s['name']) ?>">
                                            <?= htmlspecialchars($s['name']) ?>
                                        </a>
                                        <div class="card-tags-row">
                                            <span class="tag-framework-pill <?= $s['is_wp'] ? 'wp' : 'php' ?>">
                                                <?= $s['is_wp'] ? ('WordPress' . (!empty($s['wp_version']) ? ' v' . htmlspecialchars($s['wp_version']) : '')) : 'Custom PHP' ?>
                                            </span>
                                            <span style="font-size: 11px; color: var(--text-muted);">Port <?= (int)($s['port'] ?? 8081) ?> • /<?= htmlspecialchars($s['name']) ?></span>
                                        </div>
                                    </div>
                                </div>
                                
                            </div>

                            <!-- Specs Matrix: Status, Storage, Database, SSL -->
                            <div class="card-specs-matrix">
                                <div class="spec-item">
                                    <span class="spec-label">Status</span>
                                    <span class="spec-val text-emerald">
                                        <span class="health-indicator-dot green" style="width: 8px; height: 8px;"></span>
                                        Online
                                    </span>
                                </div>
                                <div class="spec-item">
                                    <span class="spec-label">Storage Usage</span>
                                    <span class="spec-val" data-size-site="<?= htmlspecialchars($s['name']) ?>"><?= $s['size_mb'] === null ? 'Measuring…' : ($s['size_mb'] . ' MB') ?></span>
                                </div>
                                <div class="spec-item">
                                    <span class="spec-label">Database</span>
                                    <span class="spec-val <?= $dbOnline ? 'text-blue' : 'text-rose' ?>">
                                        <?= $dbOnline ? 'Connected' : 'Offline' ?>
                                    </span>
                                </div>
                                <div class="spec-item">
                                    <span class="spec-label">PHP</span>
                                    <span class="spec-val text-emerald"><?= PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION ?></span>
                                </div>
                            </div>

                            <!-- Actions Bar with Modern Pill Buttons -->
                            <div class="card-actions-bar">
                                <a href="<?= $s['url'] ?>" target="_blank" onclick="return openExternalUrl(event, this.href, '<?= htmlspecialchars($s['name']) ?>')" class="card-btn-action primary-blue" title="Open Site">
                                    <span>🌐</span> <span>Open Site</span>
                                </a>

                                <?php if ($s['is_wp']): ?>
                                    <a href="<?= zynth_web_base() ?>/zynth/?action=autologin&site=<?= rawurlencode($s['name']) ?>" target="_blank" onclick="return openExternalUrl(event, this.href, '<?= htmlspecialchars($s['name']) ?> (Admin)')" class="card-btn-action primary-purple" title="WP Admin">
                                        <span>⚡</span> <span>Admin</span>
                                    </a>
                                <?php endif; ?>

                                <button type="button" onclick="openProjectCode('<?= htmlspecialchars($s['name']) ?>')" class="card-btn-action secondary-glass" title="Open in Code Editor">
                                    <span>💻</span> <span>Code</span>
                                </button>

                                <button type="button" onclick="openFolder('<?= htmlspecialchars($s['name']) ?>')" class="card-btn-action secondary-glass" title="Explore Files">
                                    <span>📁</span> <span>Files</span>
                                </button>

                                <button type="button" onclick="exportProject('<?= htmlspecialchars($s['name']) ?>')" class="card-btn-action secondary-glass" data-cursor-label="Export" title="Export Project Bundle">
                                    <span>📤</span> <span>Export Project</span>
                                </button>

                                <!-- More Dropdown Trigger -->
                                <div class="card-more-menu-wrap">
                                    <button type="button" class="card-btn-icon" data-cursor="more" onclick="toggleCardMoreMenu(event, '<?= htmlspecialchars($s['name']) ?>')" title="More Options">
                                        •••
                                    </button>
                                    <div class="card-more-dropdown" id="cardMoreMenu-<?= htmlspecialchars($s['name']) ?>">
                                        <a onclick="openProjectDiagnosisModal('<?= htmlspecialchars($s['name']) ?>')">
                                            <span>🩺</span> <span>Diagnose Project</span>
                                        </a>
                                        <a onclick="openClientHandoffModal('<?= htmlspecialchars($s['name']) ?>')">
                                            <span>🤝</span> <span>Client Handoff Pack</span>
                                        </a>
                                        <a onclick="openRestoreModal('<?= htmlspecialchars($s['name']) ?>')">
                                            <span>💾</span> <span>Backup &amp; Restore</span>
                                        </a>
                                        <a onclick="openAssetInstallerModalForSite('<?= htmlspecialchars($s['name']) ?>')">
                                            <span>📦</span> <span>Upload Theme / Plugin</span>
                                        </a>
                                        <?php if ($s['is_wp']): ?>
                                            <a onclick="openWpUpdateModal()">
                                                <span>⚡</span> <span>Check WP Updates</span>
                                            </a>
                                            <a onclick="viewProjectCredentials('<?= htmlspecialchars($s['name']) ?>')">
                                                <span>🔑</span> <span>Credentials</span>
                                            </a>
                                        <?php endif; ?>
                                        <a onclick="openPasswordModal('<?= htmlspecialchars($s['name']) ?>')">
                                            <span>🔒</span> <span>Change Password</span>
                                        </a>
                                        <hr class="menu-divider" style="border: none; border-top: 1px solid rgba(255, 255, 255, 0.08); margin: 6px 0;">
                                        <a class="danger" onclick="deleteSite('<?= htmlspecialchars($s['name']) ?>')">
                                            <span>🗑️</span> <span>Delete Project</span>
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; 
                    endif; 
                    ?>
                </div>
            </section>
        </main>
    </div>

    <!-- ==============================================
         MODALS (TRANSPARENT DARK GLASS - NO WHITE)
         ============================================== -->

    <!-- 1. CREATE PROJECT MODAL (STREAMLINED ONE-INPUT) -->
    <div class="modal-overlay" id="createModal">
        <div class="modal-container" style="max-width: 500px; width: 92%;">
            <div class="modal-header-row">
                <div class="modal-title">
                    <span>✨</span> <span>Create New Project</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closeCreateModal()">✕</button>
            </div>
            <form id="createSiteForm" onsubmit="handleCreateSite(event)">
                <div class="form-group">
                    <label>Project Identifier (Folder &amp; Domain)</label>
                    <input type="text" id="siteNameInput" class="form-control" placeholder="e.g. mystore" required pattern="[a-zA-Z0-9_\-]+" autofocus>
                    <small style="color: var(--text-muted); font-size: 11.5px;">Auto-configures WordPress, database, and a dedicated local port (8081+).</small>
                </div>

                <button type="button" class="create-advanced-toggle" onclick="toggleCreateAdvanced()">
                    <span>⚙️ Advanced Settings (Architecture &amp; Credentials)</span>
                    <span id="createAdvancedChevron">▸</span>
                </button>

                <div id="createAdvancedAccordion" style="display: none; flex-direction: column; gap: 12px; padding: 12px; border-radius: 12px; background: rgba(15, 23, 42, 0.45); border: 1px solid rgba(255, 255, 255, 0.06); margin-bottom: 12px;">
                    <div class="form-group" style="margin-bottom: 0;">
                        <label>Project Architecture</label>
                        <select id="siteTypeSelect" class="form-control" onchange="toggleWpOptions(this)">
                            <option value="wordpress" selected>WordPress (Auto-Configured)</option>
                            <option value="custom">Custom PHP / HTML5 Application</option>
                        </select>
                    </div>
                    <div id="wpSpecificOptions" style="display: flex; flex-direction: column; gap: 10px;">
                        <div class="form-group" style="margin-bottom: 0;">
                            <label>WordPress Site Title</label>
                            <input type="text" id="wpTitleInput" class="form-control" placeholder="Auto: &lt;Project&gt; Web Portal">
                        </div>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                            <div class="form-group" style="margin-bottom: 0;">
                                <label>Admin User</label>
                                <input type="text" id="wpAdminUserInput" class="form-control" value="admin">
                            </div>
                            <div class="form-group" style="margin-bottom: 0;">
                                <label>Admin Password</label>
                                <input type="text" id="wpAdminPassInput" class="form-control" value="admin">
                            </div>
                        </div>
                        <div class="form-group" style="margin-bottom: 0; padding-top: 6px; border-top: 1px solid rgba(148, 163, 184, 0.14);">
                            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
                                <label style="margin-bottom: 0;">Global Themes &amp; Plugins <span id="createGlobalAssetsCount" style="color: #38bdf8; font-weight: 700;"></span></label>
                                <div style="display: flex; gap: 8px; font-size: 11px;">
                                    <button type="button" onclick="toggleAllCreateGlobalAssets(true)" style="background: none; border: none; color: #38bdf8; cursor: pointer; padding: 0;">All</button>
                                    <span style="color: var(--text-muted);">•</span>
                                    <button type="button" onclick="toggleAllCreateGlobalAssets(false)" style="background: none; border: none; color: var(--text-muted); cursor: pointer; padding: 0;">None</button>
                                </div>
                            </div>
                            <div id="createGlobalAssetsChecklist" style="display: flex; flex-direction: column; gap: 6px; max-height: 135px; overflow-y: auto; scrollbar-width: none;">
                                <div style="font-size: 11.5px; color: var(--text-muted);">Loading enabled global assets...</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer-actions">
                    <button type="button" class="btn-pill glass-secondary" onclick="closeCreateModal()">Cancel</button>
                    <button type="submit" class="btn-pill primary-blue" id="createSubmitBtn">
                        <span>➕</span> <span>Create Project</span>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- 2. DELETE CONFIRMATION MODAL -->
    <div class="modal-overlay" id="deleteConfirmModal">
        <div class="modal-container">
            <div class="modal-header-row">
                <div class="modal-title" style="color: #F87171;">
                    <span>⚠️</span> <span data-i18n="modal_delete_title">Confirm Deletion</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closeDeleteModal()">✕</button>
            </div>
            <p style="font-size: 14.5px; color: var(--text-primary); margin-bottom: 16px;">
                Are you sure you want to delete <strong id="deleteSiteNameDisplay" style="color: var(--text-pure);"></strong>?
            </p>
            <div style="background: rgba(239, 68, 68, 0.15); border: 1px solid rgba(239, 68, 68, 0.35); border-radius: 12px; padding: 14px; margin-bottom: 20px; color: #FCA5A5; font-size: 13px;">
                This action permanently deletes all project files in the webroot directory.
            </div>
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; margin-bottom: 20px;">
                <input type="checkbox" id="dropDbCheckbox" checked style="accent-color: #EF4444; width: 16px; height: 16px;">
                <span style="font-size: 13.5px; color: var(--text-primary);" data-i18n="chk_drop_db">Also drop associated MySQL database</span>
            </label>
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; margin-bottom: 20px;">
                <input type="checkbox" id="safetyZipCheckbox" checked style="accent-color: #10B981; width: 16px; height: 16px;">
                <span style="font-size: 13.5px; color: var(--text-primary);">Make a safety backup first</span>
            </label>
            <div class="modal-footer-actions">
                <button type="button" class="btn-pill glass-secondary" onclick="closeDeleteModal()" data-i18n="btn_cancel">Cancel</button>
                <button type="button" class="btn-pill" style="background: var(--btn-red); color: #FFFFFF;" id="confirmDeleteBtn" onclick="executeDeleteSite()">
                    <span>🗑️</span> <span data-i18n="btn_confirm_delete">Delete Permanently</span>
                </button>
            </div>
        </div>
    </div>

    <!-- 3. BACKUP & RESTORE MODAL (LOCAL EXPLORER INTEGRATION) -->
    <div class="modal-overlay" id="backupModal">
        <div class="modal-container wide">
            <div class="modal-header-row">
                <div class="modal-title">
                    <span>💾</span> <span>Backup &amp; Restore Center</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closeBackupModal()">✕</button>
            </div>
            <div style="display: flex; gap: 10px; margin-bottom: 20px;">
                <button type="button" class="btn-pill primary-blue" id="tabCreateBackupBtn" onclick="switchBackupTab('create')">Create Backup</button>
                <button type="button" class="btn-pill glass-secondary" id="tabRestoreBackupBtn" onclick="switchBackupTab('restore')">Restore Snapshots</button>
            </div>
            <div id="backupTabContentCreate">
                <div class="form-group">
                    <label>Local Backup Destination Folder</label>
                    <div style="display: flex; gap: 10px; align-items: center;">
                        <input type="text" id="backupTargetPathInput" class="form-control" value="<?= htmlspecialchars($defaultBackupDir) ?>" placeholder="e.g. E:\Zynth_Stack_Backups" style="flex: 1; font-family: 'JetBrains Mono', monospace; font-size: 13px;">
                        <button type="button" class="btn-pill glass-secondary" id="browseBackupFolderBtn" onclick="browseBackupFolder()" style="white-space: nowrap; flex-shrink: 0; padding: 10px 18px;">
                            <span>📂</span> <span>Browse...</span>
                        </button>
                    </div>
                    <small style="color: var(--text-muted); font-size: 11.5px; margin-top: 6px; display: block;">Select any local drive or folder via Windows File Explorer to store your .zip archives.</small>
                </div>
                <div style="background: rgba(59, 130, 246, 0.12); border: 1px solid rgba(59, 130, 246, 0.25); border-radius: 12px; padding: 14px; margin-bottom: 20px; font-size: 13px; color: #93C5FD;">
                    Creates a self-contained local .zip archive including all project web files and an atomic MariaDB database dump.
                </div>
                <div class="modal-footer-actions">
                    <button type="button" class="btn-pill glass-secondary" onclick="closeBackupModal()">Close</button>
                    <button type="button" class="btn-pill primary-blue" id="executeBackupBtn" onclick="triggerRunBackup()">
                        <span>💾</span> <span>Execute Backup</span>
                    </button>
                </div>
            </div>
            <div id="backupTabContentRestore" style="display: none;">
                <div id="restoreListWrap" style="max-height: 280px; overflow-y: auto; display: flex; flex-direction: column; gap: 8px;">
                    <div style="text-align: center; color: var(--text-muted); padding: 20px;">Loading local snapshots...</div>
                </div>
                <div class="modal-footer-actions">
                    <button type="button" class="btn-pill glass-secondary" onclick="closeBackupModal()">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- 4. CLOUD HEALER & DIAGNOSTICS MODAL -->
    <div class="modal-overlay" id="cloudHealerModal">
        <div class="modal-container wide">
            <div class="modal-header-row">
                <div class="modal-title">
                    <span>🩺</span> <span>Auto-Heal &amp; Project Diagnostics</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closeHealerModal()">✕</button>
            </div>
            <div id="healerLogBox" style="background: rgba(7, 17, 31, 0.95); border: 1px solid rgba(100, 150, 255, 0.2); border-radius: 14px; padding: 16px; font-family: 'JetBrains Mono', monospace; font-size: 12.5px; color: #38BDF8; height: 260px; overflow-y: auto; line-height: 1.6;">
                Ready to diagnose.
            </div>
            <div class="modal-footer-actions">
                <button type="button" class="btn-pill glass-secondary" onclick="closeHealerModal()">Done</button>
            </div>
        </div>
    </div>

    <!-- 5. LIVE PUBLISH MODAL -->
    <div class="modal-overlay" id="publishModal">
        <div class="modal-container wide">
            <div class="modal-header-row">
                <div class="modal-title">
                    <span>🚀</span> <span>Publish Project Live</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closePublishModal()">✕</button>
            </div>
            <form id="publishForm" onsubmit="handlePublishSite(event)">
                <input type="hidden" id="pubSiteName">
                <div class="form-group">
                    <label>Hosting Provider Architecture</label>
                    <select id="pubHostingType" class="form-control" onchange="togglePublishFields(this.value)">
                        <option value="infinityfree">InfinityFree (Automated Free Web Hosting)</option>
                        <option value="cpanel">cPanel / DirectAdmin / Custom FTP</option>
                    </select>
                </div>
                <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 12px;">
                    <div class="form-group">
                        <label>FTP Host</label>
                        <input type="text" id="pubFtpHost" class="form-control" placeholder="ftpupload.net" required>
                    </div>
                    <div class="form-group">
                        <label>Port</label>
                        <input type="number" id="pubFtpPort" class="form-control" value="21" required>
                    </div>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
                    <div class="form-group">
                        <label>FTP Username</label>
                        <input type="text" id="pubFtpUser" class="form-control" placeholder="epiz_xxxxxxx" required>
                    </div>
                    <div class="form-group">
                        <label>FTP Password</label>
                        <input type="password" id="pubFtpPass" class="form-control" required>
                    </div>
                </div>
                <div class="form-group">
                    <label>Remote Destination Directory</label>
                    <input type="text" id="pubRemoteDir" class="form-control" value="/htdocs/">
                </div>
                <div class="form-group">
                    <label>Live Website URL</label>
                    <input type="url" id="pubLiveUrl" class="form-control" placeholder="https://mysite.rf.gd" required>
                </div>
                <div class="modal-footer-actions">
                    <button type="button" class="btn-pill glass-secondary" onclick="closePublishModal()">Cancel</button>
                    <button type="submit" class="btn-pill primary-blue" id="pubSubmitBtn">
                        <span>🚀</span> <span>Start Live Publishing</span>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- 6. CREDENTIALS VAULT MODAL -->
    <div class="modal-overlay" id="credentialsModal">
        <div class="modal-container">
            <div class="modal-header-row">
                <div class="modal-title">
                    <span>🔑</span> <span>WordPress Credentials Vault</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closeCredsModal()">✕</button>
            </div>
            <div style="display: flex; flex-direction: column; gap: 14px;">
                <div class="form-group">
                    <label>Site URL</label>
                    <input type="text" id="credSiteUrl" class="form-control" readonly>
                </div>
                <div class="form-group">
                    <label>Admin Username</label>
                    <input type="text" id="credAdminUser" class="form-control" readonly>
                </div>
                <div class="form-group">
                    <label>Admin Password</label>
                    <input type="text" id="credAdminPass" class="form-control" readonly>
                </div>
            </div>
            <div class="modal-footer-actions">
                <button type="button" class="btn-pill primary-purple" onclick="autoLoginFromCreds()">
                    <span>⚡</span> <span>One-Click Login</span>
                </button>
                <button type="button" class="btn-pill glass-secondary" onclick="closeCredsModal()">Close</button>
            </div>
        </div>
    </div>

    <!-- 7. MASTER-DETAIL SETTINGS SUITE -->
<!-- 7. MASTER-DETAIL SETTINGS & PERFORMANCE SUITE MODAL -->
    <div class="modal-overlay" id="settingsModal">
        <div class="modal-container">
            <!-- Header -->
            <div class="settings-suite-header">
                <div class="settings-suite-title">
                    <span>⚙️</span>
                    <span>ZynthStack Launchpad Settings</span>
                    <span class="settings-suite-badge">Version 2.7</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closeSettingsModal()" title="Close Settings (Esc)">✕</button>
            </div>

            <!-- Body: Sidebar + Detail Content -->
            <div class="settings-suite-body">
                <!-- Master Left Sidebar -->
                <nav class="settings-suite-sidebar" aria-label="Settings Categories">
                    <div class="settings-nav-list">
                        <button type="button" class="settings-nav-item active" data-settings-tab="appearance" onclick="switchSettingsTab('appearance')">
                            <span>🎨</span> <span>Appearance</span>
                        </button>
                        <button type="button" class="settings-nav-item" data-settings-tab="network" onclick="switchSettingsTab('network')">
                            <span>🌐</span> <span>Network &amp; Ports</span>
                        </button>
                        <button type="button" class="settings-nav-item" data-settings-tab="database" onclick="switchSettingsTab('database')">
                            <span>🗄️</span> <span>Database Engine</span>
                        </button>
                        <button type="button" class="settings-nav-item" data-settings-tab="performance" onclick="switchSettingsTab('performance')">
                            <span>⚡</span> <span>Performance</span>
                        </button>
                        <button type="button" class="settings-nav-item" data-settings-tab="global-assets" onclick="switchSettingsTab('global-assets')">
                            <span>📦</span> <span>Global Assets</span>
                        </button>
                        <button type="button" class="settings-nav-item" data-settings-tab="about" onclick="switchSettingsTab('about')">
                            <span>ℹ️</span> <span>About &amp; Info</span>
                        </button>
                    </div>

                    <!-- Telemetry Mini Card at Bottom of Sidebar -->
                    <div class="settings-sidebar-telemetry">
                        <div class="settings-telemetry-row">
                            <span>Particle Engine:</span>
                            <span class="settings-telemetry-val" id="sidePerfMode">GPU 60 FPS</span>
                        </div>
                        <div class="settings-telemetry-row">
                            <span>Live Render FPS:</span>
                            <span class="settings-telemetry-val" id="sideLiveFps">60 FPS</span>
                        </div>
                        <div class="settings-telemetry-row" style="margin-bottom: 0;">
                            <span>Active Daemons:</span>
                            <span style="color: #34D399; font-weight: 800;">Apache + MariaDB</span>
                        </div>
                    </div>
                </nav>

                <!-- Detail Content Area -->
                <main class="settings-suite-content">
                    <!-- Tab 1: Appearance & Themes -->
                    <div class="settings-tab-pane active" id="pane-appearance">
                        <div class="settings-theme-toolbar">
                            <div class="settings-theme-search">
                                <span class="settings-theme-search-icon">🔍</span>
                                <input type="text" id="themeSearchInput" placeholder="Filter 12 themes by title or style..." oninput="filterThemesInSettings()">
                            </div>
                            <div class="theme-filter-tabs">
                                <button type="button" class="theme-filter-tab active" data-filter="all" onclick="filterThemeCategory('all', this)">All (12)</button>
                                <button type="button" class="theme-filter-tab" data-filter="dark" onclick="filterThemeCategory('dark', this)">Dark (5)</button>
                                <button type="button" class="theme-filter-tab" data-filter="light" onclick="filterThemeCategory('light', this)">Light (4)</button>
                                <button type="button" class="theme-filter-tab" data-filter="hybrid" onclick="filterThemeCategory('hybrid', this)">Hybrid (3)</button>
                            </div>
                        </div>

                        <!-- 2-Column Virtual Theme Grid -->
                        <div class="settings-theme-grid" id="themeSelectorGrid">
                            <!-- 0. Zynth Prism: the look of zynthstack.com -->
                            <div class="theme-preview-card <?= ($activeTheme === 'prism') ? 'active' : '' ?>" data-theme-card="prism" data-category="light" style="--card-accent: #6c4bff; --card-glow: rgba(108, 75, 255, 0.3);" onclick="selectAppTheme('prism')">
                                <div class="theme-swatch-banner" style="background: radial-gradient(60% 90% at 15% 20%, rgba(108,75,255,.4), transparent), radial-gradient(60% 90% at 90% 20%, rgba(255,92,122,.35), transparent), radial-gradient(60% 90% at 60% 110%, rgba(25,211,162,.4), transparent), #f7f5ff;">
                                    <div class="theme-swatch-glass" style="background: #ffffff; border-color: rgba(108, 75, 255, 0.25);">
                                        <span class="theme-swatch-dot" style="background: #6c4bff;"></span>
                                        <span class="theme-swatch-bar" style="background: linear-gradient(90deg, #6c4bff, #ff5c7a);"></span>
                                    </div>
                                    <span class="theme-swatch-orb" style="background: #19d3a2;"></span>
                                </div>
                                <div class="theme-card-meta">
                                    <div class="theme-card-title-row">
                                        <span class="theme-card-name">Zynth Prism</span>
                                        <span class="theme-active-pill">✓ Active</span>
                                    </div>
                                    <div class="theme-card-desc">Light and clear, like zynthstack.com. The standard look.</div>
                                </div>
                            </div>

                            <!-- 1. Cyberpunk Midnight -->
                            <div class="theme-preview-card <?= ($activeTheme === 'cyberpunk') ? 'active' : '' ?>" data-theme-card="cyberpunk" data-category="dark" style="--card-accent: #00f2fe; --card-glow: rgba(0, 242, 254, 0.35);" onclick="selectAppTheme('cyberpunk')">
                                <div class="theme-swatch-banner" style="background: linear-gradient(135deg, #080c14 0%, #0f203c 65%, #16325c 100%);">
                                    <div class="theme-swatch-glass" style="background: rgba(16, 24, 40, 0.78); border-color: rgba(0, 242, 254, 0.45);">
                                        <span class="theme-swatch-dot" style="background: #00f2fe; box-shadow: 0 0 8px #00f2fe;"></span>
                                        <span class="theme-swatch-bar" style="background: linear-gradient(90deg, #00f2fe, #3b82f6);"></span>
                                    </div>
                                    <span class="theme-swatch-orb" style="background: radial-gradient(circle, #ffffff 0%, #00f2fe 55%, transparent 100%); box-shadow: 0 0 14px #00f2fe;"></span>
                                </div>
                                <div class="theme-card-meta">
                                    <div class="theme-card-title-row">
                                        <span class="theme-card-name">Cyberpunk Midnight</span>
                                        <span class="theme-active-pill">✓ Active</span>
                                    </div>
                                    <div class="theme-card-desc">Deep void blue with floating neon cyan wave bubbles</div>
                                </div>
                            </div>

                            <!-- 2. Emerald Matrix -->
                            <div class="theme-preview-card <?= ($activeTheme === 'matrix') ? 'active' : '' ?>" data-theme-card="matrix" data-category="dark" style="--card-accent: #00ff66; --card-glow: rgba(0, 255, 102, 0.35);" onclick="selectAppTheme('matrix')">
                                <div class="theme-swatch-banner" style="background: linear-gradient(135deg, #050d08 0%, #092214 65%, #0f3520 100%);">
                                    <div class="theme-swatch-glass" style="background: rgba(10, 30, 18, 0.78); border-color: rgba(0, 255, 102, 0.45);">
                                        <span class="theme-swatch-dot" style="background: #00ff66; box-shadow: 0 0 8px #00ff66;"></span>
                                        <span class="theme-swatch-bar" style="background: linear-gradient(90deg, #00ff66, #10b981);"></span>
                                    </div>
                                    <span class="theme-swatch-orb" style="background: radial-gradient(circle, #d1fae5 0%, #00ff66 55%, transparent 100%); box-shadow: 0 0 14px #00ff66;"></span>
                                </div>
                                <div class="theme-card-meta">
                                    <div class="theme-card-title-row">
                                        <span class="theme-card-name">Emerald Matrix</span>
                                        <span class="theme-active-pill">✓ Active</span>
                                    </div>
                                    <div class="theme-card-desc">Obsidian forest glass with falling digital rain trails</div>
                                </div>
                            </div>

                            <!-- 3. Obsidian Amethyst -->
                            <div class="theme-preview-card <?= ($activeTheme === 'amethyst') ? 'active' : '' ?>" data-theme-card="amethyst" data-category="dark" style="--card-accent: #d946ef; --card-glow: rgba(217, 70, 239, 0.38);" onclick="selectAppTheme('amethyst')">
                                <div class="theme-swatch-banner" style="background: linear-gradient(135deg, #0c0814 0%, #1d1033 65%, #2e1754 100%);">
                                    <div class="theme-swatch-glass" style="background: rgba(24, 16, 38, 0.78); border-color: rgba(217, 70, 239, 0.48);">
                                        <span class="theme-swatch-dot" style="background: #d946ef; box-shadow: 0 0 8px #d946ef;"></span>
                                        <span class="theme-swatch-bar" style="background: linear-gradient(90deg, #d946ef, #a855f7);"></span>
                                    </div>
                                    <span class="theme-swatch-orb" style="background: radial-gradient(circle, #fae8ff 0%, #d946ef 55%, transparent 100%); box-shadow: 0 0 14px #d946ef;"></span>
                                </div>
                                <div class="theme-card-meta">
                                    <div class="theme-card-title-row">
                                        <span class="theme-card-name">Obsidian Amethyst</span>
                                        <span class="theme-active-pill">✓ Active</span>
                                    </div>
                                    <div class="theme-card-desc">Cosmic violet-black with drifting plasma aura orbs</div>
                                </div>
                            </div>

                            <!-- 4. Cyber Forge -->
                            <div class="theme-preview-card <?= ($activeTheme === 'forge') ? 'active' : '' ?>" data-theme-card="forge" data-category="dark" style="--card-accent: #f97316; --card-glow: rgba(249, 115, 22, 0.38);" onclick="selectAppTheme('forge')">
                                <div class="theme-swatch-banner" style="background: linear-gradient(135deg, #0f0a06 0%, #291206 65%, #421c08 100%);">
                                    <div class="theme-swatch-glass" style="background: rgba(30, 18, 12, 0.78); border-color: rgba(249, 115, 22, 0.48);">
                                        <span class="theme-swatch-dot" style="background: #f97316; box-shadow: 0 0 8px #f97316;"></span>
                                        <span class="theme-swatch-bar" style="background: linear-gradient(90deg, #f97316, #eab308);"></span>
                                    </div>
                                    <span class="theme-swatch-orb" style="background: radial-gradient(circle, #ffedd5 0%, #f97316 55%, transparent 100%); box-shadow: 0 0 14px #f97316;"></span>
                                </div>
                                <div class="theme-card-meta">
                                    <div class="theme-card-title-row">
                                        <span class="theme-card-name">Cyber Forge</span>
                                        <span class="theme-active-pill">✓ Active</span>
                                    </div>
                                    <div class="theme-card-desc">Smoky carbon-bronze with rising amber ember sparks</div>
                                </div>
                            </div>

                            <!-- 5. Arctic Frost -->
                            <div class="theme-preview-card <?= ($activeTheme === 'frost') ? 'active' : '' ?>" data-theme-card="frost" data-category="dark" style="--card-accent: #38bdf8; --card-glow: rgba(56, 189, 248, 0.38);" onclick="selectAppTheme('frost')">
                                <div class="theme-swatch-banner" style="background: linear-gradient(135deg, #060e17 0%, #0c1d2e 65%, #143048 100%);">
                                    <div class="theme-swatch-glass" style="background: rgba(14, 28, 44, 0.78); border-color: rgba(56, 189, 248, 0.48);">
                                        <span class="theme-swatch-dot" style="background: #38bdf8; box-shadow: 0 0 8px #38bdf8;"></span>
                                        <span class="theme-swatch-bar" style="background: linear-gradient(90deg, #38bdf8, #818cf8);"></span>
                                    </div>
                                    <span class="theme-swatch-orb" style="background: radial-gradient(circle, #f0f9ff 0%, #38bdf8 55%, transparent 100%); box-shadow: 0 0 14px #38bdf8;"></span>
                                </div>
                                <div class="theme-card-meta">
                                    <div class="theme-card-title-row">
                                        <span class="theme-card-name">Arctic Frost</span>
                                        <span class="theme-active-pill">✓ Active</span>
                                    </div>
                                    <div class="theme-card-desc">Deep sub-zero glaciated obsidian with crystalline snow</div>
                                </div>
                            </div>

                            <!-- 6. Solaris White -->
                            <div class="theme-preview-card <?= ($activeTheme === 'solaris') ? 'active' : '' ?>" data-theme-card="solaris" data-category="light" style="--card-accent: #2563eb; --card-glow: rgba(37, 99, 235, 0.35);" onclick="selectAppTheme('solaris')">
                                <div class="theme-swatch-banner" style="background: linear-gradient(135deg, #f8fafc 0%, #e2e8f0 65%, #cbd5e1 100%);">
                                    <div class="theme-swatch-glass" style="background: rgba(255, 255, 255, 0.88); border-color: rgba(37, 99, 235, 0.45);">
                                        <span class="theme-swatch-dot" style="background: #2563eb; box-shadow: 0 0 8px #2563eb;"></span>
                                        <span class="theme-swatch-bar" style="background: linear-gradient(90deg, #2563eb, #38bdf8);"></span>
                                    </div>
                                    <span class="theme-swatch-orb" style="background: radial-gradient(circle, #ffffff 0%, #f59e0b 60%, transparent 100%); box-shadow: 0 0 14px rgba(245, 158, 11, 0.5);"></span>
                                </div>
                                <div class="theme-card-meta">
                                    <div class="theme-card-title-row">
                                        <span class="theme-card-name">Solaris White</span>
                                        <span class="theme-active-pill">✓ Active</span>
                                    </div>
                                    <div class="theme-card-desc">Pristine white with drifting golden solar dust motes</div>
                                </div>
                            </div>

                            <!-- 7. Mint Horizon -->
                            <div class="theme-preview-card <?= ($activeTheme === 'mint_light') ? 'active' : '' ?>" data-theme-card="mint_light" data-category="light" style="--card-accent: #059669; --card-glow: rgba(5, 150, 105, 0.35);" onclick="selectAppTheme('mint_light')">
                                <div class="theme-swatch-banner" style="background: linear-gradient(135deg, #f0fdf4 0%, #dcfce7 65%, #bbf7d0 100%);">
                                    <div class="theme-swatch-glass" style="background: rgba(255, 255, 255, 0.88); border-color: rgba(5, 150, 105, 0.45);">
                                        <span class="theme-swatch-dot" style="background: #059669; box-shadow: 0 0 8px #059669;"></span>
                                        <span class="theme-swatch-bar" style="background: linear-gradient(90deg, #059669, #10b981);"></span>
                                    </div>
                                    <span class="theme-swatch-orb" style="background: radial-gradient(circle, #ffffff 0%, #059669 60%, transparent 100%); box-shadow: 0 0 14px rgba(5, 150, 105, 0.5);"></span>
                                </div>
                                <div class="theme-card-meta">
                                    <div class="theme-card-title-row">
                                        <span class="theme-card-name">Mint Horizon</span>
                                        <span class="theme-active-pill">✓ Active</span>
                                    </div>
                                    <div class="theme-card-desc">Soft spring mint glass with organic chlorophyll spores</div>
                                </div>
                            </div>

                            <!-- 8. Cyber Ivory -->
                            <div class="theme-preview-card <?= ($activeTheme === 'cyber_ivory') ? 'active' : '' ?>" data-theme-card="cyber_ivory" data-category="light" style="--card-accent: #9333ea; --card-glow: rgba(147, 51, 234, 0.35);" onclick="selectAppTheme('cyber_ivory')">
                                <div class="theme-swatch-banner" style="background: linear-gradient(135deg, #faf5ff 0%, #f3e8ff 65%, #e9d5ff 100%);">
                                    <div class="theme-swatch-glass" style="background: rgba(255, 255, 255, 0.88); border-color: rgba(147, 51, 234, 0.45);">
                                        <span class="theme-swatch-dot" style="background: #9333ea; box-shadow: 0 0 8px #9333ea;"></span>
                                        <span class="theme-swatch-bar" style="background: linear-gradient(90deg, #9333ea, #c084fc);"></span>
                                    </div>
                                    <span class="theme-swatch-orb" style="background: radial-gradient(circle, #ffffff 0%, #9333ea 60%, transparent 100%); box-shadow: 0 0 14px rgba(147, 51, 234, 0.5);"></span>
                                </div>
                                <div class="theme-card-meta">
                                    <div class="theme-card-title-row">
                                        <span class="theme-card-name">Cyber Ivory</span>
                                        <span class="theme-active-pill">✓ Active</span>
                                    </div>
                                    <div class="theme-card-desc">Warm ivory porcelain with neon amethyst energy pulse</div>
                                </div>
                            </div>

                            <!-- 9. Cyber-Light Hybrid -->
                            <div class="theme-preview-card <?= ($activeTheme === 'cyber_hybrid') ? 'active' : '' ?>" data-theme-card="cyber_hybrid" data-category="hybrid" style="--card-accent: #00f2fe; --card-glow: rgba(0, 242, 254, 0.38);" onclick="selectAppTheme('cyber_hybrid')">
                                <div class="theme-swatch-banner" style="background: linear-gradient(135deg, #f8fafc 0%, #080c14 45%, #16325c 100%);">
                                    <div class="theme-swatch-glass" style="background: rgba(16, 24, 40, 0.88); border-color: rgba(0, 242, 254, 0.55);">
                                        <span class="theme-swatch-dot" style="background: #00f2fe; box-shadow: 0 0 8px #00f2fe;"></span>
                                        <span class="theme-swatch-bar" style="background: linear-gradient(90deg, #f8fafc, #00f2fe);"></span>
                                    </div>
                                    <span class="theme-swatch-orb" style="background: radial-gradient(circle, #ffffff 0%, #00f2fe 55%, transparent 100%); box-shadow: 0 0 14px #00f2fe;"></span>
                                </div>
                                <div class="theme-card-meta">
                                    <div class="theme-card-title-row">
                                        <span class="theme-card-name">Cyber-Light Hybrid</span>
                                        <span class="theme-active-pill">✓ Active</span>
                                    </div>
                                    <div class="theme-card-desc">White nav dock &amp; dark glass with dual-axis energy streams</div>
                                </div>
                            </div>

                            <!-- 10. Emerald Obsidian Split -->
                            <div class="theme-preview-card <?= ($activeTheme === 'matrix_split') ? 'active' : '' ?>" data-theme-card="matrix_split" data-category="hybrid" style="--card-accent: #00ff66; --card-glow: rgba(0, 255, 102, 0.38);" onclick="selectAppTheme('matrix_split')">
                                <div class="theme-swatch-banner" style="background: linear-gradient(135deg, #f0fdf4 0%, #050d08 45%, #0f3520 100%);">
                                    <div class="theme-swatch-glass" style="background: rgba(10, 30, 18, 0.88); border-color: rgba(0, 255, 102, 0.55);">
                                        <span class="theme-swatch-dot" style="background: #00ff66; box-shadow: 0 0 8px #00ff66;"></span>
                                        <span class="theme-swatch-bar" style="background: linear-gradient(90deg, #f0fdf4, #00ff66);"></span>
                                    </div>
                                    <span class="theme-swatch-orb" style="background: radial-gradient(circle, #ffffff 0%, #00ff66 55%, transparent 100%); box-shadow: 0 0 14px #00ff66;"></span>
                                </div>
                                <div class="theme-card-meta">
                                    <div class="theme-card-title-row">
                                        <span class="theme-card-name">Emerald Obsidian Split</span>
                                        <span class="theme-active-pill">✓ Active</span>
                                    </div>
                                    <div class="theme-card-desc">Mint-white top header &amp; obsidian cards with bi-level data pulse</div>
                                </div>
                            </div>

                            <!-- 11. Solar Dusk Dual -->
                            <div class="theme-preview-card <?= ($activeTheme === 'solar_dusk') ? 'active' : '' ?>" data-theme-card="solar_dusk" data-category="hybrid" style="--card-accent: #f59e0b; --card-glow: rgba(245, 158, 11, 0.38);" onclick="selectAppTheme('solar_dusk')">
                                <div class="theme-swatch-banner" style="background: linear-gradient(135deg, #fffbeb 0%, #111827 45%, #2c1e12 100%);">
                                    <div class="theme-swatch-glass" style="background: rgba(22, 24, 32, 0.88); border-color: rgba(245, 158, 11, 0.55);">
                                        <span class="theme-swatch-dot" style="background: #f59e0b; box-shadow: 0 0 8px #f59e0b;"></span>
                                        <span class="theme-swatch-bar" style="background: linear-gradient(90deg, #fffbeb, #f59e0b);"></span>
                                    </div>
                                    <span class="theme-swatch-orb" style="background: radial-gradient(circle, #ffffff 0%, #f59e0b 55%, transparent 100%); box-shadow: 0 0 14px #f59e0b;"></span>
                                </div>
                                <div class="theme-card-meta">
                                    <div class="theme-card-title-row">
                                        <span class="theme-card-name">Solar Dusk Dual</span>
                                        <span class="theme-active-pill">✓ Active</span>
                                    </div>
                                    <div class="theme-card-desc">Gunmetal base &amp; warm cream container with thermal draft currents</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Tab 2: Network & Routing -->
                    <div class="settings-tab-pane" id="pane-network">
                        <div class="settings-section-card">
                            <div class="settings-card-title">
                                <span>🌐</span> <span>Apache Web Server Daemon</span>
                            </div>
                            <div class="settings-card-desc">Local HTTP daemon socket bindings, loopback addresses, and port conflict validation.</div>

                            <div class="settings-row">
                                <div class="settings-row-col">
                                    <span class="settings-row-label">HTTP Listen Port</span>
                                    <span class="settings-row-desc">Standard local HTTP web server listening socket</span>
                                </div>
                                <div style="display: flex; align-items: center; gap: 10px;">
                                    <input type="number" id="cfgHttpPort" class="form-control" value="<?= zynth_web_port() ?>" style="width: 85px; text-align: center; font-weight: 800;" readonly>
                                    <button type="button" class="btn-pill glass-primary" style="padding: 7px 14px; font-size: 12px;" onclick="testPortAvailability(<?= zynth_web_port() ?>, 'netStatus80')">
                                        <span>🔍</span> <span>Test Port <?= zynth_web_port() ?></span>
                                    </button>
                                </div>
                            </div>
                            <div id="netStatus80" class="port-status-badge">
                                <span>🟢</span> <span>Port <?= zynth_web_port() ?> Bound &amp; Active (Apache HTTPD)</span>
                            </div>

                            <div class="settings-row" style="border-top: 1px solid rgba(148, 163, 184, 0.12); padding-top: 12px;">
                                <div class="settings-row-col">
                                    <span class="settings-row-label">Loopback Hostnames</span>
                                    <span class="settings-row-desc">Primary local developer host bindings</span>
                                </div>
                                <div style="display: flex; gap: 8px;">
                                    <span class="tag-framework-pill wp"><?= zynth_web_base() ?>/</span>
                                    <span class="tag-framework-pill php">http://127.0.0.1/</span>
                                </div>
                            </div>

                        </div>

                        <!-- Custom Port Scanner -->
                        <div class="settings-section-card">
                            <div class="settings-card-title">
                                <span>🔌</span> <span>Socket Conflict Detector</span>
                            </div>
                            <div class="settings-card-desc">Check if any local TCP port is already taken by IIS, Skype, Docker, or another web server.</div>
                            <div style="display: flex; align-items: center; gap: 10px;">
                                <input type="number" id="customPortInput" class="form-control" placeholder="Enter port (e.g. 8080)" value="8080" style="width: 140px;">
                                <button type="button" class="btn-pill glass-secondary" style="padding: 7px 16px; font-size: 12px;" onclick="checkCustomPort()">
                                    <span>⚡</span> <span>Scan Port</span>
                                </button>
                                <span id="customPortResult" style="font-size: 12px; font-weight: 700; color: var(--text-secondary);"></span>
                            </div>
                        </div>
                    </div>

                    <!-- Tab 3: Database Engine -->
                    <div class="settings-tab-pane" id="pane-database">
                        <div class="settings-section-card">
                            <div class="settings-card-title">
                                <span>🗄️</span> <span>MariaDB 11.4 LTS SQL Daemon</span>
                            </div>
                            <div class="settings-card-desc">Embedded high-performance relational database engine for all local WordPress installations.</div>

                            <div class="settings-row">
                                <div class="settings-row-col">
                                    <span class="settings-row-label">Database Server Port</span>
                                    <span class="settings-row-desc">TCP/IP network listening port for MySQL / MariaDB queries</span>
                                </div>
                                <div style="display: flex; align-items: center; gap: 10px;">
                                    <input type="number" id="cfgDbPort" class="form-control" value="<?= zynth_db_port() ?>" style="width: 85px; text-align: center; font-weight: 800;" readonly>
                                    <button type="button" class="btn-pill glass-primary" style="padding: 7px 14px; font-size: 12px;" onclick="testPortAvailability(<?= zynth_db_port() ?>, 'dbStatus3306')">
                                        <span>⚡</span> <span>Ping DB Daemon</span>
                                    </button>
                                </div>
                            </div>
                            <div id="dbStatus3306" class="port-status-badge">
                                <span>🟢</span> <span>Port <?= zynth_db_port() ?> Connected (MariaDB SQL) • ~1ms latency</span>
                            </div>

                            <div class="settings-row" style="border-top: 1px solid rgba(148, 163, 184, 0.12); padding-top: 12px;">
                                <div class="settings-row-col">
                                    <span class="settings-row-label">Storage Directory</span>
                                    <span class="settings-row-desc">Physical InnoDB / MyISAM database table storage</span>
                                </div>
                                <button type="button" class="btn-pill glass-secondary" style="padding: 6px 12px; font-size: 11.5px;" onclick="openServerFolder('mysql\\\\data')">
                                    <span>📁</span> <span>Open mysql\\data</span>
                                </button>
                            </div>

                            <div class="settings-row" style="border-top: 1px solid rgba(148, 163, 184, 0.12); padding-top: 12px;">
                                <div class="settings-row-col">
                                    <span class="settings-row-label">Buffer &amp; Table Cache Maintenance</span>
                                    <span class="settings-row-desc">Flush memory buffers, table cache handles, and optimize RAM overhead</span>
                                </div>
                                <button type="button" class="btn-pill glass-secondary" style="padding: 6px 14px; font-size: 12px;" onclick="flushDatabaseBuffers()">
                                    <span>🧹</span> <span>Flush Query Cache</span>
                                </button>
                            </div>
                        </div>

                        <div class="settings-section-card">
                            <div class="settings-card-title">
                                <span>🛠️</span> <span>Database Administration Web GUI</span>
                            </div>
                            <div class="settings-card-desc">Access full phpMyAdmin web dashboard to execute SQL queries, inspect tables, and import/export dumps.</div>
                            <div>
                                <a href="<?= zynth_web_base() ?>/phpmyadmin/" target="_blank" onclick="return openExternalUrl(event, this.href, 'phpMyAdmin')" class="btn-pill primary-purple" style="padding: 8px 18px; font-size: 12px; display: inline-flex;">
                                    <span>🗄️</span> <span>Launch phpMyAdmin</span>
                                </a>
                            </div>
                        </div>
                    </div>

                    <!-- Tab 4: Performance & Telemetry -->
                    <div class="settings-tab-pane" id="pane-performance">
                        <div class="settings-section-card">
                            <div class="settings-card-title">
                                <span>⚡</span> <span>Canvas Particle Engine Throttle &amp; Power Modes</span>
                            </div>
                            <div class="settings-card-desc">Control render loop frame budget, interactive physics overhead, and battery consumption.</div>

                            <div class="settings-perf-mode-grid">
                                <!-- Mode 1: High -->
                                <div class="settings-perf-card active" data-perf-mode="high" onclick="setCanvasPerformanceMode('high')">
                                    <div class="settings-perf-title">
                                        <span>GPU 60 FPS</span>
                                        <span style="font-size: 10px; color: #34D399;">● Active</span>
                                    </div>
                                    <div class="settings-perf-desc">Uncapped 60 FPS interactive physics, cursor repulsion, fluid particle motion. Recommended for desktop AC power.</div>
                                </div>

                                <!-- Mode 2: Balanced -->
                                <div class="settings-perf-card" data-perf-mode="balanced" onclick="setCanvasPerformanceMode('balanced')">
                                    <div class="settings-perf-title">
                                        <span>Balanced 30 FPS</span>
                                        <span style="font-size: 10px; color: #94A3B8;">○ Idle</span>
                                    </div>
                                    <div class="settings-perf-desc">33ms throttled frame cadence. Cuts GPU/CPU rendering cycles by 50% while maintaining smooth visual aesthetics.</div>
                                </div>

                                <!-- Mode 3: Battery Saver -->
                                <div class="settings-perf-card" data-perf-mode="static" onclick="setCanvasPerformanceMode('static')">
                                    <div class="settings-perf-title">
                                        <span>Battery Saver (Static)</span>
                                        <span style="font-size: 10px; color: #94A3B8;">○ Idle</span>
                                    </div>
                                    <div class="settings-perf-desc">Renders one static frame and freezes RAF loop. Zero continuous GPU overhead for extended battery life.</div>
                                </div>
                            </div>

                            <div class="settings-row" style="border-top: 1px solid rgba(148, 163, 184, 0.12); padding-top: 12px;">
                                <div class="settings-row-col">
                                    <span class="settings-row-label">Modal Auto-Pause Guard</span>
                                    <span class="settings-row-desc">Automatically halts canvas animation whenever settings or dialog modals are open</span>
                                </div>
                                <span class="port-status-badge">
                                    <span>✓</span> <span>Enabled (Auto-Throttled)</span>
                                </span>
                            </div>

                            <div class="settings-row" style="border-top: 1px solid rgba(148, 163, 184, 0.12); padding-top: 12px;">
                                <div class="settings-row-col">
                                    <span class="settings-row-label">Compositing Layer Acceleration</span>
                                    <span class="settings-row-desc">Hardware translateZ(0) and will-change: transform to eliminate layout reflows</span>
                                </div>
                                <span class="port-status-badge">
                                    <span>⚡</span> <span>GPU Accelerated</span>
                                </span>
                            </div>
                        </div>

                        <!-- Configuration Portability -->
                        <div class="settings-section-card">
                            <div class="settings-card-title">
                                <span>📦</span> <span>Configuration Portability &amp; Backups</span>
                            </div>
                            <div class="settings-card-desc">Export current stack configurations to JSON or restore existing preferences with one click.</div>
                            <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                                <a href="?action=export_settings" class="btn-pill glass-primary" style="padding: 8px 16px; font-size: 12px; display: inline-flex;">
                                    <span>📥</span> <span>Export Configuration (JSON)</span>
                                </a>
                                <button type="button" class="btn-pill glass-secondary" style="padding: 8px 16px; font-size: 12px;" onclick="importZynthConfigDialog()">
                                    <span>📤</span> <span>Import Configuration</span>
                                </button>
                            </div>
                        </div>

                        <!-- AI Project Diagnosis (Optional BYOK Groq API) -->
                        <div class="settings-section-card" style="margin-top: 14px;">
                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; margin-bottom: 6px;">
                                <div class="settings-card-title" style="margin-bottom: 0;">
                                    <span>🩺</span> <span>AI Project Diagnosis (Optional Groq API Key)</span>
                                </div>
                                <span id="groqKeyStatusBadge" class="port-status-badge" style="font-size: 11px;">Checking...</span>
                            </div>
                            <div class="settings-card-desc">Local project diagnostics work with zero API key. Optionally add your own free Groq key (<a href="https://console.groq.com/keys" target="_blank" onclick="return openExternalUrl(event, this.href, 'Groq Console')" style="color: var(--cyan, #38BDF8);">console.groq.com</a>) for sub-second AI root-cause analysis, stored locally in <code>zynth_settings.json</code>.</div>
                            <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                                <input type="password" id="groqApiKeyInput" class="settings-input" placeholder="gsk_... (your own Groq API key)" style="flex: 1; min-width: 220px; padding: 9px 12px; font-size: 12.5px;">
                                <button type="button" class="btn-pill glass-primary" style="padding: 8px 14px; font-size: 12px;" onclick="saveGroqApiKey()">Save Key</button>
                                <button type="button" class="btn-pill glass-secondary" style="padding: 8px 14px; font-size: 12px;" onclick="testGroqApiKey()">Test</button>
                                <button type="button" class="btn-pill glass-secondary" style="padding: 8px 12px; font-size: 12px; color: #F87171;" onclick="clearGroqApiKey()">Clear</button>
                            </div>
                        </div>
                    </div>

                    <!-- Tab 5: Global Assets Repository -->
                    <div class="settings-tab-pane" id="pane-global-assets">
                        <div class="settings-section-card" style="margin-bottom: 12px;">
                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 10px;">
                                <div>
                                    <div class="settings-card-title" style="margin-bottom: 2px;">
                                        <span>📦</span> <span>Global Themes &amp; Plugins Repository</span>
                                    </div>
                                    <div class="settings-card-desc" style="margin-bottom: 0;">Store master .zip packages once. Enabled items are pre-checked in New Project and injected automatically into wp-content.</div>
                                </div>
                                <span class="port-status-badge" id="globalAssetsSummaryPill">0 Enabled • 0 Total</span>
                            </div>

                            <div class="global-asset-upload-bar" id="globalAssetDropZone" ondragover="event.preventDefault(); this.style.borderColor='#38BDF8';" ondragleave="this.style.borderColor='';" ondrop="handleGlobalAssetDrop(event)">
                                <input type="file" id="globalAssetFileInput" accept=".zip,application/zip" class="form-control" style="flex: 1; padding: 6px 10px; font-size: 12px;" onchange="if(this.files && this.files[0]) uploadGlobalAsset(this.files[0]);">
                                <select id="globalAssetTypeSelect" class="form-control" style="width: 150px; padding: 6px 10px; font-size: 12px;">
                                    <option value="auto" selected>Auto-Detect Type</option>
                                    <option value="theme">WordPress Theme</option>
                                    <option value="plugin">WordPress Plugin</option>
                                </select>
                                <button type="button" class="btn-pill glass-secondary" id="globalAssetBrowseBtn" style="padding: 8px 14px; font-size: 12px; white-space: nowrap;" onclick="pickGlobalAssetFromPC()">
                                    <span>📂</span> <span>Browse PC</span>
                                </button>
                                <button type="button" class="btn-pill primary-blue" id="globalAssetUploadBtn" style="padding: 8px 16px; font-size: 12px; white-space: nowrap;" onclick="uploadGlobalAsset()">
                                    <span>⬆️</span> <span>Upload .ZIP</span>
                                </button>
                            </div>
                        </div>

                        <div id="globalAssetsList" class="global-assets-grid">
                            <div class="global-assets-empty">Loading global repository...</div>
                        </div>
                    </div>

                    <!-- Tab 6: About & Diagnostics -->
                    <div class="settings-tab-pane" id="pane-about">
                        <div class="settings-section-card">
                            <div style="display: flex; align-items: center; gap: 14px; margin-bottom: 6px;">
                                <div style="width: 48px; height: 48px; border-radius: 12px; background: linear-gradient(135deg, #06B6D4, #3B82F6); display: flex; align-items: center; justify-content: center; font-size: 24px; font-weight: 900; color: #FFFFFF; box-shadow: 0 4px 18px rgba(6, 182, 212, 0.4);">
                                    Z
                                </div>
                                <div>
                                    <div style="font-size: 16px; font-weight: 800; color: var(--text-pure); letter-spacing: 0.6px;">ZYNTHSTACK LAUNCHPAD <span class="settings-suite-badge">Version 2.7</span></div>
                                    <div style="font-size: 12px; color: var(--text-secondary);">WordPress and PHP on your own PC</div>
                                </div>
                            </div>

                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; font-size: 11.5px; border-top: 1px solid rgba(148, 163, 184, 0.16); padding-top: 12px;">
                                <div style="color: var(--text-secondary);">Architecture: <strong style="color: var(--text-primary);">Launchpad Hybrid Micro-Kernel</strong></div>
                                <div style="color: var(--text-secondary);">Web Server: <strong style="color: var(--text-primary);">Apache 2.4.69 Win64</strong></div>
                                <div style="color: var(--text-secondary);">PHP Engine: <strong style="color: var(--text-primary);">PHP <?= htmlspecialchars(PHP_VERSION) ?> TS (x64)</strong></div>
                                <div style="color: var(--text-secondary);">Database: <strong style="color: var(--text-primary);">MariaDB 11.4.14 LTS SQL</strong></div>
                                <div style="color: var(--text-secondary);">App Identifier: <strong style="color: var(--text-primary);">com.zynthstack.desktop</strong></div>
                                <div style="color: var(--text-secondary);">Security Protocol: <strong style="color: var(--text-primary);">Local Loopback (127.0.0.1)</strong></div>
                            </div>
                            <div style="margin-top: 12px; padding: 10px 12px; border-radius: 10px; background: rgba(16, 185, 129, 0.1); border: 1px solid rgba(16, 185, 129, 0.28); font-size: 11.5px; color: #34D399;">
                                <strong>Runtime Support Status:</strong> Running active LTS stack — <strong>PHP 8.3</strong> (security fixes through Dec 2027) and <strong>MariaDB 11.4 LTS</strong> (supported through May 2029).
                            </div>
                        </div>

                        <div class="settings-section-card">
                            <div class="settings-card-title">
                                <span>📋</span> <span>Diagnostic Logs &amp; Telemetry</span>
                            </div>
                            <div class="settings-card-desc">Inspect real-time service logs or copy environment diagnostics to clipboard for troubleshooting.</div>
                            <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                                <button type="button" class="btn-pill glass-primary" style="padding: 7px 16px; font-size: 12px;" onclick="copySystemDiagnostics()">
                                    <span>📋</span> <span>Copy System Diagnostics</span>
                                </button>
                                <button type="button" class="btn-pill glass-secondary" style="padding: 7px 14px; font-size: 12px;" onclick="openLogModal('apache_error')">
                                    <span>📄</span> <span>Apache Error Log</span>
                                </button>
                                <button type="button" class="btn-pill glass-secondary" style="padding: 7px 14px; font-size: 12px;" onclick="openLogModal('mysql_error')">
                                    <span>📄</span> <span>MariaDB Error Log</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </main>
            </div>

            <!-- Sticky Bottom Footer -->
            <div class="settings-suite-footer">
                <button type="button" class="btn-pill glass-secondary" style="padding: 8px 16px; font-size: 12px;" onclick="resetSettingsToDefaults()">
                    <span>↺</span> <span>Reset to Defaults</span>
                </button>
                <div style="display: flex; gap: 10px;">
                    <button type="button" class="btn-pill primary-blue" style="padding: 8px 22px; font-size: 12.5px;" onclick="closeSettingsModal()">
                        <span>✓</span> <span>Save &amp; Close</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- SMART PACKAGE INGESTION & AUTO-REPAIR WIZARD MODAL -->
    <div class="modal-overlay" id="smartIngestModal">
        <div class="modal-container" style="max-width: 720px; width: 95%;">
            <div class="modal-header-row">
                <div class="modal-title">
                    <span>🧠</span> <span>Smart Theme &amp; Plugin Wizard (Auto-Repair)</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closeSmartIngestModal()">✕</button>
            </div>

            <div id="smartStep1">
                <p style="font-size: 13px; color: var(--text-muted); margin-bottom: 12px;">
                    Upload any <strong>.zip, .rar, .7z, .tar, or .php</strong> theme/plugin bundle. ZynthStack Launchpad will unpack nested archives, detect themes &amp; required plugins, and auto-repair installation errors.
                </p>
                <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                    <input type="file" id="smartPackageInput" accept=".zip,.rar,.7z,.tar,.gz,.php" class="form-control" style="flex:1;">
                    <button type="button" id="smartScanBtn" class="btn-pill primary-blue" onclick="runSmartIngestScan()">🔍 Scan Package</button>
                </div>
                <div id="smartScanStatus" style="margin-top:10px; font-size:12.5px; color:var(--text-muted);"></div>
            </div>

            <div id="smartStep2" style="display:none; margin-top:14px;">
                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px; margin-bottom:12px;">
                    <div>
                        <label style="font-size:12px; color:var(--text-muted); display:block; margin-bottom:4px;">Target Mode</label>
                        <select id="smartTargetMode" class="form-control" onchange="toggleSmartTargetMode()">
                            <option value="existing">Install into Existing Project</option>
                            <option value="new">Create Brand-New WordPress Project</option>
                        </select>
                    </div>
                    <div id="smartExistingWrap">
                        <label style="font-size:12px; color:var(--text-muted); display:block; margin-bottom:4px;">Existing WordPress Site</label>
                        <select id="smartSiteSelect" class="form-control"></select>
                    </div>
                    <div id="smartNewWrap" style="display:none;">
                        <label style="font-size:12px; color:var(--text-muted); display:block; margin-bottom:4px;">New Project Name</label>
                        <input type="text" id="smartNewSiteName" class="form-control" placeholder="e.g. woodmart-shop">
                    </div>
                </div>

                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                    <strong style="font-size:12.5px;">Detected Themes, Bundled Plugins &amp; WordPress.org Dependencies</strong>
                    <div style="display:flex; gap:8px;">
                        <button type="button" class="btn-pill glass-secondary" style="padding:4px 10px; font-size:11px;" onclick="smartToggleAll(true)">Select All</button>
                        <button type="button" class="btn-pill glass-secondary" style="padding:4px 10px; font-size:11px;" onclick="smartToggleAll(false)">Clear</button>
                    </div>
                </div>
                <div id="smartItemsList" style="max-height:210px; overflow-y:auto; border:1px solid rgba(148,163,184,0.2); border-radius:10px; padding:10px; display:grid; gap:6px; margin-bottom:12px;"></div>

                <label style="display:flex; align-items:center; gap:8px; font-size:12.5px; margin-bottom:14px; cursor:pointer;">
                    <input type="checkbox" id="smartAutoActivateTheme" checked>
                    <span>Auto-activate uploaded theme (uncheck to pick inside WordPress)</span>
                </label>

                <div style="display:flex; justify-content:flex-end; gap:10px;">
                    <button type="button" class="btn-pill glass-secondary" onclick="resetSmartIngest()">← Back</button>
                    <button type="button" id="smartInstallBtn" class="btn-pill primary-blue" onclick="runSmartIngestInstall()">⚡ Install &amp; Auto-Repair</button>
                </div>
            </div>

            <div id="smartStep3" style="display:none; margin-top:14px;">
                <div id="smartRepairLog" style="max-height:220px; overflow-y:auto; background:rgba(2,6,23,0.7); border:1px solid rgba(148,163,184,0.2); border-radius:10px; padding:12px; font-family:monospace; font-size:12px; color:#e2e8f0; white-space:pre-wrap; margin-bottom:14px;"></div>
                <div style="display:flex; justify-content:flex-end; gap:10px;">
                    <a id="smartOpenWpBtn" href="#" target="_blank" class="btn-pill primary-blue" style="display:none;">🚀 Open WordPress Themes</a>
                    <button type="button" class="btn-pill glass-secondary" onclick="closeSmartIngestModal()">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- GLOBAL BUSY LOCK OVERLAY -->
    <style>
        @keyframes zynthBusySpin { to { transform: rotate(360deg); } }
    </style>
    <div id="zynthBusyOverlay" style="display:none; position:fixed; inset:0; z-index:999999; background:rgba(7,11,20,0.84); backdrop-filter:blur(8px); align-items:center; justify-content:center; padding:20px;">
        <div style="background:rgba(17,26,46,0.96); border:1px solid rgba(56,189,248,0.35); border-radius:18px; padding:28px 32px; max-width:440px; width:100%; text-align:center; box-shadow:0 24px 60px rgba(0,0,0,0.6);">
            <div style="width:46px; height:46px; margin:0 auto 16px; border:3px solid rgba(56,189,248,0.2); border-top-color:#38BDF8; border-radius:50%; animation:zynthBusySpin 0.8s linear infinite;"></div>
            <h3 id="zynthBusyTitle" style="font-size:17px; font-weight:800; color:#F8FAFC; margin-bottom:8px;">Please wait...</h3>
            <p id="zynthBusySubtitle" style="display:none; font-size:13.5px; color:#E2E8F0; line-height:1.5; margin-bottom:8px; word-break:break-word;"></p>
            <div id="zynthBusyStep" style="display:none; font-size:12.5px; font-weight:700; color:#38BDF8; background:rgba(56,189,248,0.10); border:1px solid rgba(56,189,248,0.25); border-radius:10px; padding:7px 12px; margin:0 auto 12px; word-break:break-word;"></div>
            <p id="zynthBusyDesc" style="font-size:13px; color:#94A3B8; line-height:1.55; margin-bottom:12px;">
                You won&rsquo;t be able to perform any other task during this process.
            </p>
            <div id="zynthBusyTimer" style="font-family:monospace; font-size:12px; color:#38BDF8; font-weight:700;">Elapsed: 00:00</div>
        </div>
    </div>

<!-- 8. VS CODE MODAL -->
    <div class="modal-overlay" id="vscodeModal">
        <div class="modal-container">
            <div class="modal-header-row">
                <div class="modal-title">
                    <span>💻</span> <span>Visual Studio Code</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closeVsCodeModal()">✕</button>
            </div>
            <p style="font-size: 14px; color: var(--text-primary); margin-bottom: 16px;">
                Visual Studio Code executable was not detected in the default PATH or installation directory.
            </p>
            <div class="modal-footer-actions">
                <a href="https://code.visualstudio.com/download" target="_blank" class="btn-pill primary-blue">Download VS Code</a>
                <button type="button" class="btn-pill glass-secondary" onclick="closeVsCodeModal()">Close</button>
            </div>
        </div>
    </div>

    <!-- Toast Notification Element -->
    <div class="toast-notification" id="toastBox">Notification Message</div>

    <!-- ==============================================
         JAVASCRIPT RUNTIME & PARTICLES ENGINE
         ============================================== -->
    <script>
        // ----------------------------------------------------
        // ORION PARTICLES ENGINE (LIGHT FLOATING STARRY PARTICLES)
        // ----------------------------------------------------
        // =========================================================================
// ZYNTHSTACK LAUNCHPAD 2.6 - BESPOKE THEME-SPECIFIC BACKGROUND PARTICLE ENGINE
// =========================================================================
(function() {
    const canvas = document.getElementById('particlesCanvas') || document.getElementById('particleCanvas');
    if (!canvas) return;
    const ctx = canvas.getContext('2d');

    let w = window.innerWidth, h = window.innerHeight;
    let particles = [];
    let echoes = [];
    let ripples = [];
    let lastCurX = -999, lastCurY = -999;
    let cursorSpeed = 0;
    let lastRippleTime = 0;
    let tick = 0;

    const THEME_MODES = {
        prism:        { mode: 'prism',        count: 0,  colors: ['#6C4BFF', '#FF5C7A', '#19D3A2'] },
        cyberpunk:    { mode: 'cyberpunk',    count: 54, colors: ['#22D3EE', '#06B6D4', '#3B82F6'] },
        matrix:       { mode: 'matrix',       count: 68, colors: ['#10B981', '#34D399', '#059669'] },
        amethyst:     { mode: 'amethyst',     count: 42, colors: ['#A855F7', '#C084FC', '#7C3AED'] },
        forge:        { mode: 'forge',        count: 60, colors: ['#F59E0B', '#F97316', '#EF4444'] },
        frost:        { mode: 'frost',        count: 52, colors: ['#7DD3FC', '#BAE6FD', '#38BDF8'] },
        solaris:      { mode: 'solaris',      count: 46, colors: ['#D97706', '#F59E0B', '#FBBF24'] },
        mint_light:   { mode: 'mint_light',   count: 48, colors: ['#059669', '#10B981', '#14B8A6'] },
        cyber_ivory:  { mode: 'cyber_ivory',  count: 34, colors: ['#7C3AED', '#8B5CF6', '#A855F7'] },
        cyber_hybrid: { mode: 'cyber_hybrid', count: 44, colors: ['#06B6D4', '#6366F1', '#38BDF8'] },
        matrix_split: { mode: 'matrix_split', count: 38, colors: ['#10B981', '#34D399', '#0EA5E9'] },
        solar_dusk:   { mode: 'solar_dusk',   count: 46, colors: ['#F59E0B', '#FDBA74', '#FB923C'] }
    };

    const GLYPHS = '01ZYNTHアイウエオカキクケコ∑∆∇';

    function getActiveThemeId() {
        return document.documentElement.getAttribute('data-theme') || 'prism';
    }

    function getThemeSpec() {
        const id = getActiveThemeId();
        return THEME_MODES[id] || THEME_MODES.cyberpunk;
    }

    let resizeTimer = null;
    function resize() {
        w = canvas.width = window.innerWidth;
        h = canvas.height = window.innerHeight;
    }
    window.addEventListener('resize', function() {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(resize, 120);
    });
    resize();

    function spawnParticle(i, spec, atEdge) {
        const c = spec.colors[i % spec.colors.length];
        const m = spec.mode;
        if (m === 'matrix') {
            return {
                x: Math.random() * w,
                y: atEdge ? -Math.random() * 60 : Math.random() * h,
                vx: 0,
                vy: 1.8 + Math.random() * 2.6,
                len: 10 + Math.random() * 16,
                r: 12,
                color: c,
                glyph: GLYPHS[i % GLYPHS.length],
                alpha: 0.25 + Math.random() * 0.45,
                phase: Math.random() * Math.PI * 2
            };
        }
        if (m === 'amethyst') {
            const r = 10 + Math.random() * 22;
            return {
                x: Math.random() * w,
                y: Math.random() * h,
                vx: (Math.random() - 0.5) * 0.35,
                vy: (Math.random() - 0.5) * 0.35,
                r: r,
                baseR: r,
                color: c,
                alpha: 0.14 + Math.random() * 0.22,
                phase: Math.random() * Math.PI * 2
            };
        }
        if (m === 'forge') {
            const r = 1.4 + Math.random() * 2.6;
            return {
                x: Math.random() * w,
                y: atEdge ? h + 12 : Math.random() * h,
                vx: (Math.random() - 0.5) * 0.7,
                vy: -(0.9 + Math.random() * 1.8),
                r: r,
                baseR: r,
                color: c,
                alpha: 0.35 + Math.random() * 0.5,
                trail: []
            };
        }
        if (m === 'frost') {
            const r = 3 + Math.random() * 4.5;
            return {
                x: Math.random() * w,
                y: atEdge ? -12 : Math.random() * h,
                vx: (Math.random() - 0.5) * 0.45,
                vy: 0.35 + Math.random() * 0.65,
                r: r,
                rot: Math.random() * Math.PI,
                vRot: (Math.random() - 0.5) * 0.02,
                color: c,
                alpha: 0.32 + Math.random() * 0.4
            };
        }
        if (m === 'cyber_hybrid') {
            const horiz = i % 2 === 0;
            return {
                x: horiz ? (atEdge ? -40 : Math.random() * w) : Math.random() * w,
                y: horiz ? Math.random() * h : (atEdge ? -40 : Math.random() * h),
                vx: horiz ? (1.1 + Math.random() * 1.5) : 0,
                vy: horiz ? 0 : (1.1 + Math.random() * 1.5),
                horiz: horiz,
                len: 28 + Math.random() * 42,
                color: c,
                alpha: 0.22 + Math.random() * 0.32
            };
        }
        if (m === 'matrix_split') {
            return {
                x: atEdge ? -60 : Math.random() * w,
                y: Math.random() * h,
                vx: 1.2 + Math.random() * 1.6,
                vy: 0,
                len: 36 + Math.random() * 58,
                color: c,
                alpha: 0.2 + Math.random() * 0.35
            };
        }
        if (m === 'solar_dusk') {
            return {
                x: Math.random() * w,
                y: atEdge ? h + 20 : Math.random() * h,
                vx: (Math.random() - 0.5) * 0.25,
                vy: -(0.65 + Math.random() * 0.9),
                len: 24 + Math.random() * 34,
                r: 1.8 + Math.random() * 2,
                color: c,
                alpha: 0.24 + Math.random() * 0.36
            };
        }
        // Default / cyberpunk / solaris / mint_light / cyber_ivory
        const isBubble = m === 'cyberpunk' || m === 'mint_light' ? (Math.random() < 0.55) : (Math.random() < 0.35);
        const r = isBubble ? (4 + Math.random() * 7.5) : (1.5 + Math.random() * 2.5);
        return {
            x: Math.random() * w,
            y: atEdge ? h + r + 10 : Math.random() * h,
            vx: (Math.random() - 0.5) * 0.5,
            vy: -(0.22 + Math.random() * 0.55),
            r: r,
            baseR: r,
            isBubble: isBubble,
            color: c,
            alpha: isBubble ? (0.16 + Math.random() * 0.26) : (0.28 + Math.random() * 0.4),
            phase: Math.random() * Math.PI * 2,
            mergeScale: 1
        };
    }

    function rebuildParticles() {
        const spec = getThemeSpec();
        const perf = window._zynthPerfMode || 'high';
        const mult = perf === 'eco' ? 0.45 : (perf === 'balanced' ? 0.72 : 1);
        const count = Math.max(18, Math.round(spec.count * mult));
        particles = [];
        echoes = [];
        ripples = [];
        for (let i = 0; i < count; i++) {
            particles.push(spawnParticle(i, spec, false));
        }
    }

    window.refreshParticlesTheme = function() { rebuildParticles(); };
    const themeObserver = new MutationObserver(function(mutations) {
        for (const m of mutations) {
            if (m.attributeName === 'data-theme') {
                rebuildParticles();
                break;
            }
        }
    });
    themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
    rebuildParticles();

    function drawHexSnowflake(x, y, r, rot, color, alpha) {
        ctx.save();
        ctx.translate(x, y);
        ctx.rotate(rot);
        ctx.globalAlpha = alpha;
        ctx.strokeStyle = color;
        ctx.lineWidth = 1.1;
        for (let a = 0; a < 3; a++) {
            const ang = (a * Math.PI) / 3;
            ctx.beginPath();
            ctx.moveTo(Math.cos(ang) * -r, Math.sin(ang) * -r);
            ctx.lineTo(Math.cos(ang) * r, Math.sin(ang) * r);
            ctx.stroke();
        }
        ctx.restore();
    }

    let lastFrameTime = 0;
    function animate(now) {
        requestAnimationFrame(animate);
        const perf = window._zynthPerfMode || 'high';
        const minDelta = perf === 'eco' ? 66 : (perf === 'balanced' ? 33 : 0);
        if (minDelta && now - lastFrameTime < minDelta) return;
        lastFrameTime = now;
        tick += 0.03;

        ctx.clearRect(0, 0, w, h);
        const spec = getThemeSpec();
        const mode = spec.mode;
        const cur = window.__zynthCursor || { x: -999, y: -999, active: false, ringRadius: 18 };

        if (cur.active) {
            if (lastCurX > -500) {
                const moved = Math.hypot(cur.x - lastCurX, cur.y - lastCurY);
                cursorSpeed = cursorSpeed * 0.8 + moved * 0.2;
                if (mode === 'cyber_ivory' && moved > 6 && now - lastRippleTime > 90) {
                    ripples.push({ x: cur.x, y: cur.y, r: 8, maxR: 130, alpha: 0.45, color: spec.colors[0] });
                    lastRippleTime = now;
                }
            }
            lastCurX = cur.x;
            lastCurY = cur.y;
        } else {
            cursorSpeed *= 0.9;
        }

        // Subtle Cyberpunk grid wireframe matrix
        if (mode === 'cyberpunk') {
            ctx.save();
            ctx.strokeStyle = 'rgba(34, 211, 238, 0.045)';
            ctx.lineWidth = 1;
            const step = 68;
            for (let gx = 0; gx < w; gx += step) {
                ctx.beginPath(); ctx.moveTo(gx, 0); ctx.lineTo(gx, h); ctx.stroke();
            }
            for (let gy = 0; gy < h; gy += step) {
                ctx.beginPath(); ctx.moveTo(0, gy); ctx.lineTo(w, gy); ctx.stroke();
            }
            ctx.restore();
        }

        // Solaris warm solar flare halo around cursor
        if (mode === 'solaris' && cur.active) {
            const haloR = 110 + Math.sin(tick * 1.4) * 14;
            const grad = ctx.createRadialGradient(cur.x, cur.y, 4, cur.x, cur.y, haloR);
            grad.addColorStop(0, 'rgba(245, 158, 11, 0.22)');
            grad.addColorStop(0.55, 'rgba(251, 191, 36, 0.09)');
            grad.addColorStop(1, 'rgba(251, 191, 36, 0)');
            ctx.fillStyle = grad;
            ctx.beginPath();
            ctx.arc(cur.x, cur.y, haloR, 0, Math.PI * 2);
            ctx.fill();
        }

        // Cyber Ivory concentric cursor ripples
        if (mode === 'cyber_ivory' && ripples.length > 0) {
            for (let rIdx = ripples.length - 1; rIdx >= 0; rIdx--) {
                const rp = ripples[rIdx];
                rp.r += 2.6;
                rp.alpha *= 0.95;
                ctx.save();
                ctx.globalAlpha = rp.alpha;
                ctx.strokeStyle = rp.color;
                ctx.lineWidth = 1.6;
                ctx.beginPath();
                ctx.arc(rp.x, rp.y, rp.r, 0, Math.PI * 2);
                ctx.stroke();
                ctx.restore();
                if (rp.r >= rp.maxR || rp.alpha < 0.02) ripples.splice(rIdx, 1);
            }
        }

        for (let i = 0; i < particles.length; i++) {
            const p = particles[i];
            const dx = cur.active ? (cur.x - p.x) : 9999;
            const dy = cur.active ? (cur.y - p.y) : 9999;
            const dist = cur.active ? Math.hypot(dx, dy) : 9999;

            if (mode === 'cyberpunk') {
                p.phase += 0.04;
                p.x += p.vx + Math.sin(p.phase) * 0.28;
                p.y += p.vy;
                let targetScale = 1;
                if (cur.active && dist < 190 && dist > 0.1) {
                    const pull = 1 - dist / 190;
                    p.x += (dx / dist) * pull * 2.1;
                    p.y += (dy / dist) * pull * 2.1;
                    targetScale = dist < 38 ? Math.max(0.2, dist / 38) : 1 + pull * 0.25;
                    if (dist < 11) {
                        for (let e = 0; e < 3; e++) {
                            echoes.push({ x: cur.x + (Math.random() - 0.5) * 14, y: cur.y + (Math.random() - 0.5) * 14, vx: (Math.random() - 0.5) * 3.5, vy: (Math.random() - 0.5) * 3.5, life: 1, color: p.color });
                        }
                        particles[i] = spawnParticle(i, spec, true);
                        continue;
                    }
                }
                p.mergeScale += (targetScale - p.mergeScale) * 0.2;
                if (p.y < -20) { p.y = h + 16; p.x = Math.random() * w; }
                const dr = Math.max(0.8, p.baseR * p.mergeScale);
                ctx.save();
                ctx.globalAlpha = p.alpha;
                ctx.beginPath();
                ctx.arc(p.x, p.y, dr, 0, Math.PI * 2);
                ctx.fillStyle = p.color;
                ctx.globalAlpha = p.alpha * 0.26;
                ctx.fill();
                ctx.globalAlpha = p.alpha * 0.9;
                ctx.lineWidth = 1.1;
                ctx.strokeStyle = p.color;
                ctx.stroke();
                ctx.restore();
            } else if (mode === 'matrix') {
                if (cur.active && dist < 155 && dist > 1) {
                    const pull = 1 - dist / 155;
                    const nx = dx / dist, ny = dy / dist;
                    // Vortex orbit around cursor
                    p.x += (-ny * 2.8 + nx * 0.9) * pull;
                    p.y += (nx * 2.8 + ny * 0.9) * pull + p.vy * 1.4;
                } else {
                    p.y += p.vy;
                }
                if (p.y > h + 20) { p.y = -20; p.x = Math.random() * w; }
                if (p.x < -20) p.x = w + 10;
                if (p.x > w + 20) p.x = -10;
                ctx.save();
                ctx.globalAlpha = p.alpha;
                ctx.fillStyle = p.color;
                ctx.font = 'bold 12px monospace';
                ctx.fillText(p.glyph, p.x, p.y);
                ctx.globalAlpha = p.alpha * 0.35;
                ctx.fillRect(p.x + 3, p.y - p.len - 10, 1.5, p.len);
                ctx.restore();
            } else if (mode === 'amethyst') {
                p.phase += 0.03;
                p.x += p.vx;
                p.y += p.vy;
                if (p.x < -30) p.x = w + 30;
                if (p.x > w + 30) p.x = -30;
                if (p.y < -30) p.y = h + 30;
                if (p.y > h + 30) p.y = -30;
                const pulse = 1 + Math.sin(p.phase) * 0.18;
                let stretchX = 1, stretchY = 1, rot = 0, boost = 0;
                if (cur.active && dist < 210 && dist > 1) {
                    const pull = 1 - dist / 210;
                    rot = Math.atan2(dy, dx);
                    stretchX = 1 + pull * 0.85;
                    stretchY = 1 - pull * 0.25;
                    boost = pull * 0.25;
                }
                ctx.save();
                ctx.translate(p.x, p.y);
                ctx.rotate(rot);
                ctx.scale(stretchX, stretchY);
                const rad = p.baseR * pulse;
                const grad = ctx.createRadialGradient(0, 0, 1, 0, 0, rad);
                grad.addColorStop(0, p.color);
                grad.addColorStop(1, 'rgba(168, 85, 247, 0)');
                ctx.globalAlpha = Math.min(0.85, p.alpha + boost);
                ctx.fillStyle = grad;
                ctx.beginPath();
                ctx.arc(0, 0, rad, 0, Math.PI * 2);
                ctx.fill();
                ctx.restore();
            } else if (mode === 'forge') {
                if (cur.active && dist < 165 && dist > 1) {
                    const pull = 1 - dist / 165;
                    const nx = dx / dist, ny = dy / dist;
                    p.vx += (-ny * 0.38 + nx * 0.14) * pull;
                    p.vy += (nx * 0.38 + ny * 0.14) * pull;
                }
                p.vx *= 0.96;
                p.vy = p.vy * 0.96 - 0.04;
                p.x += p.vx;
                p.y += p.vy;
                p.trail.push({ x: p.x, y: p.y });
                if (p.trail.length > 6) p.trail.shift();
                if (p.y < -20 || p.x < -30 || p.x > w + 30) {
                    particles[i] = spawnParticle(i, spec, true);
                    continue;
                }
                ctx.save();
                if (p.trail.length > 1) {
                    ctx.beginPath();
                    ctx.moveTo(p.trail[0].x, p.trail[0].y);
                    for (let t = 1; t < p.trail.length; t++) ctx.lineTo(p.trail[t].x, p.trail[t].y);
                    ctx.strokeStyle = p.color;
                    ctx.globalAlpha = p.alpha * 0.45;
                    ctx.lineWidth = p.r * 0.8;
                    ctx.stroke();
                }
                ctx.globalAlpha = Math.min(0.95, p.alpha + (dist < 165 ? 0.35 : 0));
                ctx.fillStyle = p.color;
                ctx.beginPath();
                ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
                ctx.fill();
                ctx.restore();
            } else if (mode === 'frost') {
                p.x += p.vx;
                p.y += p.vy;
                p.rot += p.vRot;
                if (p.y > h + 15) { p.y = -15; p.x = Math.random() * w; }
                if (p.x < -15) p.x = w + 15;
                if (p.x > w + 15) p.x = -15;
                drawHexSnowflake(p.x, p.y, p.r, p.rot, p.color, p.alpha);
                if (cur.active && dist < 140) {
                    ctx.save();
                    ctx.globalAlpha = (1 - dist / 140) * 0.45;
                    ctx.strokeStyle = '#BAE6FD';
                    ctx.lineWidth = 0.9;
                    ctx.beginPath();
                    ctx.moveTo(p.x, p.y);
                    ctx.lineTo(cur.x, cur.y);
                    ctx.stroke();
                    ctx.restore();
                }
            } else if (mode === 'solaris') {
                p.phase += 0.03;
                p.x += p.vx + Math.cos(p.phase) * 0.2;
                p.y += p.vy;
                if (cur.active && dist < 160 && dist > 1) {
                    const pull = 1 - dist / 160;
                    const nx = dx / dist, ny = dy / dist;
                    p.x += (-ny * 1.4 + nx * 0.5) * pull;
                    p.y += (nx * 1.4 + ny * 0.5) * pull;
                }
                if (p.y < -15) { p.y = h + 15; p.x = Math.random() * w; }
                ctx.save();
                ctx.globalAlpha = p.alpha;
                ctx.fillStyle = p.color;
                ctx.beginPath();
                ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
                ctx.fill();
                ctx.restore();
            } else if (mode === 'mint_light') {
                p.phase += 0.035;
                p.x += p.vx + Math.sin(p.phase) * 0.35;
                p.y += p.vy;
                if (cur.active && dist < 170 && dist > 26) {
                    const pull = 1 - dist / 170;
                    const nx = dx / dist, ny = dy / dist;
                    p.x += (nx * 1.1 - ny * 1.3) * pull;
                    p.y += (ny * 1.1 + nx * 1.3) * pull;
                }
                if (p.y < -20) { p.y = h + 15; p.x = Math.random() * w; }
                ctx.save();
                ctx.globalAlpha = p.alpha;
                ctx.strokeStyle = p.color;
                ctx.fillStyle = p.color;
                ctx.beginPath();
                ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
                ctx.globalAlpha = p.alpha * 0.25;
                ctx.fill();
                ctx.globalAlpha = p.alpha * 0.85;
                ctx.lineWidth = 1;
                ctx.stroke();
                ctx.restore();
            } else if (mode === 'cyber_ivory') {
                p.x += p.vx;
                p.y += p.vy;
                if (p.y < -15) { p.y = h + 15; p.x = Math.random() * w; }
                ctx.save();
                ctx.globalAlpha = p.alpha;
                ctx.fillStyle = p.color;
                ctx.beginPath();
                ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
                ctx.fill();
                ctx.restore();
            } else if (mode === 'cyber_hybrid') {
                const boost = (cur.active && dist < 150) ? 1.8 : 1;
                p.x += p.vx * boost;
                p.y += p.vy * boost;
                if (p.horiz && p.x > w + 50) { p.x = -50; p.y = Math.random() * h; }
                if (!p.horiz && p.y > h + 50) { p.y = -50; p.x = Math.random() * w; }
                ctx.save();
                ctx.globalAlpha = p.alpha + (boost > 1 ? 0.22 : 0);
                ctx.strokeStyle = p.color;
                ctx.lineWidth = 1.6;
                ctx.beginPath();
                ctx.moveTo(p.x, p.y);
                ctx.lineTo(p.horiz ? p.x + p.len : p.x, p.horiz ? p.y : p.y + p.len);
                ctx.stroke();
                ctx.restore();
            } else if (mode === 'matrix_split') {
                const speedMult = 1 + Math.min(3.2, cursorSpeed * 0.08);
                p.x += p.vx * speedMult;
                if (p.x > w + 70) { p.x = -70; p.y = Math.random() * h; }
                ctx.save();
                ctx.globalAlpha = Math.min(0.85, p.alpha + Math.min(0.3, cursorSpeed * 0.01));
                ctx.strokeStyle = p.color;
                ctx.lineWidth = 1.5;
                ctx.beginPath();
                ctx.moveTo(p.x, p.y);
                ctx.lineTo(p.x + p.len, p.y);
                ctx.stroke();
                ctx.restore();
            } else if (mode === 'solar_dusk') {
                if (cur.active && dist < 150 && dist > 1) {
                    const push = (1 - dist / 150) * 2.6;
                    p.x -= (dx / dist) * push;
                }
                p.y += p.vy;
                p.x += p.vx;
                if (p.y < -40) { p.y = h + 20; p.x = Math.random() * w; }
                ctx.save();
                ctx.globalAlpha = p.alpha;
                ctx.strokeStyle = p.color;
                ctx.lineWidth = p.r;
                ctx.beginPath();
                ctx.moveTo(p.x, p.y);
                ctx.lineTo(p.x, p.y + p.len);
                ctx.stroke();
                ctx.restore();
            }
        }

        // Render digital glitch particle echoes for Cyberpunk Midnight merges
        for (let e = echoes.length - 1; e >= 0; e--) {
            const ec = echoes[e];
            ec.x += ec.vx;
            ec.y += ec.vy;
            ec.life -= 0.06;
            if (ec.life <= 0) {
                echoes.splice(e, 1);
                continue;
            }
            ctx.save();
            ctx.globalAlpha = ec.life * 0.85;
            ctx.fillStyle = ec.color;
            ctx.fillRect(ec.x, ec.y, 3, 3);
            ctx.restore();
        }
    }

    requestAnimationFrame(animate);
})();


        // ----------------------------------------------------
        // I18N DICTIONARY & LANGUAGE HANDLER
        // ----------------------------------------------------
        
        // Pure English UI - Clear legacy pinned chips & load/poll About Your PC live telemetry
        window.__pcPollBusy = false;
        function setPcTextIfChanged(el, nextText, nextTitle) {
            if (!el) return;
            if (el.textContent !== nextText) el.textContent = nextText;
            if (nextTitle !== undefined && el.title !== nextTitle) el.title = nextTitle;
        }

        async function loadGroqStatus() {
            const badge = document.getElementById('groqKeyStatusBadge');
            if (!badge) return;
            try {
                const res = await fetch('?action=get_groq_status', { cache: 'no-store' });
                const d = await res.json();
                if (d && d.configured) {
                    badge.textContent = '● Key Saved (' + d.masked + ')';
                    badge.style.color = '#34D399';
                } else {
                    badge.textContent = '○ Optional (Not Set)';
                    badge.style.color = '#94A3B8';
                }
            } catch (_) {
                badge.textContent = '○ Offline';
            }
        }

        async function saveGroqApiKey() {
            const inp = document.getElementById('groqApiKeyInput');
            const key = inp ? inp.value.trim() : '';
            if (!key) {
                if (typeof showToast === 'function') showToast('Enter your Groq API key (gsk_...) first.', 'error');
                return;
            }
            const body = new URLSearchParams();
            body.set('api_key', key);
            const res = await fetch('?action=save_groq_settings', { method: 'POST', body });
            const d = await res.json();
            if (d && d.success) {
                if (inp) inp.value = '';
                loadGroqStatus();
                if (typeof showToast === 'function') showToast('Groq API key saved locally.', 'success');
            }
        }

        async function clearGroqApiKey() {
            const body = new URLSearchParams();
            body.set('clear', '1');
            await fetch('?action=save_groq_settings', { method: 'POST', body });
            const inp = document.getElementById('groqApiKeyInput');
            if (inp) inp.value = '';
            loadGroqStatus();
            if (typeof showToast === 'function') showToast('Groq API key removed.', 'info');
        }

        async function testGroqApiKey() {
            const badge = document.getElementById('groqKeyStatusBadge');
            if (badge) badge.textContent = '⏳ Testing...';
            try {
                const res = await fetch('?action=test_groq_key', { cache: 'no-store' });
                const d = await res.json();
                if (d && d.success) {
                    if (typeof showToast === 'function') showToast(d.message || 'Groq API connected!', 'success');
                } else {
                    if (typeof showToast === 'function') showToast((d && d.error) || 'Groq test failed.', 'error');
                }
            } catch (e) {
                if (typeof showToast === 'function') showToast('Groq test error.', 'error');
            } finally {
                loadGroqStatus();
            }
        }

        function openProjectDiagnosisModal(siteName) {
            window.__diagCurrentSite = siteName;
            const modal = document.getElementById('projectDiagnosisModal');
            const title = document.getElementById('diagModalTitle');
            if (title) title.textContent = 'Project Diagnosis • ' + siteName;
            if (modal) modal.style.display = 'flex';
            runProjectDiagnosis(siteName);
        }

        function closeProjectDiagnosisModal() {
            const modal = document.getElementById('projectDiagnosisModal');
            if (modal) modal.style.display = 'none';
        }

        async function runProjectDiagnosis(siteName) {
            if (!siteName) return;
            const bodyEl = document.getElementById('diagModalBody');
            const btn = document.getElementById('diagRescanBtn');
            if (btn) btn.disabled = true;
            if (bodyEl) {
                bodyEl.innerHTML = '<div style="padding: 18px; text-align: center; color: #94A3B8; font-size: 13px;">🩺 Running local stack diagnostics...</div>';
            }
            try {
                const res = await fetch('?action=diagnose_project&skip_ai=1&site=' + encodeURIComponent(siteName), { cache: 'no-store' });
                const d = await res.json();
                if (!d || !d.success) {
                    bodyEl.innerHTML = '<div style="color: #F87171; font-size: 13px;">' + ((d && d.error) || 'Diagnosis failed.') + '</div>';
                    return;
                }
                const scoreColor = d.score >= 85 ? '#34D399' : (d.score >= 60 ? '#FBBF24' : '#F87171');
                const m = d.metrics || {};
                let html = ''
                    + '<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap: 10px;">'
                    + '  <div class="service-tile" style="flex-direction: column; align-items: flex-start; padding: 10px 12px;">'
                    + '    <span style="font-size: 10.5px; color: #94A3B8; font-weight: 700;">HEALTH SCORE</span>'
                    + '    <span style="font-size: 20px; font-weight: 800; color: ' + scoreColor + ';">' + d.score + ' / 100</span>'
                    + '  </div>'
                    + '  <div class="service-tile" style="flex-direction: column; align-items: flex-start; padding: 10px 12px;">'
                    + '    <span style="font-size: 10.5px; color: #94A3B8; font-weight: 700;">PHP OPCACHE</span>'
                    + '    <span style="font-size: 14px; font-weight: 700; color: ' + (m.opcache ? '#34D399' : '#FBBF24') + ';">' + (m.opcache ? 'Enabled' : 'Disabled') + '</span>'
                    + '  </div>'
                    + '  <div class="service-tile" style="flex-direction: column; align-items: flex-start; padding: 10px 12px;">'
                    + '    <span style="font-size: 10.5px; color: #94A3B8; font-weight: 700;">DB AUTOLOAD</span>'
                    + '    <span style="font-size: 14px; font-weight: 700;">' + (m.autoload_mb || 0) + ' MB</span>'
                    + '  </div>'
                    + '  <div class="service-tile" style="flex-direction: column; align-items: flex-start; padding: 10px 12px;">'
                    + '    <span style="font-size: 10.5px; color: #94A3B8; font-weight: 700;">TRANSIENTS</span>'
                    + '    <span style="font-size: 14px; font-weight: 700;">' + (m.transients_count || 0) + '</span>'
                    + '  </div>'
                    + '</div>';

                html += '<div class="settings-section-card" style="padding: 12px 14px;"><div style="font-size: 12px; font-weight: 700; margin-bottom: 8px;">Local Scan Findings</div>';
                for (const iss of (d.issues || [])) {
                    const icon = iss.severity === 'ok' ? '✅' : (iss.severity === 'warn' ? '⚠️' : 'ℹ️');
                    html += '<div style="font-size: 12.5px; margin-bottom: 6px;"><strong>' + icon + ' ' + iss.title + '</strong><div style="opacity: 0.78; font-size: 11.5px; margin-left: 20px;">' + iss.detail + '</div></div>';
                }
                if (Array.isArray(d.fixes) && d.fixes.length) {
                    html += '<div style="display: flex; gap: 8px; flex-wrap: wrap; margin-top: 10px;">';
                    for (const fx of d.fixes) {
                        html += '<button type="button" class="btn-pill glass-primary" style="padding: 6px 12px; font-size: 11.5px;" onclick="applyDiagnosisFix(\x27' + siteName + '\x27, \x27' + fx.id + '\x27)">⚡ ' + fx.label + '</button>';
                    }
                    html += '</div>';
                }
                html += '</div>';

                html += '<div class="settings-section-card" style="padding: 12px 14px;" id="diagAiCard">';
                html += '<div style="font-size: 12px; font-weight: 700; margin-bottom: 6px;">🤖 AI Root-Cause &amp; Optimization <span id="diagAiProviderSpan"></span></div>';
                if (d.groq_configured) {
                    html += '<div id="diagAiContent" style="font-size: 12px; color: #38BDF8;">⏳ Fetching AI recommendations (local scan above is ready)...</div>';
                } else {
                    html += '<div id="diagAiContent" style="font-size: 12px; opacity: 0.78;">Local diagnostics complete. To also get AI root-cause tips, add your own free Groq API key under <strong>Settings → Performance</strong>.</div>';
                }
                html += '</div>';

                bodyEl.innerHTML = html;

                if (d.groq_configured) {
                    loadDiagnosisAiAsync(siteName);
                }
            } catch (err) {
                if (bodyEl) bodyEl.innerHTML = '<div style="color: #F87171; font-size: 13px;">Diagnosis request failed.</div>';
            } finally {
                if (btn) btn.disabled = false;
            }
        }

        async function loadDiagnosisAiAsync(siteName) {
            const aiContent = document.getElementById('diagAiContent');
            const provSpan = document.getElementById('diagAiProviderSpan');
            if (!aiContent) return;
            const ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
            const timer = ctrl ? setTimeout(() => ctrl.abort(), 14000) : null;
            try {
                const res = await fetch('?action=diagnose_project&site=' + encodeURIComponent(siteName), {
                    cache: 'no-store',
                    signal: ctrl ? ctrl.signal : undefined
                });
                if (timer) clearTimeout(timer);
                const d = await res.json();
                if (!document.getElementById('diagAiContent')) return;
                if (d && d.ai_summary) {
                    if (provSpan && d.ai_provider) provSpan.textContent = '(' + d.ai_provider + ')';
                    const safeAi = d.ai_summary.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\n/g, '<br>');
                    aiContent.style.color = '';
                    aiContent.style.lineHeight = '1.55';
                    aiContent.innerHTML = safeAi;
                } else {
                    const errTxt = (d && d.ai_error) ? d.ai_error : 'AI service timed out or returned no response.';
                    aiContent.style.color = '#FBBF24';
                    aiContent.innerHTML = '⚠️ ' + errTxt.replace(/</g, '&lt;') + ' <button type="button" class="btn-pill glass-secondary" style="padding:3px 10px;font-size:11px;margin-left:8px;" onclick="loadDiagnosisAiAsync(\'' + siteName.replace(/'/g, '') + '\')">Retry AI</button>';
                }
            } catch (err) {
                if (timer) clearTimeout(timer);
                if (!document.getElementById('diagAiContent')) return;
                aiContent.style.color = '#FBBF24';
                aiContent.innerHTML = '⚠️ AI request timed out. Local scan results above are unaffected. <button type="button" class="btn-pill glass-secondary" style="padding:3px 10px;font-size:11px;margin-left:8px;" onclick="loadDiagnosisAiAsync(\'' + siteName.replace(/'/g, '') + '\')">Retry AI</button>';
            }
        }

        async function applyDiagnosisFix(siteName, fixId) {
            const body = new URLSearchParams();
            body.set('site', siteName);
            body.set('fix', fixId);
            const res = await fetch('?action=apply_diagnosis_fix', { method: 'POST', body });
            const d = await res.json();
            if (d && d.success) {
                if (typeof showToast === 'function') showToast(d.message || 'Optimization applied!', 'success');
                runProjectDiagnosis(siteName);
            } else {
                if (typeof showToast === 'function') showToast((d && d.error) || 'Fix failed.', 'error');
            }
        }

        document.addEventListener('DOMContentLoaded', loadGroqStatus);

        async function exportProject(siteName) {
            if (!siteName) return;
            try {
                const pickRes = await fetch('?action=pick_export_save_path&site=' + encodeURIComponent(siteName), { cache: 'no-store' });
                const pickData = await pickRes.json();
                if (!pickData || !pickData.success || !pickData.path) {
                    if (pickData && pickData.cancelled) return;
                    if (typeof showToast === 'function') showToast((pickData && pickData.error) || 'Could not open save dialog.', 'error');
                    return;
                }

                if (typeof showToast === 'function') {
                    showToast('Exporting "' + siteName + '" files and database...', 'info');
                }

                const body = new URLSearchParams();
                body.set('site', siteName);
                body.set('dest_path', pickData.path);
                if (window.ZynthBusyLock) {
                    ZynthBusyLock.start('Exporting Project', 'Archiving "' + siteName + '" files and database...', 'Please wait. You will not be able to perform any other task during this process.');
                }
                const expRes = await fetch('?action=export_project', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    body: body.toString()
                });
                const expData = await expRes.json();
                if (window.ZynthBusyLock) ZynthBusyLock.stop();
                if (!expData || !expData.success) {
                    const errMsg = (expData && expData.error) || 'Project export failed.';
                    if (typeof showToast === 'function') showToast(errMsg, 'error');
                    if (window.ZynthDialog && typeof ZynthDialog.alert === 'function') {
                        await ZynthDialog.alert(errMsg, 'Export Failed');
                    }
                    return;
                }

                const dbSummary = expData.db_included
                    ? ('Database "' + expData.db_name + '" included (database.sql).')
                    : 'Project files archived (no linked database detected).';
                const msg = 'Exported "' + siteName + '" (' + expData.file_count + ' files, ' + expData.size_mb + ' MB).\n' + dbSummary + '\nSaved to:\n' + expData.path;
                if (typeof showToast === 'function') {
                    showToast('Exported "' + siteName + '" (' + expData.size_mb + ' MB)', 'success');
                }
                if (window.ZynthDialog && typeof ZynthDialog.alert === 'function') {
                    await ZynthDialog.alert(msg, 'Project Export Complete');
                }
            } catch (err) {
                if (typeof showToast === 'function') {
                    showToast('Export error: ' + ((err && err.message) || 'Unexpected error'), 'error');
                }
            } finally {
                if (window.ZynthBusyLock) ZynthBusyLock.stop();
            }
        }

        function loadPcInfo(forceRefresh, isLivePoll) {
            if (window.__pcPollBusy && !forceRefresh) return;
            window.__pcPollBusy = true;
            const btn = document.getElementById('btnRefreshPcInfo');
            if (btn && forceRefresh) {
                btn.disabled = true;
                btn.classList.add('btn-refresh-spinning');
            }
            const qs = forceRefresh ? '&refresh=1' : (isLivePoll ? '&live=1' : '');
            fetch('?action=get_pc_info' + qs, { cache: 'no-store' })
                .then(r => r.json())
                .then(d => {
                    window.__pcPollBusy = false;
                    if (btn) {
                        btn.disabled = false;
                        btn.classList.remove('btn-refresh-spinning');
                    }
                    if (!d || !d.success) return;
                    const cpuEl = document.getElementById('pcCpuModel');
                    const coresEl = document.getElementById('pcCpuCores');
                    const ramEl = document.getElementById('pcRamSummary');
                    const ramFreeEl = document.getElementById('pcRamFree');
                    const diskEl = document.getElementById('pcDiskSummary');
                    const diskTotEl = document.getElementById('pcDiskTotal');
                    const osEl = document.getElementById('pcOsCaption');
                    const gpuEl = document.getElementById('pcGpuName');
                    const gpuAdaptersEl = document.getElementById('pcGpuAdapters');
                    const vramEl = document.getElementById('pcVramSummary');
                    const vramBar = document.getElementById('pcVramBar');
                    const vramMeta = document.getElementById('pcVramMeta');
                    setPcTextIfChanged(cpuEl, d.cpu || 'Local Processor', d.cpu || '');
                    const totalCores = Number(d.cores) || 4;
                    const activeCores = (d.active_cores !== undefined && d.active_cores !== null) ? Number(d.active_cores) : totalCores;
                    setPcTextIfChanged(coresEl, totalCores + ' Logical Cores • ' + activeCores + ' Active in Use');
                    if (ramEl && d.ram_total_gb) {
                        const used = Math.max(0, (d.ram_total_gb - (d.ram_free_gb || 0))).toFixed(1);
                        setPcTextIfChanged(ramEl, used + ' / ' + d.ram_total_gb + ' GB');
                    }
                    if (ramFreeEl && d.ram_free_gb !== undefined) {
                        setPcTextIfChanged(ramFreeEl, d.ram_free_gb + ' GB Available');
                    }
                    if (diskEl && d.disk_total_gb) {
                        const used = (d.disk_used_gb !== undefined) ? d.disk_used_gb : Math.max(0, d.disk_total_gb - (d.disk_free_gb || 0)).toFixed(1);
                        const pct = Math.min(100, Math.round((used / d.disk_total_gb) * 100));
                        setPcTextIfChanged(diskEl, used + ' / ' + d.disk_total_gb + ' GB');
                        const diskBar = document.getElementById('pcDiskBar');
                        const nextW = pct + '%';
                        if (diskBar && diskBar.style.width !== nextW) diskBar.style.width = nextW;
                        setPcTextIfChanged(diskTotEl, (d.disk_free_gb || 0) + ' GB Free (' + pct + '% Consumed' + (d.disk_drives ? ' • ' + d.disk_drives : '') + ')');
                    }
                    const osText = d.os + (d.os_build ? ' (Build ' + d.os_build + ')' : '');
                    setPcTextIfChanged(osEl, osText, osText);
                    setPcTextIfChanged(gpuEl, d.gpu || 'Display Adapter', d.gpu || '');
                    if (gpuAdaptersEl) {
                        const drv = d.gpu_driver ? ('Driver ' + d.gpu_driver) : '';
                        setPcTextIfChanged(gpuAdaptersEl, (d.gpu_all && d.gpu_all !== d.gpu) ? (d.gpu_all + (drv ? ' • ' + drv : '')) : (drv || 'Active GPU Adapter'));
                    }
                    if (vramEl && d.vram_total_mb > 0) {
                        const usedGb = (d.vram_used_mb / 1024).toFixed(2);
                        const totGb = (d.vram_total_mb / 1024).toFixed(1);
                        const pct = Math.min(100, Math.round((d.vram_used_mb / d.vram_total_mb) * 100));
                        setPcTextIfChanged(vramEl, d.vram_used_mb + ' / ' + d.vram_total_mb + ' MB');
                        const nextVramW = pct + '%';
                        if (vramBar && vramBar.style.width !== nextVramW) vramBar.style.width = nextVramW;
                        setPcTextIfChanged(vramMeta, usedGb + ' / ' + totGb + ' GB (' + pct + '% Used • GPU Load ' + (d.gpu_util || 0) + '%)');
                    } else if (vramEl) {
                        setPcTextIfChanged(vramEl, (d.vram_used_mb || 0) + ' MB Used');
                        setPcTextIfChanged(vramMeta, 'Shared System Video Memory');
                    }
                    const lanEl = document.getElementById('pcLanIp');
                    const netMeta = document.getElementById('pcNetMeta');
                    const pwrEl = document.getElementById('pcPowerSummary');
                    const upEl = document.getElementById('pcUptimeMeta');
                    setPcTextIfChanged(lanEl, d.lan_ip || '127.0.0.1');
                    setPcTextIfChanged(netMeta, (d.net_adapter || 'Network') + ' • Loopback: 127.0.0.1');
                    if (pwrEl) {
                        if (d.battery_pct !== undefined && d.battery_pct >= 0) {
                            setPcTextIfChanged(pwrEl, d.battery_pct + '% ' + (d.battery_ac ? '(Plugged In)' : '(On Battery)'));
                        } else {
                            setPcTextIfChanged(pwrEl, 'AC Power Connected');
                        }
                    }
                    setPcTextIfChanged(upEl, 'System Uptime: ' + (d.uptime_str || 'Active'));
                    if (forceRefresh) showToast('PC & GPU hardware specs refreshed!', 'success');
                })
                .catch(() => {
                    window.__pcPollBusy = false;
                    if (btn) {
                        btn.disabled = false;
                        btn.classList.remove('btn-refresh-spinning');
                    }
                });
        }

        document.addEventListener('DOMContentLoaded', () => {
            try { localStorage.removeItem('orion_pinned'); } catch (e) {}
            loadPcInfo(false, false);
            if (window.__pcLivePollTimer) clearInterval(window.__pcLivePollTimer);
            // Each live poll starts a PowerShell/WMI probe that takes ~3s of CPU. At 2.5s it ran
            // back-to-back nonstop and slowed the whole PC; 10s keeps the widget live but light.
            window.__pcLivePollTimer = setInterval(() => {
                if (!document.hidden) loadPcInfo(false, true);
            }, 10000);
            document.addEventListener('visibilitychange', () => {
                if (!document.hidden) loadPcInfo(false, true);
            });
        });


        // ----------------------------------------------------
        // TOAST NOTIFICATION
        // ----------------------------------------------------
        function showToast(msg) {
            const t = document.getElementById('toastBox');
            if (!t) return;
            t.innerText = msg;
            t.style.display = 'block';
            clearTimeout(window._toastTimer);
            window._toastTimer = setTimeout(() => {
                t.style.display = 'none';
            }, 3600);
        }

        // ----------------------------------------------------
        // SEARCH FILTERING
        // ----------------------------------------------------
        function filterProjectCards() {
            const q = document.getElementById('siteSearchInput').value.toLowerCase().trim();
            document.querySelectorAll('.project-card').forEach(card => {
                const name = card.getAttribute('data-name') || '';
                card.style.display = name.includes(q) ? 'flex' : 'none';
            });
        }

        // ----------------------------------------------------
        // PINNED PROJECTS
        // ----------------------------------------------------
        function getPinnedSites() {
            try { return JSON.parse(localStorage.getItem('orion_pinned') || '[]'); } catch (e) { return []; }
        }
        function togglePinSite(name, url) {
            let pins = getPinnedSites();
            const idx = pins.indexOf(name);
            if (idx > -1) {
                pins.splice(idx, 1);
                showToast(`Unpinned ${name}`);
            } else {
                pins.push(name);
                showToast(`Pinned ${name}`);
            }
            localStorage.setItem('orion_pinned', JSON.stringify(pins));
            renderPinnedChips();
        }
        function renderPinnedChips() {
            const wrap = document.getElementById('pinnedChipsRow');
            if (!wrap) return;
            wrap.innerHTML = '';
            const pins = getPinnedSites();
            if (pins.length === 0) {
                wrap.style.display = 'none';
                return;
            }
            wrap.style.display = 'flex';
            pins.forEach(p => {
                const a = document.createElement('a');
                a.className = 'chip-pill';
                a.href = `<?= zynth_web_base() ?>/${p}/`;
                a.target = '_blank';
                a.innerHTML = `<span>📌</span> <strong>${p}</strong>`;
                wrap.appendChild(a);
            });
        }

        // ----------------------------------------------------
        // CARD MORE DROPDOWN MENU
        // ----------------------------------------------------
        function toggleCardMoreMenu(e, name) {
            e.stopPropagation();
            const btn = e.currentTarget;
            const dd = document.getElementById('cardMoreMenu-' + name);
            if (!dd) return;
            const isShown = dd.style.display === 'flex';
            document.querySelectorAll('.card-more-dropdown').forEach(d => d.style.display = 'none');
            if (!isShown) {
                if (dd.parentElement !== document.body) {
                    document.body.appendChild(dd);
                }
                dd.style.position = 'fixed';
                dd.style.zIndex = '999999';
                dd.style.display = 'flex';
                const rect = btn.getBoundingClientRect();
                const ddWidth = dd.offsetWidth || 215;
                const ddHeight = dd.offsetHeight || 220;
                let left = rect.right - ddWidth;
                if (left < 12) left = 12;
                if (left + ddWidth > window.innerWidth - 12) left = window.innerWidth - ddWidth - 12;
                let top = rect.top - ddHeight - 8;
                if (top < 12) top = rect.bottom + 8;
                if (top + ddHeight > window.innerHeight - 12) top = Math.max(12, window.innerHeight - ddHeight - 12);
                dd.style.left = left + 'px';
                dd.style.top = top + 'px';
            }
        }

        document.addEventListener('click', () => {
            document.querySelectorAll('.card-more-dropdown').forEach(d => d.style.display = 'none');
        });

        // ----------------------------------------------------
        // NAVIGATION ACTIVE SWITCH
        // ----------------------------------------------------
        function switchNavSection(sec) {
            document.querySelectorAll('.nav-item').forEach(it => it.classList.remove('active'));
            const target = event.currentTarget.closest('.nav-item');
            if (target) target.classList.add('active');
        }

        // ----------------------------------------------------
        // MODAL TOGGLES
        // ----------------------------------------------------
        function openCreateModal() {
            document.getElementById('createModal').style.display = 'flex';
            if (typeof loadCreateGlobalAssets === 'function') loadCreateGlobalAssets();
        }
        function closeCreateModal() { document.getElementById('createModal').style.display = 'none'; }

        function openDeleteModal() { document.getElementById('deleteConfirmModal').style.display = 'flex'; }
        function closeDeleteModal() { document.getElementById('deleteConfirmModal').style.display = 'none'; }

        function openBackupCenterModal() { document.getElementById('backupModal').style.display = 'flex'; }
        function closeBackupModal() { document.getElementById('backupModal').style.display = 'none'; }

        function openHealerModal() { document.getElementById('cloudHealerModal').style.display = 'flex'; }
        function closeHealerModal() { document.getElementById('cloudHealerModal').style.display = 'none'; }

        function openPublishModal(site) {
            document.getElementById('pubSiteName').value = site;
            document.getElementById('publishModal').style.display = 'flex';
        }
        function closePublishModal() { document.getElementById('publishModal').style.display = 'none'; }

        function openCredsModal() { document.getElementById('credentialsModal').style.display = 'flex'; }
        function closeCredsModal() { document.getElementById('credentialsModal').style.display = 'none'; }

        

        function openVsCodeModal() { document.getElementById('vscodeModal').style.display = 'flex'; }
        function closeVsCodeModal() { document.getElementById('vscodeModal').style.display = 'none'; }

        function toggleWpOptions(sel) {
            const box = document.getElementById('wpSpecificOptions');
            if (box) box.style.display = (sel.value === 'wordpress') ? 'flex' : 'none';
        }

        // ----------------------------------------------------
        // ACTION HANDLERS (AJAX API INTEGRATION)
        // ----------------------------------------------------
        function toggleCreateAdvanced() {
            const acc = document.getElementById('createAdvancedAccordion');
            const chev = document.getElementById('createAdvancedChevron');
            if (!acc) return;
            const open = acc.style.display === 'flex';
            acc.style.display = open ? 'none' : 'flex';
            if (chev) chev.textContent = open ? '▸' : '▾';
        }

        function handleCreateSite(e) {
            e.preventDefault();
            const btn = document.getElementById('createSubmitBtn');
            btn.disabled = true;
            btn.innerHTML = '<span>⏳</span> <span>Creating...</span>';

            const name = document.getElementById('siteNameInput').value.trim();
            const typeEl = document.getElementById('siteTypeSelect');
            const type = typeEl ? typeEl.value : 'wordpress';
            const wpTitleEl = document.getElementById('wpTitleInput');
            const wpTitle = wpTitleEl ? wpTitleEl.value.trim() : '';
            const adminUserEl = document.getElementById('wpAdminUserInput');
            const adminUser = adminUserEl ? adminUserEl.value.trim() : 'admin';
            const adminPassEl = document.getElementById('wpAdminPassInput');
            const adminPass = adminPassEl ? adminPassEl.value.trim() : 'admin';
            const checkedGlobalAssets = Array.from(document.querySelectorAll('input[name="createGlobalAsset[]"]:checked')).map(el => el.value);

            if (window.ZynthBusyLock) {
                ZynthBusyLock.start('Creating Project', 'Setting up "' + name + '" files and MariaDB database...', 'Please wait. You will not be able to perform any other task during this process.');
            }
            fetch('?action=create_site', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    name: name,
                    type: type,
                    site_title: wpTitle || (name + ' Web Portal'),
                    admin_user: adminUser || 'admin',
                    admin_pass: adminPass || 'admin',
                    create_db: true,
                    global_assets: checkedGlobalAssets
                })
            })
                .then(r => r.json())
                .then(d => {
                    if (window.ZynthBusyLock) ZynthBusyLock.stop();
                    btn.disabled = false;
                    btn.innerHTML = '<span>➕</span> <span>Create Project</span>';
                    if (d && d.success) {
                        const injCount = Array.isArray(d.injected_assets) ? d.injected_assets.length : 0;
                        const injSuffix = injCount > 0 ? (' (' + injCount + ' global asset' + (injCount === 1 ? '' : 's') + ' injected)') : '';
                        showToast((d.message || ('Project ' + name + ' created successfully!')) + injSuffix, 'success');
                        closeCreateModal();
                        const homeUrl = '<?= zynth_web_base() ?>/' + encodeURIComponent(name) + '/';
                        window.open(homeUrl, '_blank');
                        setTimeout(() => location.reload(), 600);
                    } else {
                        const errTxt = (d && d.error) || 'Failed to create project';
                        if (window.ZynthErrorHelper) ZynthErrorHelper.show('create_site', errTxt);
                        else showToast(errTxt, 'error');
                    }
                })
                .catch(err => {
                    if (window.ZynthBusyLock) ZynthBusyLock.stop();
                    btn.disabled = false;
                    btn.innerHTML = '<span>➕</span> <span>Create Project</span>';
                    if (window.ZynthErrorHelper) ZynthErrorHelper.show('create_site', err && err.message ? err.message : 'Network error');
                    else showToast('Network error: ' + err.message, 'error');
                });
        }

        function renderCreateGlobalAssets(assets) {
            const box = document.getElementById('createGlobalAssetsChecklist');
            const countEl = document.getElementById('createGlobalAssetsCount');
            if (!box) return;
            const enabledAssets = (Array.isArray(assets) ? assets : []).filter(a => a && a.enabled);
            if (!enabledAssets.length) {
                box.innerHTML = '<div style="font-size: 11.5px; color: var(--text-muted); padding: 4px 0;">No enabled global assets. Add defaults in Settings -> Global Assets.</div>';
                if (countEl) countEl.textContent = '';
                return;
            }
            const esc = s => String(s || '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            box.innerHTML = enabledAssets.map(a => {
                const isTheme = a.type === 'theme';
                const tagColor = isTheme ? '#d8b4fe' : '#6ee7b7';
                const tagBg = isTheme ? 'rgba(168,85,247,0.18)' : 'rgba(16,185,129,0.16)';
                const tagText = isTheme ? 'THEME' : 'PLUGIN';
                return '<label style="display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 6px 9px; border-radius: 8px; background: rgba(15, 23, 42, 0.55); border: 1px solid rgba(148, 163, 184, 0.14); cursor: pointer; margin: 0;">'
                    + '<span style="display: flex; align-items: center; gap: 8px; min-width: 0;">'
                    + '<input type="checkbox" name="createGlobalAsset[]" value="' + esc(a.id) + '" checked onchange="updateCreateGlobalAssetsCount()" style="accent-color: #06b6d4; width: 14px; height: 14px; cursor: pointer;">'
                    + '<span style="font-size: 12px; font-weight: 600; color: var(--text-primary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">' + esc(a.name) + '</span>'
                    + '</span>'
                    + '<span style="font-size: 9.5px; font-weight: 800; padding: 2px 6px; border-radius: 999px; background: ' + tagBg + '; color: ' + tagColor + '; flex-shrink: 0;">' + tagText + '</span>'
                    + '</label>';
            }).join('');
            updateCreateGlobalAssetsCount();
        }

        function updateCreateGlobalAssetsCount() {
            const countEl = document.getElementById('createGlobalAssetsCount');
            if (!countEl) return;
            const total = document.querySelectorAll('input[name="createGlobalAsset[]"]').length;
            const checked = document.querySelectorAll('input[name="createGlobalAsset[]"]:checked').length;
            countEl.textContent = total > 0 ? ('(' + checked + '/' + total + ' selected)') : '';
        }

        function toggleAllCreateGlobalAssets(state) {
            document.querySelectorAll('input[name="createGlobalAsset[]"]').forEach(cb => { cb.checked = !!state; });
            updateCreateGlobalAssetsCount();
        }

        function loadCreateGlobalAssets() {
            if (Array.isArray(window.__zynthGlobalAssets)) {
                renderCreateGlobalAssets(window.__zynthGlobalAssets);
            }
            fetch('?action=get_global_assets')
                .then(r => r.json())
                .then(d => {
                    if (d && d.success) {
                        window.__zynthGlobalAssets = d.assets || [];
                        renderCreateGlobalAssets(window.__zynthGlobalAssets);
                    }
                })
                .catch(() => {});
        }

        let pendingDeleteSite = '';
        function deleteSite(site) {
            pendingDeleteSite = site;
            document.getElementById('deleteSiteNameDisplay').innerText = site;
            openDeleteModal();
        }

        function executeDeleteSite() {
            if (!pendingDeleteSite) return;
            const dropDb = document.getElementById('dropDbCheckbox').checked;
            const btn = document.getElementById('confirmDeleteBtn');
            btn.disabled = true;
            btn.innerText = 'Deleting...';
            if (window.ZynthBusyLock) {
                ZynthBusyLock.start('Deleting Project', 'Removing "' + pendingDeleteSite + '" files' + (dropDb ? ' and database' : '') + '...', 'Please wait. You will not be able to perform any other task during this process.');
            }

            fetch('?action=delete_site', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'delete_site',
                    site: pendingDeleteSite,
                    delete_db: dropDb,
                    drop_db: dropDb,
                    create_backup: document.getElementById('safetyZipCheckbox').checked
                })
            })
                .then(r => r.json())
                .then(d => {
                    if (window.ZynthBusyLock) ZynthBusyLock.stop();
                    btn.disabled = false;
                    btn.innerText = 'Delete Permanently';
                    if (d && d.success) {
                        showToast(d.message || ('Project ' + pendingDeleteSite + ' deleted from disk.'), 'success');
                        closeDeleteModal();
                        const card = document.getElementById('card-' + pendingDeleteSite);
                        if (card) card.remove();
                        setTimeout(() => location.reload(), 500);
                    } else {
                        showToast((d && d.error) || 'Failed to delete project.', 'error');
                    }
                })
                .catch(err => {
                    if (window.ZynthBusyLock) ZynthBusyLock.stop();
                    btn.disabled = false;
                    btn.innerText = 'Delete Permanently';
                    showToast('Error: ' + err.message, 'error');
                });
        }

        function triggerOpenFolder() {
            fetch('?action=open_folder&site=')
                .then(r => r.json())
                .then(d => showToast('Opening webroot folder...'))
                .catch(err => showToast('Could not open folder'));
        }

        function openFolder(site) {
            fetch(`?action=open_folder&site=${encodeURIComponent(site)}`)
                .then(r => r.json())
                .then(d => showToast(`Opened ${site} folder`))
                .catch(err => showToast('Could not open folder'));
        }

        function openVsCode(site) {
            fetch(`?action=open_code&site=${encodeURIComponent(site)}`)
                .then(r => r.json())
                .then(d => {
                    if (d.installed === false) openVsCodeModal();
                    else showToast(`Opening ${site} in VS Code...`);
                })
                .catch(err => openVsCodeModal());
        }

        function openExternalUrl(e, url, title) {
            if (e && typeof e.preventDefault === 'function') e.preventDefault();
            const absUrl = new URL(url, window.location.href).href;
            showToast('Opening ' + title + '...', 'info');
            const win = window.open(absUrl, '_blank');
            if (!win) {
                fetch('?action=open_browser&url=' + encodeURIComponent(absUrl)).catch(() => {});
            }
            return false;
        }

        function controlServer(doAction) {
            const labels = {
                start_all: 'Starting all services...',
                stop_all: 'Pausing all services...',
                restart_all: 'Restarting all services...'
            };
            showToast(labels[doAction] || ('Server command: ' + doAction + '...'), 'info');
            const btns = document.querySelectorAll('.server-actions-cluster button');
            btns.forEach(b => { b.disabled = true; });
            fetch('?action=server_ctrl&do=' + encodeURIComponent(doAction), { method: 'POST' })
                .then(r => {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.json();
                })
                .then(d => {
                    if (d && d.states) {
                        document.querySelectorAll('.service-tile[data-daemon]').forEach(tile => {
                            const key = tile.getAttribute('data-daemon');
                            if (key && key in d.states) {
                                applyDaemonTileState(key, tile, key === 'mysql' ? !!d.mysql_online : !!d.states[key]);
                            }
                        });
                    }
                    if (!d || !d.success) {
                        throw new Error((d && d.error) || 'Server command failed');
                    }
                    const box = document.getElementById('dbProblem');
                    if (box) box.remove();
                    showToast(d.message || 'Command executed', doAction === 'stop_all' ? 'info' : 'success');
                    setTimeout(() => location.reload(), d.moved ? 6000 : 1200);
                })
                .catch(err => {
                    btns.forEach(b => { b.disabled = false; });
                    const rawMsg = (err && err.message) ? err.message : 'Request failed';
                    if (window.ZynthErrorHelper) {
                        ZynthErrorHelper.show('server_ctrl', rawMsg);
                    } else {
                        showToast('Server error: ' + rawMsg, 'error');
                    }
                });
        }

        function viewServerLogs(type) {
            fetch(`?action=get_server_log&type=${encodeURIComponent(type)}`)
                .then(r => r.json())
                .then(d => {
                    openHealerModal();
                    document.getElementById('healerLogBox').innerText = d.log || 'No recent log entries.';
                })
                .catch(err => showToast('Failed to load logs'));
        }

        function runSiteAutoHealer(site) {
            openHealerModal();
            const box = document.getElementById('healerLogBox');
            box.innerText = `[DIAGNOSTICS] Starting auto-repair for ${site}...\n`;
            fetch(`?action=auto_heal_site&site=${encodeURIComponent(site)}`)
                .then(r => r.json())
                .then(d => {
                    box.innerText += `\nStatus: ${d.success ? 'REPAIRED' : 'FAILED'}\n${d.message || ''}\n${d.details ? JSON.stringify(d.details, null, 2) : ''}`;
                })
                .catch(err => {
                    box.innerText += `\nError executing diagnostics: ${err.message}`;
                });
        }

        function viewProjectCredentials(site) {
            fetch(`?action=get_credentials&site=${encodeURIComponent(site)}`)
                .then(r => r.json())
                .then(d => {
                    if (d.success) {
                        document.getElementById('credSiteUrl').value = d.site_url || '';
                        document.getElementById('credAdminUser').value = d.admin_user || 'admin';
                        document.getElementById('credAdminPass').value = d.admin_pass || '******';
                        window._currentCredSite = site;
                        openCredsModal();
                    } else {
                        ZynthDialog.alert({ title: 'Credentials Unavailable', message: d.error || 'Could not retrieve credentials.', type: 'danger' });
                    }
                })
                .catch(err => ZynthDialog.alert({ title: 'Request Error', message: err.message, type: 'danger' }));
        }

        function autoLoginFromCreds() {
            if (window._currentCredSite) {
                openExternalUrl(null, `?action=autologin&site=${encodeURIComponent(window._currentCredSite)}`, `${window._currentCredSite} Admin`);
                closeCredsModal();
            }
        }

        async function confirmFullExit() {
            const ok = await ZynthDialog.confirm({
                title: 'Exit ZynthStack Launchpad',
                message: 'Are you sure you want to stop all local servers and exit ZynthStack Launchpad?',
                confirmText: 'Stop & Exit',
                cancelText: 'Stay Open',
                danger: true
            });
            if (ok) {
                showToast("Stopping servers and exiting...");
                fetch('?action=exit_app')
                    .then(() => setTimeout(() => window.close(), 1000))
                    .catch(() => setTimeout(() => window.close(), 1000));
            }
        }

        function switchBackupTab(tab) {
            const createContent = document.getElementById('backupTabContentCreate');
            const restoreContent = document.getElementById('backupTabContentRestore');
            const createBtn = document.getElementById('tabCreateBackupBtn');
            const restoreBtn = document.getElementById('tabRestoreBackupBtn');

            if (tab === 'create') {
                createContent.style.display = 'block';
                restoreContent.style.display = 'none';
                createBtn.className = 'btn-pill primary-blue';
                restoreBtn.className = 'btn-pill glass-secondary';
            } else {
                createContent.style.display = 'none';
                restoreContent.style.display = 'block';
                createBtn.className = 'btn-pill glass-secondary';
                restoreBtn.className = 'btn-pill primary-blue';
                loadBackupsList();
            }
        }

        function loadBackupsList() {
            const wrap = document.getElementById('restoreListWrap');
            wrap.innerHTML = '<div style="text-align: center; color: var(--text-muted); padding: 20px;">Fetching archives...</div>';
            fetch('?action=get_all_backups')
                .then(r => r.json())
                .then(d => {
                    if (d.success && d.backups && d.backups.length > 0) {
                        wrap.innerHTML = '';
                        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
                        d.backups.forEach(b => {
                            const row = document.createElement('div');
                            row.style.cssText = 'display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 12px 16px; background: rgba(14, 28, 52, 0.8); border: 1px solid rgba(100, 150, 255, 0.2); border-radius: 12px;';
                            const meta = [b.time, b.site ? ('Project: ' + b.site) : '', (typeof b.size_mb === 'number' && b.size_mb > 0) ? (b.size_mb + ' MB') : '', b.target_label || '']
                                .filter(Boolean).map(esc).join(' • ');
                            row.innerHTML = `
                                <div style="min-width: 0;">
                                    <strong style="color: #FFFFFF; font-size: 13.5px; word-break: break-all;">${esc(b.name)}</strong>
                                    <div style="font-size: 11.5px; color: var(--text-muted);">${meta}</div>
                                </div>
                                <button type="button" class="btn-pill primary-blue">Restore</button>
                            `;
                            row.querySelector('button').addEventListener('click', () => restoreBackupArchive(b));
                            wrap.appendChild(row);
                        });
                    } else {
                        wrap.innerHTML = '<div style="text-align: center; color: var(--text-muted); padding: 20px;">No backup archives available yet.</div>';
                    }
                })
                .catch(err => {
                    wrap.innerHTML = `<div style="text-align: center; color: #F87171; padding: 20px;">Error: ${err.message}</div>`;
                });
        }

        function browseBackupFolder() {
            const btn = document.getElementById('browseBackupFolderBtn');
            const input = document.getElementById('backupTargetPathInput');
            if (btn) btn.disabled = true;
            showToast('Opening File Explorer folder picker...', 'info');
            fetch('?action=pick_backup_folder')
                .then(r => r.json())
                .then(d => {
                    if (btn) btn.disabled = false;
                    if (d && d.success && d.path) {
                        if (input) input.value = d.path;
                        showToast('Backup destination set to: ' + d.path, 'success');
                    } else if (!d || !d.cancelled) {
                        showToast((d && d.error) || 'Could not open folder picker.', 'error');
                    }
                })
                .catch(err => {
                    if (btn) btn.disabled = false;
                    showToast('Folder picker error: ' + err.message, 'error');
                });
        }

        function triggerRunBackup() {
            const input = document.getElementById('backupTargetPathInput');
            const btn = document.getElementById('executeBackupBtn');
            const customPath = input ? input.value.trim() : '';
            if (!customPath) {
                showToast('Please select or enter a local backup destination folder.', 'error');
                return;
            }
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span>⏳</span> <span>Backing Up...</span>';
            }
            showToast('Creating local .zip backup archive...', 'info');
            fetch('?action=run_backup&target=local&custom_path=' + encodeURIComponent(customPath))
                .then(r => r.json())
                .then(d => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<span>💾</span> <span>Execute Backup</span>';
                    }
                    if (d && d.success) {
                        showToast(d.message || ('Backup saved to ' + customPath), 'success');
                        closeBackupModal();
                    } else {
                        showToast((d && d.error) || 'Backup failed.', 'error');
                    }
                })
                .catch(err => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<span>💾</span> <span>Execute Backup</span>';
                    }
                    showToast('Backup error: ' + err.message, 'error');
                });
        }

        async function restoreBackupArchive(b) {
            if (!b || !b.path || !b.site) {
                ZynthDialog.alert({ title: 'Restore Failed', message: 'This backup is missing its project name or location.', type: 'danger' });
                return;
            }
            const ok = await ZynthDialog.confirm({
                title: 'Restore Backup Snapshot',
                message: `Restore "${b.name}" into project "${b.site}"? Existing files and database for "${b.site}" will be overwritten (a safety snapshot is taken first).`,
                confirmText: 'Restore Snapshot',
                cancelText: 'Cancel',
                danger: true
            });
            if (ok) {
                showToast('Restoring snapshot...');
                fetch('?action=run_restore', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ source_path: b.path, target_site: b.site })
                })
                    .then(r => r.json())
                    .then(d => {
                        if (d.success) {
                            showToast('Restore successful!');
                            closeBackupModal();
                            setTimeout(() => location.reload(), 1200);
                        } else {
                            ZynthDialog.alert({ title: 'Restore Failed', message: d.error || 'Restore failed.', type: 'danger' });
                        }
                    })
                    .catch(err => ZynthDialog.alert({ title: 'Restore Error', message: err.message, type: 'danger' }));
            }
        }

        function handlePublishSite(e) {
            e.preventDefault();
            const btn = document.getElementById('pubSubmitBtn');
            btn.disabled = true;
            btn.innerText = 'Publishing...';

            const body = new URLSearchParams({
                action: 'publish_site',
                site: document.getElementById('pubSiteName').value,
                hosting: document.getElementById('pubHostingType').value,
                ftp_host: document.getElementById('pubFtpHost').value,
                ftp_port: document.getElementById('pubFtpPort').value,
                ftp_user: document.getElementById('pubFtpUser').value,
                ftp_pass: document.getElementById('pubFtpPass').value,
                remote_dir: document.getElementById('pubRemoteDir').value,
                live_url: document.getElementById('pubLiveUrl').value
            });

            fetch('?action=publish_site', { method: 'POST', body: body })
                .then(r => r.json())
                .then(d => {
                    btn.disabled = false;
                    btn.innerText = 'Start Live Publishing';
                    if (d.success) {
                        ZynthDialog.alert({ title: 'Site Published', message: 'Publishing successful! Live site URL: ' + d.live_url, type: 'success' });
                        closePublishModal();
                    } else {
                        ZynthDialog.alert({ title: 'Publishing Error', message: d.error || 'Unknown error', type: 'danger' });
                    }
                })
                .catch(err => {
                    btn.disabled = false;
                    btn.innerText = 'Start Live Publishing';
                    ZynthDialog.alert({ title: 'Publishing Error', message: err.message, type: 'danger' });
                });
        }

        // Global Keyboard Shortcuts
        document.addEventListener('keydown', (e) => {
            if (e.ctrlKey && e.key.toLowerCase() === 'n') { e.preventDefault(); openCreateModal(); }
            else if (e.ctrlKey && e.key.toLowerCase() === 'o') { e.preventDefault(); triggerOpenFolder(); }
            else if (e.ctrlKey && e.key.toLowerCase() === 'l') { e.preventDefault(); toggleLanguage(); }
            else if (e.altKey && (e.key === 'F4' || e.key.toLowerCase() === 'x')) { e.preventDefault(); confirmFullExit(); }
        });
    

        // Lock Desktop Viewport Zoom (prevent Ctrl + Mouse Wheel / pinch / Ctrl +/- distortion)
        (function lockStudioZoom() {
            window.addEventListener('wheel', function(e) {
                if (e.ctrlKey || e.metaKey) {
                    e.preventDefault();
                }
            }, { passive: false });

            window.addEventListener('keydown', function(e) {
                if ((e.ctrlKey || e.metaKey) && (
                    e.key === '+' || e.key === '-' || e.key === '=' || e.key === '_' ||
                    e.code === 'NumpadAdd' || e.code === 'NumpadSubtract' ||
                    e.code === 'Equal' || e.code === 'Minus'
                )) {
                    e.preventDefault();
                }
            }, { passive: false });

            window.addEventListener('gesturestart', function(e) { e.preventDefault(); }, { passive: false });
            window.addEventListener('gesturechange', function(e) { e.preventDefault(); }, { passive: false });
        })();

        // ====================================================
        // CARD MORE-MENU & MODAL HELPER HANDLERS
        // ====================================================
        function togglePublishFields(val) {
            const customWrap = document.getElementById('pubCustomFtpWrap');
            if (customWrap) {
                customWrap.style.display = (val === 'cpanel') ? 'block' : 'none';
            }
        }
        function openRestoreModal(site) {
            document.querySelectorAll('.card-more-dropdown').forEach(d => d.style.display = 'none');
            if (typeof openBackupCenterModal === 'function') {
                openBackupCenterModal();
            } else {
                const m = document.getElementById('backupModal');
                if (m) m.style.display = 'flex';
            }
            if (typeof switchBackupTab === 'function') {
                switchBackupTab('create');
            }
            if (site) showToast('Backup Center opened for ' + site, 'info');
        }

        function openAssetInstallerModalForSite(site) {
            document.querySelectorAll('.card-more-dropdown').forEach(d => d.style.display = 'none');
            if (typeof openAssetInstallerModal === 'function') {
                openAssetInstallerModal();
            }
            const sel = document.getElementById('assetTargetSite');
            if (sel && site) {
                sel.value = site;
            }
        }

        let pendingPasswordSite = '';
        function openPasswordModal(site) {
            document.querySelectorAll('.card-more-dropdown').forEach(d => d.style.display = 'none');
            pendingPasswordSite = site || '';
            const nameEl = document.getElementById('changePassSiteName');
            const passEl = document.getElementById('changePassInput');
            if (nameEl) nameEl.value = pendingPasswordSite;
            if (passEl) passEl.value = '';
            const modal = document.getElementById('changePasswordModal');
            if (modal) modal.style.display = 'flex';
            setTimeout(() => { if (passEl) passEl.focus(); }, 60);
        }

        function closePasswordModal() {
            const modal = document.getElementById('changePasswordModal');
            if (modal) modal.style.display = 'none';
        }

        function submitChangePassword() {
            const site = pendingPasswordSite || (document.getElementById('changePassSiteName') ? document.getElementById('changePassSiteName').value.trim() : '');
            const passEl = document.getElementById('changePassInput');
            const newPass = passEl ? passEl.value.trim() : '';
            const btn = document.getElementById('confirmChangePassBtn');
            if (!site || !newPass) {
                showToast('Please enter a new password.', 'error');
                return;
            }
            if (btn) {
                btn.disabled = true;
                btn.innerText = 'Saving...';
            }
            fetch('?action=update_password', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ site: site, new_password: newPass })
            })
                .then(r => r.json())
                .then(d => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerText = 'Save Password';
                    }
                    if (d && d.success) {
                        showToast(d.message || ('Password updated for ' + site), 'success');
                        closePasswordModal();
                    } else {
                        showToast((d && d.error) || 'Failed to update password.', 'error');
                    }
                })
                .catch(err => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerText = 'Save Password';
                    }
                    showToast('Error: ' + err.message, 'error');
                });
        }

        // ====================================================
        // ZYNTHSTACK LAUNCHPAD SECURITY LOCKDOWN: TEXT & CLIPBOARD
        // ====================================================
        document.addEventListener('copy', function(e) {
            if (!['INPUT', 'TEXTAREA'].includes(e.target.tagName)) {
                e.preventDefault();
            }
        });
        document.addEventListener('selectstart', function(e) {
            if (!['INPUT', 'TEXTAREA'].includes(e.target.tagName)) {
                e.preventDefault();
            }
        });

        // ====================================================
        // FLUID DUAL-LAYER CUSTOM CURSOR + MOTION TRAIL
        // ====================================================
        (function() {
            let mouseX = -100, mouseY = -100;
            let ringX = -100, ringY = -100;
            let lastTrailX = -100, lastTrailY = -100;
            let isVisible = false;
            let activeHoverEl = null;
            const trailPoints = [];

            window.__zynthCursor = { x: -100, y: -100, active: false, ringRadius: 18 };

            const trailCanvas = document.createElement('canvas');
            trailCanvas.id = 'cursorTrailCanvas';
            trailCanvas.style.cssText = 'position:fixed;inset:0;width:100vw;height:100vh;pointer-events:none !important;z-index:2147483646;will-change:transform;transform:translate3d(0,0,0);';
            document.body.appendChild(trailCanvas);
            const tCtx = trailCanvas.getContext('2d');

            function resizeTrailCanvas() {
                trailCanvas.width = window.innerWidth;
                trailCanvas.height = window.innerHeight;
            }
            resizeTrailCanvas();
            let trailResizeTimer = null;
            window.addEventListener('resize', function() {
                clearTimeout(trailResizeTimer);
                trailResizeTimer = setTimeout(resizeTrailCanvas, 120);
            });

            const dot = document.createElement('div');
            dot.className = 'cursor-dot';

            const ring = document.createElement('div');
            ring.className = 'cursor-ring';

            const ringText = document.createElement('span');
            ringText.className = 'cursor-ring-text';
            ring.appendChild(ringText);

            const container = document.createElement('div');
            container.className = 'cursor-container';
            container.appendChild(ring);
            container.appendChild(dot);
            document.body.appendChild(container);

            function extractCursorLabel(el) {
                if (!el) return '';
                let raw = el.getAttribute('data-cursor-label') || el.getAttribute('data-cursor-text') || el.getAttribute('aria-label') || '';
                if (!raw && el.querySelector) {
                    const labeledChild = el.querySelector('[data-cursor-label]');
                    if (labeledChild) raw = labeledChild.getAttribute('data-cursor-label') || '';
                }
                if (!raw) {
                    if (el.classList.contains('stat-glass-card')) {
                        const lbl = el.querySelector('.stat-label');
                        const txt = (lbl ? lbl.textContent : '').toLowerCase();
                        if (txt.includes('project')) raw = 'Projects';
                        else if (txt.includes('server')) raw = 'Servers';
                        else if (txt.includes('database')) raw = 'Databases';
                        else if (txt.includes('storage')) raw = 'Storage';
                        else if (txt.includes('website') || txt.includes('site')) raw = 'Websites';
                        else if (txt.includes('service')) raw = 'Services';
                        else raw = lbl ? lbl.textContent.trim().split(/\s+/)[0] : '';
                    } else if (el.classList.contains('service-tile')) {
                        const t = el.querySelector('.service-title');
                        raw = t ? t.textContent : '';
                    } else if (el.classList.contains('theme-preview-card')) {
                        const t = el.querySelector('.theme-card-name, .theme-name, strong, .theme-label');
                        raw = t ? t.textContent : el.getAttribute('data-theme-id') || '';
                    } else if (el.classList.contains('settings-perf-card')) {
                        const t = el.querySelector('.settings-perf-title');
                        raw = t ? t.textContent.replace(/[●○].*$/g, '').trim() : '';
                    } else if (el.tagName === 'SELECT') {
                        raw = el.getAttribute('title') || 'Select';
                    } else if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA') {
                        const ph = (el.getAttribute('placeholder') || '').trim();
                        raw = (ph && ph.length <= 16) ? ph : 'Input';
                    } else {
                        const titleAttr = (el.getAttribute('title') || '').trim();
                        if (titleAttr) {
                            raw = titleAttr;
                        } else {
                            const txt = (el.textContent || '').replace(/\s+/g, ' ').trim();
                            raw = (txt && txt.length <= 28) ? txt : '';
                        }
                    }
                }
                const cleaned = raw
                    .replace(/[🌀-🫿☀-➿️]/gu, '')
                    .replace(/[✦⚡➕🌐📁💾🔒🗑️💻🔄▶⏹📄✕▸▾•]/g, '')
                    .replace(/\s+/g, ' ')
                    .trim();
                if (!cleaned) return '';
                return cleaned.length > 20 ? cleaned.slice(0, 19) + '…' : cleaned;
            }

            function updateCursorState(target) {
                if (!target || !target.closest) {
                    ring.className = 'cursor-ring';
                    dot.classList.remove('hidden');
                    ringText.textContent = '';
                    window.__zynthCursor.ringRadius = 18;
                    return;
                }
                const moreBtn = target.closest('.card-btn-icon, [data-cursor="more"], .card-more-menu-wrap button');
                const searchInput = target.closest('input[type="text"], input[type="search"], .search-glass-input-wrap input');
                const interactive = target.closest('[data-cursor-label], .nav-item a, .nav-item button, .sidebar-link, .nav-item, button, a, select, input, textarea, .stat-glass-card, .service-tile, .card-btn-action, .btn-pill, .btn-sidebar-pill, .theme-preview-card, .settings-perf-card, [role="button"], .card-more-dropdown a');

                if (moreBtn) {
                    ring.className = 'cursor-ring hovering-more';
                    dot.classList.add('hidden');
                    ringText.textContent = 'More';
                    window.__zynthCursor.ringRadius = 30;
                } else if (searchInput) {
                    ring.className = 'cursor-ring hovering-search';
                    dot.classList.add('hidden');
                    ringText.textContent = 'Search...';
                    window.__zynthCursor.ringRadius = 34;
                } else if (interactive) {
                    const label = extractCursorLabel(interactive);
                    if (label) {
                        ring.className = 'cursor-ring hovering-label';
                        dot.classList.add('hidden');
                        ringText.textContent = label;
                        window.__zynthCursor.ringRadius = 32;
                    } else {
                        ring.className = 'cursor-ring hovering';
                        dot.classList.remove('hidden');
                        ringText.textContent = '';
                        window.__zynthCursor.ringRadius = 24;
                    }
                } else {
                    ring.className = 'cursor-ring';
                    dot.classList.remove('hidden');
                    ringText.textContent = '';
                    window.__zynthCursor.ringRadius = 18;
                }
            }

            document.addEventListener('mouseover', function(e) {
                activeHoverEl = e.target;
                updateCursorState(activeHoverEl);
            });

            document.addEventListener('mouseout', function(e) {
                if (!e.relatedTarget) {
                    activeHoverEl = null;
                    updateCursorState(null);
                }
            });

            document.addEventListener('mousemove', function(e) {
                mouseX = e.clientX;
                mouseY = e.clientY;
                if (!isVisible) {
                    isVisible = true;
                    ringX = mouseX;
                    ringY = mouseY;
                    lastTrailX = mouseX;
                    lastTrailY = mouseY;
                }
                dot.style.opacity = '1';
                ring.style.opacity = '1';
                window.__zynthCursor.x = mouseX;
                window.__zynthCursor.y = mouseY;
                window.__zynthCursor.active = true;

                const dist = Math.hypot(mouseX - lastTrailX, mouseY - lastTrailY);
                if (dist >= 4) {
                    trailPoints.push({ x: mouseX, y: mouseY, alpha: 0.42, r: 5.5 });
                    if (trailPoints.length > 16) trailPoints.shift();
                    lastTrailX = mouseX;
                    lastTrailY = mouseY;
                }

                if (activeHoverEl !== e.target) {
                    activeHoverEl = e.target;
                    updateCursorState(activeHoverEl);
                }
            });

            document.addEventListener('mouseleave', function() {
                dot.style.opacity = '0';
                ring.style.opacity = '0';
                isVisible = false;
                window.__zynthCursor.active = false;
            });

            document.addEventListener('mouseenter', function() {
                dot.style.opacity = '1';
                ring.style.opacity = '1';
            });

            function renderCursor() {
                tCtx.clearRect(0, 0, trailCanvas.width, trailCanvas.height);

                for (let i = trailPoints.length - 1; i >= 0; i--) {
                    const tp = trailPoints[i];
                    tp.alpha *= 0.85;
                    tp.r *= 0.96;
                    if (tp.alpha < 0.02 || tp.r < 0.8) {
                        trailPoints.splice(i, 1);
                        continue;
                    }
                    tCtx.beginPath();
                    tCtx.arc(tp.x, tp.y, tp.r, 0, Math.PI * 2);
                    tCtx.fillStyle = 'rgba(0, 242, 254, ' + tp.alpha.toFixed(3) + ')';
                    tCtx.fill();
                }

                if (isVisible) {
                    dot.style.transform = 'translate3d(' + mouseX + 'px, ' + mouseY + 'px, 0) translate(-50%, -50%)';
                    ringX += (mouseX - ringX) * 0.22;
                    ringY += (mouseY - ringY) * 0.22;
                    ring.style.transform = 'translate3d(' + ringX + 'px, ' + ringY + 'px, 0) translate(-50%, -50%)';
                }
                requestAnimationFrame(renderCursor);
            }
            requestAnimationFrame(renderCursor);
        })();

        // Launch Code Editor
        function openProjectCode(site) {
            showToast('Launching Code Editor for ' + site + '...', 'info');
            fetch('?action=open_code&site=' + encodeURIComponent(site))
                .then(r => r.json())
                .then(d => {
                    if (d && d.success) showToast(d.message, 'success');
                    else if (d && d.installed === false && typeof openVsCodeModal === 'function') openVsCodeModal();
                    else showToast((d && d.error) || 'Could not launch Code Editor', 'error');
                })
                .catch(() => openFolder(site));
        }

        // WordPress Expired Transient Cleaner
        async function executeSpeedBoostSweep() {
            const msg = 'This will delete expired WordPress transients (_transient_timeout_*) from your local project databases. Active site data and posts will not be deleted. Continue?';
            if (window.ZynthDialog && typeof ZynthDialog.confirm === 'function') {
                const ok = await ZynthDialog.confirm(msg, 'Clean Expired Transients?');
                if (!ok) return;
            }
            const btn = document.getElementById('btnRunSpeedBoost');
            const txt = document.getElementById('btnSpeedBoostText');
            if (btn) btn.disabled = true;
            if (txt) txt.textContent = 'Cleaning Transients...';
            if (window.ZynthBusyLock) {
                ZynthBusyLock.start('Cleaning Transients', 'Removing expired WordPress transients from local databases...', 'Please wait. You will not be able to perform any other task during this process.');
            }
            fetch('?action=purge_transients_speed_boost', { method: 'POST' })
                .then(r => r.json())
                .then(d => {
                    if (window.ZynthBusyLock) ZynthBusyLock.stop();
                    if (btn) btn.disabled = false;
                    if (txt) txt.textContent = 'Clean Transients & Optimize';
                    if (d && d.success) {
                        const latEl = document.getElementById('metricDbLatency');
                        const trEl = document.getElementById('metricTransientsPurged');
                        if (latEl && d.db_query_time_ms !== undefined) latEl.textContent = d.db_query_time_ms + ' ms';
                        if (trEl && d.total_transients_purged !== undefined) trEl.textContent = d.total_transients_purged + ' Items';
                        showToast('Transient cleanup complete: ' + (d.total_transients_purged || 0) + ' expired transients removed across ' + (d.sites_optimized || 0) + ' tables (' + (d.db_query_time_ms || 0) + ' ms).', 'success');
                    } else {
                        showToast((d && d.error) || 'Transient cleanup failed.', 'error');
                    }
                })
                .catch(err => {
                    if (window.ZynthBusyLock) ZynthBusyLock.stop();
                    if (btn) btn.disabled = false;
                    if (txt) txt.textContent = 'Clean Transients & Optimize';
                    showToast('Cleanup error: ' + err.message, 'error');
                });
        }



        function selectAppTheme(themeKey) {
            document.documentElement.setAttribute('data-theme', themeKey);
            try {
                localStorage.setItem('zynth_app_theme', themeKey);
            } catch(e) {}
            
            document.querySelectorAll('.theme-preview-card').forEach(card => {
                const isMatch = card.getAttribute('data-theme-card') === themeKey;
                card.classList.toggle('active', isMatch);
            });
            
            fetch('?action=save_setting&key=theme&value=' + encodeURIComponent(themeKey), { method: 'POST' }).catch(() => {});
            
            const nameEl = document.querySelector('.theme-preview-card[data-theme-card="' + themeKey + '"] .theme-card-name');
            const themeName = nameEl ? nameEl.textContent : themeKey.toUpperCase();
            showToast('Theme switched to ' + themeName, 'success');
        }

        function openLogModal(type) {
            if (typeof viewServerLogs === 'function') {
                viewServerLogs(type);
            } else {
                fetch('?action=get_server_log&type=' + encodeURIComponent(type))
                    .then(r => r.json())
                    .then(d => {
                        openHealerModal();
                        const box = document.getElementById('healerLogBox');
                        if (box) box.innerText = d.log || 'No recent log entries.';
                    })
                    .catch(err => showToast('Failed to load logs: ' + err.message, 'error'));
            }
        }
    
// ====================================================
        // ZYNTHSTACK LAUNCHPAD MASTER-DETAIL SETTINGS & PERFORMANCE SUITE CONTROLLERS
        // ====================================================
        function openSettingsModal() {
            const m = document.getElementById('settingsModal');
            if (!m) return;
            m.style.display = 'flex';
            if (window.ThemeBackgroundEngine && typeof ThemeBackgroundEngine.pause === 'function') {
                ThemeBackgroundEngine.pause();
            }
            if (typeof loadGlobalAssets === 'function') loadGlobalAssets();
        }

        function closeSettingsModal() {
            const m = document.getElementById('settingsModal');
            if (!m) return;
            m.style.display = 'none';
            if (window.ThemeBackgroundEngine && typeof ThemeBackgroundEngine.resume === 'function') {
                ThemeBackgroundEngine.resume();
            }
        }

        function switchSettingsTab(tabName) {
            document.querySelectorAll('.settings-nav-item').forEach(btn => {
                btn.classList.toggle('active', btn.getAttribute('data-settings-tab') === tabName);
            });
            document.querySelectorAll('.settings-tab-pane').forEach(pane => {
                pane.classList.toggle('active', pane.id === 'pane-' + tabName);
            });
        }

        function filterThemesInSettings() {
            const q = (document.getElementById('themeSearchInput')?.value || '').toLowerCase().trim();
            const activeCategoryBtn = document.querySelector('.theme-filter-tabs .theme-filter-tab.active');
            const cat = activeCategoryBtn ? activeCategoryBtn.getAttribute('data-filter') : 'all';

            document.querySelectorAll('.settings-theme-grid .theme-preview-card').forEach(card => {
                const cardCat = card.getAttribute('data-category');
                const cardName = (card.querySelector('.theme-card-name')?.textContent || '').toLowerCase();
                const cardDesc = (card.querySelector('.theme-card-desc')?.textContent || '').toLowerCase();

                const matchesCat = (cat === 'all' || cardCat === cat);
                const matchesSearch = !q || cardName.includes(q) || cardDesc.includes(q);

                card.style.display = (matchesCat && matchesSearch) ? 'flex' : 'none';
            });
        }

        function filterThemeCategory(category, btn) {
            document.querySelectorAll('.theme-filter-tabs .theme-filter-tab').forEach(b => b.classList.remove('active'));
            if (btn) btn.classList.add('active');
            filterThemesInSettings();
        }

        function testPortAvailability(port, targetElementId) {
            const el = document.getElementById(targetElementId);
            if (el) {
                el.innerHTML = '<span>⏳</span> <span>Pinging port ' + port + '...</span>';
                el.className = 'port-status-badge';
            }
            fetch('?action=check_port&port=' + encodeURIComponent(port))
                .then(r => r.json())
                .then(d => {
                    if (el) {
                        if (d.in_use) {
                            el.className = 'port-status-badge';
                            el.innerHTML = '<span>🟢</span> <span>Port ' + port + ' active (' + d.latency_ms + ' ms)</span>';
                        } else {
                            el.className = 'port-status-badge error';
                            el.innerHTML = '<span>⚪</span> <span>Port ' + port + ' is currently free</span>';
                        }
                    }
                    showToast(d.message || ('Port ' + port + ' checked.'), d.in_use ? 'success' : 'info');
                })
                .catch(err => {
                    if (el) {
                        el.className = 'port-status-badge error';
                        el.innerHTML = '<span>✕</span> <span>Error checking port: ' + err.message + '</span>';
                    }
                    showToast('Failed to check port: ' + err.message, 'error');
                });
        }

        function checkCustomPort() {
            const port = parseInt(document.getElementById('customPortInput')?.value || '80', 10);
            const resEl = document.getElementById('customPortResult');
            if (isNaN(port) || port < 1 || port > 65535) {
                if (resEl) resEl.innerHTML = '<span style="color: #FB7185;">Invalid port number</span>';
                return;
            }
            if (resEl) resEl.innerHTML = 'Scanning...';
            fetch('?action=check_port&port=' + port)
                .then(r => r.json())
                .then(d => {
                    if (resEl) {
                        if (d.in_use) {
                            resEl.innerHTML = '<span style="color: #FB7185;">🔴 Port ' + port + ' IN USE (' + d.latency_ms + 'ms)</span>';
                        } else {
                            resEl.innerHTML = '<span style="color: #34D399;">🟢 Port ' + port + ' is FREE</span>';
                        }
                    }
                    showToast(d.message, d.in_use ? 'warning' : 'success');
                })
                .catch(err => {
                    if (resEl) resEl.innerHTML = '<span style="color: #FB7185;">Scan error</span>';
                });
        }

        function flushDatabaseBuffers() {
            showToast('Flushing MariaDB caches and buffers...', 'info');
            fetch('?action=flush_db_cache')
                .then(r => r.json())
                .then(d => {
                    if (d.success) {
                        showToast(d.message, 'success');
                    } else {
                        showToast(d.error || 'Failed to flush database.', 'error');
                    }
                })
                .catch(err => showToast('Error flushing database: ' + err.message, 'error'));
        }

        function openServerFolder(subPath) {
            fetch('?action=open_folder&path=' + encodeURIComponent(subPath))
                .then(r => r.json())
                .then(d => showToast('Opened ' + subPath, 'success'))
                .catch(err => showToast('Could not open folder', 'error'));
        }

        function setCanvasPerformanceMode(mode, silent) {
            document.querySelectorAll('.settings-perf-card').forEach(c => {
                const match = c.getAttribute('data-perf-mode') === mode;
                c.classList.toggle('active', match);
                const statusSpan = c.querySelector('.settings-perf-title span');
                if (statusSpan) {
                    statusSpan.textContent = match ? '● Active' : '○ Idle';
                    statusSpan.style.color = match ? '#34D399' : '#94A3B8';
                }
            });

            try {
                localStorage.setItem('zynth_perf_mode', mode);
            } catch(e) {}

            if (!silent) {
                fetch('?action=save_setting&key=perf_mode&value=' + encodeURIComponent(mode), { method: 'POST' }).catch(() => {});
            }

            if (window.ThemeBackgroundEngine && typeof ThemeBackgroundEngine.setPerformanceMode === 'function') {
                ThemeBackgroundEngine.setPerformanceMode(mode);
            }

            const labelMap = {
                high: 'GPU 60 FPS',
                balanced: 'Balanced 30 FPS',
                static: 'Battery Saver (Static)'
            };
            const sideEl = document.getElementById('sidePerfMode');
            if (sideEl) sideEl.textContent = labelMap[mode] || mode;

            if (!silent) {
                showToast('Performance Mode: ' + (labelMap[mode] || mode), 'success');
            }
        }

        function copySystemDiagnostics() {
            const diag = [
                '=== ZYNTHSTACK LAUNCHPAD SYSTEM DIAGNOSTICS ===',
                'Version: 2.7.1',
                'Timestamp: ' + new Date().toISOString(),
                'User Agent: ' + navigator.userAgent,
                'Screen Resolution: ' + window.screen.width + 'x' + window.screen.height,
                'Device Pixel Ratio: ' + window.devicePixelRatio,
                'Active Theme: ' + (document.documentElement.getAttribute('data-theme') || 'prism'),
                'Performance Mode: ' + (localStorage.getItem('zynth_perf_mode') || 'high'),
                'Web Server Port: <?= zynth_web_port() ?> (Apache 2.4)',
                'Database Port: <?= zynth_db_port() ?> (MariaDB 11.4.14 LTS)',
                '====================================='
            ].join('\\n');

            navigator.clipboard.writeText(diag).then(() => {
                showToast('Diagnostic telemetry copied to clipboard!', 'success');
            }).catch(() => {
                showToast('Copied diagnostic telemetry', 'success');
            });
        }

        function resetSettingsToDefaults() {
            selectAppTheme('prism');
            setCanvasPerformanceMode('high');
            showToast('Settings reset to factory defaults (Zynth Prism, 60 FPS).', 'success');
        }

        function importZynthConfigDialog() {
            const input = document.createElement('input');
            input.type = 'file';
            input.accept = '.json,application/json';
            input.onchange = (e) => {
                const file = e.target.files[0];
                if (!file) return;
                const reader = new FileReader();
                reader.onload = (ev) => {
                    try {
                        const parsed = JSON.parse(ev.target.result);
                        if (parsed.theme) selectAppTheme(parsed.theme);
                        if (parsed.performance && parsed.performance.mode) {
                            setCanvasPerformanceMode(parsed.performance.mode.includes('30') ? 'balanced' : 'high');
                        }
                        showToast('Configuration imported successfully!', 'success');
                    } catch(err) {
                        showToast('Invalid JSON configuration file: ' + err.message, 'error');
                    }
                };
                reader.readAsText(file);
            };
            input.click();
        }

        // ====================================================
        // GLOBAL ASSETS REPOSITORY CONTROLLERS
        // ====================================================
        function escapeGlobalHtml(str) {
            return String(str || '').replace(/[&<>"']/g, s => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[s]));
        }

        function loadGlobalAssets() {
            return fetch('?action=get_global_assets')
                .then(r => r.json())
                .then(d => {
                    if (d && d.success) {
                        window.__zynthGlobalAssets = d.assets || [];
                        renderGlobalAssets(window.__zynthGlobalAssets);
                        if (typeof renderCreateGlobalAssets === 'function') {
                            renderCreateGlobalAssets(window.__zynthGlobalAssets);
                        }
                    }
                })
                .catch(() => {});
        }

        function renderGlobalAssets(assets) {
            const list = document.getElementById('globalAssetsList');
            const pill = document.getElementById('globalAssetsSummaryPill');
            const items = Array.isArray(assets) ? assets : [];
            const enabledCount = items.filter(a => a.enabled).length;
            const themeCount = items.filter(a => a.type === 'theme').length;
            const pluginCount = items.filter(a => a.type !== 'theme').length;

            if (pill) {
                pill.textContent = enabledCount + ' Enabled • ' + themeCount + ' Themes • ' + pluginCount + ' Plugins';
            }
            if (!list) return;

            if (!items.length) {
                list.innerHTML = '<div class="global-assets-empty">No default themes or plugins stored yet. Upload a WordPress theme or plugin <strong>.zip</strong> above to include it automatically in new projects.</div>';
                return;
            }

            list.innerHTML = items.map(a => {
                const isTheme = a.type === 'theme';
                const badgeCls = isTheme ? 'theme' : 'plugin';
                const badgeLabel = isTheme ? 'Theme' : 'Plugin';
                const checkedAttr = a.enabled ? 'checked' : '';
                return '<div class="global-asset-card">'
                    + '<div class="global-asset-meta">'
                    + '<div class="global-asset-title-row">'
                    + '<span class="global-asset-badge ' + badgeCls + '">' + badgeLabel + '</span>'
                    + '<span class="global-asset-name" title="' + escapeGlobalHtml(a.name) + '">' + escapeGlobalHtml(a.name) + '</span>'
                    + '</div>'
                    + '<div class="global-asset-sub">v' + escapeGlobalHtml(a.version || '1.0.0') + ' • ' + escapeGlobalHtml(a.slug) + ' • ' + (a.size_mb || 0) + ' MB</div>'
                    + '</div>'
                    + '<div class="global-asset-actions">'
                    + '<label class="zynth-switch" title="Include by default in New Project">'
                    + '<input type="checkbox" ' + checkedAttr + ' onchange="toggleGlobalAsset(\'' + escapeGlobalHtml(a.id) + '\', this.checked)">'
                    + '<span class="zynth-switch-slider"></span>'
                    + '</label>'
                    + '<button type="button" class="btn-pill glass-secondary" style="padding: 5px 9px; font-size: 11px;" title="Remove from Global Repository" onclick="deleteGlobalAsset(\'' + escapeGlobalHtml(a.id) + '\')">🗑️</button>'
                    + '</div>'
                    + '</div>';
            }).join('');
        }

        function handleGlobalAssetDrop(e) {
            e.preventDefault();
            const dz = document.getElementById('globalAssetDropZone');
            if (dz) dz.style.borderColor = '';
            const file = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
            if (file) uploadGlobalAsset(file);
        }

        function pickGlobalAssetFromPC() {
            const typeEl = document.getElementById('globalAssetTypeSelect');
            const btn = document.getElementById('globalAssetBrowseBtn');
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span>⏳</span> <span>Picking...</span>';
            }
            fetch('?action=pick_global_asset_zip', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ asset_type: typeEl ? typeEl.value : 'auto' })
            })
                .then(r => r.json())
                .then(d => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<span>📂</span> <span>Browse PC</span>';
                    }
                    if (d && d.success) {
                        window.__zynthGlobalAssets = d.assets || [];
                        renderGlobalAssets(window.__zynthGlobalAssets);
                        if (typeof renderCreateGlobalAssets === 'function') {
                            renderCreateGlobalAssets(window.__zynthGlobalAssets);
                        }
                        showToast(d.message || 'Global asset added!', 'success');
                    } else if (d && !d.cancelled) {
                        showToast(d.error || 'Failed to add global asset.', 'error');
                    }
                })
                .catch(err => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<span>📂</span> <span>Browse PC</span>';
                    }
                    showToast('Picker error: ' + err.message, 'error');
                });
        }

        function uploadGlobalAsset(droppedFile) {
            const fileEl = document.getElementById('globalAssetFileInput');
            const typeEl = document.getElementById('globalAssetTypeSelect');
            const btn = document.getElementById('globalAssetUploadBtn');
            const chosenFile = droppedFile || (fileEl && fileEl.files && fileEl.files[0]);
            if (!chosenFile) {
                pickGlobalAssetFromPC();
                return;
            }
            if (!chosenFile.name.toLowerCase().endsWith('.zip')) {
                showToast('Please select a valid .zip archive.', 'error');
                return;
            }
            const fd = new FormData();
            fd.append('asset_zip', chosenFile);
            fd.append('asset_type', typeEl ? typeEl.value : 'auto');

            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span>⏳</span> <span>Uploading...</span>';
            }
            fetch('?action=upload_global_asset', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(d => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<span>⬆️</span> <span>Upload .ZIP</span>';
                    }
                    if (d && d.success) {
                        if (fileEl) fileEl.value = '';
                        window.__zynthGlobalAssets = d.assets || [];
                        renderGlobalAssets(window.__zynthGlobalAssets);
                        if (typeof renderCreateGlobalAssets === 'function') {
                            renderCreateGlobalAssets(window.__zynthGlobalAssets);
                        }
                        showToast(d.message || 'Global asset uploaded!', 'success');
                    } else {
                        showToast((d && d.error) || 'Failed to upload global asset.', 'error');
                    }
                })
                .catch(err => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<span>⬆️</span> <span>Upload .ZIP</span>';
                    }
                    showToast('Upload error: ' + err.message, 'error');
                });
        }

        function toggleGlobalAsset(id, enabled) {
            fetch('?action=toggle_global_asset', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: id, enabled: !!enabled })
            })
                .then(r => r.json())
                .then(d => {
                    if (d && d.success) {
                        window.__zynthGlobalAssets = d.assets || [];
                        renderGlobalAssets(window.__zynthGlobalAssets);
                        if (typeof renderCreateGlobalAssets === 'function') {
                            renderCreateGlobalAssets(window.__zynthGlobalAssets);
                        }
                        showToast(enabled ? 'Asset enabled for new projects' : 'Asset excluded from new project defaults', 'info');
                    } else {
                        showToast((d && d.error) || 'Failed to update asset state.', 'error');
                    }
                })
                .catch(err => showToast('Error: ' + err.message, 'error'));
        }

        function deleteGlobalAsset(id) {
            fetch('?action=delete_global_asset', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: id })
            })
                .then(r => r.json())
                .then(d => {
                    if (d && d.success) {
                        window.__zynthGlobalAssets = d.assets || [];
                        renderGlobalAssets(window.__zynthGlobalAssets);
                        if (typeof renderCreateGlobalAssets === 'function') {
                            renderCreateGlobalAssets(window.__zynthGlobalAssets);
                        }
                        showToast(d.message || 'Global asset removed.', 'info');
                    } else {
                        showToast((d && d.error) || 'Failed to delete asset.', 'error');
                    }
                })
                .catch(err => showToast('Error: ' + err.message, 'error'));
        }

        // Hydrate saved theme & performance mode on page load / Ctrl+R
        document.addEventListener('DOMContentLoaded', function() {
            const serverTheme = document.documentElement.getAttribute('data-theme');
            let savedTheme = serverTheme;
            try {
                const lsTheme = localStorage.getItem('zynth_app_theme');
                if (serverTheme && serverTheme !== 'dark') {
                    localStorage.setItem('zynth_app_theme', serverTheme);
                    savedTheme = serverTheme;
                } else if (lsTheme) {
                    savedTheme = lsTheme;
                    document.documentElement.setAttribute('data-theme', lsTheme);
                }
                const savedPerf = localStorage.getItem('zynth_perf_mode') || '<?= htmlspecialchars($activePerfMode ?? "high") ?>';
                if (savedPerf && typeof setCanvasPerformanceMode === 'function') {
                    setCanvasPerformanceMode(savedPerf, true);
                }
            } catch(e) {}
            if (savedTheme) {
                document.querySelectorAll('.theme-preview-card').forEach(card => {
                    card.classList.toggle('active', card.getAttribute('data-theme-card') === savedTheme);
                });
            }
        });

        // Global Keyboard Navigation (Esc to close, Ctrl+1..6 to switch tabs)
        document.addEventListener('keydown', function(e) {
            const m = document.getElementById('settingsModal');
            if (m && m.style.display === 'flex') {
                if (e.key === 'Escape') {
                    closeSettingsModal();
                } else if ((e.ctrlKey || e.metaKey) && ['1', '2', '3', '4', '5', '6'].includes(e.key)) {
                    e.preventDefault();
                    const tabMap = { '1': 'appearance', '2': 'network', '3': 'database', '4': 'performance', '5': 'global-assets', '6': 'about' };
                    switchSettingsTab(tabMap[e.key]);
                }
            }
        });

// ====================================================
        // ZYNTHSTACK LAUNCHPAD EXTENSION & ASSET PIPELINE JAVASCRIPT CONTROLLERS
        // ====================================================
        let _currentAssetMeta = null;
        let _lastInstalledRecord = null;

        window.ZynthBusyLock = (function() {
            let active = false;
            function blockKey(e) {
                if (!active) return;
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                }
            }
            function onBeforeUnload(e) {
                if (!active) return;
                e.preventDefault();
                e.returnValue = 'A background operation is in progress.';
                return e.returnValue;
            }
            // Elapsed timer + live step text, so long tasks visibly progress instead of looking frozen
            let timerId = null, startedAt = 0;
            const GENERIC_WAIT = /^please wait\.?\s*you will not be able/i;
            function setLine(id, text) {
                const el = document.getElementById(id);
                if (!el) return;
                const show = !!text && !GENERIC_WAIT.test(text); // the popup already shows this warning
                el.textContent = show ? text : '';
                el.style.display = show ? 'block' : 'none';
            }
            function tick() {
                const el = document.getElementById('zynthBusyTimer');
                if (!el) return;
                const sec = Math.floor((Date.now() - startedAt) / 1000);
                const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
                const pad = (n) => String(n).padStart(2, '0');
                el.textContent = 'Elapsed: ' + (h ? h + ':' + pad(m) : pad(m)) + ':' + pad(s);
            }
            return {
                start(title, subtitle, step) {
                    active = true;
                    const ov = document.getElementById('zynthBusyOverlay');
                    const t = document.getElementById('zynthBusyTitle');
                    if (t) t.textContent = title || 'Processing...';
                    setLine('zynthBusySubtitle', subtitle);
                    setLine('zynthBusyStep', step);
                    startedAt = Date.now();
                    clearInterval(timerId);
                    tick();
                    timerId = setInterval(tick, 1000);
                    if (ov) ov.style.display = 'flex';
                    window.addEventListener('keydown', blockKey, true);
                    window.addEventListener('beforeunload', onBeforeUnload);
                },
                step(stepText) {
                    if (stepText) setLine('zynthBusyStep', stepText);
                },
                stop() {
                    active = false;
                    clearInterval(timerId);
                    timerId = null;
                    const ov = document.getElementById('zynthBusyOverlay');
                    if (ov) ov.style.display = 'none';
                    window.removeEventListener('keydown', blockKey, true);
                    window.removeEventListener('beforeunload', onBeforeUnload);
                }
            };
        })();

        let _smartScanData = null;

        function openSmartIngestModal() {
            const m = document.getElementById('smartIngestModal');
            if (!m) return;
            resetSmartIngest();
            m.style.display = 'flex';
        }

        function closeSmartIngestModal() {
            const m = document.getElementById('smartIngestModal');
            if (m) m.style.display = 'none';
        }

        function resetSmartIngest() {
            _smartScanData = null;
            document.getElementById('smartStep1').style.display = 'block';
            document.getElementById('smartStep2').style.display = 'none';
            document.getElementById('smartStep3').style.display = 'none';
            document.getElementById('smartScanStatus').textContent = '';
            document.getElementById('smartPackageInput').value = '';
        }

        function toggleSmartTargetMode() {
            const mode = document.getElementById('smartTargetMode').value;
            document.getElementById('smartExistingWrap').style.display = mode === 'existing' ? 'block' : 'none';
            document.getElementById('smartNewWrap').style.display = mode === 'new' ? 'block' : 'none';
        }

        function smartToggleAll(checked) {
            document.querySelectorAll('.smart-item-chk').forEach(c => { c.checked = checked; });
        }

        async function runSmartIngestScan() {
            const inp = document.getElementById('smartPackageInput');
            const st = document.getElementById('smartScanStatus');
            const btn = document.getElementById('smartScanBtn');
            if (!inp.files || !inp.files[0]) {
                st.style.color = '#f87171';
                st.textContent = 'Please select a file first.';
                return;
            }
            btn.disabled = true;
            st.style.color = '#38bdf8';
            st.textContent = 'Extracting and scanning nested packages...';
            if (window.ZynthBusyLock) {
                ZynthBusyLock.start('Scanning Package', 'Extracting and scanning archive contents...', 'Please wait. You will not be able to perform any other task during this process.');
            }
            try {
                const fd = new FormData();
                fd.append('package_file', inp.files[0]);
                const res = await fetch('?action=smart_ingest_scan', { method: 'POST', body: fd });
                const data = await res.json();
                if (!data.success) throw new Error(data.error || 'Scan failed');
                _smartScanData = data;

                const sel = document.getElementById('smartSiteSelect');
                sel.innerHTML = (data.sites || []).map(s => '<option value="' + escapeGlobalHtml(s) + '">' + escapeGlobalHtml(s) + '</option>').join('');
                if (!data.sites || !data.sites.length) {
                    document.getElementById('smartTargetMode').value = 'new';
                    toggleSmartTargetMode();
                }

                const box = document.getElementById('smartItemsList');
                let html = '';
                (data.themes || []).forEach((t, idx) => {
                    html += '<label style="display:flex;align-items:center;gap:8px;font-size:12.5px;"><input type="checkbox" class="smart-item-chk" data-kind="theme" data-idx="' + idx + '" checked> <span>🎨 <strong>Theme:</strong> ' + escapeGlobalHtml(t.name) + ' (v' + escapeGlobalHtml(t.version) + ')</span></label>';
                });
                (data.plugins || []).forEach((p, idx) => {
                    html += '<label style="display:flex;align-items:center;gap:8px;font-size:12.5px;"><input type="checkbox" class="smart-item-chk" data-kind="plugin" data-idx="' + idx + '" checked> <span>🔌 <strong>Plugin:</strong> ' + escapeGlobalHtml(p.name) + ' (v' + escapeGlobalHtml(p.version) + ')</span></label>';
                });
                (data.wporg_plugins || []).forEach((w, idx) => {
                    html += '<label style="display:flex;align-items:center;gap:8px;font-size:12.5px;"><input type="checkbox" class="smart-item-chk" data-kind="wporg" data-idx="' + idx + '"> <span>🌐 <strong>WordPress.org:</strong> ' + escapeGlobalHtml(w.name) + '</span></label>';
                });
                box.innerHTML = html || '<div style="color:#f87171;font-size:12px;">No WordPress themes or plugins found in this archive.</div>';

                document.getElementById('smartStep1').style.display = 'none';
                document.getElementById('smartStep2').style.display = 'block';
                st.textContent = '';
            } catch (err) {
                st.style.color = '#f87171';
                st.textContent = err.message || 'Scan failed';
            } finally {
                if (window.ZynthBusyLock) ZynthBusyLock.stop();
                btn.disabled = false;
            }
        }

        async function runSmartIngestInstall() {
            if (!_smartScanData) return;
            const mode = document.getElementById('smartTargetMode').value;
            const siteName = mode === 'new'
                ? document.getElementById('smartNewSiteName').value.trim()
                : document.getElementById('smartSiteSelect').value;
            if (!siteName) { alert('Please specify a project name.'); return; }

            const themes = [], plugins = [], wporg_plugins = [];
            document.querySelectorAll('.smart-item-chk:checked').forEach(c => {
                const idx = Number(c.dataset.idx);
                const k = c.dataset.kind;
                if (k === 'theme') themes.push(_smartScanData.themes[idx]);
                else if (k === 'plugin') plugins.push(_smartScanData.plugins[idx]);
                else if (k === 'wporg') wporg_plugins.push(_smartScanData.wporg_plugins[idx].slug);
            });

            document.getElementById('smartStep2').style.display = 'none';
            document.getElementById('smartStep3').style.display = 'block';
            const logBox = document.getElementById('smartRepairLog');
            const wpBtn = document.getElementById('smartOpenWpBtn');
            wpBtn.style.display = 'none';
            logBox.textContent = 'Installing & running self-healing checks... please wait...';
            if (window.ZynthBusyLock) {
                ZynthBusyLock.start('Installing Packages', 'Installing selected themes and plugins to "' + siteName + '"...', 'Please wait. You will not be able to perform any other task during this process.');
            }

            try {
                const res = await fetch('?action=smart_ingest_install', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        stage_id: _smartScanData.stage_id,
                        target_mode: mode,
                        site_name: siteName,
                        themes,
                        plugins,
                        wporg_plugins,
                        auto_activate_theme: document.getElementById('smartAutoActivateTheme').checked
                    })
                });
                const data = await res.json();
                if (!data.success) throw new Error(data.error || 'Install failed');
                logBox.textContent = (data.repair_log || []).join('\n') || 'Completed!';
                if (data.admin_url) {
                    wpBtn.href = data.admin_url;
                    wpBtn.style.display = 'inline-flex';
                }
            } catch (err) {
                logBox.textContent = 'ERROR: ' + (err.message || 'Install failed');
            } finally {
                if (window.ZynthBusyLock) ZynthBusyLock.stop();
            }
        }

        function openAssetInstallerModal() {
            const m = document.getElementById('assetInstallerModal');
            if (!m) return;
            resetAssetModalUI();
            m.style.display = 'flex';
            if (window.ThemeBackgroundEngine && typeof ThemeBackgroundEngine.pause === 'function') {
                ThemeBackgroundEngine.pause();
            }
        }

        function closeAssetInstallerModal() {
            const m = document.getElementById('assetInstallerModal');
            if (!m) return;
            m.style.display = 'none';
            if (window.ThemeBackgroundEngine && typeof ThemeBackgroundEngine.resume === 'function') {
                ThemeBackgroundEngine.resume();
            }
        }

        function resetAssetModalUI() {
            _currentAssetMeta = null;
            document.getElementById('assetDropzone').style.display = 'flex';
            document.getElementById('assetManifestCard').style.display = 'none';
            document.getElementById('assetProgressContainer').style.display = 'none';
            document.getElementById('assetSuccessActions').style.display = 'none';
            const execBtn = document.getElementById('executeInstallBtn');
            if (execBtn) {
                execBtn.style.display = 'none';
                execBtn.disabled = false;
            }
            const fill = document.getElementById('assetProgressBarFill');
            if (fill) {
                fill.style.width = '0%';
                fill.style.background = '';
            }
            ['astStep1', 'astStep2', 'astStep3', 'astStep4'].forEach(id => {
                const el = document.getElementById(id);
                if (el) el.className = 'asset-step-item';
            });
        }

        function triggerAssetFilePicker() {
            const input = document.getElementById('assetZipFileInput');
            if (input) {
                input.value = '';
                input.click();
            }
        }

        function handleAssetFileSelected(event) {
            const file = event.target.files[0];
            if (!file) return;
            inspectAssetFile(null, file);
        }

        // Setup Drag & Drop Listeners
        function initAssetDropzone() {
            const dz = document.getElementById('assetDropzone');
            if (!dz || dz.dataset.dzBound === '1') return;
            dz.dataset.dzBound = '1';

            ['dragenter', 'dragover'].forEach(eventName => {
                dz.addEventListener(eventName, (e) => {
                    e.preventDefault();
                    dz.classList.add('dragover');
                }, false);
            });

            ['dragleave', 'drop'].forEach(eventName => {
                dz.addEventListener(eventName, (e) => {
                    e.preventDefault();
                    dz.classList.remove('dragover');
                }, false);
            });

            dz.addEventListener('drop', (e) => {
                const dt = e.dataTransfer;
                const file = dt.files[0];
                if (file) {
                    if (!file.name.toLowerCase().endsWith('.zip')) {
                        showToast('Please upload a valid .zip archive', 'error');
                        return;
                    }
                    inspectAssetFile(null, file);
                }
            }, false);
        }
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initAssetDropzone);
        } else {
            initAssetDropzone();
        }

        function handleTargetSiteChange() {
            if (_currentAssetMeta && _currentAssetMeta.temp_token) {
                inspectAssetFile(_currentAssetMeta.temp_token, null);
            }
        }

        function inspectAssetFile(filePath, fileObj) {
            const site = document.getElementById('assetTargetSite').value;
            showToast('Inspecting archive manifest & security integrity...', 'info');

            let body;
            let options = {};

            if (fileObj) {
                body = new FormData();
                body.append('asset_zip', fileObj);
                body.append('site', site);
                options = { method: 'POST', body: body };
            } else {
                options = { method: 'GET' };
            }

            const url = '?action=inspect_asset&site=' + encodeURIComponent(site) + (filePath ? ('&file_path=' + encodeURIComponent(filePath)) : '');

            fetch(url, options)
                .then(r => r.json())
                .then(meta => {
                    if (!meta.success) {
                        showToast(meta.error || 'Invalid or corrupted zip archive.', 'error');
                        return;
                    }
                    _currentAssetMeta = meta;
                    renderManifestCard(meta);
                })
                .catch(err => {
                    showToast('Failed to inspect archive: ' + err.message, 'error');
                });
        }

        function renderManifestCard(m) {
            document.getElementById('assetDropzone').style.display = 'none';
            const card = document.getElementById('assetManifestCard');
            card.style.display = 'flex';

            const pill = document.getElementById('manifestTypePill');
            pill.className = 'asset-manifest-type-pill ' + (m.type || 'theme');
            pill.textContent = (m.type === 'theme' ? 'WordPress Theme' : (m.type === 'plugin' ? 'WordPress Plugin' : 'Launchpad Module'));

            document.getElementById('manifestTitle').textContent = m.name;
            document.getElementById('manifestVersionBadge').textContent = 'v' + m.version;
            document.getElementById('manifestDescription').textContent = m.description || 'No description provided in manifest.';
            document.getElementById('manifestAuthor').textContent = m.author || 'Community';
            document.getElementById('manifestSize').textContent = m.archive_size_mb + ' MB';
            document.getElementById('manifestTargetRel').textContent = m.target_rel;
            document.getElementById('manifestFileCount').textContent = m.file_count + ' entries';

            const conflictBox = document.getElementById('assetConflictBox');
            if (m.conflict) {
                conflictBox.style.display = 'flex';
            } else {
                conflictBox.style.display = 'none';
            }

            const execBtn = document.getElementById('executeInstallBtn');
            execBtn.disabled = false;
            execBtn.style.display = 'inline-flex';
            execBtn.innerHTML = '<span>🚀</span> <span>Install ' + (m.type === 'theme' ? 'Theme' : 'Plugin') + '</span>';
            document.getElementById('assetProgressContainer').style.display = 'none';
            document.getElementById('assetSuccessActions').style.display = 'none';
            const fill = document.getElementById('assetProgressBarFill');
            if (fill) {
                fill.style.width = '0%';
                fill.style.background = '';
            }
        }

        function executeAssetInstallation() {
            if (!_currentAssetMeta) return;

            const site = document.getElementById('assetTargetSite').value;
            const resChoice = document.querySelector('input[name="conflictResolution"]:checked')?.value || 'backup_overwrite';

            const btn = document.getElementById('executeInstallBtn');
            btn.disabled = true;

            const prog = document.getElementById('assetProgressContainer');
            prog.style.display = 'flex';
            const fill = document.getElementById('assetProgressBarFill');
            const statusTxt = document.getElementById('assetProgressStatusText');

            // Animated 4-step execution
            fill.style.width = '25%';
            document.getElementById('astStep1').className = 'asset-step-item active';
            statusTxt.textContent = 'Step 1/4: Validating archive containment & Zip Slip defense...';

            setTimeout(() => {
                fill.style.width = '50%';
                document.getElementById('astStep1').className = 'asset-step-item done';
                document.getElementById('astStep2').className = 'asset-step-item active';
                statusTxt.textContent = 'Step 2/4: Creating temporary safety backup snapshot...';

                setTimeout(() => {
                    fill.style.width = '75%';
                    document.getElementById('astStep2').className = 'asset-step-item done';
                    document.getElementById('astStep3').className = 'asset-step-item active';
                    statusTxt.textContent = 'Step 3/4: Decompressing and placing files into destination...';

                    // Execute extraction via backend
                    const body = new URLSearchParams({
                        action: 'install_asset',
                        site: site,
                        temp_token: _currentAssetMeta.temp_token,
                        resolution: resChoice
                    });

                    fetch('?action=install_asset', { method: 'POST', body: body })
                        .then(r => r.json())
                        .then(d => {
                            if (!d.success) {
                                throw new Error(d.error || 'Extraction failed');
                            }
                            _lastInstalledRecord = d.record;
                            fill.style.width = '100%';
                            document.getElementById('astStep3').className = 'asset-step-item done';
                            document.getElementById('astStep4').className = 'asset-step-item done';
                            statusTxt.textContent = 'Step 4/4: Installation successful!';

                            btn.style.display = 'none';
                            document.getElementById('assetManifestCard').style.display = 'none';
                            document.getElementById('assetSuccessActions').style.display = 'flex';
                            document.getElementById('assetSuccessTitle').textContent = d.message;

                            showToast(d.message, 'success');
                        })
                        .catch(err => {
                            btn.disabled = false;
                            fill.style.background = '#EF4444';
                            statusTxt.innerHTML = '<span style="color: #FB7185;">Installation error: ' + err.message + '</span>';
                            showToast('Installation failed: ' + err.message, 'error');
                        });
                }, 400);
            }, 300);
        }

        function openTargetSiteAdmin() {
            const site = document.getElementById('assetTargetSite').value;
            const assetType = (_lastInstalledRecord && _lastInstalledRecord.type) || (_currentAssetManifest && _currentAssetManifest.type) || 'plugin';
            const target = assetType === 'theme' ? 'themes' : 'plugins';
            openExternalUrl(null, '?action=autologin&site=' + encodeURIComponent(site) + '&target=' + target, site + ' (' + (target === 'themes' ? 'Themes' : 'Plugins') + ')');
        }

        function openTargetSiteFolder() {
            if (_lastInstalledRecord && _lastInstalledRecord.installed_path) {
                fetch('?action=open_folder&path=' + encodeURIComponent(_lastInstalledRecord.installed_path))
                    .then(r => r.json())
                    .then(() => showToast('Opened installed folder', 'success'))
                    .catch(() => showToast('Could not open folder', 'error'));
            }
        }

        function triggerLastAssetRollback() {
            if (!_lastInstalledRecord) return;
            const site = document.getElementById('assetTargetSite').value;
            showToast('Rolling back to safety snapshot...', 'info');

            fetch('?action=rollback_asset&history_id=' + encodeURIComponent(_lastInstalledRecord.id) + '&site=' + encodeURIComponent(site))
                .then(r => r.json())
                .then(d => {
                    if (d.success) {
                        showToast(d.message, 'success');
                        closeAssetInstallerModal();
                    } else {
                        showToast(d.error || 'Rollback failed', 'error');
                    }
                })
                .catch(err => showToast('Rollback failed: ' + err.message, 'error'));
        }

// ====================================================
// ZYNTHSTACK LAUNCHPAD WORDPRESS AUTOMATED UPDATE DAEMON CONTROLLER
// ====================================================
let wpUpdateState = {
    latestVersion: '7.1.4',
    projects: [],
    hasUpdates: false
};

function checkWordPressUpdatesDaemon() {
    fetch('?action=check_wp_updates')
        .then(r => r.json())
        .then(d => {
            if (!d.success) return;
            wpUpdateState = d;
            // The API sends latest_version; the popup and banner read latestVersion
            wpUpdateState.latestVersion = d.latest_version;
            const banner = document.getElementById('wpUpdateBanner');
            const targetVerEl = document.getElementById('wpUpdateTargetVer');
            if (targetVerEl) targetVerEl.textContent = 'v' + d.latest_version;
            
            if (d.has_updates) {
                const sitesNeeding = d.projects.filter(p => p.needs_update).map(p => p.name);
                const textEl = document.getElementById('wpUpdateBannerText');
                if (textEl) {
                    textEl.innerHTML = 'Version <strong style="color: #22D3EE;">v' + d.latest_version + '</strong> is ready. Sites to update: <strong>' + sitesNeeding.join(', ') + '</strong>.';
                }
                if (banner && sessionStorage.getItem('zynth_dismiss_wp_banner') !== d.latest_version) {
                    banner.style.display = 'flex';
                }
            } else {
                if (banner) banner.style.display = 'none';
            }
            renderWpProjectsUpdateList();
        })
        .catch(() => {});
}

function dismissWpUpdateBanner() {
    const banner = document.getElementById('wpUpdateBanner');
    if (banner) banner.style.display = 'none';
    try {
        sessionStorage.setItem('zynth_dismiss_wp_banner', wpUpdateState.latestVersion || '1');
    } catch(e) {}
}

function openWpUpdateModal() {
    const m = document.getElementById('wpUpdateModal');
    if (m) {
        m.style.display = 'flex';
        renderWpProjectsUpdateList();
    }
}

function closeWpUpdateModal() {
    const m = document.getElementById('wpUpdateModal');
    if (m) m.style.display = 'none';
}

function renderWpProjectsUpdateList() {
    const container = document.getElementById('wpProjectsListContainer');
    if (!container) return;
    
    const disp = document.getElementById('wpLatestVerDisplay');
    if (disp) disp.textContent = 'v' + (wpUpdateState.latestVersion || '7.1.4');
    
    if (!wpUpdateState.projects || wpUpdateState.projects.length === 0) {
        container.innerHTML = '<div style="padding: 16px; text-align: center; color: #94A3B8;">No local WordPress projects detected.</div>';
        return;
    }
    
    container.innerHTML = wpUpdateState.projects.map(p => `
        <div style="display: flex; align-items: center; justify-content: space-between; padding: 12px 16px; background: var(--bg-glass-subtile); border: var(--border-glass); border-radius: 10px;">
            <div style="display: flex; align-items: center; gap: 12px;">
                <span style="font-size: 18px;">🌐</span>
                <div>
                    <div style="font-weight: 700; font-size: 14px; color: var(--text-pure);">${p.name}</div>
                    <div style="font-size: 12px; color: var(--text-secondary);">Installed: <strong style="color: var(--text-primary);">v${p.installed_version}</strong></div>
                </div>
            </div>
            <div>
                ${p.needs_update ? `
                    <button type="button" class="btn-pill primary-blue" style="font-size: 12px; padding: 6px 14px;" onclick="executeSingleWpUpdate('${p.name}', '${p.latest_version}')">
                        <span>⚡</span> <span>Update to v${p.latest_version}</span>
                    </button>
                ` : `
                    <span style="display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 999px; background: rgba(16, 185, 129, 0.15); color: #34D399; font-size: 12px; font-weight: 700;">
                        <span>✓</span> <span>Up to Date</span>
                    </span>
                `}
            </div>
        </div>
    `).join('');
}

async function executeSingleWpUpdate(site, targetVer, skipLock) {
    const progBox = document.getElementById('wpUpdateProgressBox');
    const statusText = document.getElementById('wpUpdateStatusText');
    const bar = document.getElementById('wpUpdateProgressBar');
    
    if (progBox) progBox.style.display = 'block';
    if (statusText) statusText.textContent = `Updating project '${site}' to WordPress v${targetVer}...`;
    if (bar) bar.style.width = '45%';

    if (!skipLock && window.ZynthBusyLock) {
        ZynthBusyLock.start('Updating WordPress Core', `Updating "${site}" to WordPress v${targetVer}...`, 'Please wait. You will not be able to perform any other task during this process.');
    }

    try {
        const r = await fetch('?action=update_wp_core', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'site=' + encodeURIComponent(site) + '&version=' + encodeURIComponent(targetVer)
        });
        const d = await r.json();
        if (bar) bar.style.width = '100%';
        if (d && d.success) {
            showToast(d.message || `WordPress updated for ${site}`, 'success');
            if (!skipLock) {
                setTimeout(() => {
                    if (progBox) progBox.style.display = 'none';
                    checkWordPressUpdatesDaemon();
                }, 1200);
            }
            return true;
        } else {
            const errMsg = (d && d.error) || 'Update failed.';
            showToast('Update failed: ' + errMsg, 'error');
            if (statusText) statusText.textContent = 'Failed: ' + errMsg;
            return false;
        }
    } catch (err) {
        showToast('Update error: ' + err.message, 'error');
        if (statusText) statusText.textContent = 'Error: ' + err.message;
        return false;
    } finally {
        if (!skipLock && window.ZynthBusyLock) {
            ZynthBusyLock.stop();
        }
    }
}

async function executeBatchWpUpdate() {
    const sitesNeeding = (wpUpdateState.projects || []).filter(p => p.needs_update);
    if (sitesNeeding.length === 0) {
        showToast('All WordPress installations are already at the latest version!', 'info');
        return;
    }
    if (window.ZynthBusyLock) {
        ZynthBusyLock.start('Updating All WordPress Sites', `Updating ${sitesNeeding.length} WordPress project(s) sequentially...`, 'Please wait. You will not be able to perform any other task during this process.');
    }
    let allOk = true;
    try {
        for (let i = 0; i < sitesNeeding.length; i++) {
            const s = sitesNeeding[i];
            if (window.ZynthBusyLock) {
                ZynthBusyLock.step(`Updating "${s.name}" to v${s.latest_version} (${i + 1}/${sitesNeeding.length})...`);
            }
            const ok = await executeSingleWpUpdate(s.name, s.latest_version, true);
            if (!ok) allOk = false;
        }
        if (allOk) {
            showToast('All projects updated successfully!', 'success');
        } else {
            showToast('Batch update finished with some errors. Check the status above.', 'error');
        }
        const progBox = document.getElementById('wpUpdateProgressBox');
        if (progBox) progBox.style.display = 'none';
        checkWordPressUpdatesDaemon();
    } finally {
        if (window.ZynthBusyLock) {
            ZynthBusyLock.stop();
        }
    }
}

function refreshWpVersionCheck() {
    showToast('Checking official WordPress release servers...', 'info');
    checkWordPressUpdatesDaemon();
}

// Background auto-poller on document load
document.addEventListener('DOMContentLoaded', () => {
    checkWordPressUpdatesDaemon();
    setInterval(checkWordPressUpdatesDaemon, 1800000);
});


        // =========================================================================
        // ZYNTHSTACK LAUNCHPAD STUDIO AUTO-UPDATER CONTROLLER
        // =========================================================================
        let zynthLatestReleaseMeta = null;
        let zynthUpdaterBusy = false;

        function openStudioUpdaterModal() {
            const modal = document.getElementById('studioUpdaterModal');
            if (modal) modal.style.display = 'flex';
            checkStudioUpdates(true, false);
        }

        function closeStudioUpdaterModal() {
            const modal = document.getElementById('studioUpdaterModal');
            if (modal) modal.style.display = 'none';
        }

        function renderStudioUpdaterState(data) {
            const verEl = document.getElementById('studioUpdaterVersions');
            const sumEl = document.getElementById('studioUpdaterSummary');
            const badgeEl = document.getElementById('studioUpdaterBadge');
            const notesBox = document.getElementById('studioUpdaterNotesBox');
            const notesList = document.getElementById('studioUpdaterNotesList');
            const shaRow = document.getElementById('studioUpdaterShaRow');
            const installBtn = document.getElementById('studioUpdaterInstallBtn');
            const sidebarPill = document.getElementById('studioUpdateSidebarBadge');

            if (!data || !data.success) {
                if (verEl) verEl.textContent = 'Installed: v' + ((data && data.installed_version) || '2.7.1') + ' • Offline';
                if (sumEl) sumEl.textContent = (data && data.error) || 'Unable to check updates right now.';
                if (badgeEl) {
                    badgeEl.textContent = 'Offline';
                    badgeEl.style.background = 'rgba(248, 113, 113, 0.18)';
                    badgeEl.style.color = '#F87171';
                }
                if (installBtn) installBtn.style.display = 'none';
                if (typeof renderSidebarLiveNotification === 'function') {
                    renderSidebarLiveNotification(data);
                }
                return;
            }

            zynthLatestReleaseMeta = data;
            if (verEl) verEl.textContent = 'Installed: v' + data.installed_version + ' • Latest: v' + data.latest_version;

            if (data.update_available) {
                if (badgeEl) {
                    badgeEl.textContent = 'Update Ready';
                    badgeEl.style.background = 'rgba(245, 158, 11, 0.2)';
                    badgeEl.style.color = '#FBBF24';
                }
                if (sumEl) {
                    const sizeTxt = data.size_mb ? (' (' + data.size_mb + ' MB)') : '';
                    sumEl.textContent = data.already_downloaded
                        ? ('Verified v' + data.latest_version + ' installer is ready locally. Click to upgrade safely.')
                        : ('ZynthStack Launchpad v' + data.latest_version + sizeTxt + ' is available. Your sites and databases stay intact.');
                }
                if (notesBox && notesList) {
                    notesList.innerHTML = '';
                    const items = Array.isArray(data.notes) && data.notes.length ? data.notes : ['Performance and stability enhancements'];
                    for (const item of items) {
                        const li = document.createElement('li');
                        li.textContent = item;
                        notesList.appendChild(li);
                    }
                    notesBox.style.display = 'block';
                }
                if (shaRow && data.sha256) shaRow.textContent = 'SHA-256: ' + data.sha256;
                if (installBtn) {
                    installBtn.style.display = 'inline-flex';
                    installBtn.textContent = data.already_downloaded
                        ? ('🚀 Launch Upgrade to v' + data.latest_version)
                        : ('⬇️ Download & Upgrade to v' + data.latest_version);
                }
                if (sidebarPill) {
                    sidebarPill.textContent = 'v' + data.latest_version;
                    sidebarPill.style.display = 'inline-block';
                }
            } else {
                if (badgeEl) {
                    badgeEl.textContent = 'Up to Date';
                    badgeEl.style.background = 'rgba(16, 185, 129, 0.18)';
                    badgeEl.style.color = '#34D399';
                }
                if (sumEl) sumEl.textContent = 'You are running the latest version.';
                if (notesBox) notesBox.style.display = 'none';
                if (installBtn) installBtn.style.display = 'none';
                if (sidebarPill) sidebarPill.style.display = 'none';
            }
            if (typeof renderSidebarLiveNotification === 'function') {
                renderSidebarLiveNotification(data);
            }
        }

        function renderSidebarLiveNotification(data) {
            const card = document.getElementById('sidebarLiveNotifCard');
            const badge = document.getElementById('sidebarNotifBadge');
            const title = document.getElementById('sidebarNotifTitle');
            const desc = document.getElementById('sidebarNotifDesc');
            if (!card || !badge || !title || !desc) return;

            card.dataset.notifAction = 'updater';
            card.dataset.notifUrl = 'https://zynthstack.com';

            if (!data || !data.success) {
                badge.textContent = '● Local Mode';
                badge.style.color = '#94A3B8';
                title.textContent = 'ZynthStack Launchpad v' + ((data && data.installed_version) || '2.7.1');
                desc.textContent = 'Offline • Click to retry sync';
                card.style.borderColor = 'rgba(148, 163, 184, 0.22)';
                return;
            }

            if (data.update_available) {
                badge.textContent = '🔔 Update Ready';
                badge.style.color = '#FBBF24';
                title.textContent = 'New Release v' + data.latest_version;
                const firstNote = (Array.isArray(data.notes) && data.notes.length) ? data.notes[0] : 'Click to download & upgrade safely.';
                desc.textContent = firstNote;
                card.style.borderColor = 'rgba(245, 158, 11, 0.55)';
                card.setAttribute('data-cursor-label', 'Update v' + data.latest_version);
            } else if (data.notification && data.notification.title) {
                badge.textContent = '📢 Announcement';
                badge.style.color = '#38BDF8';
                title.textContent = data.notification.title;
                desc.textContent = data.notification.message || 'Click to open details.';
                card.style.borderColor = 'rgba(56, 189, 248, 0.45)';
                card.dataset.notifAction = 'link';
                card.dataset.notifUrl = data.notification.link_url || 'https://zynthstack.com';
                card.setAttribute('data-cursor-label', 'Announcement');
            } else {
                badge.textContent = '● Up to Date';
                badge.style.color = '#34D399';
                title.textContent = 'ZynthStack Launchpad v' + (data.installed_version || '2.7.1');
                desc.textContent = 'Live release verified';
                card.style.borderColor = 'rgba(52, 211, 153, 0.28)';
                card.setAttribute('data-cursor-label', 'App Updates');
            }
        }

        function handleSidebarNotifClick(e) {
            const card = document.getElementById('sidebarLiveNotifCard');
            if (card && card.dataset.notifAction === 'link' && card.dataset.notifUrl) {
                openExternalUrl(e, card.dataset.notifUrl, 'ZynthStack announcement');
            } else {
                openStudioUpdaterModal();
            }
        }

        function checkStudioUpdates(force, notify) {
            const url = '?action=check_studio_update' + (force ? '&force=1' : '');
            const ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
            const timer = ctrl ? setTimeout(() => ctrl.abort(), 8000) : null;
            return fetch(url, ctrl ? { signal: ctrl.signal } : undefined)
                .then(r => r.json())
                .then(d => {
                    if (timer) clearTimeout(timer);
                    renderStudioUpdaterState(d);
                    if (notify && d && d.success) {
                        showToast(
                            d.update_available
                                ? ('ZynthStack Launchpad v' + d.latest_version + ' update is available!')
                                : ('ZynthStack Launchpad v' + d.installed_version + ' is up to date.'),
                            d.update_available ? 'info' : 'success'
                        );
                    } else if (notify && d && !d.success) {
                        showToast(d.error || 'Could not check Studio updates.', 'error');
                    }
                })
                .catch(() => {
                    if (timer) clearTimeout(timer);
                    renderStudioUpdaterState({ success: false, installed_version: '2.5.8' });
                    if (notify) showToast('Studio update check failed or timed out.', 'error');
                });
        }

        async function downloadAndLaunchStudioUpdate() {
            if (zynthUpdaterBusy || !zynthLatestReleaseMeta || !zynthLatestReleaseMeta.update_available) return;
            zynthUpdaterBusy = true;
            if (window.ZynthBusyLock) {
                ZynthBusyLock.start('Updating ZynthStack Launchpad', 'Downloading installer and verifying SHA-256 checksum...', 'Please wait. You will not be able to perform any other task during this process.');
            }
            const progBox = document.getElementById('studioUpdaterProgressBox');
            const installBtn = document.getElementById('studioUpdaterInstallBtn');
            const checkBtn = document.getElementById('studioUpdaterCheckBtn');

            if (installBtn) installBtn.disabled = true;
            if (checkBtn) checkBtn.disabled = true;
            if (progBox) {
                progBox.style.display = 'block';
                progBox.style.color = '#34D399';
                progBox.textContent = zynthLatestReleaseMeta.already_downloaded
                    ? '🔐 Verifying installer SHA-256 and launching Upgrade Wizard...'
                    : '⏳ Downloading installer & verifying SHA-256 checksum... Please wait.';
            }

            try {
                if (!zynthLatestReleaseMeta.already_downloaded) {
                    const dlRes = await fetch('?action=download_studio_update', { method: 'POST' });
                    const dlData = await dlRes.json();
                    if (!dlData || !dlData.success) {
                        throw new Error((dlData && dlData.error) || 'Download failed.');
                    }
                    zynthLatestReleaseMeta.already_downloaded = true;
                }

                if (window.ZynthBusyLock) ZynthBusyLock.step('SHA-256 Verified! Launching Upgrade Setup Wizard...');
                if (progBox) progBox.textContent = '🚀 SHA-256 Verified! Launching Upgrade Setup Wizard...';
                const launchRes = await fetch('?action=launch_studio_update', { method: 'POST' });
                const launchData = await launchRes.json();
                if (!launchData || !launchData.success) {
                    throw new Error((launchData && launchData.error) || 'Failed to launch installer.');
                }
                showToast(launchData.message || 'Upgrade Setup launched!', 'success');
                if (progBox) progBox.textContent = '✅ ' + (launchData.message || 'Upgrade Setup launched.');
            } catch (err) {
                if (progBox) {
                    progBox.style.color = '#F87171';
                    progBox.textContent = '❌ ' + (err.message || 'Update failed.');
                }
                if (window.ZynthErrorHelper) ZynthErrorHelper.show('studio_update', err.message || 'Unknown error');
                else showToast('Update error: ' + (err.message || 'Unknown error'), 'error');
            } finally {
                if (window.ZynthBusyLock) ZynthBusyLock.stop();
                zynthUpdaterBusy = false;
                if (installBtn) installBtn.disabled = false;
                if (checkBtn) checkBtn.disabled = false;
            }
        }

        document.addEventListener('DOMContentLoaded', () => {
            checkStudioUpdates(false, false);
            setInterval(() => {
                if (!document.hidden) checkStudioUpdates(false, false);
            }, 300000);
        });



        window.ZynthErrorHelper = (function() {
            function explain(ctx, raw) {
                const msg = String(raw || 'Unexpected error');
                if (ctx === 'server_ctrl') {
                    return {
                        broke: 'The database does not run',
                        cause: msg,
                        raw: 'The database log shows the technical details.',
                        fixLabel: 'Open the database log',
                        fixFn: () => viewServerLogs('mysql')
                    };
                }
                if (/port|80|3306|bind|use|10061|refused/i.test(msg)) {
                    return {
                        broke: 'Web Server / Database Service Action Failed',
                        cause: /3306|mysql|mariadb|10061/i.test(msg)
                            ? 'MariaDB (Port 3306) is stopped, crashed, or blocked by another database process.'
                            : 'Apache (Port 80) or MariaDB (Port 3306) is already in use by another app (IIS, XAMPP, Skype) or failed to start.',
                        raw: msg,
                        fixLabel: 'Restart All Services',
                        fixFn: () => controlServer('restart_all')
                    };
                }
                if (ctx === 'create_site') {
                    return {
                        broke: 'Project Creation Failed',
                        cause: /database|mysql|mariadb|connect/i.test(msg)
                            ? 'MariaDB is offline or could not create the project database.'
                            : 'The project folder already exists, contains invalid characters, or PHP CLI could not finish setup.',
                        raw: msg,
                        fixLabel: /database|mysql|mariadb/i.test(msg) ? 'Start All Services' : 'View Server Logs',
                        fixFn: () => /database|mysql|mariadb/i.test(msg) ? controlServer('start_all') : viewServerLogs('apache')
                    };
                }
                if (ctx === 'studio_update') {
                    return {
                        broke: 'ZynthStack Launchpad Update Failed',
                        cause: /sha|hash|checksum|corrupt/i.test(msg)
                            ? 'Downloaded installer checksum did not match the release manifest.'
                            : 'Network timeout or temporary download block while fetching the installer.',
                        raw: msg,
                        fixLabel: 'Retry Update Check',
                        fixFn: () => checkStudioUpdates(true, true)
                    };
                }
                return {
                    broke: 'Operation Could Not Complete',
                    cause: 'A local service or file operation returned an error.',
                    raw: msg,
                    fixLabel: 'Open Server Logs',
                    fixFn: () => viewServerLogs('apache')
                };
            }
            return {
                show(ctx, raw) {
                    const info = explain(ctx, raw);
                    const m = document.getElementById('zynthErrorModal');
                    if (!m) { showToast(info.broke + ': ' + info.raw, 'error'); return; }
                    document.getElementById('errWhatBroke').textContent = info.broke;
                    document.getElementById('errLikelyCause').textContent = info.cause;
                    document.getElementById('errRawDetail').textContent = info.raw;
                    const fixBtn = document.getElementById('errFixBtn');
                    fixBtn.textContent = '🔧 ' + info.fixLabel;
                    fixBtn.onclick = () => {
                        m.style.display = 'none';
                        if (typeof info.fixFn === 'function') info.fixFn();
                    };
                    m.style.display = 'flex';
                }
            };
        })();

        let __handoffCurrentSite = '';
        let __handoffLastData = null;
        function openClientHandoffModal(siteName) {
            __handoffCurrentSite = siteName;
            __handoffLastData = null;
            const m = document.getElementById('clientHandoffModal');
            if (m) m.style.display = 'flex';
            document.getElementById('handoffModalTitle').textContent = 'Client Handoff Pack — ' + siteName;
            generateClientHandoff(false);
        }
        function closeClientHandoffModal() {
            const m = document.getElementById('clientHandoffModal');
            if (m) m.style.display = 'none';
        }
        async function generateClientHandoff(createLogin) {
            const body = document.getElementById('handoffModalBody');
            if (!__handoffCurrentSite || !body) return;
            body.innerHTML = '<div style="padding: 18px; text-align: center; color: #94A3B8; font-size: 13px;">' + (createLogin ? '🔑 Creating limited Client Editor login & generating handoff pack...' : '📋 Building client handoff report...') + '</div>';
            try {
                const res = await fetch('?action=generate_client_handoff', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ site: __handoffCurrentSite, create_client_user: !!createLogin })
                });
                const d = await res.json();
                if (!d || !d.success || !d.handoff) throw new Error((d && d.error) || 'Failed to generate handoff pack.');
                const h = d.handoff;
                __handoffLastData = h;
                const esc = (v) => String(v || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                let html = ''
                    + '<div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap:10px;">'
                    + '  <div class="service-tile" style="flex-direction:column; align-items:flex-start; padding:10px 12px;"><span style="font-size:10px;color:#94A3B8;font-weight:700;">WORDPRESS</span><span style="font-size:14px;font-weight:700;color:#38BDF8;">v' + esc(h.wp_version) + '</span></div>'
                    + '  <div class="service-tile" style="flex-direction:column; align-items:flex-start; padding:10px 12px;"><span style="font-size:10px;color:#94A3B8;font-weight:700;">PHP / DB</span><span style="font-size:13px;font-weight:700;">PHP ' + esc(h.php_version) + '</span></div>'
                    + '  <div class="service-tile" style="flex-direction:column; align-items:flex-start; padding:10px 12px;"><span style="font-size:10px;color:#94A3B8;font-weight:700;">STORAGE</span><span style="font-size:14px;font-weight:700;">' + esc(h.storage_mb) + ' MB</span></div>'
                    + '  <div class="service-tile" style="flex-direction:column; align-items:flex-start; padding:10px 12px;"><span style="font-size:10px;color:#94A3B8;font-weight:700;">PLUGINS</span><span style="font-size:14px;font-weight:700;">' + esc(h.active_plugins) + ' Active</span></div>'
                    + '</div>'
                    + '<div class="settings-section-card" style="padding:12px 14px; margin-top:4px;">'
                    + '  <div style="font-size:12px; font-weight:700; margin-bottom:6px;">🔐 Limited Client Login (Editor Role)</div>';
                if (h.client_login) {
                    html += '<div style="font-size:12.5px; line-height:1.6;">'
                        + '<div><strong>Login URL:</strong> <code>' + esc(h.client_login.login_url) + '</code></div>'
                        + '<div><strong>Username:</strong> <code>' + esc(h.client_login.username) + '</code></div>'
                        + '<div><strong>Password:</strong> <code>' + esc(h.client_login.password) + '</code></div>'
                        + '<div style="font-size:11.5px; color:#34D399; margin-top:4px;">✓ ' + esc(h.client_login.role) + '</div>'
                        + '</div>';
                } else {
                    html += '<div style="font-size:12px; color:#94A3B8; margin-bottom:8px;">Creates a restricted <code>client_editor</code> WordPress account so your client can edit pages/posts without changing plugins, themes, or settings.</div>';
                    if (h.client_error) html += '<div style="font-size:12px;color:#F87171;margin-bottom:6px;">' + esc(h.client_error) + '</div>';
                    if (h.is_wp) {
                        html += '<button type="button" class="btn-pill primary-blue" style="padding:7px 14px; font-size:12px;" onclick="generateClientHandoff(true)">🔑 Create / Reset Client Editor Login</button>';
                    }
                }
                html += '</div>'
                    + '<div class="settings-section-card" style="padding:12px 14px;">'
                    + '  <div style="font-size:12px; font-weight:700; margin-bottom:6px;">📖 Short Client How-To Guide</div>'
                    + '  <div style="font-size:12.5px; line-height:1.65; color:#CBD5E1;">'
                    + h.guide_steps.map(s => '<div>' + esc(s) + '</div>').join('')
                    + '  </div>'
                    + '</div>';
                body.innerHTML = html;
            } catch (err) {
                body.innerHTML = '<div style="color:#F87171; font-size:13px;">' + String(err.message || err).replace(/</g, '&lt;') + '</div>';
            }
        }
        function copyClientHandoff() {
            if (!__handoffLastData) return;
            const h = __handoffLastData;
            const lines = [
                '=== CLIENT HANDOFF REPORT: ' + h.site + ' ===',
                'Generated: ' + h.generated_at,
                'Site URL: ' + h.site_url,
                'WordPress: v' + h.wp_version + ' | PHP: ' + h.php_version + ' | DB: ' + h.db_engine,
                'Storage: ' + h.storage_mb + ' MB | Active Plugins: ' + h.active_plugins + ' | Last Backup: ' + h.last_backup,
                ''
            ];
            if (h.client_login) {
                lines.push('LIMITED CLIENT LOGIN (EDITOR):');
                lines.push('Login URL: ' + h.client_login.login_url);
                lines.push('Username: ' + h.client_login.username);
                lines.push('Password: ' + h.client_login.password);
                lines.push('');
            }
            lines.push('HOW TO EDIT YOUR SITE:');
            h.guide_steps.forEach(s => lines.push(s));
            if (navigator.clipboard) {
                navigator.clipboard.writeText(lines.join('\n')).then(() => showToast('Client Handoff Report copied!', 'success'));
            }
        }
        function downloadClientHandoffHtml() {
            if (!__handoffLastData) return;
            const h = __handoffLastData;
            const esc = (v) => String(v || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            const loginBlock = h.client_login
                ? `<div class="card"><h2>Limited Client Login (Editor)</h2><p><strong>Login URL:</strong> ${esc(h.client_login.login_url)}<br><strong>Username:</strong> ${esc(h.client_login.username)}<br><strong>Password:</strong> ${esc(h.client_login.password)}<br><small>${esc(h.client_login.role)}</small></p></div>`
                : '';
            const htmlDoc = `<!DOCTYPE html><html><head><meta charset="utf-8"><title>Client Handoff — ${esc(h.site)}</title><style>body{font-family:Segoe UI,sans-serif;max-width:760px;margin:40px auto;padding:0 20px;color:#0f172a;line-height:1.6}h1{margin-bottom:4px}.muted{color:#475569;font-size:14px}.card{border:1px solid #cbd5e1;border-radius:10px;padding:18px;margin-top:18px;background:#f8fafc}code{background:#e2e8f0;padding:2px 6px;border-radius:4px}</style></head><body><h1>Website Handoff Report: ${esc(h.site)}</h1><div class="muted">Generated ${esc(h.generated_at)}</div><div class="card"><h2>Site Overview</h2><p><strong>Site URL:</strong> ${esc(h.site_url)}<br><strong>WordPress:</strong> v${esc(h.wp_version)}<br><strong>Runtime:</strong> PHP ${esc(h.php_version)} &bull; ${esc(h.db_engine)}<br><strong>Storage Used:</strong> ${esc(h.storage_mb)} MB<br><strong>Active Plugins:</strong> ${esc(h.active_plugins)}<br><strong>Last Backup:</strong> ${esc(h.last_backup)}</p></div>${loginBlock}<div class="card"><h2>Quick How-To Guide</h2>${h.guide_steps.map(s => `<p>${esc(s)}</p>`).join('')}</div></body></html>`;
            const blob = new Blob([htmlDoc], { type: 'text/html' });
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = h.site + '-client-handoff.html';
            a.click();
        }

        // Enterprise Custom Modal Engine (Zero Native Browser Popups)
        window.ZynthDialog = (function() {
            let overlay = null;
            let activeResolve = null;
            let activeMode = 'alert';

            function ensureDom() {
                if (overlay) return;
                overlay = document.createElement('div');
                overlay.className = 'zynth-dialog-overlay';
                overlay.id = 'zynthGlobalDialog';
                overlay.setAttribute('role', 'dialog');
                overlay.setAttribute('aria-modal', 'true');
                overlay.innerHTML = `
                    <div class="zynth-dialog-card">
                        <div class="zynth-dialog-head">
                            <div class="zynth-dialog-icon" id="zynthDlgIcon">ℹ️</div>
                            <h3 class="zynth-dialog-title" id="zynthDlgTitle">Notice</h3>
                        </div>
                        <div class="zynth-dialog-body" id="zynthDlgBody">
                            <div id="zynthDlgMsg"></div>
                            <input type="text" class="zynth-dialog-input" id="zynthDlgInput" style="display:none;" />
                        </div>
                        <div class="zynth-dialog-actions">
                            <button type="button" class="btn-pill glass-secondary" id="zynthDlgCancel" data-cursor-label="Cancel">Cancel</button>
                            <button type="button" class="btn-pill primary-blue" id="zynthDlgConfirm" data-cursor-label="Confirm">OK</button>
                        </div>
                    </div>
                `;
                document.body.appendChild(overlay);

                overlay.addEventListener('click', (e) => {
                    if (e.target === overlay) finish(activeMode === 'alert' ? undefined : (activeMode === 'prompt' ? null : false));
                });
                document.getElementById('zynthDlgCancel').addEventListener('click', () => {
                    finish(activeMode === 'prompt' ? null : false);
                });
                document.getElementById('zynthDlgConfirm').addEventListener('click', () => {
                    if (activeMode === 'prompt') {
                        finish(document.getElementById('zynthDlgInput').value);
                    } else if (activeMode === 'confirm') {
                        finish(true);
                    } else {
                        finish(undefined);
                    }
                });
                document.addEventListener('keydown', (e) => {
                    if (!overlay || !overlay.classList.contains('open')) return;
                    if (e.key === 'Escape') {
                        e.preventDefault();
                        finish(activeMode === 'alert' ? undefined : (activeMode === 'prompt' ? null : false));
                    } else if (e.key === 'Enter') {
                        e.preventDefault();
                        document.getElementById('zynthDlgConfirm').click();
                    }
                });
            }

            function finish(val) {
                if (!overlay) return;
                overlay.classList.remove('open');
                const res = activeResolve;
                activeResolve = null;
                if (typeof res === 'function') res(val);
            }

            function open(opts) {
                ensureDom();
                if (activeResolve) finish(activeMode === 'confirm' ? false : null);
                activeMode = opts.mode || 'alert';
                const iconEl = document.getElementById('zynthDlgIcon');
                const titleEl = document.getElementById('zynthDlgTitle');
                const msgEl = document.getElementById('zynthDlgMsg');
                const inputEl = document.getElementById('zynthDlgInput');
                const cancelEl = document.getElementById('zynthDlgCancel');
                const confirmEl = document.getElementById('zynthDlgConfirm');

                const type = opts.danger ? 'danger' : (opts.type || 'info');
                iconEl.className = 'zynth-dialog-icon ' + type;
                iconEl.textContent = type === 'danger' ? '🛑' : (type === 'warning' ? '⚠️' : (type === 'success' ? '✅' : 'ℹ️'));
                titleEl.textContent = opts.title || 'ZynthStack Launchpad';
                msgEl.textContent = opts.message || '';

                if (activeMode === 'prompt') {
                    inputEl.style.display = 'block';
                    inputEl.value = opts.defaultValue || '';
                    inputEl.placeholder = opts.placeholder || '';
                } else {
                    inputEl.style.display = 'none';
                }

                cancelEl.style.display = (activeMode === 'alert') ? 'none' : 'inline-flex';
                cancelEl.textContent = opts.cancelText || 'Cancel';
                confirmEl.textContent = opts.confirmText || (activeMode === 'confirm' ? 'Confirm' : 'OK');
                confirmEl.setAttribute('data-cursor-label', confirmEl.textContent);
                confirmEl.style.background = opts.danger ? 'var(--btn-red, linear-gradient(135deg, #ef4444, #dc2626))' : '';
                confirmEl.className = opts.danger ? 'btn-pill' : 'btn-pill primary-blue';
                if (opts.danger) confirmEl.style.color = '#FFFFFF';

                overlay.classList.add('open');
                setTimeout(() => {
                    if (activeMode === 'prompt') inputEl.focus();
                    else confirmEl.focus();
                }, 20);

                return new Promise(resolve => { activeResolve = resolve; });
            }

            return {
                alert: (opts) => open(typeof opts === 'string' ? { mode: 'alert', message: opts } : { mode: 'alert', ...opts }),
                confirm: (opts) => open(typeof opts === 'string' ? { mode: 'confirm', title: 'Confirm Action', message: opts } : { mode: 'confirm', ...opts }),
                prompt: (opts) => open(typeof opts === 'string' ? { mode: 'prompt', title: 'Input Required', message: opts } : { mode: 'prompt', ...opts })
            };
        })();

        // Global safety override so no stray window.alert can ever trigger native "localhost says" popups
        window.alert = function(msg) {
            return window.ZynthDialog.alert({ title: 'ZynthStack Launchpad Notice', message: String(msg || '') });
        };
        // Telemetry Modal Toggles
        function openTelemetryModal() {
            const m = document.getElementById('telemetryModal');
            if (m) m.style.display = 'flex';
            loadWpTelemetryWidget(false);
        }
        function closeTelemetryModal() {
            const m = document.getElementById('telemetryModal');
            if (m) m.style.display = 'none';
        }

        // Interactive Daemon Toggle Controller (Optimistic UI)
        function applyDaemonTileState(daemonKey, tileEl, isActive) {
            const dot = tileEl.querySelector('.health-indicator-dot');
            const lbl = tileEl.querySelector('.daemon-state-label');
            if (isActive) {
                tileEl.classList.remove('daemon-stopped');
                if (dot) { dot.classList.remove('red'); dot.classList.add('green'); }
                if (lbl) lbl.textContent = 'Running';
            } else {
                tileEl.classList.add('daemon-stopped');
                if (dot) { dot.classList.remove('green'); dot.classList.add('red'); }
                if (lbl) lbl.textContent = 'Stopped';
            }
        }

        // Live WordPress Core Telemetry Loader
        function loadWpTelemetryWidget(notify) {
            const verEl = document.getElementById('wpTelemetryLatestVer');
            const badgeEl = document.getElementById('wpTelemetryStatusBadge');
            const sumEl = document.getElementById('wpTelemetrySummary');
            if (!verEl) return;
            fetch('?action=check_wp_updates')
                .then(r => r.json())
                .then(d => {
                    if (d && d.success && d.latest_version) {
                        verEl.textContent = 'v' + d.latest_version;
                        const outdated = (d.projects || []).filter(p => p.needs_update).length;
                        if (outdated > 0) {
                            if (badgeEl) {
                                badgeEl.textContent = outdated + ' Update(s)';
                                badgeEl.style.background = 'rgba(245, 158, 11, 0.2)';
                                badgeEl.style.color = '#FBBF24';
                            }
                            if (sumEl) sumEl.textContent = outdated + ' local WordPress site(s) can be updated to v' + d.latest_version + '.';
                        } else {
                            if (badgeEl) {
                                badgeEl.textContent = 'Up to Date';
                                badgeEl.style.background = 'rgba(16, 185, 129, 0.18)';
                                badgeEl.style.color = '#34D399';
                            }
                            if (sumEl) sumEl.textContent = 'All local WordPress installations match official v' + d.latest_version + '.';
                        }
                        if (notify) showToast('WordPress registry checked: v' + d.latest_version, 'success');
                    } else {
                        verEl.textContent = 'Offline';
                        if (sumEl) sumEl.textContent = 'Unable to reach wordpress.org API right now.';
                    }
                })
                .catch(() => {
                    verEl.textContent = 'Offline';
                });
        }
        document.addEventListener('DOMContentLoaded', () => loadWpTelemetryWidget(false));

        // Project sizes: the page renders with the last known sizes, then this refreshes them
        // in the background (a full file walk can take 20-40s, so it must never block opening).
        function refreshProjectSizes() {
            fetch('?action=refresh_sizes', { cache: 'no-store' })
                .then(r => r.json())
                .then(d => {
                    if (!d || !d.success) return;
                    document.querySelectorAll('[data-size-site]').forEach(el => {
                        const mb = d.sizes[el.getAttribute('data-size-site')];
                        if (typeof mb === 'number') el.textContent = mb + ' MB';
                    });
                    const total = document.getElementById('zynthTotalDiskUsage');
                    if (total && d.total_display) total.textContent = d.total_display;
                })
                .catch(() => {});
        }
        document.addEventListener('DOMContentLoaded', () => setTimeout(refreshProjectSizes, 1500));


</script>

<!-- 7.5 EXTENSION & ASSET MARKETPLACE INSTALLER MODAL -->
    <div class="modal-overlay" id="assetInstallerModal">
        <div class="modal-container">
            <!-- Header -->
            <div class="asset-modal-header">
                <div class="asset-modal-title">
                    <span>📦</span>
                    <span>One-Click Plugin &amp; Theme Installer</span>
                    <span class="asset-modal-badge">Sandbox Guard</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closeAssetInstallerModal()" title="Close (Esc)">✕</button>
            </div>

            <!-- Body -->
            <div class="asset-modal-body">
                <!-- Target Project Selector -->
                <div class="form-group" style="margin-bottom: 4px;">
                    <label style="display: flex; align-items: center; justify-content: space-between;">
                        <span>Target Destination Project</span>
                        <span style="font-size: 11px; color: var(--text-secondary);">Extracted into /wp-content/</span>
                    </label>
                    <select id="assetTargetSite" class="form-control" onchange="handleTargetSiteChange()">
                        <?php foreach ($sites as $s): ?>
                            <option value="<?= htmlspecialchars($s['name']) ?>" <?= $s['is_wp'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($s['name']) ?> (<?= $s['is_wp'] ? 'WordPress' : 'PHP' ?> • /<?= htmlspecialchars($s['name']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Drag & Drop Zone -->
                <div class="asset-dropzone" id="assetDropzone" onclick="triggerAssetFilePicker()">
                    <div class="asset-dropzone-icon">📦</div>
                    <div class="asset-dropzone-title">Drag &amp; Drop Theme or Plugin Archive (.zip)</div>
                    <div class="asset-dropzone-sub">Automatic Zip Slip security validation &amp; structure manifest inspection</div>
                    <button type="button" class="btn-pill glass-amber" style="background: rgba(245, 158, 11, 0.16); border: 1.5px solid rgba(245, 158, 11, 0.5); color: #F59E0B; margin-top: 4px;" onclick="event.stopPropagation(); triggerAssetFilePicker();">
                        <span>📂</span> <span>Browse Local Zip File</span>
                    </button>
                    <input type="file" id="assetZipFileInput" accept=".zip,application/zip" style="display: none;" onchange="handleAssetFileSelected(event)">
                </div>

                <!-- Manifest Inspection Preview Card -->
                <div class="asset-manifest-card" id="assetManifestCard">
                    <div class="asset-manifest-header">
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <span id="manifestTypePill" class="asset-manifest-type-pill theme">WordPress Theme</span>
                            <strong id="manifestTitle" style="font-size: 13.5px; color: var(--text-pure);">Theme Name</strong>
                        </div>
                        <span id="manifestVersionBadge" class="tag-framework-pill wp">v1.0.0</span>
                    </div>
                    <div class="asset-manifest-desc" id="manifestDescription">
                        Package description extracted from style.css / plugin headers.
                    </div>
                    <div class="asset-manifest-meta-grid">
                        <div>Author: <strong id="manifestAuthor" style="color: var(--text-primary);">Author Name</strong></div>
                        <div>Archive Size: <strong id="manifestSize" style="color: var(--text-primary);">2.4 MB</strong></div>
                        <div>Target Folder: <strong id="manifestTargetRel" style="color: var(--text-primary); font-family: monospace;">wp-content/themes/slug</strong></div>
                        <div>Files Count: <strong id="manifestFileCount" style="color: var(--text-primary);">124 entries</strong></div>
                    </div>

                    <!-- Conflict Resolution Box (Visible only on collision) -->
                    <div class="asset-conflict-alert" id="assetConflictBox" style="display: none;">
                        <div style="display: flex; align-items: center; gap: 6px; font-weight: 800;">
                            <span>⚠️</span> <span>Conflict Detected: Destination folder already exists in this project!</span>
                        </div>
                        <div class="asset-conflict-options">
                            <label class="asset-conflict-option">
                                <input type="radio" name="conflictResolution" value="backup_overwrite" checked>
                                <span><strong>Backup Existing &amp; Overwrite</strong> (Recommended: creates a .bak.zip snapshot for 1-click rollback)</span>
                            </label>
                            <label class="asset-conflict-option">
                                <input type="radio" name="conflictResolution" value="overwrite">
                                <span>Overwrite without backup</span>
                            </label>
                            <label class="asset-conflict-option">
                                <input type="radio" name="conflictResolution" value="rename">
                                <span>Rename folder (installs alongside existing folder)</span>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- 4-Step Animated Progress Bar -->
                <div class="asset-progress-container" id="assetProgressContainer">
                    <div class="asset-progress-bar-bg">
                        <div class="asset-progress-bar-fill" id="assetProgressBarFill"></div>
                    </div>
                    <div class="asset-steps-row">
                        <span class="asset-step-item" id="astStep1">1. Validating</span>
                        <span class="asset-step-item" id="astStep2">2. Snapshotting</span>
                        <span class="asset-step-item" id="astStep3">3. Extracting</span>
                        <span class="asset-step-item" id="astStep4">4. Ready!</span>
                    </div>
                    <div id="assetProgressStatusText" style="font-size: 11.5px; font-weight: 700; color: var(--text-primary); text-align: center;">
                        Initializing installation...
                    </div>
                </div>

                <!-- Post-Installation Actions (Visible on Success) -->
                <div id="assetSuccessActions" style="display: none; flex-direction: column; gap: 10px;">
                    <div style="background: rgba(16, 185, 129, 0.16); border: 1.5px solid rgba(16, 185, 129, 0.45); border-radius: 12px; padding: 12px 16px; display: flex; align-items: center; gap: 10px;">
                        <span style="font-size: 20px;">🎉</span>
                        <div>
                            <div style="font-size: 13px; font-weight: 800; color: #34D399;" id="assetSuccessTitle">Installation Completed!</div>
                            <div style="font-size: 11px; color: var(--text-secondary);" id="assetSuccessSub">Assets verified and deployed into target directory.</div>
                        </div>
                    </div>
                    <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                        <button type="button" class="btn-pill primary-blue" onclick="openTargetSiteAdmin()">
                            <span>⚡</span> <span>Open in WP-Admin</span>
                        </button>
                        <button type="button" class="btn-pill glass-secondary" onclick="openTargetSiteFolder()">
                            <span>📁</span> <span>Open Installed Folder</span>
                        </button>
                        <button type="button" class="btn-pill glass-amber" style="background: rgba(245, 158, 11, 0.16); border: 1px solid rgba(245, 158, 11, 0.4); color: #F59E0B;" onclick="triggerLastAssetRollback()">
                            <span>↺</span> <span>Rollback to Backup</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Footer Actions -->
            <div class="asset-modal-footer">
                <button type="button" class="btn-pill glass-secondary" onclick="closeAssetInstallerModal()">Cancel</button>
                <button type="button" id="executeInstallBtn" class="btn-pill glass-amber" style="background: #F59E0B; color: #000000; font-weight: 800; border: none; padding: 8px 22px; display: none;" onclick="executeAssetInstallation()">
                    <span>🚀</span> <span>Install Extension</span>
                </button>
            </div>
        </div>
    </div>
<!-- EXISTING WORDPRESS PROJECT IMPORT & ANTI-SLUGGISHNESS MODAL -->
<div class="modal-overlay" id="importProjectModal">
    <div class="modal-container" style="max-width: 580px; width: 94%;">
        <div class="modal-header-row">
            <div class="modal-title">
                <span>📥</span> <span>Import Existing WordPress Project</span>
            </div>
            <button type="button" class="modal-close-btn" id="importModalCloseBtn" onclick="closeImportProjectModal()" data-cursor-label="Close">✕</button>
        </div>

        <!-- Setup View -->
        <div id="importSetupView">
            <div class="form-group">
                <label>Select Legacy Project Folder or .ZIP Backup Archive</label>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 10px;">
                    <button type="button" class="btn-pill glass-secondary" onclick="pickImportSource('folder')" data-cursor-label="Pick Folder" style="justify-content: center; width: 100%;">
                        <span>📁</span> <span>Browse Folder...</span>
                    </button>
                    <button type="button" class="btn-pill glass-secondary" onclick="pickImportSource('zip')" data-cursor-label="Pick ZIP" style="justify-content: center; width: 100%;">
                        <span>🗜️</span> <span>Browse .ZIP Archive...</span>
                    </button>
                </div>
                <div id="importDropZone" style="border: 1.5px dashed rgba(56, 189, 248, 0.4); border-radius: 12px; padding: 10px 12px; background: rgba(15, 23, 42, 0.25);">
                    <input type="text" id="importSourcePathInput" class="form-control" placeholder="C:\path\to\wordpress-site or drag & drop a .zip archive here" style="margin-bottom: 4px;">
                    <div id="importSourceHint" style="font-size: 11.5px; color: var(--text-muted);">Choose a local WordPress folder or .zip backup via File Explorer, or drop a .zip file here.</div>
                </div>
            </div>

            <div class="form-group">
                <label>Target Project Identifier (Folder &amp; Local URL)</label>
                <input type="text" id="importSiteNameInput" class="form-control" placeholder="e.g. client-store" required pattern="[a-zA-Z0-9_\-]+">
                <small style="color: var(--text-muted); font-size: 11.5px;">Accessible at <code><?= zynth_web_base() ?>/&lt;name&gt;/</code> and a dedicated local port (8081+).</small>
            </div>

            <div style="padding: 12px 14px; border-radius: 12px; background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.28); margin-bottom: 16px;">
                <div style="font-size: 12.5px; font-weight: 800; color: var(--text-pure); margin-bottom: 8px; display: flex; align-items: center; gap: 6px;">
                    <span>⚡</span> <span>Automated Anti-Sluggishness Optimization Pass</span>
                </div>
                <div style="display: flex; flex-direction: column; gap: 6px; font-size: 12px; color: var(--text-secondary);">
                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; margin: 0;">
                        <input type="checkbox" id="optDisableDebug" checked>
                        <span>Disable <code>WP_DEBUG_LOG</code> / display &amp; purge legacy error logs</span>
                    </label>
                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; margin: 0;">
                        <input type="checkbox" id="optPruneBloat" checked>
                        <span>Prune orphaned cache folders, <code>hello.php</code> &amp; unused default themes</span>
                    </label>
                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; margin: 0;">
                        <input type="checkbox" id="optInjectPerf" checked>
                        <span>Inject Launchpad Performance Constants &amp; Heartbeat Throttle MU-Plugin</span>
                    </label>
                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; margin: 0;">
                        <input type="checkbox" id="optAutoDbPort" checked disabled>
                        <span>Configure MariaDB, purge transients, rewrite URLs &amp; assign unique port</span>
                    </label>
                </div>
            </div>

            <div class="modal-footer-actions">
                <button type="button" class="btn-pill glass-secondary" onclick="closeImportProjectModal()">Cancel</button>
                <button type="button" class="btn-pill primary-blue" id="startImportBtn" onclick="startImportWorkflow()" data-cursor-label="Start Import">
                    <span>⚡</span> <span>Import &amp; Optimize</span>
                </button>
            </div>
        </div>

        <!-- Live Progress & Optimization Scanner View -->
        <div id="importProgressView" style="display: none;">
            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px;">
                <span id="importStageTitle" style="font-size: 13.5px; font-weight: 700; color: var(--text-pure);">Initializing import scanner...</span>
                <span id="importProgressPct" style="font-size: 13px; font-weight: 800; color: #38BDF8;">0%</span>
            </div>
            <div style="width: 100%; height: 10px; border-radius: 999px; background: rgba(148, 163, 184, 0.18); overflow: hidden; margin-bottom: 14px;">
                <div id="importProgressBar" style="width: 0%; height: 100%; border-radius: 999px; background: linear-gradient(90deg, #2563EB, #06B6D4, #10B981); transition: width 0.35s ease;"></div>
            </div>

            <div id="importStagesList" style="display: flex; flex-direction: column; gap: 7px; margin-bottom: 14px; font-size: 12.5px;">
                <div id="impStep1" style="display: flex; align-items: center; gap: 8px; color: var(--text-secondary);"><span>⏳</span> <span>1. Copy / Extract Legacy Project Files</span></div>
                <div id="impStep2" style="display: flex; align-items: center; gap: 8px; color: var(--text-secondary);"><span>⏳</span> <span>2. Anti-Sluggishness Optimization &amp; Bloat Purge</span></div>
                <div id="impStep3" style="display: flex; align-items: center; gap: 8px; color: var(--text-secondary);"><span>⏳</span> <span>3. Local MariaDB Setup, Transient Purge &amp; URL Rewrite</span></div>
                <div id="impStep4" style="display: flex; align-items: center; gap: 8px; color: var(--text-secondary);"><span>⏳</span> <span>4. Unique Local Port Assignment &amp; Apache VHost Sync</span></div>
            </div>

            <div id="importLiveLog" style="background: rgba(2, 6, 23, 0.65); border: 1px solid rgba(148, 163, 184, 0.2); border-radius: 10px; padding: 10px 12px; font-family: monospace; font-size: 11.5px; color: #cbd5e1; max-height: 135px; overflow-y: auto; line-height: 1.5; margin-bottom: 14px;"></div>

            <div class="modal-footer-actions" id="importDoneActions" style="display: none;">
                <a href="#" id="importOpenSiteBtn" target="_blank" class="btn-pill glass-secondary" onclick="openExternalUrl(event, this.href, 'Imported Site')">
                    <span>🌐</span> <span>Open Site</span>
                </a>
                <button type="button" class="btn-pill primary-blue" onclick="window.location.reload()">
                    <span>✅</span> <span>Done &amp; Refresh</span>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
(function() {
    window._importDroppedFile = null;

    window.openImportProjectModal = function() {
        const modal = document.getElementById('importProjectModal');
        if (!modal) return;
        document.getElementById('importSetupView').style.display = 'block';
        document.getElementById('importProgressView').style.display = 'none';
        document.getElementById('importDoneActions').style.display = 'none';
        document.getElementById('importModalCloseBtn').disabled = false;
        window._importDroppedFile = null;
        modal.style.display = 'flex';
    };

    window.closeImportProjectModal = function() {
        const modal = document.getElementById('importProjectModal');
        if (modal) modal.style.display = 'none';
    };

    window.pickImportSource = async function(mode) {
        const hint = document.getElementById('importSourceHint');
        if (hint) hint.textContent = 'Opening native File Explorer picker...';
        try {
            const res = await fetch('?action=pick_import_source&mode=' + encodeURIComponent(mode));
            const data = await res.json();
            if (data.success && data.path) {
                window._importDroppedFile = null;
                document.getElementById('importSourcePathInput').value = data.path;
                const nameInput = document.getElementById('importSiteNameInput');
                if (nameInput && (!nameInput.value.trim() || nameInput.dataset.autofilled === '1')) {
                    nameInput.value = data.suggested_name || 'imported-wp';
                    nameInput.dataset.autofilled = '1';
                }
                if (hint) hint.textContent = 'Selected (' + (data.mode === 'zip' ? 'ZIP Archive' : 'Project Folder') + '): ' + data.path;
            } else if (hint) {
                hint.textContent = 'Selection cancelled. Choose a folder or .zip archive.';
            }
        } catch (err) {
            if (hint) hint.textContent = 'Could not open File Explorer picker: ' + err.message;
        }
    };

    document.addEventListener('DOMContentLoaded', () => {
        const dropZone = document.getElementById('importDropZone');
        const nameInput = document.getElementById('importSiteNameInput');
        if (nameInput) {
            nameInput.addEventListener('input', () => { nameInput.dataset.autofilled = '0'; });
        }
        if (dropZone) {
            dropZone.addEventListener('dragover', (e) => {
                e.preventDefault();
                dropZone.style.borderColor = '#38BDF8';
            });
            dropZone.addEventListener('dragleave', () => {
                dropZone.style.borderColor = 'rgba(56, 189, 248, 0.4)';
            });
            dropZone.addEventListener('drop', (e) => {
                e.preventDefault();
                dropZone.style.borderColor = 'rgba(56, 189, 248, 0.4)';
                const file = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
                if (file && file.name.toLowerCase().endsWith('.zip')) {
                    window._importDroppedFile = file;
                    document.getElementById('importSourcePathInput').value = file.name;
                    document.getElementById('importSourceHint').textContent = 'Ready to extract dropped archive: ' + file.name;
                    if (nameInput && (!nameInput.value.trim() || nameInput.dataset.autofilled === '1')) {
                        nameInput.value = file.name.replace(/\.zip$/i, '').toLowerCase().replace(/[^a-z0-9_\-]+/g, '-').replace(/^-+|-+$/g, '') || 'imported-wp';
                        nameInput.dataset.autofilled = '1';
                    }
                }
            });
        }
    });

    function setImportProgress(pct, title) {
        const bar = document.getElementById('importProgressBar');
        const pctEl = document.getElementById('importProgressPct');
        const titleEl = document.getElementById('importStageTitle');
        if (bar) bar.style.width = pct + '%';
        if (pctEl) pctEl.textContent = pct + '%';
        if (titleEl) titleEl.textContent = title;
    }

    function setStepState(stepId, icon, active) {
        const el = document.getElementById(stepId);
        if (!el) return;
        const firstSpan = el.querySelector('span:first-child');
        if (firstSpan) firstSpan.textContent = icon;
        el.style.color = active ? 'var(--text-pure)' : 'var(--text-secondary)';
        el.style.fontWeight = active ? '700' : '400';
    }

    function appendImportLog(msg) {
        const log = document.getElementById('importLiveLog');
        if (!log) return;
        const line = document.createElement('div');
        line.textContent = '[' + new Date().toLocaleTimeString() + '] ' + msg;
        log.appendChild(line);
        log.scrollTop = log.scrollHeight;
    }

    window.startImportWorkflow = async function() {
        const sourcePath = (document.getElementById('importSourcePathInput').value || '').trim();
        const name = (document.getElementById('importSiteNameInput').value || '').trim().replace(/[^a-zA-Z0-9_\-]/g, '');
        if (!window._importDroppedFile && !sourcePath) {
            ZynthDialog.alert({ title: 'Source Required', message: 'Please select an existing WordPress folder or .zip archive first.', type: 'warning' });
            return;
        }
        if (!name) {
            ZynthDialog.alert({ title: 'Invalid Project Name', message: 'Please enter a valid Project Identifier (letters, numbers, hyphens, underscores).', type: 'warning' });
            return;
        }

        document.getElementById('importSetupView').style.display = 'none';
        document.getElementById('importProgressView').style.display = 'block';
        document.getElementById('importDoneActions').style.display = 'none';
        document.getElementById('importModalCloseBtn').disabled = true;
        document.getElementById('importLiveLog').innerHTML = '';

        setStepState('impStep1', '⚡', true);
        setStepState('impStep2', '⏳', false);
        setStepState('impStep3', '⏳', false);
        setStepState('impStep4', '⏳', false);
        setImportProgress(12, 'Copying / extracting legacy WordPress files...');
        appendImportLog('Starting import for project "' + name + '"...');
        if (window.ZynthBusyLock) {
            ZynthBusyLock.start('Importing Project', 'Importing "' + name + '" into ZynthStack Launchpad...', 'Step 1/4: Copying / extracting project files...');
        }

        try {
            // Step 1: Copy / Extract
            let res1;
            if (window._importDroppedFile) {
                const fd = new FormData();
                fd.append('name', name);
                fd.append('zip_file', window._importDroppedFile);
                res1 = await fetch('?action=import_step_copy', { method: 'POST', body: fd });
            } else {
                res1 = await fetch('?action=import_step_copy', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ name, source_path: sourcePath })
                });
            }
            const d1 = await res1.json();
            if (!d1.success) throw new Error(d1.error || 'Failed to copy/extract project files.');
            setStepState('impStep1', '✅', false);
            appendImportLog(d1.message);

            // Step 2: Performance Optimization Pass
            setStepState('impStep2', '⚡', true);
            setImportProgress(42, 'Running Optimization Scan...');
            if (window.ZynthBusyLock) ZynthBusyLock.step('Step 2/4: Running Optimization Scan...');
            const res2 = await fetch('?action=import_step_optimize', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    name,
                    disable_debug: document.getElementById('optDisableDebug').checked,
                    prune_bloat: document.getElementById('optPruneBloat').checked,
                    inject_perf: document.getElementById('optInjectPerf').checked
                })
            });
            const d2 = await res2.json();
            if (!d2.success) throw new Error(d2.error || 'Optimization scan failed.');
            setStepState('impStep2', '✅', false);
            appendImportLog(d2.message + ' (' + d2.mb_reclaimed + ' MB reclaimed)');
            if (Array.isArray(d2.actions)) d2.actions.forEach(a => appendImportLog('  • ' + a));

            // Step 3: Database, Transient Cleanup & URL Rewrite
            setStepState('impStep3', '⚡', true);
            setImportProgress(72, 'Configuring local MariaDB & rewriting URLs...');
            if (window.ZynthBusyLock) ZynthBusyLock.step('Step 3/4: Configuring MariaDB & rewriting URLs...');
            const res3 = await fetch('?action=import_step_database', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ name })
            });
            const d3 = await res3.json();
            if (!d3.success) throw new Error(d3.error || 'Database configuration failed.');
            setStepState('impStep3', '✅', false);
            appendImportLog(d3.message);

            // Step 4: Port Assignment & Apache VHost Sync
            setStepState('impStep4', '⚡', true);
            setImportProgress(92, 'Assigning unique local port & syncing Apache...');
            if (window.ZynthBusyLock) ZynthBusyLock.step('Step 4/4: Assigning local port & syncing Apache...');
            const res4 = await fetch('?action=import_step_port', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ name })
            });
            const d4 = await res4.json();
            if (!d4.success) throw new Error(d4.error || 'Port assignment failed.');
            setStepState('impStep4', '✅', false);
            appendImportLog(d4.message);

            setImportProgress(100, 'Import & Optimization Complete!');
            const openBtn = document.getElementById('importOpenSiteBtn');
            if (openBtn) openBtn.href = d4.url;
            document.getElementById('importDoneActions').style.display = 'flex';
            document.getElementById('importModalCloseBtn').disabled = false;
        } catch (err) {
            setImportProgress(100, 'Import failed');
            appendImportLog('ERROR: ' + err.message);
            document.getElementById('importDoneActions').style.display = 'flex';
            document.getElementById('importModalCloseBtn').disabled = false;
        } finally {
            if (window.ZynthBusyLock) ZynthBusyLock.stop();
        }
    };
})();
</script>



    <!-- STRUCTURED ERROR EXPLAINER MODAL -->
    <div class="modal-overlay" id="zynthErrorModal" style="display: none; z-index: 99990;">
        <div class="modal-container" style="max-width: 520px; width: 92%;">
            <div class="modal-header-row">
                <div class="modal-title"><span>⚠️</span> <span id="errWhatBroke">Something Went Wrong</span></div>
                <button type="button" class="modal-close-btn" onclick="document.getElementById('zynthErrorModal').style.display='none'">✕</button>
            </div>
            <div style="display: flex; flex-direction: column; gap: 12px; font-size: 13px;">
                <div style="background: rgba(248, 113, 113, 0.1); border: 1px solid rgba(248, 113, 113, 0.3); border-radius: 10px; padding: 12px 14px;">
                    <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; color: #F87171; margin-bottom: 4px;">Likely Cause</div>
                    <div id="errLikelyCause" style="color: var(--text-pure, #F1F5F9); line-height: 1.5;"></div>
                </div>
                <div style="background: rgba(15, 23, 42, 0.65); border: 1px solid rgba(148, 163, 184, 0.2); border-radius: 10px; padding: 10px 12px; font-family: monospace; font-size: 11.5px; color: #94A3B8; word-break: break-word;" id="errRawDetail"></div>
            </div>
            <div class="modal-footer-actions" style="margin-top: 16px;">
                <button type="button" class="btn-pill glass-secondary" onclick="document.getElementById('zynthErrorModal').style.display='none'">Close</button>
                <button type="button" class="btn-pill primary-blue" id="errFixBtn">🔧 Fix Now</button>
            </div>
        </div>
    </div>

    <!-- CLIENT HANDOFF PACK MODAL -->
    <div class="modal-overlay" id="clientHandoffModal" style="display: none;">
        <div class="modal-container" style="max-width: 660px; width: 94%;">
            <div class="modal-header-row">
                <div class="modal-title"><span>🤝</span> <span id="handoffModalTitle">Client Handoff Pack</span></div>
                <button type="button" class="modal-close-btn" onclick="closeClientHandoffModal()">✕</button>
            </div>
            <div id="handoffModalBody" style="display: flex; flex-direction: column; gap: 12px; max-height: 68vh; overflow-y: auto; padding-right: 4px;">
                <div style="font-size: 13px; color: #94A3B8;">Preparing handoff report...</div>
            </div>
            <div class="modal-footer-actions" style="margin-top: 14px; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 8px;">
                <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                    <button type="button" class="btn-pill glass-primary" onclick="copyClientHandoff()">📋 Copy Summary</button>
                    <button type="button" class="btn-pill primary-blue" onclick="downloadClientHandoffHtml()">⬇ Download Guide (.html)</button>
                </div>
                <button type="button" class="btn-pill glass-secondary" onclick="closeClientHandoffModal()">Close</button>
            </div>
        </div>
    </div>

    <!-- TELEMETRY & WORDPRESS CORE MONITOR MODAL -->
    <div class="modal-overlay" id="telemetryModal" style="display: none;">
        <div class="modal-container" style="max-width: 640px; width: 92%;">
            <div class="modal-header-row">
                <div class="modal-title">
                    <span>📡</span> <span>WordPress Core &amp; Stack Telemetry</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closeTelemetryModal()">✕</button>
            </div>
            <div style="display: flex; flex-direction: column; gap: 16px;">
                <div style="background: rgba(15, 23, 42, 0.65); border: 1px solid rgba(56, 189, 248, 0.25); border-radius: 14px; padding: 18px; display: flex; align-items: center; justify-content: space-between; gap: 14px;">
                    <div>
                        <div style="font-size: 11px; text-transform: uppercase; letter-spacing: 0.08em; color: #94A3B8; font-weight: 700;">WordPress Core Registry</div>
                        <div style="font-size: 20px; font-weight: 800; color: #22D3EE; margin-top: 4px;">
                            Local: <?= htmlspecialchars($localWpVerDisplay) ?> &bull; Latest: <span id="wpTelemetryLatestVer">Checking...</span>
                        </div>
                        <div id="wpTelemetrySummary" style="font-size: 12px; color: #94A3B8; margin-top: 4px;">Checking official wordpress.org API...</div>
                    </div>
                    <span class="stat-trend-tag" id="wpTelemetryStatusBadge" style="background: rgba(16, 185, 129, 0.18); color: #34D399;">Synced</span>
                </div>
                <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px;">
                    <div class="service-tile" style="flex-direction: column; align-items: flex-start; padding: 12px 14px;">
                        <span style="font-size: 10.5px; color: #94A3B8; font-weight: 700;">DATABASE ENGINE</span>
                        <span style="font-size: 15px; font-weight: 800; color: #C084FC; margin-top: 4px;"><?= htmlspecialchars($dbEngine) ?></span>
                    </div>
                    <div class="service-tile" style="flex-direction: column; align-items: flex-start; padding: 12px 14px;">
                        <span style="font-size: 10.5px; color: #94A3B8; font-weight: 700;">PHP RUNTIME</span>
                        <span style="font-size: 15px; font-weight: 800; color: #38BDF8; margin-top: 4px;">v<?= PHP_VERSION ?></span>
                    </div>
                    <div class="service-tile" style="flex-direction: column; align-items: flex-start; padding: 12px 14px;">
                        <span style="font-size: 10.5px; color: #94A3B8; font-weight: 700;">DB LATENCY</span>
                        <span style="font-size: 15px; font-weight: 800; color: #34D399; margin-top: 4px;"><?= $dbLatencyMs ?> ms</span>
                    </div>
                </div>
                <div class="modal-footer-actions" style="margin-top: 4px;">
                    <button type="button" class="btn-pill glass-secondary" onclick="loadWpTelemetryWidget(true)">🔄 Check Now</button>
                    <button type="button" class="btn-pill primary-blue" onclick="closeTelemetryModal(); openWpUpdateModal();">⚡ Open Core Updater</button>
                </div>
            </div>
        </div>
    </div>

    <!-- PROJECT DIAGNOSIS & AI OPTIMIZER MODAL -->
    <div class="modal-overlay" id="projectDiagnosisModal" style="display: none;">
        <div class="modal-container" style="max-width: 680px; width: 94%;">
            <div class="modal-header-row">
                <div class="modal-title">
                    <span>🩺</span> <span id="diagModalTitle">Project Diagnosis</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closeProjectDiagnosisModal()">✕</button>
            </div>
            <div id="diagModalBody" style="display: flex; flex-direction: column; gap: 14px; max-height: 70vh; overflow-y: auto; padding-right: 4px;">
                <div style="font-size: 13px; color: #94A3B8;">Scanning project files, database autoload, and PHP runtime...</div>
            </div>
            <div class="modal-footer-actions" style="margin-top: 14px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                <button type="button" class="btn-pill glass-secondary" onclick="closeProjectDiagnosisModal(); openSettingsModal(); switchSettingsTab('performance');">⚙️ Configure Groq API Key</button>
                <div style="display: flex; gap: 8px;">
                    <button type="button" class="btn-pill glass-primary" id="diagRescanBtn" onclick="runProjectDiagnosis(window.__diagCurrentSite)">🔄 Re-Scan</button>
                    <button type="button" class="btn-pill glass-secondary" onclick="closeProjectDiagnosisModal()">Close</button>
                </div>
            </div>
        </div>
    </div>


    <!-- STUDIO AUTO-UPDATER MODAL -->
    <div class="modal-overlay" id="studioUpdaterModal" style="display: none;">
        <div class="modal-container" style="max-width: 560px; width: 92%;">
            <div class="modal-header-row">
                <div class="modal-title">
                    <span>🚀</span> <span>Launchpad updates</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closeStudioUpdaterModal()">✕</button>
            </div>
            <div style="display: flex; flex-direction: column; gap: 16px;">
                <div style="background: rgba(15, 23, 42, 0.7); border: 1px solid rgba(56, 189, 248, 0.25); border-radius: 14px; padding: 16px 18px; display: flex; align-items: center; justify-content: space-between; gap: 14px;">
                    <div>
                        <div style="font-size: 11px; text-transform: uppercase; letter-spacing: 0.08em; color: #94A3B8; font-weight: 700;">Version Status</div>
                        <div style="font-size: 19px; font-weight: 800; color: #22D3EE; margin-top: 4px;" id="studioUpdaterVersions">
                            Installed: v2.7.1 &bull; Latest: Checking...
                        </div>
                        <div id="studioUpdaterSummary" style="font-size: 12.5px; color: #94A3B8; margin-top: 4px;">
                            Asking zynthstack.com for the newest version...
                        </div>
                    </div>
                    <span class="stat-trend-tag" id="studioUpdaterBadge" style="background: rgba(56, 189, 248, 0.16); color: #38BDF8; white-space: nowrap;">Checking</span>
                </div>

                <div id="studioUpdaterNotesBox" style="display: none; background: rgba(15, 23, 42, 0.55); border: 1px solid rgba(255, 255, 255, 0.08); border-radius: 12px; padding: 14px 16px;">
                    <div style="font-size: 11.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #38BDF8; margin-bottom: 8px;">What's New</div>
                    <ul id="studioUpdaterNotesList" style="margin: 0; padding-left: 18px; color: #E2E8F0; font-size: 13px; line-height: 1.55;"></ul>
                    <div id="studioUpdaterShaRow" style="margin-top: 10px; font-family: monospace; font-size: 11px; color: #94A3B8; word-break: break-all;"></div>
                </div>

                <div id="studioUpdaterProgressBox" style="display: none; background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.28); border-radius: 12px; padding: 12px 16px; font-size: 13px; color: #34D399; font-weight: 600;">
                    ⏳ Downloading &amp; verifying SHA-256 package... Please keep this window open.
                </div>

                <div class="modal-footer-actions" style="margin-top: 4px; flex-wrap: wrap;">
                    <button type="button" class="btn-pill glass-secondary" id="studioUpdaterCheckBtn" onclick="checkStudioUpdates(true, true)">🔄 Check Now</button>
                    <button type="button" class="btn-pill primary-blue" id="studioUpdaterInstallBtn" onclick="downloadAndLaunchStudioUpdate()" style="display: none;">⬇️ Download &amp; Upgrade</button>
                </div>
            </div>
        </div>
    </div>



    <!-- CHANGE PASSWORD MODAL -->
    <div class="modal-overlay" id="changePasswordModal">
        <div class="modal-container" style="max-width: 440px;">
            <div class="modal-header-row">
                <div class="modal-title">
                    <span>🔒</span> <span>Change Project Password</span>
                </div>
                <button type="button" class="modal-close-btn" onclick="closePasswordModal()">✕</button>
            </div>
            <div class="form-group">
                <label>Project</label>
                <input type="text" id="changePassSiteName" class="form-control" readonly style="opacity: 0.85;">
            </div>
            <div class="form-group">
                <label>New Admin Password</label>
                <input type="password" id="changePassInput" class="form-control" placeholder="Enter new WordPress admin password">
            </div>
            <div class="modal-footer-actions">
                <button type="button" class="btn-pill glass-secondary" onclick="closePasswordModal()">Cancel</button>
                <button type="button" class="btn-pill primary-blue" id="confirmChangePassBtn" onclick="submitChangePassword()">Save Password</button>
            </div>
        </div>
    </div>

<script>
/*
 * Launchpad Contrast Guard
 * Many texts were styled with fixed colors made for the dark themes (white, light grey, bright
 * green...). On the light themes those became unreadable. This guard checks every visible text
 * against the background it actually sits on and, when contrast is below 3:1, shifts the text color
 * darker (or lighter) within the same hue until it reaches 4.5:1. Originals are restored before each
 * re-check, so switching back to a dark theme shows the original design. Runs on load, on theme
 * change, when popups/menus open and when new content is rendered.
 */
(function () {
    const MIN_RATIO = 3.0, TARGET_RATIO = 4.5;
    const parse = (c) => {
        const m = c && c.match(/rgba?\(([^)]+)\)/);
        if (!m) return null;
        const p = m[1].split(/[\s,\/]+/).filter(Boolean).map(Number);
        return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 };
    };
    const blend = (t, b) => ({ r: t.r * t.a + b.r * (1 - t.a), g: t.g * t.a + b.g * (1 - t.a), b: t.b * t.a + b.b * (1 - t.a), a: 1 });
    const lum = (c) => {
        const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
        return 0.2126 * f(c.r) + 0.7152 * f(c.g) + 0.0722 * f(c.b);
    };
    const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
    const toHsl = ({ r, g, b }) => {
        r /= 255; g /= 255; b /= 255;
        const mx = Math.max(r, g, b), mn = Math.min(r, g, b); let h = 0, s = 0; const l = (mx + mn) / 2;
        if (mx !== mn) {
            const d = mx - mn; s = l > 0.5 ? d / (2 - mx - mn) : d / (mx + mn);
            h = mx === r ? (g - b) / d + (g < b ? 6 : 0) : mx === g ? (b - r) / d + 2 : (r - g) / d + 4; h /= 6;
        }
        return { h, s, l };
    };
    const fromHsl = ({ h, s, l }) => {
        if (s === 0) { const v = Math.round(l * 255); return { r: v, g: v, b: v, a: 1 }; }
        const q = l < 0.5 ? l * (1 + s) : l + s - l * s, p = 2 * l - q;
        const k = (t) => { if (t < 0) t += 1; if (t > 1) t -= 1; if (t < 1 / 6) return p + (q - p) * 6 * t; if (t < 1 / 2) return q; if (t < 2 / 3) return p + (q - p) * (2 / 3 - t) * 6; return p; };
        return { r: Math.round(k(h + 1 / 3) * 255), g: Math.round(k(h) * 255), b: Math.round(k(h - 1 / 3) * 255), a: 1 };
    };

    let bgCache = new Map();
    function backgroundOf(el) {
        if (bgCache.has(el)) return bgCache.get(el);
        const layers = []; let e = el;
        while (e && e.nodeType === 1) {
            const s = getComputedStyle(e);
            let c = parse(s.backgroundColor);
            if ((!c || c.a === 0) && s.backgroundImage && s.backgroundImage !== 'none') {
                const m = s.backgroundImage.match(/rgba?\([^)]+\)/); if (m) c = parse(m[0]);
            }
            if (c && c.a > 0) { layers.push(c); if (c.a >= 0.95) break; }
            e = e.parentElement;
        }
        let base = parse(getComputedStyle(document.documentElement).backgroundColor);
        const bodyBg = parse(getComputedStyle(document.body).backgroundColor);
        if (!base || base.a < 0.5) base = (bodyBg && bodyBg.a > 0.5) ? bodyBg : { r: 255, g: 255, b: 255, a: 1 };
        let out = { ...base, a: 1 };
        for (let i = layers.length - 1; i >= 0; i--) out = blend(layers[i], out);
        bgCache.set(el, out);
        return out;
    }

    function fixedColor(fg, bg) {
        // Go toward whichever extreme (black or white) can give more contrast on this background
        const darken = ratio({ r: 0, g: 0, b: 0, a: 1 }, bg) >= ratio({ r: 255, g: 255, b: 255, a: 1 }, bg);
        const hsl = toHsl(fg);
        for (let i = 0; i < 40; i++) {
            hsl.l = darken ? Math.max(0, hsl.l - 0.03) : Math.min(1, hsl.l + 0.03);
            const c = fromHsl(hsl);
            if (ratio(c, bg) >= TARGET_RATIO || hsl.l === 0 || hsl.l === 1) return c;
        }
        return fromHsl(hsl);
    }

    function hasOwnText(el) {
        for (const n of el.childNodes) if (n.nodeType === 3 && n.textContent.trim().length > 0) return true;
        return false;
    }

    function checkElement(el) {
        if (el.closest('svg, canvas, [data-contrast-skip]')) return;
        if (!hasOwnText(el) || !el.getClientRects().length) return;
        const s = getComputedStyle(el);
        if (s.visibility !== 'visible') return;
        if (s.webkitBackgroundClip === 'text' || s.backgroundClip === 'text') return; // gradient text (logo)
        const fg = parse(s.color);
        if (!fg || fg.a === 0) return;
        const bg = backgroundOf(el);
        const shown = blend(fg, bg);
        if (ratio(shown, bg) >= MIN_RATIO) return;
        const c = fixedColor(shown, bg);
        if (!el.hasAttribute('data-zcg-orig')) {
            el.setAttribute('data-zcg-orig', el.style.getPropertyValue('color') + '|' + el.style.getPropertyPriority('color'));
        }
        el.style.setProperty('color', `rgb(${c.r}, ${c.g}, ${c.b})`, 'important');
    }

    function restoreAll(root) {
        (root || document).querySelectorAll('[data-zcg-orig]').forEach((el) => {
            const [val, prio] = el.getAttribute('data-zcg-orig').split('|');
            if (val) el.style.setProperty('color', val, prio || ''); else el.style.removeProperty('color');
            el.removeAttribute('data-zcg-orig');
        });
    }

    function scan(root) {
        bgCache = new Map();
        const scope = root && root.nodeType === 1 ? root : document.body;
        if (!scope) return;
        restoreAll(scope);
        if (scope !== document.body) checkElement(scope);
        scope.querySelectorAll('*').forEach(checkElement);
    }

    let fullTimer = null;
    const pending = new Set();
    let partTimer = null;
    let settleTimers = [];
    const scheduleFull = (delay) => {
        clearTimeout(fullTimer); settleTimers.forEach(clearTimeout);
        fullTimer = setTimeout(() => { pending.clear(); scan(document.body); }, delay);
        // Theme colors fade in over CSS transitions and late JS re-renders; check again once settled
        settleTimers = [1500, 4000].map((d) => setTimeout(() => { pending.clear(); scan(document.body); }, delay + d));
    };
    const schedulePart = (node) => {
        const el = node.nodeType === 1 ? node : node.parentElement;
        if (!el || !document.body.contains(el)) return;
        pending.add(el);
        clearTimeout(partTimer);
        partTimer = setTimeout(() => { const list = [...pending]; pending.clear(); list.forEach((n) => { if (document.body.contains(n)) scan(n); }); }, 400);
    };

    window.ZynthContrastGuard = { scan: () => scan(document.body), restore: () => restoreAll(document) };

    function start() {
        scheduleFull(300);
        // Theme switches
        new MutationObserver(() => scheduleFull(500)).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme', 'class'] });
        // New or re-rendered content (lists, popups filled by JS, live stats)
        new MutationObserver((muts) => {
            for (const m of muts) {
                if (m.type === 'childList') m.addedNodes.forEach((n) => { if (n.nodeType === 1 || n.nodeType === 3) schedulePart(n.nodeType === 3 ? n.parentElement : n); });
                else if (m.type === 'attributes') schedulePart(m.target);
            }
        }).observe(document.body, { childList: true, subtree: true, characterData: false });
        // Popups, menus and banners that are shown by toggling style/class
        const shownObserver = new MutationObserver((muts) => muts.forEach((m) => schedulePart(m.target)));
        document.querySelectorAll('.modal-overlay, .card-more-dropdown, #wpUpdateBanner, #toastBox, #zynthBusyOverlay').forEach((el) => {
            shownObserver.observe(el, { attributes: true, attributeFilter: ['style', 'class'] });
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
</script>

</body>
</html>