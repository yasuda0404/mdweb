<?php

/**
 * エディターの入口(/_edit/…)。engine/router.php から、MDWEB_EDITOR=1 のとき(mise run edit)だけ読み込まれる。
 * 本番には置かない(リリース zip に editor/ は含めない)。
 *
 *   /_edit/            画面(editor/public/index.html。npm run build で作る)
 *   /_edit/assets/…    画面の JS・CSS
 *   /_edit/api/…       API(editor/src/Api.php)
 */

declare(strict_types=1);

require dirname(__DIR__) . '/engine/vendor/autoload.php';

use Mdweb\Editor\Api;
use Mdweb\Editor\Sites;
use Mdweb\Response;

/** @var string $path router.php でデコード済みの URL パス */
$root = dirname(__DIR__);
$public = __DIR__ . '/public';

if ($path === '/_edit') {
    Response::redirect('/_edit/')->send();
    return;
}

if ($path === '/_edit/') {
    $index = $public . '/index.html';
    if (!is_file($index)) {
        (new Response(500, "エディターの画面がまだビルドされていません。mdweb のフォルダで mise run editor-build を実行してください。\n", ['Content-Type' => 'text/plain; charset=utf-8']))->send();
        return;
    }
    Response::html(200, (string) file_get_contents($index), ['Cache-Control' => 'no-store'])->send();
    return;
}

if (str_starts_with($path, '/_edit/assets/')) {
    $file = realpath($public . substr($path, strlen('/_edit')));
    if ($file !== false && is_file($file) && str_starts_with($file, realpath($public) . DIRECTORY_SEPARATOR)) {
        $types = ['js' => 'text/javascript; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'svg' => 'image/svg+xml', 'map' => 'application/json', 'woff2' => 'font/woff2'];
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        (new Response(200, (string) file_get_contents($file), ['Content-Type' => $types[$ext] ?? 'application/octet-stream', 'Cache-Control' => 'no-cache']))->send();
        return;
    }
}

if (str_starts_with($path, '/_edit/api/')) {
    $headers = [];
    foreach ($_SERVER as $name => $value) {
        if (str_starts_with($name, 'HTTP_')) {
            $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = (string) $value;
        }
    }
    $state = getenv('MDWEB_EDITOR_STATE');
    $api = new Api($root . '/engine', (string) getenv('MDWEB_CONTENT_DIR'), new Sites($root, $state !== false && $state !== '' ? $state : null));
    $api->handle(
        $_SERVER['REQUEST_METHOD'] ?? 'GET',
        substr($path, strlen('/_edit/api/')),
        $headers,
        array_map('strval', $_GET),
        (string) file_get_contents('php://input'),
        $_POST,
        $_FILES,
    )->send();
    return;
}

(new Response(404, 'Not Found', ['Content-Type' => 'text/plain; charset=utf-8']))->send();
