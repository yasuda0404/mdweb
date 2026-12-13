<?php

/**
 * 新しいページのフォルダと index.md を雛形から作る。
 *
 *   php tools/new.php <web ディレクトリ> <カテゴリーのフォルダ> <タイトル> [名前]
 *
 *   記事型(type: posts)  → <カテゴリー>/<今日の日付>-<名前>/index.md(title・date 入り)
 *   固定ページ型など     → <カテゴリー>/<名前>/index.md
 *
 * 名前を省くと、タイトルが英数字ならそこから作り、日本語なら記事は日付だけ、固定ページは page。
 * 作り方はエディターの「新しいページ」と同じ(editor/src/PageCreator.php)。
 */

declare(strict_types=1);

require dirname(__DIR__) . '/engine/vendor/autoload.php';

use Mdweb\Config;
use Mdweb\Editor\EditorException;
use Mdweb\Editor\PageCreator;

[$self, $web, $dir, $title, $name] = array_pad($argv, 5, null);
if ($web === null || $dir === null || $title === null) {
    fwrite(STDERR, "使い方: mise run new <カテゴリーのフォルダ> \"<タイトル>\" [名前(英数字)]\n  例: mise run new news \"展示会に出展しました\" expo\n");
    exit(1);
}
if (!is_dir($web)) {
    fwrite(STDERR, "error: {$web} がありません\n");
    exit(1);
}

$config = Config::load(dirname(__DIR__) . '/engine', ['content_dir' => $web]);
try {
    $page = (new PageCreator($config))->create($dir, $title, $name);
} catch (EditorException $e) {
    fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "作成: web/{$page['path']}\n";
echo "URL : {$page['url']}\n";
if (!$page['inSection']) {
    $dir = trim($dir, '/');
    echo "メモ: {$dir} は _site.yml の sections にないので、メニューには出ません(ページは公開されます)\n";
}
