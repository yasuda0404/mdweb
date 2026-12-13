<?php

declare(strict_types=1);

namespace Mdweb;

/**
 * 公開ディレクトリ内の Markdown ページの一覧。URL の解決・ナビ・一覧ブロックに使う。
 *
 * 全 .md の「パス + 更新時刻」と設定からハッシュを作り、変わっていなければキャッシュを使う。
 * ファイルの追加・削除・更新でハッシュが変わるので、自動的に作り直される。
 *
 * 多言語のサイト(_site.yml の languages)では、ファイル名の言語の印でページの言語を決める。
 *   about/index.md      基本の言語(印がない)
 *   about/index.en.md   英語。基本の言語を明示した index.ja.md も書ける(index.md より優先)
 * 同じ場所で言語だけが違うページは訳どうし(group が同じ)。url は言語の印を除いた URL(/about/)で、
 * 実際の URL(/en/about/)は path。表示するときは forLanguage() でその言語のページだけにした索引を使う。
 */
final class PageIndex
{
    /** @var array<string, int> URL => $pages の添字 */
    private array $byUrl = [];

    /** @var array<string, int> 相対ファイルパス => $pages の添字 */
    private array $byFile = [];

    /** @var array<string, int> group(言語の印を除いた相対パス)=> $pages の添字 */
    private array $byGroup = [];

    /**
     * @param list<array{url: string, path: string, relFile: string, group: string, lang: string, title: string, order: float, collection: ?string, date: ?string, thumbnail: ?string, tags: list<string>, excerpt: ?string, nav: bool, layout: ?string}> $pages
     * @param ?self $all 言語で絞り込んだ索引のとき、絞り込む前の索引
     */
    private function __construct(public readonly array $pages, public readonly string $hash, private readonly ?self $all = null, public readonly ?string $language = null)
    {
        foreach ($pages as $i => $page) {
            $this->byUrl[$page['url']] ??= $i; // 同じ URL が重なったら先のページを優先
            $this->byFile[$page['relFile']] = $i;
            $this->byGroup[$page['group'] ?? $page['relFile']] ??= $i;
        }
    }

