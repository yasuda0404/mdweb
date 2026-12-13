<?php

declare(strict_types=1);

namespace Mdweb\Tests;

use Mdweb\App;
use Mdweb\Cache;
use Mdweb\Config;
use Mdweb\Markdown;
use Mdweb\RenderContext;
use PHPUnit\Framework\TestCase;

/**
 * 末尾スラッシュ付き URL、コレクション、記法ブロック、タイトル表示(WordPress から移行したサイト向けの機能)。
 */
final class SiteFeaturesTest extends TestCase
{
    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/mdweb-site-' . bin2hex(random_bytes(4));
        $files = [
            '_site/config.yml' => "site_title: Example\ntrailing_slash: true\ncollections:\n  news: { dir: news, url: '/{slug}/' }\n  project: { dir: project }\n",
            'index.md' => "---\ntitle: ホーム\n---\n::: list collection=project,news layout=tiles\n:::\n",
            'about-us/index.md' => "---\ntitle: About Us\n---\n本文。[アクセス](access.md)、[ニュース](../news/news_231225_expo.md)\n",
            'about-us/access.md' => "---\ntitle: アクセス\n---\n::: map 神戸市中央区元町通5-3-16\n:::\n",
            'news/news_231225_expo.md' => "---\ntitle: 展示会に出展\ndate: 2023-12-25\nslug: news_231225_expo\n---\n出展しました。\n",
            'news/old.md' => "---\ntitle: 古いお知らせ\ndate: 2009-03-16\n---\n昔の記事。\n",
            'project/portrait-maker.md' => "---\ntitle: 肖像画メイカー\ndate: 2019-09-23\ntags: [interactive]\nthumbnail: /uploads/2019/09/pm.jpg\n---\n::: youtube 8EIX7yYiOKw\n:::\n",
        ];
        foreach ($files as $rel => $content) {
            @mkdir(dirname(self::$dir . '/' . $rel), 0755, true);
            file_put_contents(self::$dir . '/' . $rel, $content);
        }
    }

    public static function tearDownAfterClass(): void
    {
        exec('rm -rf ' . escapeshellarg(self::$dir));
    }

    private function app(array $overrides = []): App
    {
        return new App(Config::load(dirname(__DIR__) . '/engine', ['content_dir' => self::$dir] + $overrides), new Cache(null));
    }

    public function testTrailingSlashUrls(): void
    {
        $app = $this->app();
        $this->assertSame(200, $app->handle('GET', '/about-us/access/')->status);
        $this->assertSame('/about-us/access/', $app->handle('GET', '/about-us/access')->headers['Location']);
        $this->assertSame('/about-us/', $app->handle('GET', '/about-us')->headers['Location']);
        $this->assertSame('/about-us/access/', $app->handle('GET', '/about-us/access.md')->headers['Location']);
        $this->assertSame('/project/portrait-maker/', $app->handle('GET', '/project/portrait-maker')->headers['Location']);
    }

    public function testCollectionUrlPattern(): void
    {
        $app = $this->app();
        $res = $app->handle('GET', '/news_231225_expo/');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('<h1 class="page-title">展示会に出展</h1>', $res->body);
        $this->assertStringContainsString('<time datetime="2023-12-25">2023.12.25</time>', $res->body);
        $this->assertSame(200, $app->handle('GET', '/old/')->status, 'slug がなければファイル名');
        $this->assertSame(404, $app->handle('GET', '/news/news_231225_expo/')->status, 'ディレクトリの場所の URL では出さない');
        $this->assertSame('/news_231225_expo/', $app->handle('GET', '/news/news_231225_expo.md')->headers['Location']);
    }

    public function testLinksUseComputedUrls(): void
    {
        $body = $this->app()->handle('GET', '/about-us/')->body;
        $this->assertStringContainsString('<a href="/about-us/access/">アクセス</a>', $body);
        $this->assertStringContainsString('<a href="/news_231225_expo/">ニュース</a>', $body);
        $this->assertStringContainsString('<h1 class="page-title">About Us</h1>', $body);
    }

    public function testNavExcludesCollectionPages(): void
    {
        $body = $this->app()->handle('GET', '/about-us/')->body;
        preg_match('~<nav id="site-nav".*?</nav>~s', $body, $m);
        $this->assertStringContainsString('/about-us/access/', $m[0]);
        $this->assertStringNotContainsString('news_231225_expo', $m[0]);
        $this->assertStringNotContainsString('portrait-maker', $m[0]);
    }

    public function testListBlockAndSubdirectory(): void
    {
        $body = $this->app(['base_path' => '/mdweb'])->handle('GET', '/mdweb/')->body;
        $this->assertStringContainsString('<ul class="md-list md-list-tiles">', $body);
        // 新しい順: 2023 のニュース → 2019 の実績 → 2009 のニュース
        preg_match_all('~<span class="md-list-title">([^<]+)</span>~', $body, $m);
        $this->assertSame(['展示会に出展', '肖像画メイカー', '古いお知らせ'], $m[1]);
        $this->assertStringContainsString('<li data-tags="interactive" data-collection="project"><a href="/mdweb/project/portrait-maker/"><span class="md-list-thumb"><img src="/mdweb/uploads/2019/09/pm.jpg" alt="" loading="lazy"></span>', $body);
        $this->assertStringContainsString('<span class="md-list-thumb md-list-thumb-empty"></span><span class="md-list-title">展示会に出展</span>', $body, 'サムネイルがなければ空の枠');
        $this->assertStringContainsString('<h1 class="page-title">ホーム</h1>', $body, 'トップ(本文に h1 なし)でもタイトルが出る');
    }

    public function testDirectives(): void
    {
        $html = Markdown::render(<<<'MD'
            ::: youtube 8EIX7yYiOKw
            :::

            ::: vimeo 12911582
            :::

            ::: niconico sm28625533
            :::

            ::: map 神戸市 元町
            :::

            ::: note
            **注意**: [リンク](about.md)
            :::

            ::: columns 1-5 4-5
            住所

            ---

            神戸市
            :::

            ::: gallery
            ![A](a.jpg)
            ![B](b.jpg)
            :::

            ```
            ::: youtube notreplaced
            :::
            ```
            MD, 'project/x.md', new RenderContext('/mdweb'))['html'];

        $this->assertStringContainsString('<iframe src="https://www.youtube-nocookie.com/embed/8EIX7yYiOKw"', $html);
        $this->assertStringContainsString('<iframe src="https://player.vimeo.com/video/12911582"', $html);
        $this->assertStringContainsString('<iframe src="https://embed.nicovideo.jp/watch/sm28625533"', $html);
        $this->assertStringContainsString('src="https://maps.google.com/maps?q=%E7%A5%9E%E6%88%B8%E5%B8%82%20%E5%85%83%E7%94%BA&amp;output=embed"', $html);
        $this->assertStringContainsString('<div class="md-note"><p><strong>注意</strong>: <a href="/mdweb/project/about">リンク</a></p>', $html);
        $this->assertStringContainsString('<div class="md-col" style="flex-basis: 20.0000%"><p>住所</p>', $html);
        $this->assertStringContainsString('<div class="md-col" style="flex-basis: 80.0000%"><p>神戸市</p>', $html);
        $this->assertStringContainsString('<li><a href="/mdweb/project/a.jpg"><img loading="lazy" src="/mdweb/project/a.jpg" alt="A" /></a></li>', $html);
        $this->assertStringContainsString("<code>::: youtube notreplaced\n:::\n</code>", $html, 'コードブロックの中はそのまま');
        $this->assertStringNotContainsString('MDWEBDIRECTIVE', $html);
    }

    public function testListFilterAndPaging(): void
    {
        $index = \Mdweb\PageIndex::load(Config::load(dirname(__DIR__) . '/engine', ['content_dir' => self::$dir]), new Cache(null));
        $ctx = new RenderContext('', $index, true, ['interactive' => 'Interactive', 'movie' => 'Movie'], ['movie', 'interactive']);

        $html = Markdown::render("::: list collection=project,news layout=tiles filter=tags page=2\n:::\n", 'index.md', $ctx)['html'];
        $this->assertStringContainsString('<div class="md-listing" data-page-size="2">', $html);
        // movie はこの一覧のページに付いていないので出ない。表示名は tags.yml から
        $this->assertStringContainsString('<div class="md-filter" role="group" aria-label="絞り込み" hidden><button type="button" data-filter="*" aria-pressed="true">All</button><button type="button" data-filter="interactive" aria-pressed="false">Interactive</button></div>', $html);
        $this->assertStringContainsString('<button type="button" class="md-more" hidden>もっと見る</button>', $html, '3 件 > 2 件');

        $html = Markdown::render("::: list collection=project page=2\n:::\n", 'index.md', $ctx)['html'];
        $this->assertStringNotContainsString('md-more', $html, '件数が page 以下なら「もっと見る」は出さない');
        $this->assertStringNotContainsString('md-filter', $html);
    }

    public function testGalleryGrid(): void
    {
        $md = "::: gallery 2x2\n" . implode("\n", array_map(static fn ($i) => "![P{$i}](p{$i}.jpg)", range(1, 5))) . "\n:::\n";
        $html = Markdown::render($md, 'project/x.md', new RenderContext('/mdweb'))['html'];
        $this->assertStringContainsString('<ul class="md-gallery md-gallery-grid" style="--md-gallery-cols: 2" data-close="閉じる">', $html);
        $this->assertStringContainsString('alt="P4"', $html);
        $this->assertStringNotContainsString('p5.jpg', $html, '表示するのは横 2 x 縦 2 = 4 枚まで');

        $html = Markdown::render("::: gallery\n![A](a.jpg)\n:::\n", 'x.md', new RenderContext('', strings: \Mdweb\Translator::forLanguage('en')))['html'];
        $this->assertStringContainsString('<ul class="md-gallery" data-close="Close">', $html, '枚数の指定がなければ幅に合わせて並べる');

        $html = Markdown::render("::: gallery 0x2\n![A](a.jpg)\n:::\n")['html'];
        $this->assertStringNotContainsString('md-gallery-grid', $html, '不正な指定は無視する');
    }

    public function testAccordion(): void
    {
        $md = <<<'MD'
            ::: accordion
            よくある質問です。

            ## 営業時間は？
            平日 **9 時**から 18 時です。

            ## [予約](/contact/)は必要？
            ```
            # これは見出しではない
            ```
            :::
            MD;
        $html = Markdown::render($md, 'x.md', new RenderContext())['html'];
        $this->assertStringContainsString("<p>よくある質問です。</p>\n<div class=\"md-accordion\">", $html, '最初の見出しより前は、アコーディオンの前に出す');
        $this->assertStringContainsString('<details><summary>営業時間は？</summary>', $html);
        $this->assertStringContainsString('<strong>9 時</strong>', $html);
        $this->assertStringContainsString('<details><summary><a href="/contact/">予約</a>は必要？</summary>', $html);
        $this->assertSame(2, substr_count($html, '<details>'), 'コードブロックの中の "#" では分けない');
        $this->assertStringNotContainsString('<h2', $html);

        $html = Markdown::render("::: accordion 詳しく見る\n本文\n:::\n")['html'];
        $this->assertStringContainsString("<div class=\"md-accordion\">\n<details><summary>詳しく見る</summary>\n<div class=\"md-accordion-body\"><p>本文</p>", $html, '見出しがなければ引数を見出しにした 1 項目');
    }

    public function testAccordionBodyCanHoldMediaAndSubheadings(): void
    {
        $md = <<<'MD'
            ::: accordion
            ## アクセス
            ![地図](map.svg)

            ### 電車で来るとき
            | 駅 | 徒歩 |
            | --- | --- |
            | 元町 | 5 分 |

            ::: map 神戸市中央区元町通5-3-16
            :::

            ::: note
            ## 注記の中の見出し
            :::

            ## 動画
            ::: youtube 8EIX7yYiOKw
            :::
            :::
            MD;
        $html = Markdown::render($md, 'about/index.md', new RenderContext('/mdweb'))['html'];
        $this->assertSame(2, substr_count($html, '<details>'), '分けるのはいちばん浅い見出しだけ。入れ子のブロックの中の見出しでも分けない');
        $this->assertStringContainsString('<img loading="lazy" src="/mdweb/about/map.svg" alt="地図" />', $html, '画像はページのフォルダからの相対');
        $this->assertMatchesRegularExpression('~<h3 id="電車で来るとき">.*電車で来るとき</h3>~', $html);
        $this->assertStringContainsString('<td>元町</td>', $html);
        $this->assertStringContainsString('<div class="md-embed md-map">', $html);
        $this->assertMatchesRegularExpression('~<div class="md-note"><h2 [^>]*>.*注記の中の見出し</h2>~', $html);
        $this->assertMatchesRegularExpression('~<summary>動画</summary>\s*<div class="md-accordion-body"><div class="md-embed md-video"><iframe src="https://www.youtube-nocookie.com/embed/8EIX7yYiOKw"~', $html);
        $this->assertStringNotContainsString('MDWEBDIRECTIVE', $html);
    }

    public function testSlider(): void
    {
        $md = "::: slider\n![一枚目](a.jpg)\n![](b.jpg)\n![三枚目](c.jpg)\n:::\n";
        $html = Markdown::render($md, 'x.md', new RenderContext(''))['html'];
        $this->assertStringContainsString('<div class="md-slider" role="region" aria-roledescription="carousel" aria-label="スライダー" data-prev="前へ" data-next="次へ" data-pause="一時停止" data-play="再生">', $html, '間隔の指定がなければ手動だけ');
        $this->assertSame(3, substr_count($html, '<figure class="md-slider-slide"'));
        $this->assertStringContainsString('aria-label="1 / 3"><img src="/a.jpg" alt="一枚目" /><figcaption>一枚目</figcaption></figure>', $html);
        $this->assertStringContainsString('aria-label="2 / 3"><img src="/b.jpg" alt="" /></figure>', $html, '説明がなければ字幕を出さない');

        $html = Markdown::render("::: slider auto=5 ratio=4:3\n![A](a.jpg)\n:::\n", 'x.md', new RenderContext('', strings: \Mdweb\Translator::forLanguage('en')))['html'];
        $this->assertStringContainsString('aria-label="Slider" data-interval="5" style="--md-slider-ratio: 4 / 3" data-prev="Previous" data-next="Next"', $html);
        $this->assertStringContainsString('data-interval="2.5"', Markdown::render("::: slider 2.5\n![A](a.jpg)\n:::\n")['html'], '"::: slider 2.5" とも書ける');
        $this->assertStringContainsString('data-interval="1"', Markdown::render("::: slider auto=0.1\n![A](a.jpg)\n:::\n")['html'], '短すぎる間隔は 1 秒にする');

        $html = Markdown::render("::: slider auto=abc ratio=x\n![A](a.jpg)\n:::\n")['html'];
        $this->assertStringNotContainsString('data-interval', $html, '不正な指定は無視する');
        $this->assertStringNotContainsString('--md-slider-ratio', $html);
        $this->assertStringNotContainsString('md-slider', Markdown::render("::: slider\n画像なし\n:::\n")['html']);
    }

    public function testInvalidVideoIdIsNotEmbedded(): void
    {
        $html = Markdown::render("::: youtube \"><script>\n:::\n")['html'];
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<iframe', $html);
    }
}
