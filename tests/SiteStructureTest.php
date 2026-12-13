<?php

declare(strict_types=1);

namespace Mdweb\Tests;

use Mdweb\App;
use Mdweb\Cache;
use Mdweb\Config;
use Mdweb\PageIndex;
use Mdweb\SiteNav;
use PHPUnit\Framework\TestCase;

/**
 * _site.yml(サイト定義)で作るサイト: フォルダ = URL、ページフォルダ、メニュー・一覧の自動生成、転送、sitemap。
 */
final class SiteStructureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mdweb-site-' . bin2hex(random_bytes(4));
        $files = [
            '_site.yml' => <<<'YAML'
                site:
                  title: Example
                  url: https://example.jp
                  company: { name: 例株式会社 }
                sections:
                  - { dir: project, title: Works, type: posts, per_page: 2, tags: { movie: Movie, device: Device } }
                  - { dir: about, title: About, sub: 会社情報, type: pages, order: [privacy, access], top_link: 会社概要 }
                  - { dir: news, title: News, type: posts, view: list, submenu: 1, top_link: 一覧 }
                  - { dir: hidden-menu, title: Hidden, menu: false }
                redirects:
                  /old-news/: /news/2024-01-02-a/
                  /tag-portfolio/movie/: /project/?tag=movie
                  /old-ja/: /news/日本語-フォルダ/
                YAML,
            'index.md' => "# トップ\n",
            'about/index.md' => "---\ntitle: 会社概要\n---\n本文\n",
            'about/access/index.md' => "---\ntitle: アクセス\n---\n![地図](map.png)\n",
            'about/access/map.png' => 'png',
            'about/privacy.md' => "---\ntitle: プライバシー\n---\n本文\n",
            'about/zzz/index.md' => "---\ntitle: 会社案内 PDF\norder: 1\n---\n[PDF](guide.pdf)\n",
            'about/_draft.md' => "下書き\n",
            'news/2024-01-02-a/index.md' => "---\ntitle: 新しいお知らせ\ndate: 2024-01-02\nthumbnail: thumb.jpg\n---\n![写真](photo.jpg)\n\n[共用](/shared/logo.png)\n",
            'news/2023-05-01-b.md' => "---\ntitle: 古いお知らせ\ndate: 2023-05-01\n---\n本文\n",
            'project/index.md' => "---\ntitle: Works\n---\n実績の紹介。\n",
            'project/p1/index.md' => "---\ntitle: 実績1\ndate: 2024-03-01\ntags: [movie]\n---\n本文\n",
            'project/p2/index.md' => "---\ntitle: 実績2\ndate: 2024-02-01\ntags: [device]\n---\n本文\n",
            'project/p3/index.md' => "---\ntitle: 実績3\ndate: 2024-01-01\ntags: [movie]\n---\n本文\n",
            'shared/logo.png' => 'png',
        ];
        foreach ($files as $rel => $content) {
            @mkdir(dirname($this->dir . '/' . $rel), 0755, true);
            file_put_contents($this->dir . '/' . $rel, $content);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function config(): Config
    {
        return Config::load(dirname(__DIR__) . '/engine', ['content_dir' => $this->dir, 'base_path' => '']);
    }

    private function get(string $path): \Mdweb\Response
    {
        return (new App($this->config(), new Cache(null)))->handle('GET', $path, ['host' => 'localhost']);
    }

    public function testFolderIsUrl(): void
    {
        $index = PageIndex::load($this->config(), new Cache(null));
        $urls = array_column($index->pages, 'url');
        sort($urls);
        $this->assertSame([
            '/', '/about/', '/about/access/', '/about/privacy/', '/about/zzz/',
            '/news/2023-05-01-b/', '/news/2024-01-02-a/',
            '/project/', '/project/p1/', '/project/p2/', '/project/p3/',
        ], $urls, '_site.yml の形式では末尾スラッシュ付き。shared/ と _ で始まるファイルはページにしない');

        $news = $index->findByUrl('/news/2024-01-02-a/');
        $this->assertSame('news', $news['collection'], 'ページフォルダの index.md も記事になる');
        $this->assertSame('/news/2024-01-02-a/thumb.jpg', $news['thumbnail'], 'thumbnail はページからの相対');
        $this->assertNull($index->findByUrl('/project/')['collection'], 'カテゴリーの index.md は記事ではない');
    }

    public function testAssetsBesideThePage(): void
    {
        $body = $this->get('/news/2024-01-02-a/')->body;
        $this->assertStringContainsString('src="/news/2024-01-02-a/photo.jpg"', $body);
        $this->assertStringContainsString('href="/shared/logo.png"', $body);
        $this->assertStringContainsString('src="/about/access/map.png"', $this->get('/about/access/')->body);
        $this->assertStringContainsString('href="/about/zzz/guide.pdf"', $this->get('/about/zzz/')->body);
    }

    public function testMenuFromSections(): void
    {
        $config = $this->config();
        $nav = new SiteNav($config, PageIndex::load($config, new Cache(null)));
        $menu = $nav->menu();
        $this->assertSame(['Works', 'About', 'News'], array_column($menu, 'title'), 'sections の順。menu: false は出さない');
        $this->assertSame([], $menu[0]['children'], '記事型にサブメニューはない');
        $this->assertSame(
            [['title' => '会社概要', 'url' => '/about/'], ['title' => 'プライバシー', 'url' => '/about/privacy/'], ['title' => 'アクセス', 'url' => '/about/access/'], ['title' => '会社案内 PDF', 'url' => '/about/zzz/']],
            $menu[1]['children'],
            'top_link が先頭、order の順、残りは front matter の order → タイトル',
        );
        $this->assertSame('会社情報', $menu[1]['sub']);
        $this->assertSame(
            [['title' => '一覧', 'url' => '/news/'], ['title' => '新しいお知らせ', 'url' => '/news/2024-01-02-a/']],
            $menu[2]['children'],
            '記事型は submenu を書くと記事をサブメニューに出す(新しい順に submenu 件)',
        );
        $this->assertSame(
            [['title' => 'トップ', 'url' => '/'], ['title' => '会社概要', 'url' => '/about/'], ['title' => 'アクセス', 'url' => '/about/access/']],
            $nav->breadcrumbs('/about/access/'),
        );
        $this->assertSame(
            [['title' => 'トップ', 'url' => '/'], ['title' => 'News', 'url' => '/news/'], ['title' => '新しいお知らせ', 'url' => '/news/2024-01-02-a/']],
            $nav->breadcrumbs('/news/2024-01-02-a/'),
            '自動の一覧ページはカテゴリー名',
        );
    }

    public function testAutomaticListPage(): void
    {
        $res = $this->get('/news/');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('<ul class="md-list md-list-list">', $res->body, 'view: list');
        $this->assertLessThan(strpos($res->body, '古いお知らせ'), strpos($res->body, '新しいお知らせ'), '新しい順');
        $this->assertStringNotContainsString('md-filter', $res->body, 'tags がなければ絞り込みなし');
        $this->assertSame(['Location' => '/news/'], array_intersect_key($this->get('/news')->headers, ['Location' => 1]));
    }

    public function testSectionIndexGetsList(): void
    {
        $body = $this->get('/project/')->body;
        $this->assertStringContainsString('実績の紹介。', $body, 'index.md の本文');
        $this->assertStringContainsString('<ul class="md-list md-list-tiles">', $body, '本文の下に一覧');
        $this->assertStringContainsString('data-filter="movie" aria-pressed="false">Movie</button>', $body, 'tags の表示名で絞り込み');
        $this->assertStringContainsString('data-page-size="2"', $body, 'per_page');
        $this->assertSame(3, substr_count($body, 'data-collection="project"'));
    }

    public function testRedirects(): void
    {
        $this->assertSame('/news/2024-01-02-a/', $this->get('/old-news/')->headers['Location']);
        $this->assertSame('/news/2024-01-02-a/', $this->get('/old-news')->headers['Location'], '末尾スラッシュなしでも転送');
        $this->assertSame('/project/?tag=movie', $this->get('/tag-portfolio/movie/')->headers['Location']);
        $this->assertSame('/news/' . rawurlencode('日本語-フォルダ') . '/', $this->get('/old-ja/')->headers['Location'], '日本語の転送先も壊さない');
        $this->assertSame(404, $this->get('/nothing/')->status);
    }

    public function testSitemap(): void
    {
        $res = $this->get('/sitemap.xml');
        $this->assertSame('application/xml; charset=utf-8', $res->headers['Content-Type']);
        $this->assertStringContainsString('<loc>https://example.jp/about/access/</loc><lastmod>', $res->body);
        $this->assertStringContainsString('<loc>https://example.jp/news/</loc></url>', $res->body, '自動の一覧ページも含む');
        $this->assertStringNotContainsString('_draft', $res->body);
    }

    public function testStandardThemeRendersEveryPageType(): void
    {
        $warnings = [];
        set_error_handler(static function (int $no, string $msg, string $file, int $line) use (&$warnings): bool {
            $warnings[] = "{$msg} ({$file}:{$line})";
            return true;
        });
        try {
            $pages = [
                '/' => 'st-hero', '/about/access/' => 'st-section-nav', '/news/2024-01-02-a/' => 'st-recent',
                '/project/p1/' => 'st-related', '/news/' => 'md-listing', '/nothing/' => '404 Not Found',
            ];
            foreach ($pages as $path => $marker) {
                $body = $this->get($path)->body;
                $this->assertStringContainsString('class="st-header"', $body, $path);
                $this->assertStringContainsString($marker, $body, $path);
                $this->assertStringContainsString('class="st-footer"', $body, $path);
            }
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings, 'テンプレートで PHP の警告が出ない');
        $this->assertStringContainsString('href="/project/?tag=movie"', $this->get('/project/p1/')->body, 'タグは一覧の絞り込みへ');
    }

    public function testSiteCssReplacesStandardCss(): void
    {
        $this->assertStringContainsString('/assets/standard.css', $this->get('/')->body);
        $this->assertStringNotContainsString('/theme/site.css', $this->get('/')->body);

        @mkdir($this->dir . '/theme');
        file_put_contents($this->dir . '/theme/site.css', 'body{}');
        file_put_contents($this->dir . '/_site.yml', str_replace("  title: Example\n", "  title: Example\n  standard_css: false\n", (string) file_get_contents($this->dir . '/_site.yml')));
        $body = $this->get('/')->body;
        $this->assertStringNotContainsString('/assets/standard.css', $body, 'standard_css: false で標準テーマの CSS を読まない');
        $this->assertMatchesRegularExpression('~href="/theme/site\.css\?v=\d+"~', $body, 'サイトの CSS は更新時刻付き');
    }

    public function testLegacyConfigStillWorks(): void
    {
        unlink($this->dir . '/_site.yml');
        @mkdir($this->dir . '/_site');
        file_put_contents($this->dir . '/_site/config.yml', "site_title: Old\n");
        $this->assertSame(200, $this->get('/about/privacy')->status, '旧形式は末尾スラッシュなし');
        $this->assertSame(404, $this->get('/news/')->status, '旧形式ではカテゴリーの自動一覧なし');
    }
    public function testPickupSectionOnHome(): void
    {
        $yml = (string) file_get_contents($this->dir . '/_site.yml');
        file_put_contents($this->dir . '/_site.yml', $yml . "\nhome:\n  list: [project, news]\n  pickup: { heading: Pick Up, subheading: 注目記事 }\n  heading: Works & News\n");
        $home = $this->get('/')->body;
        $this->assertStringNotContainsString('st-home-pickup', $home, '注目記事がなければ Pick Up は出さない');

        file_put_contents($this->dir . '/project/p2/index.md', "---\ntitle: 実績2\ndate: 2024-02-01\ntags: [device]\npickup: true\n---\n本文\n");
        $home = $this->get('/')->body;
        $this->assertStringContainsString('<span>Pick Up</span>注目記事', $home);
        [$pickup, $works] = explode('id="st-home-title"', $home, 2);
        $pickup = substr($pickup, (int) strpos($pickup, 'st-home-pickup'));
        $this->assertStringContainsString('実績2', $pickup, 'Pick Up には注目記事');
        $this->assertStringNotContainsString('実績1', $pickup, 'Pick Up には注目記事だけ');
        $this->assertStringContainsString('md-list-tiles', $pickup, 'Works & News と同じ見せ方');
        $this->assertStringContainsString('実績1', $works, 'Works & News には全部');
        $this->assertLessThan(strpos($home, 'id="st-home-title"'), strpos($home, 'st-home-pickup'), 'Pick Up は Works & News の上');
    }

    public function testListDirectivePickupFilter(): void
    {
        file_put_contents($this->dir . '/project/p3/index.md', "---\ntitle: 実績3\ndate: 2024-01-01\npickup: true\n---\n本文\n");
        file_put_contents($this->dir . '/about/index.md', "---\ntitle: 会社概要\n---\n::: list collection=project pickup=true\n:::\n");
        $body = $this->get('/about/')->body;
        $this->assertStringContainsString('実績3', $body);
        $this->assertStringNotContainsString('実績1', $body);
    }

    public function testFooterPostsShowsLatestN(): void
    {
        $yml = (string) file_get_contents($this->dir . '/_site.yml');
        file_put_contents($this->dir . '/_site.yml', str_replace('submenu: 1, top_link: 一覧', 'submenu: 1, top_link: 一覧, footer_posts: 2', $yml));
        $footer = strstr($this->get('/about/')->body, 'class="st-footer"');
        $this->assertStringContainsString('新しいお知らせ', $footer);
        $this->assertStringContainsString('古いお知らせ', $footer, 'footer_posts: 2 なら 2 件');
        $this->assertStringNotContainsString('>一覧<', $footer, 'フッターの欄は記事だけ(サブメニューの top_link は出さない)');

        file_put_contents($this->dir . '/_site.yml', str_replace('footer_posts: 2', 'footer_posts: 1', (string) file_get_contents($this->dir . '/_site.yml')));
        $footer = strstr($this->get('/about/')->body, 'class="st-footer"');
        $this->assertStringContainsString('新しいお知らせ', $footer);
        $this->assertStringNotContainsString('古いお知らせ', $footer, 'footer_posts: 1 なら最新の 1 件だけ');
    }
}
