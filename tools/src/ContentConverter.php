<?php

declare(strict_types=1);

namespace Mdweb\Migrate;

use League\HTMLToMarkdown\Converter\TableConverter;
use League\HTMLToMarkdown\HtmlConverter;

/**
 * WordPress の本文(クラシックエディタの HTML + ショートコード)を Markdown に変換する。
 *
 * 1. ショートコードを処理する
 *    - [caption] [button] [fancy_link] [list] … HTML に置き換える
 *    - [column] [note] [gmap] [media] [custom_gallery]、動画の iframe・URL だけの行
 *      … mdweb の記法ブロック(::: name)にして、変換が終わるまで目印に置き換えておく
 * 2. WordPress の自動段落(空行 = 段落、改行 = <br>)を HTML にする
 * 3. リンク・画像の URL を書き換える(旧ドメイン → サイト内パス、uploads → /uploads/)
 * 4. HTML → Markdown
 * 5. 目印を記法ブロックに戻す
 */
final class ContentConverter
{
    private const BLOCK_TAGS = 'table|thead|tfoot|caption|col|colgroup|tbody|tr|td|th|div|dl|dd|dt|ul|ol|li|pre|form|map|area|blockquote|address|style|p|h[1-6]|hr|fieldset|legend|section|article|aside|header|footer|nav|figure|figcaption|iframe|script|noscript';

    /** @var array<string, string> 目印 => Markdown */
    private array $blocks = [];

    /** @var array<string, true> 参照している /uploads/ のファイル */
    public array $uploads = [];

    /** @var list<string> 手で確認すべき点 */
    public array $warnings = [];

    private HtmlConverter $html2md;

    /**
     * @param string $siteHost 旧サイトのホスト名(xooms.co.jp)
     * @param \Closure(int): list<array{path: string, alt: string, title: string}> $galleryImages
     */
    public function __construct(private readonly string $siteHost, private readonly \Closure $galleryImages)
    {
        $this->html2md = new HtmlConverter([
            'header_style' => 'atx',
            'strip_tags' => false,
            'remove_nodes' => '',
            'hard_break' => false,
            'list_item_style' => '-',
            'preserve_comments' => false,
            'use_autolinks' => false,
        ]);
        $this->html2md->getEnvironment()->addConverter(new TableConverter());
    }

    /**
     * @param string $html 本文
     * @param string $pageUrl その投稿の旧 URL(相対リンクの基準)
     * @param int $postId ギャラリー([custom_gallery])の画像を探すため
     */
    public function convert(string $html, string $pageUrl, int $postId): string
    {
        $html = str_replace(["\r\n", "\r"], "\n", $html);
        $html = $this->shortcodesToHtml($html, $pageUrl);
        $html = $this->shortcodesToBlocks($html, $pageUrl, $postId);
        $html = $this->autop($html);
        $html = $this->rewriteUrls($html, $pageUrl);
        $markdown = $this->html2md->convert($html);
        return $this->finish($markdown);
    }

    /** 目印を記法ブロックに戻し、空行を整える。 */
    private function finish(string $markdown): string
    {
        // 目印は段落や <p> に包まれていることがある。行ごと置き換える
        $markdown = preg_replace_callback('/^[ \t]*(MDWEBBLOCK\d+X)[ \t]*$/m', fn ($m) => "\n" . ($this->blocks[$m[1]] ?? $m[1]) . "\n", $markdown) ?? $markdown;
        // 行の途中に残った目印(リストの中など)
        $markdown = preg_replace_callback('/MDWEBBLOCK\d+X/', function ($m) {
            $this->warnings[] = '記法ブロックが文中・リスト内にあり、位置を確認してください';
            return "\n\n" . ($this->blocks[$m[0]] ?? $m[0]) . "\n\n";
        }, $markdown) ?? $markdown;
        // <br> 由来の改行(行末の空白 2 つ)は、エディタで消えないよう行末の "\" にする
        $markdown = preg_replace("/(?<=\S) {2,}$/m", '\\', $markdown) ?? $markdown;
        $markdown = preg_replace("/[ \t]+$/m", '', $markdown) ?? $markdown;
        $markdown = preg_replace("/\n{3,}/", "\n\n", $markdown) ?? $markdown;
        return trim($markdown) . "\n";
    }

