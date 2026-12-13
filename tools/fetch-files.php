<?php

/**
 * 移行した画像などを、_migration/files.tsv の置き場所に取ってくる(ローカル専用)。
 *
 *   php tools/fetch-files.php <web ディレクトリ> <取得元>
 *
 *   取得元: 旧サイトの uploads の URL(https://example.com/wp-content/uploads)
 *           または、サーバーから SFTP でダウンロードした uploads フォルダ
 *
 * すでにあるファイルは取り直さない。取れなかったものは最後に一覧を出す。
 */

declare(strict_types=1);

[$self, $web, $source] = array_pad($argv, 3, null);
$tsv = $web !== null ? rtrim($web, '/') . '/_migration/files.tsv' : '';
if ($web === null || $source === null || !is_file($tsv)) {
    fwrite(STDERR, "使い方: php tools/fetch-files.php <web ディレクトリ> <uploads の URL またはフォルダ>\n");
    exit(1);
}
$remote = (bool) preg_match('~^https?://~', $source);
$source = rtrim($source, '/');

$lines = array_filter(explode("\n", (string) file_get_contents($tsv)));
$failed = [];
$fetched = 0;
$context = stream_context_create(['http' => ['timeout' => 30, 'user_agent' => 'mdweb-migrate/1.0', 'ignore_errors' => true]]);
foreach ($lines as $i => $line) {
    [$file, $dest] = explode("\t", $line) + [1 => null];
    if ($dest === null || str_contains($dest, '..') || str_contains($file, '..')) {
        continue;
    }
    $target = rtrim($web, '/') . '/' . $dest;
    if (is_file($target) && filesize($target) > 0) {
        continue;
    }
    @mkdir(dirname($target), 0755, true);
    if ($remote) {
        $url = $source . '/' . implode('/', array_map('rawurlencode', explode('/', $file)));
        $data = @file_get_contents($url, false, $context);
        $status = (int) (preg_match('~^HTTP/\S+ (\d+)~', $http_response_header[0] ?? '', $m) ? $m[1] : 0);
        if ($data === false || $status !== 200) {
            $failed[] = "{$file}(HTTP {$status})";
            continue;
        }
        file_put_contents($target, $data);
        usleep(100_000); // 旧サイトのサーバーに負担をかけないよう、少し間を空ける
    } else {
        if (!is_file("{$source}/{$file}")) {
            $failed[] = "{$file}(ありません)";
            continue;
        }
        copy("{$source}/{$file}", $target);
    }
    $fetched++;
    if ($fetched % 50 === 0) {
        echo "  {$fetched} 件 …\n";
    }
}
echo "取得: {$fetched} 件 / 全 " . count($lines) . " 件\n";
if ($failed) {
    echo "取れなかったもの(" . count($failed) . "):\n";
    foreach ($failed as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}
