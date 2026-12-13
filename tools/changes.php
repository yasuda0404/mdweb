<?php

/**
 * 前回アップロードしてから変わった web/ のファイルを一覧にする(アップロードし忘れを防ぐ)。
 *
 *   php tools/changes.php <web ディレクトリ> <印のファイル>          変わったファイルを表示
 *   php tools/changes.php <web ディレクトリ> <印のファイル> --done   「アップロードした」印を付ける
 *
 * 印のファイル(既定は build/.uploaded)の更新時刻より新しいファイルを出す。削除したファイルは出ないので、
 * サーバーから消すものは手で消す。
 */

declare(strict_types=1);

[$self, $web, $mark, $flag] = array_pad($argv, 4, null);
if ($web === null || $mark === null || !is_dir($web)) {
    fwrite(STDERR, "使い方: php tools/changes.php <web ディレクトリ> <印のファイル> [--done]\n");
    exit(1);
}
if ($flag === '--done') {
    @mkdir(dirname($mark), 0755, true);
    touch($mark);
    echo "アップロード済みの印を付けました(" . date('Y-m-d H:i') . ")\n";
    exit(0);
}

$since = is_file($mark) ? filemtime($mark) : 0;
$changed = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen(rtrim($web, '/')) + 1);
    if (str_starts_with($rel, '_mdweb/') || basename($rel) === '.DS_Store') {
        continue;
    }
    if ($f->getMTime() > $since) {
        $changed[] = $rel;
    }
}
sort($changed);
if (!$since) {
    echo "まだアップロードの印がありません。すべてのファイルを表示します。\n";
} else {
    echo '前回のアップロード(' . date('Y-m-d H:i', $since) . ")以降に変わったファイル:\n";
}
foreach ($changed as $rel) {
    echo "  {$rel}\n";
}
echo $changed ? "\nアップロードしたら mise run uploaded で印を付けてください。\n" : "  (なし)\n";
