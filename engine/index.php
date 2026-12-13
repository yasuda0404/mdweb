<?php

/**
 * mdweb エンジンの入口。
 * 本番(heteml)では公開ディレクトリの .htaccess が、ページへのリクエストをすべてここに回す。
 */

declare(strict_types=1);

// エラーの詳細(ファイルの場所など)を画面に出さない。記録はサーバーのエラーログへ
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header_remove('X-Powered-By');

require __DIR__ . '/vendor/autoload.php';

use Mdweb\App;
use Mdweb\Config;
use Mdweb\Response;

try {
    $config = Config::load(__DIR__, [
        'detected_base_path' => Config::detectBasePath($_SERVER['SCRIPT_NAME'] ?? '/_mdweb/index.php'),
    ]);
    $headers = [];
    foreach ($_SERVER as $name => $value) {
        if (str_starts_with($name, 'HTTP_')) {
            $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = (string) $value;
        }
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    (new App($config))
        ->handle($method, $_SERVER['REQUEST_URI'] ?? '/', $headers)
        ->send($method === 'HEAD');
} catch (Throwable $e) {
    error_log('mdweb: ' . $e);
    (new Response(500, 'Internal Server Error', ['Content-Type' => 'text/plain; charset=utf-8']))->send();
}
