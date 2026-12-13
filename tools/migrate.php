<?php

/**
 * WordPress のエクスポート(WXR)を mdweb のサイト(web/ の中身)に変換する(ローカル専用。本番には置かない)。
 *
 *   php tools/migrate.php <export.xml> <出力先> [ja|en] [--site=<_site.yml のテンプレート>] [--overlay=<重ねるフォルダ>]
 *
 *   --site     手で整えたサイト定義。生成した _site.yml より優先する(redirects は足し合わせる)
 *   --overlay  出力の後に上から重ねるファイル(テーマの調整 theme/site.css など)
 *
 * 出力先は毎回作り直す(画像などは残して使い回す)。結果は <出力先>/_migration/report.md を参照。
 * 画像は tools/fetch-files.php で、_migration/files.tsv の置き場所に取ってくる。
 */

declare(strict_types=1);

require dirname(__DIR__) . '/engine/vendor/autoload.php';

use Mdweb\Migrate\Migrator;
use Mdweb\Migrate\Wxr;

$options = [];
$args = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(\w+)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    } else {
        $args[] = $arg;
    }
}
[$input, $outDir, $lang] = $args + [null, null, 'ja'];
if ($input === null || $outDir === null || !in_array($lang, ['ja', 'en'], true)) {
    fwrite(STDERR, "usage: php tools/migrate.php <export.xml> <出力先> [ja|en] [--site=<_site.yml>] [--overlay=<フォルダ>]\n");
    exit(2);
}
$template = [];
if (isset($options['site'])) {
    $template = Symfony\Component\Yaml\Yaml::parseFile($options['site']);
    if (!is_array($template)) {
        fwrite(STDERR, "サイト定義のテンプレートを読めません: {$options['site']}\n");
        exit(1);
    }
}
if (!is_file($input)) {
    fwrite(STDERR, "エクスポートファイルがありません: {$input}\n");
    exit(1);
}

// 出力先を作り直す(念のため、空か以前の出力先であることを確認してから消す)
if (is_dir($outDir)) {
    $entries = array_diff(scandir($outDir) ?: [], ['.', '..']);
    if ($entries && !is_file($outDir . '/_migration/report.md')) {
        fwrite(STDERR, "出力先が空ではなく、以前の移行の出力でもありません: {$outDir}\n");
        exit(1);
    }
    // Markdown・サイト定義・移行の記録だけを消す(取ってきた画像などは、置き場所が変わらなければ使い回す)。
    // エンジン(_mdweb/・assets/・.htaccess)は消さない
    $keep = '~^(_mdweb|assets)(/|$)|^\.htaccess$~';
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($outDir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen(rtrim($outDir, '/')) + 1);
        if (preg_match($keep, $rel)) {
            continue;
        }
        if ($f->isDir()) {
            @rmdir($f->getPathname()); // 空のフォルダだけ消える
        } elseif (str_ends_with($rel, '.md') || $rel === '_site.yml' || str_starts_with($rel, '_migration/')) {
            unlink($f->getPathname());
        }
    }
}

$result = (new Migrator(Wxr::load($input), $lang))->run($outDir, $template);

if (isset($options['overlay']) && is_dir($options['overlay'])) {
    $base = realpath($options['overlay']);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $dest = rtrim($outDir, '/') . substr($f->getPathname(), strlen($base));
        $f->isDir() ? @mkdir($dest, 0755, true) : copy($f->getPathname(), $dest);
    }
}
printf("書き出し: %d ファイル / 画像など %d 件 / 要確認 %d 件\nレポート: %s/_migration/report.md\n",
    $result['files'], $result['uploads'], $result['warnings'], rtrim($outDir, '/'));
