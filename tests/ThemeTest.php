<?php

declare(strict_types=1);

namespace Mdweb\Tests;

use Mdweb\App;
use Mdweb\Cache;
use Mdweb\Config;
use PHPUnit\Framework\TestCase;

/**
 * テーマ(_theme/)の選び方、部品、テンプレート変数、キャッシュの作り直し。
 */
final class ThemeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mdweb-theme-' . bin2hex(random_bytes(4));
        $files = [
            '_site/config.yml' => "site_title: Example\ntrailing_slash: true\ncollections:\n  news: { dir: news, url: '/{slug}/', list_url: /news/ }\n  project: { dir: project, layout: work }\ncompany: { name: 例株式会社 }\n",
            '_site/menu.yml' => "ja:\n  - { title: About, url: /about/ }\n",
            '_site/tags.yml' => "movie: Movie\n",
            '_theme/partials/header.php' => '<header><?= $e($cfg("company")["name"]) ?><?php foreach ($menu as $m): ?>[<?= $e($m["title"]) ?>]<?php endforeach ?></header>',
            '_theme/layouts/default.php' => '<?= $partial("header") ?><main class="default"><?= $e($title) ?>|<?= $content ?></main>',
            '_theme/layouts/home.php' => '<main class="home"><?= $content ?></main>',
            '_theme/layouts/news.php' => '<main class="news"><?= $e($date) ?>|<?= $e($page["collection"]) ?>|<?= $url("/a b/") ?></main>',
            '_theme/layouts/work.php' => '<main class="work"><?= $e($tagLabels[$page["tags"][0]] ?? "") ?>|<?= $e($page["data"]["client"] ?? "") ?></main>',
            '_theme/layouts/404.php' => '<main class="nf"><?= $e($title) ?></main>',
            'index.md' => "トップ\n",
            'about.md' => "---\ntitle: 会社概要\n---\n本文\n",
            'special.md' => "---\ntitle: 特別\nlayout: missing-layout\n---\n本文\n",
            'news/a.md' => "---\ntitle: お知らせ\ndate: 2024-01-02\n---\n本文\n",
            'project/p.md' => "---\ntitle: 実績\ntags: [movie]\nclient: 大学\n---\n本文\n",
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

    private function get(string $path, ?Cache $cache = null): string
    {
        $app = new App(Config::load(dirname(__DIR__) . '/engine', ['content_dir' => $this->dir, 'base_path' => '/sub']), $cache ?? new Cache(null));
        return $app->handle('GET', $path)->body;
    }

    public function testLayoutSelection(): void
    {
        $this->assertSame('<main class="home"><p>トップ</p>' . "\n" . '</main>', $this->get('/sub/'), 'トップは home');
        $this->assertStringContainsString('<main class="default">会社概要|<p>本文</p>', $this->get('/sub/about/'), '固定ページは default');
        $this->assertStringContainsString('<main class="default">特別|', $this->get('/sub/special/'), 'ないレイアウトは default');
        $this->assertSame('<main class="news">2024-01-02|news|/sub/a%20b/</main>', $this->get('/sub/a/'), 'コレクション名のレイアウト、$url() は base 付き');
        $this->assertSame('<main class="work">Movie|大学</main>', $this->get('/sub/project/p/'), 'コレクションの layout 指定、tags.yml、front matter');
        $this->assertSame('<main class="nf">Not Found</main>', $this->get('/sub/nope/'));
    }

    public function testPartialsSeeTemplateVariables(): void
    {
        $this->assertStringStartsWith('<header>例株式会社[About]</header>', $this->get('/sub/about/'));
    }

    public function testEditingThemeRebuildsCachedPages(): void
    {
        $cache = new Cache($this->dir . '/.cache');
        $this->assertStringContainsString('class="default"', $this->get('/sub/about/', $cache));
        $file = $this->dir . '/_theme/layouts/default.php';
        file_put_contents($file, '<main class="changed"><?= $content ?></main>');
        touch($file, time() + 5);
        clearstatcache();
        $this->assertStringContainsString('class="changed"', $this->get('/sub/about/', $cache));
    }

    public function testWithoutThemeUsesBuiltInLayout(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir . '/_theme'));
        $this->assertStringContainsString('<article class="markdown-body">', $this->get('/sub/about/'));
    }
}