    // ---------------------------------------------------------------- ショートコード → HTML

    private function shortcodesToHtml(string $html, string $pageUrl): string
    {
        // [caption ...]<a><img></a> キャプション[/caption] → 画像(キャプションは title 属性)
        $html = preg_replace_callback('~\[caption\b([^\]]*)\](.*?)\[/caption\]~s', function ($m) {
            $inner = trim($m[2]);
            if (!preg_match('~^((?:<a\b[^>]*>\s*)?<img\b[^>]*>(?:\s*</a>)?)(.*)$~s', $inner, $parts)) {
                $this->warnings[] = '[caption] の中身が画像ではありません';
                return $inner;
            }
            $caption = trim(strip_tags($parts[2]));
            if (self::isCameraText($caption)) {
                $caption = '';
            }
            $image = $parts[1];
            if ($caption !== '') {
                $image = preg_replace('~<img\b~', '<img data-mdweb-caption="' . htmlspecialchars($caption, ENT_QUOTES) . '"', $image, 1) ?? $image;
            }
            return "\n\n" . $image . "\n\n";
        }, $html) ?? $html;

        // [button link="..."]文字[/button]、[fancy_link link="..."]文字[/fancy_link] → リンク
        $html = preg_replace_callback('~\[(button|fancy_link)\b([^\]]*)\](.*?)\[/\1\]~s', function ($m) {
            $link = $this->attr($m[2], 'link') ?? '#';
            return '<a href="' . htmlspecialchars($link, ENT_QUOTES) . '">' . trim($m[3]) . '</a>';
        }, $html) ?? $html;

        // [list style="..."]<ul>...</ul>[/list] → 中身のリストだけ(アイコンの種類は捨てる)
        $html = preg_replace('~\[list\b[^\]]*\](.*?)\[/list\]~s', '$1', $html) ?? $html;

        return $html;
    }

    // ---------------------------------------------------------------- ショートコード → 記法ブロック

