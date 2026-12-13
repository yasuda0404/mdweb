<?php

declare(strict_types=1);

namespace Mdweb;

/**
 * 記法ブロック(::: name 引数 … :::)。
 *
 *   ::: youtube 8EIX7yYiOKw        YouTube の埋め込み
 *   ::: vimeo 12911582             Vimeo の埋め込み
 *   ::: niconico sm28625533        ニコニコ動画の埋め込み
 *   ::: map 神戸市中央区元町通5-3-16  Google マップ
 *   ::: note                       注記ボックス(中は Markdown)
 *   ::: columns 1-5 4-5            段組み(中身を "---" の行で区切る。幅は分数、省略すると等分)
 *   ::: gallery                    画像ギャラリー(中に画像を 1 行ずつ。クリックで拡大表示)
 *   ::: gallery 3x2                横 3 枚 x 縦 2 段のグリッド(最初の 6 枚。スマートフォンでは横 1 枚で縦に並べる)
 *   ::: slider                     スライダー(中に画像を 1 行ずつ。「前へ」「次へ」ボタンで切り替える)
 *   ::: slider auto=5              5 秒ごとに自動で切り替える(ボタンでも切り替えられる)。ratio=4:3 で縦横比(既定は 16:9)
 *   ::: accordion                  アコーディオン(中の見出し "## 質問" ごとに、クリックで縦に開閉する項目。本文に画像・表・動画なども書ける)
 *   ::: accordion 詳しく見る         見出しがなければ、引数を見出しにした 1 項目
 *   ::: list collection=news limit=10 layout=tiles   コレクションの一覧(pickup=true で注目記事だけ)
 *
 * Markdown の変換前にブロックを目印に置き換え、変換後に HTML を差し込む。
 * コードブロック(``` / ~~~)の中は対象外。
 */
final class Directives
{
    /** @var array<string, string> 目印 => HTML */
    private array $html = [];

    /**
     * @param \Closure(string): string $renderMarkdown ブロックの中身(Markdown)を HTML にする
     */
    public function __construct(private readonly RenderContext $ctx, private readonly \Closure $renderMarkdown)
    {
    }

