<?php

/**
 * 雛形(starter/)から新しいサイトフォルダを作る。
 *
 *   php tools/new-site.php <作るフォルダ>     (mise run new-site ../example-site)
 *
 * 作ったフォルダの mise.toml は、この mdweb の場所を相対パスで指す。
 */

declare(strict_types=1);

$target = $argv[1] ?? null;
if ($target === null) {
    fwrite(STDERR, "使い方: mise run new-site <作るフォルダ>(例: ../example-site)\n");
    exit(1);
}
if (file_exists($target) && (new FilesystemIterator($target))->valid()) {
    fwrite(STDERR, "error: {$target} は空ではありません\n");
    exit(1);
}
$root = dirname(__DIR__);
@mkdir($target, 0755, true);
$target = realpath($target);

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/starter", FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen("{$root}/starter") + 1);
    $f->isDir() ? @mkdir("{$target}/{$rel}", 0755, true) : copy($f->getPathname(), "{$target}/{$rel}");
}

// mdweb への相対パス
$from = explode('/', trim($target, '/'));
$to = explode('/', trim($root, '/'));
while ($from && $to && $from[0] === $to[0]) {
    array_shift($from);
    array_shift($to);
}
$relative = str_repeat('../', count($from)) . implode('/', $to);
$toml = "{$target}/mise.toml";
file_put_contents($toml, str_replace('__MDWEB_HOME__', rtrim($relative, '/'), (string) file_get_contents($toml)));

echo "作成: {$target}\n";
echo "次の手順:\n  cd {$target}\n  mise trust\n  mise run dev      # http://127.0.0.1:3001/\n";
echo "サイト名などは web/_site.yml で変えます。\n";