    private function shortcodesToBlocks(string $html, string $pageUrl, int $postId): string
    {
        // 続けて並んだ [column] をひとまとめにする
        $html = preg_replace_callback('~(?:\[column\b[^\]]*\].*?\[/column\]\s*)+~s', function ($m) use ($pageUrl, $postId) {
            preg_match_all('~\[column\b([^\]]*)\](.*?)\[/column\]~s', $m[0], $cols, PREG_SET_ORDER);
            // 幅の合計が 1 になるごとに 1 行(::: columns 1 つ)にする
            $rows = [];
            $row = ['sizes' => [], 'bodies' => [], 'total' => 0.0];
            foreach ($cols as [, $attrs, $body]) {
                $size = $this->attr($attrs, 'size') ?? '1-2';
                [$num, $den] = array_map('intval', explode('-', $size) + [1, 2]);
                $row['sizes'][] = $size;
                $row['bodies'][] = trim($this->nested($body, $pageUrl, $postId));
                $row['total'] += $den > 0 ? $num / $den : 0.5;
                if ($row['total'] >= 0.999) {
                    $rows[] = $row;
                    $row = ['sizes' => [], 'bodies' => [], 'total' => 0.0];
                }
            }
            if ($row['sizes']) {
                $rows[] = $row;
            }
            $this->warnings[] = '[column] を ::: columns に変換しました(段組みの見た目を確認してください)';
            $out = '';
            foreach ($rows as $r) {
                $out .= $this->block('::: columns ' . implode(' ', $r['sizes']) . "\n" . implode("\n\n---\n\n", $r['bodies']) . "\n:::");
            }
            return $out;
        }, $html) ?? $html;

        // [note color="..."]...[/note]
        $html = preg_replace_callback('~\[note\b[^\]]*\](.*?)\[/note\]~s', fn ($m) => $this->block("::: note\n" . trim($this->nested($m[1], $pageUrl, $postId)) . "\n:::"), $html) ?? $html;

        // [gmap address="..."]
        $html = preg_replace_callback('~\[gmap\b([^\]]*)\]~', function ($m) {
            $address = $this->attr($m[1], 'address');
            if ($address === null) {
                $this->warnings[] = '[gmap] に address がありません';
                return '';
            }
            return $this->block('::: map ' . $address . "\n:::");
        }, $html) ?? $html;

        // [media url="https://vimeo.com/..."]
        $html = preg_replace_callback('~\[media\b([^\]]*)\]~', function ($m) {
            $url = $this->attr($m[1], 'url') ?? '';
            return $this->videoBlock($url) ?? $this->unknown("[media url=\"{$url}\"]");
        }, $html) ?? $html;

        // <iframe src="https://www.youtube.com/embed/ID"> などの動画埋め込み
        $html = preg_replace_callback('~<iframe\b[^>]*\bsrc="([^"]+)"[^>]*>\s*</iframe>~i', fn ($m) => $this->videoBlock($m[1]) ?? $m[0], $html) ?? $html;

        // ニコニコ動画の旧埋め込み(http の script。https のページでは読み込めない)
        $html = preg_replace_callback('~<script\b[^>]*\bsrc="[^"]*nicovideo\.jp/thumb_watch/((?:sm|nm|so)\d+)[^"]*"[^>]*>\s*</script>\s*(?:<noscript>.*?</noscript>)?~is', fn ($m) => $this->block("::: niconico {$m[1]}\n:::"), $html) ?? $html;

        // URL だけの行(WordPress の自動埋め込み)
        $html = preg_replace_callback('~^[ \t]*(https?://(?:www\.)?(?:youtube\.com|youtu\.be|vimeo\.com)/\S+)[ \t]*$~mi', fn ($m) => $this->videoBlock($m[1]) ?? $m[0], $html) ?? $html;

        // [custom_gallery source="post" limit="12"] → 投稿に添付された画像
        $html = preg_replace_callback('~\[custom_gallery\b([^\]]*)\]~', function ($m) use ($postId) {
            $images = ($this->galleryImages)($postId);
            $limit = (int) ($this->attr($m[1], 'limit') ?? 0);
            if ($limit > 0) {
                $images = array_slice($images, 0, $limit);
            }
            if (!$images) {
                $this->warnings[] = '[custom_gallery] に表示する添付画像がありません';
                return '';
            }
            $lines = [];
            foreach ($images as $image) {
                $this->recordUpload($image['path']);
                $lines[] = '![' . $this->escapeAlt($image['alt']) . '](' . $this->encodePath($image['path']) . ')';
            }
            return $this->block("::: gallery\n" . implode("\n", $lines) . "\n:::");
        }, $html) ?? $html;

        // 残ったショートコード
        if (preg_match_all('~\[/?([a-z_][a-z0-9_-]*)\b[^\]]*\]~i', $html, $m)) {
            foreach (array_unique($m[1]) as $name) {
                $this->warnings[] = "未対応のショートコード [{$name}] が残っています";
            }
        }
        return $html;
    }

    private function videoBlock(string $url): ?string
    {
        if (preg_match('~(?:youtube\.com/(?:embed/|watch\?(?:.*&)?v=)|youtu\.be/)([\w-]{6,})~', $url, $m)) {
            return $this->block("::: youtube {$m[1]}\n:::");
        }
        if (preg_match('~vimeo\.com/(?:video/)?(\d+)~', $url, $m)) {
            return $this->block("::: vimeo {$m[1]}\n:::");
        }
        return null;
    }

    private function nested(string $html, string $pageUrl, int $postId): string
    {
        // 入れ子の中身も同じ手順で変換する(目印は共有)
        $html = $this->shortcodesToBlocks($html, $pageUrl, $postId);
        $html = $this->autop($html);
        $html = $this->rewriteUrls($html, $pageUrl);
        return $this->finish($this->html2md->convert($html));
    }

    private function block(string $markdown): string
    {
        $key = 'MDWEBBLOCK' . count($this->blocks) . 'X';
        $this->blocks[$key] = $markdown;
        return "\n\n{$key}\n\n";
    }

