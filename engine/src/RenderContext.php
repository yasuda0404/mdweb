<?php

declare(strict_types=1);

namespace Mdweb;

/**
 * Markdown を HTML にするときに必要なサイトの情報。
 *
 * 多言語のサイトでは、言語で絞り込んだ索引(PageIndex::forLanguage)と、その言語の URL の印("/en")を持つ。
 * ページへのリンク(/about/)は、その言語のページがあれば印を付ける(/en/about/)。
 * 画像などのファイルや、その言語のページがない URL はそのまま(基本の言語のページを指す)。
 */
final class RenderContext
{
    public readonly Translator $strings;

    public function __construct(
        public readonly string $basePath = '',
        public readonly ?PageIndex $index = null,
        public readonly bool $trailingSlash = false,
        /** @var array<string, string> タグの表示名 */
        public readonly array $tagLabels = [],
        /** @var list<string> 一覧の絞り込みボタンに出すタグ(空なら一覧にあるタグすべて) */
        public readonly array $tagFilters = [],
        /** @var array<string, list<string>> コレクション名 => 絞り込みボタンに出すタグ(_site.yml の sections の tags) */
        public readonly array $collectionTags = [],
        /** @var array<string, string> コレクション名 => 一覧のサムネイルに付ける目印 */
        public readonly array $collectionBadges = [],
        /** 言語の URL の印(基本の言語は "")。 */
        public readonly string $languagePrefix = '',
        /** @var array<string, true> どの言語にもある URL(記事型カテゴリーの一覧 /news/ など)。印を付ける */
        public readonly array $localUrls = [],
        ?Translator $strings = null,
    ) {
        $this->strings = $strings ?? Translator::forLanguage();
    }

    /** その言語で表示するための情報(Config::forLanguage と PageIndex::forLanguage の組)。 */
    public static function forSite(Config $config, PageIndex $index): self
    {
        $localUrls = ['/' => true];
        foreach ($config->sections() as $s) {
            if ($s['type'] === 'posts') {
                $localUrls['/' . $s['dir'] . '/'] = true;
            }
        }
        return new self(
            $config->basePath(),
            $index,
            $config->trailingSlash(),
            $config->tagLabels(),
            array_values(array_map('strval', (array) $config->get('tag_filters', []))),
            array_map(static fn ($s) => array_keys($s['tags']), array_column($config->sections(), null, 'dir')),
            array_filter(array_column($config->sections(), 'badge', 'dir'), 'is_string'),
            $config->languagePrefix(),
            $localUrls,
            Translator::forConfig($config),
        );
    }

    /**
     * 相対ファイルパス(news/a.md)のページの URL(サイト内パス、base なし)。
     * その言語の訳(news/a.en.md)があればそれ、ほかの言語のファイルを直接指したときはその言語の URL。
     */
    public function urlForFile(string $relFile): string
    {
        $page = $this->index?->findByFile($relFile) ?? $this->index?->findByGroup($relFile);
        if ($page !== null) {
            return $page['url'];
        }
        $other = $this->index?->all()->findByFile($relFile);
        if ($other !== null) {
            return $other['path'] ?? $other['url'];
        }
        return Paths::fileToUrl($relFile, $this->trailingSlash);
    }

    /** ページへのリンクなら、言語の URL の印を付ける(/about/ → /en/about/)。 */
    public function localize(string $sitePath): string
    {
        if ($this->languagePrefix === '' || $sitePath === '' || $sitePath[0] !== '/' || str_starts_with($sitePath, '//')) {
            return $sitePath;
        }
        $path = rawurldecode((string) preg_replace('/[?#].*$/s', '', $sitePath));
        if (isset($this->localUrls[$path]) || $this->index?->findByUrl($path) !== null) {
            return $this->languagePrefix . $sitePath;
        }
        return $sitePath;
    }

    /** サイト内パスに(言語の印と)base を付け、各部分をパーセントエンコードした URL。 */
    public function href(string $sitePath): string
    {
        if ($sitePath === '' || $sitePath[0] !== '/' || str_starts_with($sitePath, '//')) {
            return $sitePath;
        }
        $sitePath = $this->localize($sitePath);
        preg_match('/^([^?#]*)(.*)$/s', $sitePath, $m);
        $encoded = implode('/', array_map(static fn ($s) => rawurlencode(rawurldecode($s)), explode('/', $m[1])));
        return $this->basePath . $encoded . $m[2];
    }

    /** @param array<string, scalar|null> $params */
    public function t(string $key, array $params = []): string
    {
        return $this->strings->t($key, $params);
    }
}
