<?php

declare(strict_types=1);

namespace Mdweb\Tests;

use Mdweb\App;
use Mdweb\Cache;
use Mdweb\Config;
use PHPUnit\Framework\TestCase;

/**
 * キャッシュと、ファイル更新・追加・削除時の自動作り直し。
 * 一時ディレクトリにサイトを作って確かめる。
 */
final class CacheTest extends TestCase
{
    private string $dir;
    private string $content;
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mdweb-test-' . bin2hex(random_bytes(4));
        $this->content = $this->dir . '/site';
        $this->cacheDir = $this->dir . '/cache';
        mkdir($this->content . '/docs', 0755, true);
        file_put_contents($this->content . '/index.md', "# Top\n");
        file_put_contents($this->content . '/docs/a.md', "# Page A\n\nfirst version\n");
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private function get(string $path): string
    {
        $config = Config::load(dirname(__DIR__) . '/engine', ['content_dir' => $this->content]);
        return (new App($config, new Cache($this->cacheDir)))->handle('GET', $path)->body;
    }

    /** 更新時刻を確実に進めて書き換える(同じ秒に 2 回書いても変化が検出されるように) */
    private function write(string $rel, string $content): void
    {
        $file = $this->content . '/' . $rel;
        $old = is_file($file) ? filemtime($file) : time();
        file_put_contents($file, $content);
        touch($file, $old + 2);
        clearstatcache();
    }

    public function testRenderedPagesAreCached(): void
    {
        $this->assertStringContainsString('first version', $this->get('/docs/a'));
        $this->assertFileExists($this->cacheDir . '/index.json');
        $this->assertCount(1, glob($this->cacheDir . '/pages/*.html'));

        // キャッシュから返していることを確認: キャッシュファイルの本文を直接書き換えてみる
        $cacheFile = glob($this->cacheDir . '/pages/*.html')[0];
        file_put_contents($cacheFile, str_replace('first version', 'from cache', file_get_contents($cacheFile)));
        $this->assertStringContainsString('from cache', $this->get('/docs/a'));
    }

    public function testEditedPageIsRebuilt(): void
    {
        $this->get('/docs/a');
        $this->write('docs/a.md', "# Page A\n\nsecond version\n");
        $this->assertStringContainsString('second version', $this->get('/docs/a'));
        $this->assertCount(1, glob($this->cacheDir . '/pages/*.html'), '同じページのキャッシュは上書きされる');
    }

    public function testAddingAPageUpdatesNavigationOfOtherPages(): void
    {
        $this->assertStringNotContainsString('Page B', $this->get('/docs/a'));
        $this->write('docs/b.md', "# Page B\n");
        $this->assertStringContainsString('<a href="/docs/b">Page B</a>', $this->get('/docs/a'));

        unlink($this->content . '/docs/b.md');
        clearstatcache();
        $this->assertStringNotContainsString('Page B', $this->get('/docs/a'));
    }

    public function testRenamingATitleUpdatesNavigation(): void
    {
        $this->get('/');
        $this->write('docs/a.md', "---\ntitle: Renamed\n---\n# Page A\n");
        $this->assertStringContainsString('>Renamed</a>', $this->get('/'));
    }

    public function testUnwritableCacheDirectoryDoesNotBreakRendering(): void
    {
        $config = Config::load(dirname(__DIR__) . '/engine', ['content_dir' => $this->content]);
        $app = new App($config, new Cache('/dev/null/not-a-dir'));
        $this->assertSame(200, $app->handle('GET', '/docs/a')->status);
    }

    public function testCustom404Page(): void
    {
        $this->write('_404.md', "# 見つかりません\n\n[トップ](index.md)\n");
        $config = Config::load(dirname(__DIR__) . '/engine', ['content_dir' => $this->content]);
        $res = (new App($config, new Cache(null)))->handle('GET', '/missing');
        $this->assertSame(404, $res->status);
        $this->assertStringContainsString('<h1 id="見つかりません">', $res->body);
        $this->assertStringContainsString('<title>見つかりません | mdweb</title>', $res->body);
    }
}
