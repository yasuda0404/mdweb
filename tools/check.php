<?php

/**
 * サイト(web/)の点検。
 *
 *   php tools/check.php <web ディレクトリ>
 *
 * - エラー: 存在しない画像・ファイル・ページへのリンク、同じ URL になるページ、
 *           多言語のサイトで同じ言語・同じ場所のページが 2 つ(index.md と index.ja.md)
 * - 注意  : フォルダのないカテゴリー、日付のない記事、他のページのフォルダにあるファイルの参照(shared/ へ移す候補)
 * - 情報  : どのページからも参照されていないファイル
 *
 * エラーがあれば終了コード 1。
 */

declare(strict_types=1);

require dirname(__DIR__) . '/engine/vendor/autoload.php';

use Mdweb\Cache;
use Mdweb\Config;
use Mdweb\Markdown;
use Mdweb\PageIndex;
use Mdweb\RenderContext;

$web = $argv[1] ?? null;
if ($web === null || !is_dir($web)) {
    fwrite(STDERR, "使い方: php tools/check.php <web ディレクトリ>\n");
    exit(1);
}
$web = realpath($web);
$engineDir = dirname(__DIR__) . '/engine';
$config = Config::load($engineDir, ['content_dir' => $web, 'base_path' => '']);
$index = PageIndex::load($config, new Cache(null));
$base = $config->baseLanguage();
/** ページの言語で変換する(リンクに言語の印が付く)。 */
$contexts = [];
$ctxFor = static function (string $lang) use (&$contexts, $config, $index, $base): RenderContext {
    return $contexts[$lang] ??= RenderContext::forSite($config->forLanguage($lang), $config->isMultilingual() ? $index->forLanguage($lang, $base) : $index);
};

$errors = [];
$warnings = [];

foreach ($config->sections() as $s) {
    if (!is_dir("{$web}/{$s['dir']}")) {
        $warnings[] = "_site.yml のカテゴリー {$s['dir']} のフォルダがありません";
    }
}

// 多言語: 同じ言語・同じ場所のページが 2 つあると、言語を明示した方だけを使う(もう片方は表示されない)
if ($config->isMultilingual()) {
    $used = array_flip(array_column($index->pages, 'relFile'));
    foreach (array_keys(PageIndex::scan($web, $config->exclude())) as $rel) {
        if (!isset($used[$rel])) {
            $explicit = substr($rel, 0, -3) . ".{$base}.md";
            $errors[] = "同じページが 2 つあります: {$rel} と {$explicit}({$explicit} を使い、{$rel} は表示されません)";
        }
    }
}

$byUrl = [];
foreach ($index->pages as $p) {
    $byUrl[$p['path'] ?? $p['url']][] = $p['relFile'];
    if ($p['collection'] !== null && $p['date'] === null) {
        $warnings[] = "{$p['relFile']}: 記事に date がありません(一覧の並び順に使います)";
    }
}
foreach ($byUrl as $url => $files) {
    if (count($files) > 1) {
        $errors[] = "同じ URL {$url} になるページが複数あります: " . implode(', ', $files);
    }
}

// 公開ディレクトリのファイル(エンジン・テーマ・設定・Markdown を除く)
$skip = ['_mdweb', 'assets', 'theme'];
$files = [];
$it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS),
    static function (SplFileInfo $f) use ($web, $skip): bool {
        $name = $f->getFilename();
        if ($name[0] === '.' || $name[0] === '_') {
            return false;
        }
        $rel = substr($f->getPathname(), strlen($web) + 1);
        return !in_array($rel, $skip, true);
    },
));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($web) + 1);
    if (!str_ends_with($rel, '.md') && !in_array(basename($rel), ['README.txt', 'robots.txt', 'favicon.ico'], true)) {
        $files[$rel] = false; // false = まだ参照されていない
    }
}

