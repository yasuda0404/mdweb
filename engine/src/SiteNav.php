<?php

declare(strict_types=1);

namespace Mdweb;

use Symfony\Component\Yaml\Yaml;

/**
 * メニュー・パンくずなど、フォルダの構成から作るサイトの案内。
 *
 * メニューは _site.yml の sections の順に並べ、固定ページ型のカテゴリーは子ページをサブメニューにする。
 * 記事型のカテゴリーは、submenu を書いたときだけ記事(新しい順)をサブメニューにする。
 * 多言語のサイトでは、言語で絞り込んだ索引(PageIndex::forLanguage)を渡す。URL は言語の印を除いた URL のまま扱い、
 * 出力するときに RenderContext::href が印を付ける。その言語のページが 1 つもないカテゴリーはメニューに出さない。
 * 旧形式の _site/menu.yml があれば、そちらを使う。
 */
final class SiteNav
{
    public function __construct(private readonly Config $config, private readonly PageIndex $index)
    {
    }

    /**
     * グローバルメニュー。
     * @return list<array{title: string, url: string, children: list<array{title: string, url: string}>}>
     */
    public function menu(): array
    {
        $legacy = $this->legacyMenu();
        if ($legacy !== null) {
            return $legacy['items'];
        }
        $items = [];
        foreach ($this->config->sections() as $s) {
            if (!$s['menu']) {
                continue;
            }
            $url = $this->sectionUrl($s);
            if ($this->config->isMultilingual() && !$this->hasPages($s)) {
                continue;
            }
            $children = [];
            if ($s['top_link'] !== null) {
                $children[] = ['title' => $s['top_link'], 'url' => $url];
            }
            if ($s['type'] === 'pages') {
                foreach ($this->childrenOf($url, $s['order']) as $p) {
                    $children[] = ['title' => $p['title'], 'url' => $p['url']];
                }
            } elseif ($s['submenu'] > 0) {
                foreach (array_slice($this->index->collection([$s['dir']]), 0, $s['submenu']) as $p) {
                    $children[] = ['title' => $p['title'], 'url' => $p['url']];
                }
            }
            $item = ['title' => $s['title'], 'url' => $url, 'children' => $children] + ($s['sub'] !== null ? ['sub' => $s['sub']] : []);
            // フッターの欄(footer_posts を書いた記事型のカテゴリーは、最新の記事をその件数だけ)
            if ($s['type'] === 'posts' && $s['footer_posts'] > 0) {
                $item['footer_children'] = array_map(
                    static fn ($p) => ['title' => $p['title'], 'url' => $p['url']],
                    array_slice($this->index->collection([$s['dir']]), 0, $s['footer_posts']),
                );
            }
            $items[] = $item;
        }
        return $items;
    }

    /**
     * 言語切り替えのリンク(_site.yml の site.lang_switch、旧形式は menu.yml の lang_switch)。
     * @return array{title: string, url: string}|null
     */
    public function langSwitch(): ?array
    {
        $switch = $this->legacyMenu()['lang_switch'] ?? $this->config->get('lang_switch');
        return is_array($switch) && isset($switch['url']) ? ['title' => (string) ($switch['title'] ?? $switch['url']), 'url' => (string) $switch['url']] : null;
    }

    /** カテゴリーに、いまの言語のページがあるか。 */
    private function hasPages(array $section): bool
    {
        $url = $this->sectionUrl($section);
        if ($this->index->findByUrl($url) !== null) {
            return true;
        }
        return $section['type'] === 'posts'
            ? $this->index->collection([$section['dir']]) !== []
            : $this->index->children($url) !== [];
    }

    /**
     * 言語の切り替え(多言語のサイトのとき)。いまのページの各言語版へのリンク。
     * その言語の訳がなければ、その言語のトップへ。
     * @param ?array<string, mixed> $entry いまのページ(索引の項目)
     * @return list<array{code: string, label: string, hreflang: string, path: string, current: bool, available: bool, base: bool}>
     */
    public function languageLinks(string $currentUrl, ?array $entry): array
    {
        if (!$this->config->isMultilingual()) {
            return [];
        }
        $current = rawurldecode($currentUrl);
        $translations = isset($entry['group']) ? $this->index->translations($entry['group']) : [];
        $everywhere = $current === '/' || $this->isPostsList($current);
        $links = [];
        foreach ($this->config->languages() as $code => $l) {
            if ($code === $this->config->language()) {
                [$path, $available] = [$l['prefix'] . $current, !isset($entry['fallback'])];
            } elseif (isset($translations[$code])) {
                [$path, $available] = [$l['prefix'] . $translations[$code]['url'], true];
            } elseif ($everywhere) {
                [$path, $available] = [$l['prefix'] . $current, true];
            } else {
                [$path, $available] = [$l['prefix'] . '/', false];
            }
            $links[] = ['code' => $code, 'label' => $l['label'], 'hreflang' => $l['hreflang'], 'path' => $path, 'current' => $code === $this->config->language(), 'available' => $available, 'base' => $l['base']];
        }
        return $links;
    }

