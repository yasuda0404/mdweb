<?php

/**
 * ローカル開発用ルーター(PHP 内蔵サーバー用)。本番には置かない。
 *
 *   php -S 127.0.0.1:3001 engine/router.php   (mise run dev)
 *
 * 本番の .htaccess と同じ振り分けを再現する:
 *   - "_" や "." で始まるパス → 404
 *   - public/ に実在するファイル(assets など) → そのまま返す
 *   - 公開ディレクトリ(既定 starter/web/)に実在する .md 以外のファイル → そのまま返す
 *   - それ以外 → エンジン(index.php)
 */

declare(strict_types=1);

$root = dirname(__DIR__);
if (getenv('MDWEB_CONTENT_DIR') === false) {
    putenv('MDWEB_CONTENT_DIR=' . $root . '/starter/web');
}
if (getenv('MDWEB_BASE_PATH') === false) {
    putenv('MDWEB_BASE_PATH='); // ローカルではドメイン直下として動かす
}
if (getenv('MDWEB_CACHE') === false) {
    putenv('MDWEB_CACHE=0'); // 開発中はキャッシュしない
}

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');

// エディター(mise run edit のときだけ。editor/server.php)
$editor = getenv('MDWEB_EDITOR') === '1';
if ($editor && ($state = getenv('MDWEB_EDITOR_STATE'))) {
    // エディターで選んでいるサイト(画面で切り替えると状態ファイルが変わる)。サイトの表示もこのサイトにする
    require_once $root . '/engine/vendor/autoload.php';
    $selected = \Mdweb\Editor\Sites::currentFrom($state);
    if ($selected !== null) {
        putenv('MDWEB_CONTENT_DIR=' . $selected);
    }
}
if ($editor && ($path === '/_edit' || str_starts_with($path, '/_edit/'))) {
    require $root . '/editor/server.php';
    return true;
}

// 本番の .htaccess と同じく、隠しパス・プログラム・設定やバックアップのファイルは 404。
// エディターのときは、下書き("_" で始まるフォルダ)の画像などをプレビューに出せるよう、"_" の付くパスのファイルも返す
$hiddenPattern = $editor && !preg_match('/\.md$/i', $path) && !str_ends_with($path, '/') ? '~(^|/)\.~' : '~(^|/)[_.]~';
if ((preg_match($hiddenPattern, $path) && !str_starts_with($path, '/.well-known/'))
    || preg_match('#\.(php[0-9]?|phtml|phar|phps|cgi|pl|py|sh)(/|$)|\.(ya?ml|bak|old|orig|save|swp|swo|tmp|sql|log|ini|env|lock|dist)$|~$#i', $path)) {
    http_response_code(404);
    echo 'Not Found';
    return true;
}

if (!preg_match('/\.md$/i', $path) && !str_ends_with($path, '/')) {
    foreach ([$root . '/public', getenv('MDWEB_CONTENT_DIR')] as $dir) {
        $file = realpath($dir . $path);
        if ($file !== false && is_file($file) && str_starts_with($file, realpath($dir) . DIRECTORY_SEPARATOR)) {
            $types = [
                'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
                'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
                'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon', 'pdf' => 'application/pdf',
                'html' => 'text/html; charset=utf-8', 'txt' => 'text/plain; charset=utf-8', 'json' => 'application/json',
                'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'mp3' => 'audio/mpeg',
                'avif' => 'image/avif', 'zip' => 'application/zip', 'xml' => 'application/xml; charset=utf-8',
                'woff2' => 'font/woff2', 'woff' => 'font/woff',
            ];
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
            header('Content-Length: ' . filesize($file));
            readfile($file);
            return true;
        }
    }
}

require __DIR__ . '/index.php';
return true;