    /** Markdown 中のブロックを目印の段落に置き換える。 */
    public function extract(string $markdown): string
    {
        $lines = preg_split('/\r?\n/', $markdown) ?: [];
        $out = [];
        $fence = null;
        for ($i = 0, $n = count($lines); $i < $n; $i++) {
            $line = $lines[$i];
            if ($fence === null && preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m)) {
                $fence = $m[1][0];
            } elseif ($fence !== null && preg_match('/^ {0,3}' . preg_quote($fence, '/') . '{3,}\s*$/', $line)) {
                $fence = null;
            } elseif ($fence === null && preg_match('/^:::\s*([a-z][\w-]*)\s*(.*?)\s*$/i', $line, $m)) {
                // 対応する閉じ ":::" を探す(入れ子に対応)
                $depth = 1;
                $body = [];
                for ($j = $i + 1; $j < $n; $j++) {
                    if (preg_match('/^:::\s*[a-z]/i', $lines[$j])) {
                        $depth++;
                    } elseif (preg_match('/^:::\s*$/', $lines[$j]) && --$depth === 0) {
                        break;
                    }
                    $body[] = $lines[$j];
                }
                if ($depth === 0) {
                    $key = 'MDWEBDIRECTIVE' . count($this->html) . 'X';
                    $this->html[$key] = $this->render(strtolower($m[1]), $m[2], implode("\n", $body));
                    array_push($out, '', $key, '');
                    $i = $j;
                    continue;
                }
            }
            $out[] = $line;
        }
        return implode("\n", $out);
    }

    /** 変換後の HTML の目印を、ブロックの HTML に置き換える。 */
    public function restore(string $html): string
    {
        if (!$this->html) {
            return $html;
        }
        return preg_replace_callback('~<p>(MDWEBDIRECTIVE\d+X)</p>|MDWEBDIRECTIVE\d+X~', fn ($m) => $this->html[$m[1] ?? $m[0]] ?? $m[0], $html) ?? $html;
    }

    private function render(string $name, string $arg, string $body): string
    {
        return match ($name) {
            'youtube' => $this->video('youtube', $arg),
            'vimeo' => $this->video('vimeo', $arg),
            'niconico' => $this->video('niconico', $arg),
            'map' => $this->map($arg),
            'note' => '<div class="md-note">' . ($this->renderMarkdown)($body) . "</div>\n",
            'columns' => $this->columns($arg, $body),
            'gallery' => $this->gallery($arg, $body),
            'slider' => $this->slider($arg, $body),
            'accordion' => $this->accordion($arg, $body),
            'list' => $this->listBlock($arg),
            default => '<div class="md-unknown">' . Layout::escape("::: {$name} {$arg}") . '</div>' . ($this->renderMarkdown)($body),
        };
    }

    private function video(string $service, string $id): string
    {
        $patterns = ['youtube' => '/^[\w-]{6,20}$/', 'vimeo' => '/^\d+$/', 'niconico' => '/^(sm|nm|so)\d+$/'];
        if (!preg_match($patterns[$service], $id)) {
            return '<p class="md-unknown">' . Layout::escape("::: {$service} {$id}") . "</p>\n";
        }
        $src = match ($service) {
            'youtube' => "https://www.youtube-nocookie.com/embed/{$id}",
            'vimeo' => "https://player.vimeo.com/video/{$id}",
            'niconico' => "https://embed.nicovideo.jp/watch/{$id}",
        };
        return sprintf(
            '<div class="md-embed md-video"><iframe src="%s" title="%s" loading="lazy" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen></iframe></div>' . "\n",
            Layout::escape($src),
            Layout::escape(ucfirst($service) . ' video'),
        );
    }

    private function map(string $address): string
    {
        if ($address === '') {
            return '';
        }
        $src = 'https://maps.google.com/maps?q=' . rawurlencode($address) . '&output=embed';
        return sprintf(
            '<div class="md-embed md-map"><iframe src="%s" title="%s" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe></div>' . "\n",
            Layout::escape($src),
            Layout::escape($address),
        );
    }

    private function columns(string $arg, string $body): string
    {
        $parts = preg_split('/^---\s*$/m', $body) ?: [];
        $sizes = preg_split('/\s+/', trim($arg), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $cols = '';
        foreach ($parts as $i => $part) {
            $basis = '';
            if (isset($sizes[$i]) && preg_match('/^(\d+)-(\d+)$/', $sizes[$i], $m) && (int) $m[2] > 0) {
                $basis = sprintf(' style="flex-basis: %.4F%%"', 100 * (int) $m[1] / (int) $m[2]);
            }
            $cols .= "<div class=\"md-col\"{$basis}>" . ($this->renderMarkdown)(trim($part)) . "</div>\n";
        }
        return "<div class=\"md-columns\">\n{$cols}</div>\n";
    }

    private function gallery(string $arg, string $body): string
    {
        // 中の画像を、元画像へのリンク付きのタイルにする。
        // クリックしたときの拡大表示は JavaScript(assets/mdweb.js)で動く。動かない環境では元画像へのリンクとして働く
        $html = ($this->renderMarkdown)($body);
        preg_match_all('~<img\b[^>]*>~', $html, $m);
        if (!$m[0]) {
            return $html;
        }
        // "3x2" は横 3 枚 x 縦 2 段(表示するのは最初の 3 x 2 枚)。省略すると幅に合わせて並べ、全部表示する
        $imgs = $m[0];
        $class = 'md-gallery';
        $style = '';
        if (preg_match('/^(\d+)\s*[x×*]\s*(\d+)$/iu', trim($arg), $g) && (int) $g[1] > 0 && (int) $g[2] > 0) {
            $cols = min((int) $g[1], 12);
            $imgs = array_slice($imgs, 0, $cols * (int) $g[2]);
            $class .= ' md-gallery-grid';
            $style = " style=\"--md-gallery-cols: {$cols}\"";
        }
        $items = '';
        foreach ($imgs as $img) {
            $src = preg_match('~\bsrc="([^"]*)"~', $img, $s) ? $s[1] : '';
            $items .= "<li><a href=\"{$src}\">{$img}</a></li>\n";
        }
        $close = Layout::escape($this->ctx->t('close'));
        return "<ul class=\"{$class}\"{$style} data-close=\"{$close}\">\n{$items}</ul>\n";
    }

    private function slider(string $arg, string $body): string
    {
        // 中の画像を 1 枚ずつのスライドにする。切り替え(ボタン・自動・点の印)は JavaScript(assets/mdweb.js)で動く。
        // 動かない環境では、横にスクロール(スワイプ)して見られる
        $html = ($this->renderMarkdown)($body);
        preg_match_all('~<img\b[^>]*>~', $html, $m);
        if (!$m[0]) {
            return $html;
        }
        preg_match_all('/(\w+)=(\S+)/', $arg, $o, PREG_SET_ORDER);
        $opts = [];
        foreach ($o as [, $k, $v]) {
            $opts[strtolower($k)] = $v;
        }
        // "auto=5" は 5 秒ごとに自動で切り替える("::: slider 5" とも書ける)。省略すると手動だけ
        $auto = $opts['auto'] ?? (preg_match('/^\d+(?:\.\d+)?s?$/', trim($arg)) ? trim($arg) : '0');
        $interval = preg_match('/^(\d+(?:\.\d+)?)s?$/', $auto, $a) ? min(max((float) $a[1], 0.0), 3600.0) : 0.0;
        $interval = $interval > 0 ? max($interval, 1.0) : 0.0;
        // "ratio=4:3" で縦横比(既定は 16:9)。画像は枠に合わせて切り抜く
        $style = '';
        if (preg_match('/^(\d+(?:\.\d+)?)[:x×\/](\d+(?:\.\d+)?)$/u', $opts['ratio'] ?? '', $r) && (float) $r[1] > 0 && (float) $r[2] > 0) {
            $style = " style=\"--md-slider-ratio: {$r[1]} / {$r[2]}\"";
        }
        $count = count($m[0]);
        $slides = '';
        foreach ($m[0] as $i => $img) {
            // 次の画像が切り替えの瞬間に空にならないよう、遅延読み込みはしない
            $img = str_replace(' loading="lazy"', '', $img);
            $alt = preg_match('~\balt="([^"]*)"~', $img, $s) ? $s[1] : '';
            $caption = $alt !== '' ? "<figcaption>{$alt}</figcaption>" : '';
            $slides .= sprintf('<figure class="md-slider-slide" aria-label="%d / %d">%s%s</figure>' . "\n", $i + 1, $count, $img, $caption);
        }
        $t = fn (string $key) => Layout::escape($this->ctx->t($key));
        $data = $interval > 0 ? ' data-interval="' . rtrim(rtrim(sprintf('%.2F', $interval), '0'), '.') . '"' : '';
        return "<div class=\"md-slider\" role=\"region\" aria-roledescription=\"carousel\" aria-label=\"{$t('slider')}\"{$data}{$style}"
            . " data-prev=\"{$t('slider_prev')}\" data-next=\"{$t('slider_next')}\" data-pause=\"{$t('slider_pause')}\" data-play=\"{$t('slider_play')}\">\n"
            . "<div class=\"md-slider-track\" tabindex=\"0\">\n{$slides}</div>\n</div>\n";
    }

    private function accordion(string $arg, string $body): string
    {
        // 見出しの行ごとに項目に分ける。分けるのは、いちばん浅い階層の見出し(ふつうは "##")だけで、
        // それより深い見出し("###")や、コードブロック・入れ子の ::: ブロックの中の見出しは本文に残す。
        // 本文は普通の Markdown なので、画像・表・::: youtube / map / gallery なども書ける。
        // 開閉はブラウザの <details> で動くので JavaScript は使わない
        $lines = preg_split('/\r?\n/', $body) ?: [];
        $headings = [];   // 行番号 => [見出しの階層, 見出しの文字]
        $fence = null;
        $depth = 0;
        foreach ($lines as $i => $line) {
            if ($fence === null && preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m)) {
                $fence = $m[1][0];
            } elseif ($fence !== null) {
                if (preg_match('/^ {0,3}' . preg_quote($fence, '/') . '{3,}\s*$/', $line)) {
                    $fence = null;
                }
            } elseif (preg_match('/^:::\s*[a-z]/i', $line)) {
                $depth++;
            } elseif (preg_match('/^:::\s*$/', $line)) {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && preg_match('/^ {0,3}(#{1,6})\s+(.+?)(?:\s+#+)?\s*$/', $line, $m)) {
                $headings[$i] = [strlen($m[1]), $m[2]];
            }
        }
        $level = $headings ? min(array_column($headings, 0)) : 0;
        $items = [];
        $current = null;
        $intro = [];
        foreach ($lines as $i => $line) {
            if (isset($headings[$i]) && $headings[$i][0] === $level) {
                $items[] = ['title' => $headings[$i][1], 'body' => []];
                $current = array_key_last($items);
            } elseif ($current === null) {
                $intro[] = $line;
            } else {
                $items[$current]['body'][] = $line;
            }
        }
        if (!$items) {
            $items[] = ['title' => trim($arg) !== '' ? trim($arg) : '…', 'body' => $intro];
            $intro = [];
        }
        $html = trim(implode("\n", $intro)) !== '' ? ($this->renderMarkdown)(implode("\n", $intro)) : '';
        $html .= "<div class=\"md-accordion\">\n";
        foreach ($items as $item) {
            // 見出しの中の強調やリンクは使えるように、1 行の Markdown として変換して <p> を外す
            $title = preg_replace('~^<p>(.*)</p>\s*$~s', '$1', trim(($this->renderMarkdown)($item['title']))) ?? '';
            $html .= "<details><summary>{$title}</summary>\n<div class=\"md-accordion-body\">"
                . ($this->renderMarkdown)(implode("\n", $item['body'])) . "</div></details>\n";
        }
        return $html . "</div>\n";
    }

    private function listBlock(string $arg): string
    {
        $index = $this->ctx->index;
        if ($index === null) {
            return '';
        }
        preg_match_all('/(\w+)=("[^"]*"|\S+)/', $arg, $m, PREG_SET_ORDER);
        $opts = [];
        foreach ($m as [, $k, $v]) {
            $opts[$k] = trim($v, '"');
        }
        $names = array_filter(array_map('trim', explode(',', $opts['collection'] ?? '')));
        $pages = $index->collection(array_values($names));
        if (($opts['pickup'] ?? '') === 'true') {
            $pages = array_values(array_filter($pages, static fn ($p) => $p['pickup'] ?? false));
        }
        if (isset($opts['tag'])) {
            $pages = array_values(array_filter($pages, static fn ($p) => in_array($opts['tag'], $p['tags'], true)));
        }
        $limit = (int) ($opts['limit'] ?? 0);
        if ($limit > 0) {
            $pages = array_slice($pages, 0, $limit);
        }
        $layout = ($opts['layout'] ?? 'list') === 'tiles' ? 'tiles' : 'list';
        $items = '';
        foreach ($pages as $p) {
            $thumb = $layout === 'tiles'
                ? ($p['thumbnail']
                    ? '<span class="md-list-thumb"><img src="' . Layout::escape($this->ctx->href($p['thumbnail'])) . '" alt="" loading="lazy"></span>'
                    : '<span class="md-list-thumb md-list-thumb-empty"></span>')
                : '';
            $date = $p['date'] ? '<time datetime="' . Layout::escape($p['date']) . '">' . Layout::escape(str_replace('-', '.', $p['date'])) . '</time>' : '';
            $badge = count($names) > 1 && isset($this->ctx->collectionBadges[$p['collection']])
                ? ' data-badge="' . Layout::escape($this->ctx->collectionBadges[$p['collection']]) . '"'
                : '';
            $items .= sprintf(
                '<li data-tags="%s" data-collection="%s"%s><a href="%s">%s<span class="md-list-title">%s</span>%s</a></li>' . "\n",
                Layout::escape(implode(' ', $p['tags'])),
                Layout::escape((string) $p['collection']),
                $badge,
                Layout::escape($this->ctx->href($p['url'])),
                $thumb,
                Layout::escape($p['title']),
                $date,
            );
        }

        // 絞り込みボタン(filter=tags)と「もっと見る」(page=件数)は JavaScript(assets/mdweb.js)で動く。
        // JavaScript が動かない環境では全件をそのまま表示する
        $filter = '';
        if (($opts['filter'] ?? '') === 'tags') {
            $present = array_unique(array_merge(...array_map(static fn ($p) => $p['tags'], $pages ?: [['tags' => []]])));
            $filters = array_values(array_unique(array_merge(...array_map(fn ($n) => $this->ctx->collectionTags[$n] ?? [], array_values($names) ?: ['']))));
            $filters = $filters ?: $this->ctx->tagFilters;
            $tags = $filters ? array_values(array_intersect($filters, $present)) : array_values($present);
            if ($tags) {
                $buttons = '<button type="button" data-filter="*" aria-pressed="true">' . Layout::escape($this->ctx->t('all')) . '</button>';
                foreach ($tags as $tag) {
                    $buttons .= sprintf('<button type="button" data-filter="%s" aria-pressed="false">%s</button>', Layout::escape($tag), Layout::escape($this->ctx->tagLabels[$tag] ?? $tag));
                }
                $filter = '<div class="md-filter" role="group" aria-label="' . Layout::escape($this->ctx->t('filter')) . "\" hidden>{$buttons}</div>\n";
            }
        }
        $pageSize = max(0, (int) ($opts['page'] ?? 0));
        $more = $pageSize > 0 && count($pages) > $pageSize ? '<button type="button" class="md-more" hidden>' . Layout::escape($this->ctx->t('more')) . "</button>\n" : '';
        return "<div class=\"md-listing\" data-page-size=\"{$pageSize}\">\n{$filter}<ul class=\"md-list md-list-{$layout}\">\n{$items}</ul>\n{$more}</div>\n";
    }
}