    private function unknown(string $text): string
    {
        $this->warnings[] = "変換できない埋め込み: {$text}";
        return $text;
    }

    private function attr(string $attrs, string $name): ?string
    {
        if (preg_match('/\b' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|(\S+))/', $attrs, $m)) {
            return html_entity_decode($m[1] !== '' ? $m[1] : ($m[2] ?? '') . ($m[3] ?? ''), ENT_QUOTES, 'UTF-8');
        }
        return null;
    }

    // ---------------------------------------------------------------- 自動段落

    /**
     * WordPress の自動段落の簡易版。空行で段落、段落内の改行は <br>。
     * ブロック要素で始まる塊は包まない。
     */
    public function autop(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }
        // <pre> の中は触らない
        $pres = [];
        $html = preg_replace_callback('~<pre\b.*?</pre>~is', function ($m) use (&$pres) {
            $key = '<pre data-mdweb-pre="' . count($pres) . '"></pre>';
            $pres[$key] = $m[0];
            return $key;
        }, $html) ?? $html;

        $blocks = self::BLOCK_TAGS;
        // ブロック要素の前後で段落を区切る
        $html = preg_replace("~(<(?:{$blocks})\b[^>]*>)~i", "\n\n$1", $html) ?? $html;
        $html = preg_replace("~(</(?:{$blocks})>)~i", "$1\n\n", $html) ?? $html;