    public static function load(Config $config, Cache $cache): self
    {
        $files = self::scan($config->contentDir(), $config->exclude());
        $languages = $config->isMultilingual() ? $config->languages() : [];
        $hash = sha1(Config::VERSION . '|' . json_encode([$files, $config->trailingSlash(), $config->collections(), $config->sections(), $languages, $config->baseLanguage()]));

        $cached = $cache->get('index.json', $hash);
        if ($cached !== null) {
            $pages = json_decode($cached, true);
            if (is_array($pages)) {
                return new self($pages, $hash);
            }
        }

        $base = $config->baseLanguage();
        $pages = [];
        $own = []; // ページごとに front matter に書いてあった項目(訳文の引き継ぎに使う)
        foreach ($files as $relFile => $mtime) {
            $source = (string) @file_get_contents($config->contentDir() . '/' . $relFile);
            $pages[] = self::entry($config, $relFile, $source, $mtime);
            $own[] = array_keys(FrontMatter::parse($source)['data']);
        }
        if ($languages) {
            [$pages, $own] = self::dropDuplicates($pages, $own);
            $pages = self::inherit($pages, $own, $base);
        }
        usort($pages, self::compare(...));

        $cache->put('index.json', $hash, json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return new self($pages, $hash);
    }

    /**
     * 1 ページの索引の項目。
     * $urlFile: URL・カテゴリー・言語を決めるときに使うパス(省略時は $relFile)。
     *   エディターのプレビューで、下書き(news/_draft/index.md)を公開したときの場所(news/draft/index.md)として描画するのに使う。
     * @return array<string, mixed>
     */
    public static function entry(Config $config, string $relFile, string $source, int $mtime, ?string $urlFile = null): array
    {
        $languages = $config->isMultilingual() ? $config->languages() : [];
        $collections = $config->collections();
        [$group, $lang, $explicit] = self::languageOf($urlFile ?? $relFile, $languages, $config->baseLanguage());
        ['data' => $data, 'body' => $body] = FrontMatter::parse($source);
        $order = $data['order'] ?? null;
        $collection = self::collectionOf($group, $collections);
        $url = self::url($group, $data, $collection !== null ? $collections[$collection] : null, $config->trailingSlash());
        return [
            'url' => $url,
            // 実際の URL(言語の印付き。基本の言語なら url と同じ)
            'path' => ($languages[$lang]['prefix'] ?? '') . $url,
            'relFile' => $relFile,
            'group' => $group,
            'lang' => $lang,
            'explicit' => $explicit,
            'title' => self::title($data, $body, $group),
            'order' => is_numeric($order) ? (float) $order : PHP_FLOAT_MAX,
            'collection' => $collection,
            'date' => isset($data['date']) ? (string) $data['date'] : null,
            // ページのフォルダに置いた画像は thumbnail: thumb.jpg のように書ける
            'thumbnail' => isset($data['thumbnail']) ? self::assetPath((string) $data['thumbnail'], $relFile) : null,
            'tags' => array_values(array_map('strval', (array) ($data['tags'] ?? []))),
            'excerpt' => isset($data['excerpt']) ? (string) $data['excerpt'] : null,
            // nav: false でナビに出さない
            'nav' => ($data['nav'] ?? true) !== false,
            // pickup: true で注目記事(トップの Pick Up、::: list の pickup=true に出す)
            'pickup' => ($data['pickup'] ?? false) === true,
            'layout' => isset($data['layout']) && is_string($data['layout']) ? $data['layout'] : null,
            'mtime' => $mtime,
        ];
    }

    /**
     * ファイル名から、訳どうしをまとめる鍵(言語の印を除いた相対パス)と言語を求める。
     *   about/index.en.md → [about/index.md, en, true]   about/index.md → [about/index.md, 基本の言語, false]
     * 印として扱うのは languages にある名前だけ(version.1.2.md などはページ名の一部)。
     * @param array<string, mixed> $languages
     * @return array{string, string, bool}
     */
    public static function languageOf(string $relFile, array $languages, string $base): array
    {
        if ($languages && preg_match('/^(.+)\.([A-Za-z][A-Za-z0-9-]*)\.md$/', $relFile, $m) && isset($languages[$m[2]])) {
            return [$m[1] . '.md', $m[2], true];
        }
        return [$relFile, $base, false];
    }

    /**
     * 同じ言語・同じ場所のページが 2 つあるとき(基本の言語が ja で index.md と index.ja.md)は、言語を明示した方を使う。
     * @param list<array<string, mixed>> $pages
     * @param list<list<string>> $own
     * @return array{list<array<string, mixed>>, list<list<string>>}
     */
    private static function dropDuplicates(array $pages, array $own): array
    {
        $keep = [];
        foreach ($pages as $i => $p) {
            $key = $p['lang'] . '|' . $p['group'];
            if (!isset($keep[$key]) || ($p['explicit'] && !$pages[$keep[$key]]['explicit'])) {
                $keep[$key] = $i;
            }
        }
        $indexes = array_values($keep);
        sort($indexes);
        return [array_map(static fn ($i) => $pages[$i], $indexes), array_map(static fn ($i) => $own[$i], $indexes)];
    }

    /**
     * 訳文の front matter で省いた項目(date・tags・thumbnail・order・nav・layout・pickup)を、基本の言語のページから引き継ぐ。
     * @param list<array<string, mixed>> $pages
     * @param list<list<string>> $own
     * @return list<array<string, mixed>>
     */
    private static function inherit(array $pages, array $own, string $base): array
    {
        $originals = [];
        foreach ($pages as $p) {
            if ($p['lang'] === $base) {
                $originals[$p['group']] = $p;
            }
        }
        foreach ($pages as $i => $p) {
            $original = $originals[$p['group']] ?? null;
            if ($original === null || $p['lang'] === $base) {
                continue;
            }
            foreach (['date', 'tags', 'thumbnail', 'order', 'nav', 'layout', 'pickup'] as $key) {
                if (!in_array($key, $own[$i], true)) {
                    $pages[$i][$key] = $original[$key];
                }
            }
        }
        return $pages;
    }

    /**
     * その言語のページだけの索引。url は言語の印を除いた URL のままなので、メニュー・一覧・パンくずはそのまま作れる。
     * $fallback: 訳がないページを、基本の言語のページで補う(fallback: true が付く)。
     */
    public function forLanguage(string $code, string $base, bool $fallback = false): self
    {
        $pages = array_values(array_filter($this->pages, static fn ($p) => ($p['lang'] ?? $base) === $code));
        if ($fallback && $code !== $base) {
            $groups = array_flip(array_column($pages, 'group'));
            foreach ($this->pages as $p) {
                if (($p['lang'] ?? $base) === $base && !isset($groups[$p['group']])) {
                    $pages[] = ['fallback' => true] + $p;
                }
            }
            usort($pages, self::compare(...));
        }
        return new self($pages, $this->hash . '|' . $code . ($fallback ? '+' : ''), $this->all ?? $this, $code);
    }

    /**
     * 同じページの各言語のページ(言語 => ページ)。
     * @return array<string, array<string, mixed>>
     */
    public function translations(string $group): array
    {
        $out = [];
        foreach (($this->all ?? $this)->pages as $p) {
            if (($p['group'] ?? $p['relFile']) === $group && !isset($out[$p['lang'] ?? ''])) {
                $out[$p['lang'] ?? ''] = $p;
            }
        }
        return $out;
    }

    /** 言語の印を除いた相対パス(about/index.md)のページ。 */
    public function findByGroup(string $group): ?array
    {
        $i = $this->byGroup[$group] ?? null;
        return $i === null ? null : $this->pages[$i];
    }

    /** 言語で絞り込む前の索引(全言語のページ)。 */
    public function all(): self
    {
        return $this->all ?? $this;
    }

    /** URL(サイト内パス、デコード済み)に対応するページ。 */
    public function findByUrl(string $url): ?array
    {
        $i = $this->byUrl[$url] ?? null;
        return $i === null ? null : $this->pages[$i];
    }

    /** 相対ファイルパスに対応するページ。 */
    public function findByFile(string $relFile): ?array
    {
        $i = $this->byFile[$relFile] ?? null;
        return $i === null ? null : $this->pages[$i];
    }

    /**
     * コレクションのページ。新しい日付順(日付がなければタイトル順)。
     * @param list<string> $names
     * @return list<array<string, mixed>>
     */
    public function collection(array $names): array
    {
        $pages = array_values(array_filter($this->pages, static fn ($p) => in_array($p['collection'], $names, true)));
        usort($pages, static fn ($a, $b) => [$b['date'] ?? '', $a['title']] <=> [$a['date'] ?? '', $b['title']]);
        return $pages;
    }

    /**
     * 公開対象の .md を集める。
     * @param list<string> $exclude
     * @return array<string, int> 相対パス => 更新時刻(パス順)
     */
    public static function scan(string $contentDir, array $exclude = []): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($contentDir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
                static function (\SplFileInfo $file) use ($contentDir, $exclude): bool {
                    $name = $file->getFilename();
                    if ($name[0] === '.' || $name[0] === '_') {
                        return false;
                    }
                    if ($file->isDir()) {
                        $rel = substr($file->getPathname(), strlen($contentDir) + 1);
                        return !in_array($rel, $exclude, true);
                    }
                    return str_ends_with($name, '.md');
                },
            ),
        );
        foreach ($iterator as $file) {
            $files[substr($file->getPathname(), strlen($contentDir) + 1)] = $file->getMTime();
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    /**
     * ページが属するコレクション。コレクションのフォルダの index.md(一覧ページ)は含めない。
     * @param array<string, array{dir: string, url: ?string}> $collections
     */
    private static function collectionOf(string $relFile, array $collections): ?string
    {
        foreach ($collections as $name => $c) {
            if ($c['dir'] !== '' && str_starts_with($relFile, $c['dir'] . '/') && $relFile !== $c['dir'] . '/index.md') {
                return $name;
            }
        }
        return null;
    }

    /** front matter に書いたファイルのパスを、サイト内パス(/news/a/thumb.jpg)にする。 */
    public static function assetPath(string $path, string $relFile): ?string
    {
        if ($path === '') {
            return null;
        }
        if ($path[0] === '/' || preg_match('~^[a-z][a-z\d+.-]*:~i', $path)) {
            return $path;
        }
        $dir = dirname($relFile);
        $joined = Paths::normalize(($dir === '.' ? '' : $dir . '/') . $path);
        return $joined === null ? null : '/' . $joined;
    }

    /**
     * 親ページの URL(/about/access/ → /about/)。トップは null。
     */
    public static function parentUrl(string $url): ?string
    {
        $trimmed = rtrim($url, '/');
        if ($trimmed === '') {
            return null;
        }
        $parent = dirname($trimmed);
        return $parent === '/' || $parent === '.' ? '/' : $parent . '/';
    }

    /**
     * URL のすぐ下のページ(コレクションの記事と nav: false を除く)。
     * @return list<array<string, mixed>>
     */
    public function children(string $url): array
    {
        $parent = rtrim($url, '/') . '/';
        return array_values(array_filter(
            $this->pages,
            static fn ($p) => $p['url'] !== $parent && $p['url'] !== '/' && self::parentUrl($p['url']) === $parent
                && $p['collection'] === null && $p['nav'],
        ));
    }

    /**
     * ページの URL。コレクションに url の型(/{slug}/ など)があればそれを使う。
     * @param array<string, mixed> $data
     * @param array{dir: string, url: ?string}|null $collection
     */
    private static function url(string $relFile, array $data, ?array $collection, bool $trailingSlash): string
    {
        if ($collection !== null && $collection['url'] !== null) {
            $slug = isset($data['slug']) && $data['slug'] !== '' ? (string) $data['slug'] : basename($relFile, '.md');
            $url = strtr($collection['url'], ['{slug}' => $slug, '{dir}' => $collection['dir']]);
            return '/' . ltrim($url, '/');
        }
        return Paths::fileToUrl($relFile, $trailingSlash);
    }

    /** @param array<string, mixed> $data */
    private static function title(array $data, string $body, string $relFile): string
    {
        if (isset($data['title']) && $data['title'] !== '') {
            return (string) $data['title'];
        }
        if (preg_match('/^#[ \t]+(.+?)[ \t#]*$/m', $body, $m)) {
            return trim(strip_tags($m[1]));
        }
        $parts = explode('/', preg_replace('/\.md$/', '', $relFile));
        $name = end($parts);
        if ($name === 'index') {
            $name = $parts[count($parts) - 2] ?? 'Home';
        }
        return str_replace(['-', '_'], ' ', $name);
    }

    /**
     * 並び順: トップ → 同じディレクトリでは index → order → タイトル。
     * ディレクトリが違えばパス順(親ディレクトリの index が子より前に来る)。
     */
    private static function compare(array $a, array $b): int
    {
        if ($a['url'] === '/' && $b['url'] === '/') {
            return strcmp((string) ($a['lang'] ?? ''), (string) ($b['lang'] ?? ''));
        }
        if ($a['url'] === '/' || $b['url'] === '/') {
            return $a['url'] === '/' ? -1 : 1;
        }
        $fileA = $a['group'] ?? $a['relFile'];
        $fileB = $b['group'] ?? $b['relFile'];
        $dirA = dirname($fileA);
        $dirB = dirname($fileB);
        if ($dirA !== $dirB) {
            return strcmp($fileA, $fileB);
        }
        $indexA = basename($fileA) === 'index.md';
        $indexB = basename($fileB) === 'index.md';
        if ($indexA !== $indexB) {
            return $indexA ? -1 : 1;
        }
        return [$a['order'], mb_strtolower($a['title'])] <=> [$b['order'], mb_strtolower($b['title'])];
    }
}
