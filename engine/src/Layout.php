<?php

declare(strict_types=1);

namespace Mdweb;

/**
 * レイアウトテンプレート(PHP)にページ内容を流し込む。
 *
 * テーマ: レイアウトは次の順に探す。
 *   1. 公開ディレクトリの _theme/layouts/<名前>.php(サイト独自)
 *   2. エンジン同梱のテーマ(_site.yml の theme。既定は standard)の layouts/<名前>.php
 *   レイアウト名の候補 = front matter の layout → カテゴリー(コレクション)の layout → コレクション名 → post
 *     (記事)/ トップは home / カテゴリーの自動一覧は list → default
 *   どれもなければエンジン同梱の最小レイアウト(docs テーマ)。
 *   部品は partials/<名前>.php。テンプレートから $partial('名前') で読み込む(_theme/partials が優先)。
 *   テーマの CSS・画像など公開するファイルは、公開ディレクトリの theme/ に置く(更新用 zip には含まれない)。
 *
 * 多言語: Config・PageIndex は、表示する言語のもの(forLanguage)を渡す。テンプレートには
 *   $language(言語の名前)、$lang(HTML の lang)、$languages(言語の切り替え)、$alternates(hreflang)、
 *   $t('key')(文言の辞書)を渡す。$url('/about/') は、その言語のページがあれば言語の印を付ける。
 */
final class Layout
{
    /**
     * @param array{title: ?string, content: string, currentUrl: string, headings?: list<array{depth: int, id: string, text: string}>, description?: ?string, date?: ?string, hasH1?: bool, entry?: ?array, data?: array, layout?: ?string, pickup?: string, home?: ?array{intro: string, list: string}} $page
     */
    public static function render(Config $config, PageIndex $index, array $page): string
    {
        $siteTitle = (string) $config->get('site_title');
        $title = $page['title'] ?? null;
        $base = $config->basePath();
        $entry = $page['entry'] ?? null;
        $data = $page['data'] ?? [];
        $candidates = self::layoutCandidates($config, $entry, $data, $page['layout'] ?? null);
        $layout = $candidates[0];
        $site = new SiteNav($config, $index);
        $section = $site->sectionOf($page['currentUrl']);
        $ctx = RenderContext::forSite($config, $index);
        $plain = new RenderContext($base);
        $languages = array_map(
            static fn ($l) => $l + ['href' => $plain->href($l['path'])],
            $site->languageLinks($page['currentUrl'], $entry),
        );
        $content = $page['content'];
        $home = $page['home'] ?? null;
        if (!empty($entry['fallback'])) {
            // 訳がないので基本の言語の本文を出している(_site.yml の untranslated: fallback)
            $current = $config->languages()[$config->language()]['label'] ?? $config->language();
            $original = $config->languages()[$entry['lang']]['hreflang'] ?? $entry['lang'];
            $wrap = static fn (string $html): string => '<p class="md-untranslated">' . self::escape($ctx->t('untranslated', ['language' => $current])) . "</p>\n"
                . '<div lang="' . self::escape($original) . "\">\n{$html}</div>";
            $content = $wrap($content);
            if ($home !== null && trim($home['intro']) !== '') {
                $home['intro'] = $wrap($home['intro']);
            }
        }

        $vars = [
            'base' => $base,
            'lang' => (string) $config->get('lang'),
            'siteTitle' => $siteTitle,
            // トップページのタブ名はサイト名だけにする
            'pageTitle' => $title !== null && $title !== '' && $title !== $siteTitle && $page['currentUrl'] !== '/' ? "{$title} | {$siteTitle}" : $siteTitle,
            'description' => (string) (($page['description'] ?? null) ?: ($data['excerpt'] ?? null) ?: $config->get('description')),
            'content' => $content,
            // トップの注目記事の一覧(_site.yml の home.pickup。注目記事がなければ空)
            'pickup' => $page['pickup'] ?? '',
            // トップの本文と一覧を分けたもの(_site.yml の home.list で一覧を付けたとき。ほかは null で、$content に両方が入る)
            'homeIntro' => $home['intro'] ?? null,
            'homeList' => $home['list'] ?? null,
            // 本文に # 見出しがなければ、テンプレートがタイトルを見出しとして出す(WordPress から移行したページなど)
            'title' => $title,
            'showTitle' => $title !== null && $title !== '' && !($page['hasH1'] ?? true),
            'date' => $page['date'] ?? null,
            // ナビには、コレクション(ニュース・実績など、一覧で見せるページ)と nav: false のページ以外を並べる
            'nav' => self::nav(array_values(array_filter($index->pages, static fn ($p) => ($p['collection'] ?? null) === null && ($p['nav'] ?? true))), $page['currentUrl'], $base, $ctx),
            'toc' => self::toc($page['headings'] ?? [], $ctx->t('toc')),
            // テーマ向け
            'layout' => $layout,
            'currentUrl' => $page['currentUrl'],
            'page' => ($entry ?? []) + ['data' => $data, 'url' => $page['currentUrl'], 'title' => $title],
            'index' => $index,
            // メニュー([{title, url, children: [{title, url}]}])と言語切り替え
            'menu' => $site->menu(),
            'langSwitch' => $site->langSwitch(),
            // 多言語: 言語の切り替え([{code, label, hreflang, href, current, available}])と、訳のある言語の URL(hreflang)
            'language' => $config->language(),
            'languages' => $languages,
            'alternates' => array_values(array_filter($languages, static fn ($l) => $l['available'])),
            't' => static fn (string $key, array $params = []): string => $ctx->t($key, $params),
            'breadcrumbs' => $site->breadcrumbs($page['currentUrl'], $title),
            // 現在のカテゴリー(_site.yml の sections の項目)と、その子ページ($childrenOf('/about/'))
            'section' => $section,
            'sections' => $config->sections(),
            'childrenOf' => static fn (string $url): array => $site->childrenOf($url, $config->section(explode('/', trim($url, '/'))[0])['order'] ?? []),
            'tagLabels' => $config->tagLabels(),
            'cfg' => static fn (string $key, mixed $default = null): mixed => $config->get($key, $default),
            'url' => static fn (?string $path): string => $ctx->href((string) $path),
            // エンジンの CSS・JS の URL。版番号を付けて、エンジンを更新したときにブラウザに古いファイルを使わせない
            'asset' => static fn (string $file): string => $ctx->href('/assets/' . $file) . '?v=' . Config::VERSION,
            'isCurrent' => static function (string $url) use ($page): bool {
                $current = rawurldecode($page['currentUrl']);
                if ($url === '/') {
                    return $current === '/';
                }
                $url = rtrim($url, '/');
                return $current === $url || str_starts_with($current, $url . '/');
            },
        ];

        $themeDirs = [$config->contentDir() . '/_theme', $config->themeDir()];
        foreach ($candidates as $name) {
            if (!preg_match('/^[\w-]+$/', $name)) {
                continue;
            }
            foreach ($themeDirs as $dir) {
                if (is_file("{$dir}/layouts/{$name}.php")) {
                    return self::renderTemplate("{$dir}/layouts/{$name}.php", $vars, $themeDirs);
                }
            }
        }
        return self::renderTemplate((string) $config->get('template'), $vars, $themeDirs);
    }

