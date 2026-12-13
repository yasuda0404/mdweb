<?php

declare(strict_types=1);

namespace Mdweb;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\MarkdownConverter;

/**
 * Markdown → HTML 変換。
 */
final class Markdown
{
    /**
     * @param string $relFile 公開ディレクトリからの相対パス。相対リンクの解決に使う
     * @return array{html: string, title: ?string, data: array<string, mixed>, headings: list<array{depth: int, id: string, text: string}>}
     */
    public static function render(string $source, string $relFile = 'index.md', ?RenderContext $ctx = null): array
    {
        $ctx ??= new RenderContext();
        ['data' => $data, 'body' => $body] = FrontMatter::parse($source);

        // 記法ブロック(::: name)は先に取り出し、中身は同じ設定で再帰的に変換する
        $directives = new Directives($ctx, static fn (string $md): string => self::render($md, $relFile, $ctx)['html']);
        $body = $directives->extract($body);

        $html = self::converter($relFile, $ctx)->convert($body)->getContent();
        $html = $directives->restore($html);
        $headings = self::headings($html);

        $title = isset($data['title']) && $data['title'] !== '' ? (string) $data['title'] : null;
        foreach ($headings as $h) {
            if ($title === null && $h['depth'] === 1) {
                $title = $h['text'];
            }
        }

        return ['html' => $html, 'title' => $title, 'data' => $data, 'headings' => $headings];
    }

    /**
     * Markdown 内の相対リンクをサイトの絶対 URL に変換する。
     *   (guide/index.md 内で) setup.md#install -> /guide/setup#install
     *   (guide/setup.md 内で) ../images/a.png  -> /images/a.png
     * スキーム付き URL・ページ内リンクはそのまま。
     * サブディレクトリに置いたとき($basePath = "/mdweb")は、サイト内の URL と "/" で始まるリンクに付ける。
     * $localize: サイト内パスに言語の URL の印を付ける(RenderContext::localize。/about/ → /en/about/)。
     */
    public static function resolveHref(string $href, string $relFile, string $basePath = '', ?\Closure $urlForFile = null, ?\Closure $localize = null): string
    {
        if ($href !== '' && $href[0] === '/' && !str_starts_with($href, '//')) {
            return $basePath . ($localize ? $localize($href) : $href);
        }
        if ($href === '' || preg_match('~^([a-z][a-z\d+.-]*:|//|#|\?)~i', $href)) {
            return $href;
        }
        preg_match('/^([^?#]*)(.*)$/s', $href, $m);
        [$target, $suffix] = [$m[1], $m[2]];
        if ($target === '') {
            return $href;
        }

        $dir = dirname($relFile);
        $joined = Paths::normalize(($dir === '.' ? '' : $dir . '/') . rawurldecode($target));
        if ($joined === null) {
            return $href;
        }
        if (str_ends_with($target, '/') && $joined !== '') {
            $joined .= '/';
        }
        $url = str_ends_with($joined, '.md') ? ($urlForFile ? $urlForFile($joined) : Paths::fileToUrl($joined)) : '/' . $joined;
        return $basePath . self::encodePath($localize ? $localize($url) : $url) . $suffix;
    }

    private static function converter(string $relFile, RenderContext $ctx): MarkdownConverter
    {
        $environment = new Environment([
            // 書き手=サイト管理者を前提に、Markdown 中の生 HTML を許可する
            'html_input' => 'allow',
            'allow_unsafe_links' => false,
            'heading_permalink' => [
                'html_class' => 'anchor',
                'id_prefix' => '',
                'fragment_prefix' => '',
                'apply_id_to_heading' => true,
                'insert' => 'before',
                'symbol' => '#',
                'title' => '',
                'aria_hidden' => true,
            ],
            'external_link' => [
                'internal_hosts' => [],
                'open_in_new_window' => true,
            ],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new GithubFlavoredMarkdownExtension());
        $environment->addExtension(new HeadingPermalinkExtension());
        $environment->addExtension(new ExternalLinkExtension());

        $urlForFile = $ctx->urlForFile(...);
        $localize = $ctx->localize(...);
        $environment->addEventListener(DocumentParsedEvent::class, static function (DocumentParsedEvent $event) use ($relFile, $ctx, $urlForFile, $localize): void {
            foreach ($event->getDocument()->iterator() as $node) {
                if ($node instanceof Link) {
                    $node->setUrl(self::resolveHref($node->getUrl(), $relFile, $ctx->basePath, $urlForFile, $localize));
                } elseif ($node instanceof Image) {
                    $node->setUrl(self::resolveHref($node->getUrl(), $relFile, $ctx->basePath, $urlForFile));
                }
                if ($node instanceof Image) {
                    $node->data->set('attributes/loading', 'lazy');
                }
            }
        }, 10); // ExternalLink の処理より先に URL を確定させる

        return new MarkdownConverter($environment);
    }

    /** @return list<array{depth: int, id: string, text: string}> */
    private static function headings(string $html): array
    {
        preg_match_all('~<h([1-6])\b[^>]*\bid="([^"]+)"[^>]*>(.*?)</h\1>~s', $html, $matches, PREG_SET_ORDER);
        $headings = [];
        foreach ($matches as [, $depth, $id, $inner]) {
            // 先頭のアンカー(#)を除いてテキスト化
            $inner = preg_replace('~<a\b[^>]*class="anchor"[^>]*>.*?</a>~s', '', $inner) ?? $inner;
            $headings[] = [
                'depth' => (int) $depth,
                'id' => html_entity_decode($id, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'text' => trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            ];
        }
        return $headings;
    }

    private static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