    /** URL が記事型カテゴリーの一覧(/news/)か。 */
    private function isPostsList(string $url): bool
    {
        $section = $this->sectionOf($url);
        return $section !== null && $section['type'] === 'posts' && $url === $this->sectionUrl($section);
    }

    /** URL が属するカテゴリー(先頭のフォルダ)。 */
    public function sectionOf(string $url): ?array
    {
        $first = explode('/', trim(rawurldecode($url), '/'))[0];
        return $first === '' ? null : $this->config->section($first);
    }

    /** カテゴリーの一覧ページの URL(/news/)。 */
    public function sectionUrl(array $section): string
    {
        return '/' . $section['dir'] . '/';
    }

    /**
     * パンくず(トップから現在のページまで)。間のページがなければ飛ばす。
     * @return list<array{title: string, url: string}>
     */
    public function breadcrumbs(string $url, ?string $currentTitle = null): array
    {
        $url = rawurldecode($url);
        $chain = [];
        for ($u = $url; $u !== null; $u = PageIndex::parentUrl($u)) {
            $title = $u === $url && $currentTitle !== null ? $currentTitle : $this->titleOf($u);
            if ($title !== null) {
                array_unshift($chain, ['title' => $title, 'url' => $u]);
            }
        }
        if (!$chain || $chain[0]['url'] !== '/') {
            array_unshift($chain, ['title' => 'Home', 'url' => '/']);
        }
        return $chain;
    }

    /**
     * URL のすぐ下のページ。order(子フォルダ・ファイル名の並び)→ front matter の order → タイトル順。
     * @param list<string> $order
     * @return list<array<string, mixed>>
     */
    public function childrenOf(string $url, array $order = []): array
    {
        $pages = $this->index->children($url);
        $rank = array_flip($order);
        usort($pages, static function ($a, $b) use ($rank) {
            $ka = $rank[self::lastSegment($a['url'])] ?? PHP_INT_MAX;
            $kb = $rank[self::lastSegment($b['url'])] ?? PHP_INT_MAX;
            return [$ka, $a['order'], mb_strtolower($a['title'])] <=> [$kb, $b['order'], mb_strtolower($b['title'])];
        });
        return $pages;
    }

    private static function lastSegment(string $url): string
    {
        $parts = explode('/', trim($url, '/'));
        return (string) end($parts);
    }

    private function titleOf(string $url): ?string
    {
        if ($url === '/') {
            return $this->index->findByUrl('/')['title'] ?? 'Home';
        }
        $page = $this->index->findByUrl($url) ?? $this->index->findByUrl(rtrim($url, '/'));
        if ($page !== null) {
            return $page['title'];
        }
        $section = $this->sectionOf($url);
        return $section !== null && '/' . $section['dir'] . '/' === rtrim($url, '/') . '/' ? $section['title'] : null;
    }

    /** @return array{items: list<array>, lang_switch: mixed}|null */
    private function legacyMenu(): ?array
    {
        $file = $this->config->contentDir() . '/_site/menu.yml';
        if (!is_file($file)) {
            return null;
        }
        $yml = Yaml::parseFile($file);
        if (!is_array($yml)) {
            return null;
        }
        $lang = (string) $this->config->get('lang');
        $items = $yml[$lang] ?? $yml['ja'] ?? $yml['main'] ?? (array_is_list($yml) ? $yml : []);
        $norm = static fn (array $i): array => [
            'title' => (string) ($i['title'] ?? ''),
            'url' => (string) ($i['url'] ?? '/'),
            'children' => array_map(static fn ($c) => ['title' => (string) ($c['title'] ?? ''), 'url' => (string) ($c['url'] ?? '/')], (array) ($i['children'] ?? [])),
        ] + $i;
        return ['items' => array_values(array_map($norm, array_filter((array) $items, 'is_array'))), 'lang_switch' => $yml['lang_switch'] ?? null];
    }
}