    /**
     * レイアウト名の候補(先にあるものから使う)。
     * @param array<string, mixed> $data
     * @return non-empty-list<string>
     */
    private static function layoutCandidates(Config $config, ?array $entry, array $data, ?string $requested): array
    {
        $names = [];
        if ($requested !== null) {
            $names[] = $requested;
        }
        if (isset($data['layout']) && is_string($data['layout'])) {
            $names[] = $data['layout'];
        } elseif (isset($entry['layout']) && is_string($entry['layout'])) {
            $names[] = $entry['layout']; // 訳文は基本の言語のページの layout を引き継ぐ
        }
        $collection = $entry['collection'] ?? null;
        if ($collection !== null) {
            $names[] = $config->collections()[$collection]['layout'] ?? null;
            $names[] = $collection;
            $names[] = 'post';
        } elseif (($entry['url'] ?? null) === '/') {
            $names[] = 'home';
        }
        $names[] = 'default';
        return array_values(array_unique(array_filter($names, 'is_string')));
    }

    /**
     * @param array<string, mixed> $vars
     * @param list<string> $themeDirs
     */
    private static function renderTemplate(string $file, array $vars, array $themeDirs): string
    {
        $vars['e'] = static fn ($value): string => self::escape($value);
        // $partial('header') で partials/header.php を同じ変数で読み込む(_theme/ が優先)
        $vars['partial'] = static function (string $name, array $extra = []) use (&$vars, $themeDirs): string {
            if (!preg_match('/^[\w-]+$/', $name)) {
                return '';
            }
            foreach ($themeDirs as $dir) {
                if (is_file("{$dir}/partials/{$name}.php")) {
                    return self::capture("{$dir}/partials/{$name}.php", $extra + $vars);
                }
            }
            return '';
        };
        return self::capture($file, $vars);
    }

    /** @param array<string, mixed> $vars */
    private static function capture(string $file, array $vars): string
    {
        $render = static function (string $__file, array $__vars): void {
            extract($__vars, EXTR_SKIP);
            require $__file;
        };
        ob_start();
        try {
            $render($file, $vars);
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /** @param list<array{url: string, title: string}> $pages */
    public static function nav(array $pages, string $currentUrl, string $base = '', ?RenderContext $ctx = null): string
    {
        $ctx ??= new RenderContext($base);
        if (!$pages) {
            return '';
        }
        $current = self::normalizeUrl($currentUrl);
        $items = [];
        foreach ($pages as $page) {
            $segments = count(array_filter(explode('/', $page['url']), 'strlen'));
            $depth = max(0, $segments - (str_ends_with($page['url'], '/') ? 1 : 0) - 1);
            $aria = self::normalizeUrl($page['url']) === $current ? ' aria-current="page"' : '';
            $items[] = sprintf(
                '<li class="depth-%d"><a href="%s"%s>%s</a></li>',
                $depth,
                self::escape($ctx->href($page['url'])),
                $aria,
                self::escape($page['title']),
            );
        }
        return "<ul>\n" . implode("\n", $items) . "\n</ul>";
    }

    /** @param list<array{depth: int, id: string, text: string}> $headings */
    public static function toc(array $headings, string $label = '目次'): string
    {
        $items = array_values(array_filter($headings, static fn ($h) => $h['depth'] === 2 || $h['depth'] === 3));
        if (count($items) < 2) {
            return '';
        }
        $list = array_map(
            static fn ($h) => sprintf('<li class="toc-h%d"><a href="#%s">%s</a></li>', $h['depth'], self::escape(rawurlencode($h['id'])), self::escape($h['text'])),
            $items,
        );
        return '<p class="toc-title">' . self::escape($label) . "</p>\n<ul>\n" . implode("\n", $list) . "\n</ul>";
    }

    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function normalizeUrl(string $url): string
    {
        $url = rawurldecode($url);
        return strlen($url) > 1 ? rtrim($url, '/') : $url;
    }
}