/** ファイルのあるフォルダを持ち主とするページのフォルダ(index.md のある一番近いフォルダ)。 */
$ownerOf = static function (string $relFile) use ($web): ?string {
    for ($d = dirname($relFile); $d !== '.' && $d !== ''; $d = dirname($d)) {
        if (glob("{$web}/{$d}/index*.md")) {
            return $d;
        }
    }
    return null;
};
$redirects = $config->redirects();
// 実際の URL(言語の印付き)の一覧。記事型カテゴリーの一覧と各言語のトップはどの言語にもある
$paths = array_flip(array_map(static fn ($p) => $p['path'] ?? $p['url'], $index->pages));
foreach ($config->languages() as $l) {
    $paths[$l['prefix'] . '/'] = true;
    foreach ($config->sections() as $s) {
        if ($s['type'] === 'posts') {
            $paths[$l['prefix'] . '/' . $s['dir'] . '/'] = true;
        }
    }
}
$pageExists = static fn (string $path): bool => $path === '/sitemap.xml' || isset($paths[$path]) || isset($redirects[$path]);

foreach ($index->pages as $p) {
    $source = (string) file_get_contents("{$web}/{$p['relFile']}");
    $html = Markdown::render($source, $p['relFile'], $ctxFor($p['lang'] ?? $base))['html'];
    $targets = [];
    if ($html !== '') {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NONET);
        foreach (['a' => 'href', 'img' => 'src', 'source' => 'src', 'video' => 'src', 'audio' => 'src'] as $tag => $attr) {
            foreach ($dom->getElementsByTagName($tag) as $el) {
                $targets[] = $el->getAttribute($attr);
            }
        }
    }
    if ($p['thumbnail']) {
        $targets[] = $p['thumbnail'];
    }
    $pageDir = dirname($p['relFile']);
    foreach (array_unique($targets) as $target) {
        if ($target === '' || $target[0] !== '/' || str_starts_with($target, '//')) {
            continue; // 外部リンク・ページ内リンク
        }
        // parse_url は ASCII 以外の文字を壊すので、先にパーセントエンコードする
        $target = (string) preg_replace_callback('/[^\x21-\x7E]+/', static fn ($m) => rawurlencode($m[0]), $target);
        $path = rawurldecode((string) parse_url($target, PHP_URL_PATH));
        $ext = pathinfo($path, PATHINFO_EXTENSION);
        if ($ext === '' || str_ends_with($path, '/')) {
            if (!$pageExists($path) && !$pageExists(rtrim($path, '/') . '/')) {
                $errors[] = "{$p['relFile']}: リンク先のページがありません: {$path}";
            }
            continue;
        }
        $rel = ltrim($path, '/');
        if (str_starts_with($rel, 'assets/') ? is_file(dirname(__DIR__) . '/public/' . $rel) : is_file("{$web}/{$rel}")) {
            if (isset($files[$rel])) {
                $files[$rel] = true;
            }
            $owner = $ownerOf($rel);
            if ($owner !== null && $owner !== $pageDir && !str_starts_with($pageDir . '/', $owner . '/')) {
                $warnings[] = "{$p['relFile']}: 他のページのフォルダ({$owner}/)のファイルを使っています: {$rel} → 共用なら shared/ へ";
            }
        } elseif ($ext !== 'md') {
            $errors[] = "{$p['relFile']}: ファイルがありません: {$path}";
        }
    }
}

$unused = array_keys(array_filter($files, static fn ($used) => !$used));

$print = static function (string $head, array $lines): void {
    if ($lines) {
        echo "\n{$head}(" . count($lines) . ")\n";
        foreach ($lines as $line) {
            echo "  - {$line}\n";
        }
    }
};
echo 'ページ: ' . count($index->pages) . '、ファイル: ' . count($files) . "\n";
$print('エラー', $errors);
$print('注意', $warnings);
$print('どのページからも参照されていないファイル', $unused);
if (!$errors && !$warnings) {
    echo "\n問題は見つかりませんでした。\n";
}
exit($errors ? 1 : 0);
