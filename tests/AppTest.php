<?php

declare(strict_types=1);

namespace Mdweb\Tests;

use Mdweb\App;
use Mdweb\Cache;
use Mdweb\Config;
use Mdweb\PageIndex;
use PHPUnit\Framework\TestCase;

final class AppTest extends TestCase
{
    private static string $engineDir;
    private static string $pagesDir;

    public static function setUpBeforeClass(): void
    {
        self::$engineDir = dirname(__DIR__) . '/engine';
        self::$pagesDir = __DIR__ . '/fixtures/legacy-site';
    }

    private function app(array $overrides = [], ?Cache $cache = null): App
    {
        $config = Config::load(self::$engineDir, ['content_dir' => self::$pagesDir, 'site_title' => 'Test Site'] + $overrides);
        return new App($config, $cache ?? new Cache(null));
    }

    public function testTopPage(): void
    {
        $res = $this->app()->handle('GET', '/');
        $this->assertSame(200, $res->status);
        $this->assertSame('text/html; charset=utf-8', $res->headers['Content-Type']);
        $this->assertStringContainsString('<title>Test Site</title>', $res->body, 'トップのタブ名はサイト名だけ');
        $this->assertStringContainsString('<a href="/" aria-current="page">ホーム</a>', $res->body);
        $this->assertStringContainsString('href="/guide/syntax"', $res->body);
        $this->assertStringContainsString('<meta name="description" content="Markdown で書いたページを HTML で表示する mdweb のサンプルサイト">', $res->body);
    }

    public function testSubdirectoryPageWithToc(): void
    {
        $body = $this->app()->handle('GET', '/guide/syntax')->body;
        $this->assertStringContainsString('<h1 id="記法サンプル">', $body);
        $this->assertStringContainsString('class="toc-title"', $body);
        $this->assertStringContainsString('src="/guide/images/sample.svg"', $body);
        $this->assertStringContainsString('<a href="/guide/syntax" aria-current="page">', $body);
    }

    public function testDirectoryRedirectsToTrailingSlash(): void
    {
        $res = $this->app()->handle('GET', '/guide');
        $this->assertSame(301, $res->status);
        $this->assertSame('/guide/', $res->headers['Location']);
        $this->assertSame(200, $this->app()->handle('GET', '/guide/')->status);
    }

    public function testMdUrlsRedirectToCleanUrls(): void
    {
        $this->assertSame('/about', $this->app()->handle('GET', '/about.md')->headers['Location']);
        $this->assertSame('/guide/', $this->app()->handle('GET', '/guide/index.md')->headers['Location']);
        $this->assertSame('/', $this->app()->handle('GET', '/index.md')->headers['Location']);
    }

    public function testNotFound(): void
    {
        $res = $this->app()->handle('GET', '/nope');
        $this->assertSame(404, $res->status);
        $this->assertStringContainsString('ページが見つかりません', $res->body);
    }

    public function testCannotEscapeContentDirectory(): void
    {
        foreach (['/%2e%2e/composer', '/..%2fcomposer.json', '/guide/%2e%2e/%2e%2e/README', '/_site/config', '/_404'] as $path) {
            $this->assertSame(404, $this->app()->handle('GET', $path)->status, $path);
        }
    }

    public function testExcludedDirectoriesAreNotPages(): void
    {
        $this->assertSame(404, $this->app(['exclude' => ['guide']])->handle('GET', '/guide/syntax')->status);
    }

    public function testMethodNotAllowed(): void
    {
        $res = $this->app()->handle('POST', '/');
        $this->assertSame(405, $res->status);
        $this->assertSame('GET, HEAD', $res->headers['Allow']);
    }

    public function testEtagAnd304(): void
    {
        $etag = $this->app()->handle('GET', '/about')->headers['ETag'];
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{20}"$/', $etag);
        $res = $this->app()->handle('GET', '/about', ['if-none-match' => $etag]);
        $this->assertSame(304, $res->status);
        $this->assertSame('', $res->body);
    }

    public function testPageIndexOrder(): void
    {
        $config = Config::load(self::$engineDir, ['content_dir' => self::$pagesDir]);
        $pages = PageIndex::load($config, new Cache(null))->pages;
        $this->assertSame(['/', '/about', '/guide/', '/guide/syntax'], array_column($pages, 'url'));
        $this->assertSame('ホーム', $pages[0]['title']);
    }

    public function testSubdirectoryInstall(): void
    {
        $app = $this->app(['base_path' => '/mdweb']);

        $res = $app->handle('GET', '/mdweb/guide/syntax');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('href="/mdweb/assets/style.css?v=' . \Mdweb\Config::VERSION . '"', $res->body);
        $this->assertStringContainsString('src="/mdweb/assets/highlight.min.js?v=' . \Mdweb\Config::VERSION . '"', $res->body);
        $this->assertStringContainsString('<a class="site-title" href="/mdweb/">', $res->body);
        $this->assertStringContainsString('<a href="/mdweb/guide/syntax" aria-current="page">', $res->body);
        $this->assertStringContainsString('src="/mdweb/guide/images/sample.svg"', $res->body);
        $this->assertStringContainsString('href="/mdweb/guide/"', $res->body);

        $this->assertSame(200, $app->handle('GET', '/mdweb/')->status);
        $this->assertSame('/mdweb/', $app->handle('GET', '/mdweb')->headers['Location']);
        $this->assertSame('/mdweb/guide/', $app->handle('GET', '/mdweb/guide')->headers['Location']);
        $this->assertSame('/mdweb/about', $app->handle('GET', '/mdweb/about.md')->headers['Location']);
        $this->assertSame('/mdweb/', $app->handle('GET', '/mdweb/index.md')->headers['Location']);
        $this->assertSame(404, $app->handle('GET', '/about')->status, 'base の外は 404');
        $this->assertSame(404, $app->handle('GET', '/mdwebx/about')->status);
    }

    public function testBasePathDetection(): void
    {
        $this->assertSame('', Config::detectBasePath('/_mdweb/index.php'));
        $this->assertSame('/mdweb', Config::detectBasePath('/mdweb/_mdweb/index.php'));
        $this->assertSame('/a/b', Config::detectBasePath('/a/b/_mdweb/index.php'));

        $detected = Config::load(self::$engineDir, ['content_dir' => self::$pagesDir, 'detected_base_path' => '/mdweb']);
        $this->assertSame('/mdweb', $detected->basePath());
        $explicit = Config::load(self::$engineDir, ['content_dir' => self::$pagesDir, 'detected_base_path' => '/mdweb', 'base_path' => '']);
        $this->assertSame('', $explicit->basePath(), '明示した base_path が自動判定より優先');
    }

    public function testSiteConfigIsReadFromContentDirectory(): void
    {
        $config = Config::load(self::$engineDir, ['content_dir' => self::$pagesDir]);
        $this->assertSame('mdweb', $config->get('site_title'));
        $this->assertSame(['assets'], $config->exclude());
    }
}