        $out = [];
        foreach (preg_split("/\n\s*\n/", $html) ?: [] as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }
            if (preg_match("~^</?(?:{$blocks})\b~i", $chunk)) {
                $out[] = $chunk;
                continue;
            }
            if (preg_match('/^MDWEBBLOCK\d+X$/', $chunk)) {
                $out[] = "<p>{$chunk}</p>"; // 1 行に独立させる(隣の目印と同じ行にまとめられないように)
                continue;
            }
            $out[] = '<p>' . preg_replace("/\s*\n\s*/", "<br />\n", $chunk) . '</p>';
        }
        $html = implode("\n\n", $out);
        return strtr($html, $pres);
    }

    // ---------------------------------------------------------------- URL の書き換え

    private function rewriteUrls(string $html, string $pageUrl): string
    {
        if (trim($html) === '') {
            return $html;
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="mdweb-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($doc);
        foreach ($xpath->query('//a[@href]') ?: [] as $a) {
            /** @var \DOMElement $a */
            $a->setAttribute('href', $this->mapUrl($a->getAttribute('href'), $pageUrl));
            foreach (['target', 'rel', 'title'] as $attr) {
                if ($attr !== 'title' || $a->getAttribute('title') === trim($a->textContent)) {
                    $a->removeAttribute($attr);
                }
            }
        }
        foreach ($xpath->query('//img[@src]') ?: [] as $img) {
            /** @var \DOMElement $img */
            $img->setAttribute('src', $this->mapUrl($img->getAttribute('src'), $pageUrl));
            // title は [caption] のキャプションだけを残す(WordPress が付けた添付ファイル名などは捨てる)
            $caption = $img->getAttribute('data-mdweb-caption');
            $caption !== '' ? $img->setAttribute('title', $caption) : $img->removeAttribute('title');
            if (self::isCameraText($img->getAttribute('alt'))) {
                $img->setAttribute('alt', '');
            }
            foreach (['data-mdweb-caption', 'srcset', 'sizes', 'class', 'width', 'height', 'loading', 'decoding', 'fetchpriority'] as $attr) {
                $img->removeAttribute($attr);
            }
        }
        foreach ($xpath->query('//script|//noscript') ?: [] as $node) {
            $this->warnings[] = '<' . $node->nodeName . '> が本文にあります(生 HTML のまま残しました)';
        }
        // 元記事の打ち間違いのタグ(<kick> など、HTML にない要素)は外して中身だけ残す
        foreach (iterator_to_array($xpath->query('//kick') ?: []) as $node) {
            while ($node->firstChild) {
                $node->parentNode->insertBefore($node->firstChild, $node);
            }
            $node->parentNode->removeChild($node);
        }

        $root = $doc->getElementById('mdweb-root');
        $out = '';
        foreach ($root?->childNodes ?? [] as $child) {
            $out .= $doc->saveHTML($child);
        }
        return $out;
    }

    /**
     * 旧サイトの URL をサイト内パスにする。
     *   http://xooms.co.jp/wp2/wp-content/uploads/2013/08/a.jpg → /uploads/2013/08/a.jpg
     *   https://xooms.co.jp/project/foo/                         → /project/foo/
     *   ./access/(/about-us/ のページ内)                       → /about-us/access/
     */
    public function mapUrl(string $url, string $pageUrl): string
    {
        $url = trim($url);
        if ($url === '' || $url[0] === '#' || preg_match('~^(mailto|tel|javascript):~i', $url)) {
            return $url;
        }
        // parse_url は ASCII 以外の文字を "_" に置き換えてしまうので、先にパーセントエンコードしておく
        $url = preg_replace_callback('/[^\x21-\x7E]+/', static fn ($m) => rawurlencode($m[0]), $url) ?? $url;
        $absolute = $this->absolutize($url, $pageUrl);
        $parts = parse_url($absolute);
        $host = strtolower($parts['host'] ?? '');
        if ($host !== $this->siteHost && $host !== 'www.' . $this->siteHost) {
            return $url; // 外部サイト
        }
        $path = $parts['path'] ?? '/';
        $suffix = (isset($parts['query']) ? '?' . $parts['query'] : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');

        if (preg_match('~^/wp2/wp-content/uploads/(.+)$~', $path, $m)) {
            $file = rawurldecode($m[1]);
            $this->uploads[$file] = true;
            return $this->encodePath('/uploads/' . $file) . $suffix;
        }
        if (str_starts_with($path, '/wp2/')) {
            $this->warnings[] = "旧 WordPress 本体への URL: {$url}";
            return $url;
        }
        return $path . $suffix;
    }

    private function absolutize(string $url, string $base): string
    {
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $url)) {
            return $url;
        }
        $b = parse_url($base);
        $origin = ($b['scheme'] ?? 'https') . '://' . ($b['host'] ?? $this->siteHost);
        if (str_starts_with($url, '//')) {
            return ($b['scheme'] ?? 'https') . ':' . $url;
        }
        if ($url[0] === '/') {
            return $origin . $url;
        }
        $dir = preg_replace('~[^/]*$~', '', $b['path'] ?? '/');
        $path = $dir . $url;
        // ./ と ../ を解決
        $segments = [];
        foreach (explode('/', preg_replace('/[?#].*$/', '', $path)) as $seg) {
            if ($seg === '..') {
                array_pop($segments);
            } elseif ($seg !== '.') {
                $segments[] = $seg;
            }
        }
        preg_match('/[?#].*$/', $path, $q);
        $resolved = implode('/', $segments);
        if (str_ends_with($path, '/.') || str_ends_with(preg_replace('/[?#].*$/', '', $path), '/')) {
            $resolved = rtrim($resolved, '/') . '/';
        }
        return $origin . '/' . ltrim($resolved, '/') . ($q[0] ?? '');
    }

    /** 参照しているファイルを、wp-content/uploads/ からの相対パスで記録する(uploads.txt 用) */
    public function recordUpload(string $sitePath): void
    {
        $this->uploads[rawurldecode(preg_replace('~^/?uploads/~', '', $sitePath) ?? $sitePath)] = true;
    }

    /** カメラが画像に自動で入れる説明文(キャプションや代替テキストとしては意味がない) */
    private static function isCameraText(string $text): bool
    {
        return (bool) preg_match('/^\s*(OLYMPUS DIGITAL CAMERA|SONY DSC|DIGITAL CAMERA|Exif_JPEG_PICTURE|DCIM\S*)\s*$/i', $text);
    }

    private function encodePath(string $path): string
    {
        return implode('/', array_map(static fn ($s) => rawurlencode(rawurldecode($s)), explode('/', $path)));
    }

    private function escapeAlt(string $alt): string
    {
        return str_replace(['[', ']'], ['\[', '\]'], $alt);
    }
}
