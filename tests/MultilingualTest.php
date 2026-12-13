<?php

declare(strict_types=1);

namespace Mdweb\Tests;

use Mdweb\App;
use Mdweb\Cache;
use Mdweb\Config;
use Mdweb\PageIndex;
use Mdweb\Response;
use PHPUnit\Framework\TestCase;

/**
 * 多言語のサイト(_site.yml の languages): 基本の言語、ファイル名の言語の印、言語の URL、訳文の引き継ぎ、
 * リンクの言語の印、言語の切り替え、hreflang、訳がないページの扱い。
 */
final class MultilingualTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mdweb-i18n-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @param array<string, string> $files */
    private function site(array $files): void
    {
        foreach ($files as $rel => $content) {
            @mkdir(dirname($this->dir . '/' . $rel), 0755, true);
            file_put_contents($this->dir . '/' . $rel, $content);
        }
    }

    private function config(): Config
    {
        return Config::load(dirname(__DIR__) . '/engine', ['content_dir' => $this->dir, 'base_path' => '']);
    }

    private function get(string $path): Response
    {
        return (new App($this->config(), new Cache(null)))->handle('GET', $path, ['host' => 'localhost']);
    }

    /** 日本語を基本の言語にしたサイト。 */
    private function japaneseSite(string $extra = ''): void
    {
        $this->site([
            '_site.yml' => <<<YAML
                site:
                  title: { ja: 例株式会社, en: Example Inc. }
                  url: https://example.jp
                  lang: ja
                languages:
                  ja: { label: 日本語 }
                  en:
                    label: English
                    home: { title: Welcome }
                sections:
                  - { dir: about, title: { ja: 会社概要, en: About }, type: pages }
                  - { dir: news, title: { ja: お知らせ, en: News }, type: posts, view: list, per_page: 1 }
                  - { dir: recruit, title: 採用, type: pages }
                $extra
                YAML,
            'index.md' => "---\ntitle: トップ\n---\nようこそ\n",
            'index.en.md' => "---\ntitle: Top\n---\nWelcome\n",
            'about/index.md' => "---\ntitle: 会社概要\n---\n[アクセス](access/index.md)\n",
            'about/index.en.md' => "---\ntitle: About us\n---\n[Access](access/index.md) / [Privacy](/about/privacy/) / [Top](/) / [JA](/about/index.ja.md)\n\n![map](access/map.png)\n",
            'about/access/index.md' => "---\ntitle: アクセス\n---\n本文\n",
            'about/access/index.en.md' => "---\ntitle: Access\n---\nText\n",
            'about/access/map.png' => 'png',
            'about/privacy.md' => "---\ntitle: プライバシー\n---\n本文\n",
            'recruit/index.md' => "---\ntitle: 採用\n---\n本文\n",
            'news/2024-01-02-a/index.md' => "---\ntitle: 新しいお知らせ\ndate: 2024-01-02\ntags: [event]\nthumbnail: thumb.jpg\n---\n本文\n",
            'news/2024-01-02-a/index.en.md' => "---\ntitle: New notice\n---\nText\n",
            'news/2023-05-01-b/index.md' => "---\ntitle: 古いお知らせ\ndate: 2023-05-01\n---\n本文\n",
            'news/2024-06-01-c/index.en.md' => "---\ntitle: English only\ndate: 2024-06-01\n---\nText\n",
        ]);
    }

    public function testLanguageFromFileNameAndUrlPrefix(): void
    {
        $this->japaneseSite();
        $index = PageIndex::load($this->config(), new Cache(null));
        $en = $index->findByFile('about/index.en.md');
        $this->assertSame(['/about/', '/en/about/', 'about/index.md', 'en'], [$en['url'], $en['path'], $en['group'], $en['lang']]);
        $this->assertSame('ja', $index->findByFile('about/index.md')['lang']);

        $ja = $this->get('/about/');
        $this->assertSame(200, $ja->status);
        $this->assertStringContainsString('<html lang="ja">', $ja->body);
        $this->assertStringContainsString('会社概要', $ja->body);

        $enPage = $this->get('/en/about/');
        $this->assertSame(200, $enPage->status);
        $this->assertStringContainsString('<html lang="en">', $enPage->body);
        $this->assertStringContainsString('About us', $enPage->body);
        $this->assertStringContainsString('<title>About us | Example Inc.</title>', $enPage->body, 'site.title の言語ごとの値');

        $this->assertSame('/en/', $this->get('/en')->headers['Location']);
        $this->assertSame('/en/about/', $this->get('/about/index.en.md')->headers['Location']);
        $this->assertSame(200, $this->get('/en/')->status);
        $this->assertStringContainsString('Welcome', $this->get('/en/')->body, 'languages.en.home で上書き');
    }

    public function testLinksPointToTheSameLanguage(): void
    {
        $this->japaneseSite();
        $body = $this->get('/en/about/')->body;
        $this->assertStringContainsString('href="/en/about/access/"', $body, '相対リンクは訳へ');
        $this->assertStringContainsString('href="/about/privacy/"', $body, '訳がなければ元の言語のページ');
        $this->assertStringContainsString('href="/en/"', $body, 'トップはその言語のトップ');
        $this->assertStringContainsString('href="/about/"', $body, 'ほかの言語のファイルを直接指したらその言語');
        $this->assertStringContainsString('src="/about/access/map.png"', $body, '画像には印を付けない');
        $this->assertStringContainsString('<a href="/en/about/" aria-current="page">', $body, 'メニューもその言語');
    }

    public function testMenuAndListsPerLanguage(): void
    {
        $this->japaneseSite();
        $en = $this->get('/en/')->body;
        $this->assertStringContainsString('<span class="st-nav-en">About</span>', $en);
        $this->assertStringContainsString('<span class="st-nav-en">News</span>', $en);
        $this->assertStringNotContainsString('採用', $en, 'その言語のページがないカテゴリーはメニューに出さない');
        $this->assertStringContainsString('採用', $this->get('/')->body);

        $list = $this->get('/en/news/')->body;
        $this->assertStringContainsString('English only', $list);
        $this->assertStringContainsString('New notice', $list);
        $this->assertStringNotContainsString('古いお知らせ', $list);
        $this->assertStringContainsString('Show more', $list, 'エンジンの文言も英語');
        $this->assertStringNotContainsString('English only', $this->get('/news/')->body);
    }

    public function testTranslationInheritsFrontMatter(): void
    {
        $this->japaneseSite();
        $page = PageIndex::load($this->config(), new Cache(null))->findByFile('news/2024-01-02-a/index.en.md');
        $this->assertSame('2024-01-02', $page['date']);
        $this->assertSame(['event'], $page['tags']);
        $this->assertSame('/news/2024-01-02-a/thumb.jpg', $page['thumbnail']);
        $this->assertSame('New notice', $page['title'], 'title は引き継がない');
        $this->assertStringContainsString('All News', $this->get('/en/news/2024-01-02-a/')->body, 'テーマの文言も英語');
    }

    public function testTranslationInheritsPickup(): void
    {
        $this->japaneseSite("home: { list: [news], pickup: { heading: Pick Up } }");
        file_put_contents($this->dir . '/news/2024-01-02-a/index.md', "---\ntitle: 新しいお知らせ\ndate: 2024-01-02\npickup: true\n---\n本文\n");
        file_put_contents($this->dir . '/news/2023-05-01-b/index.en.md', "---\ntitle: Old notice\n---\nText\n");
        $index = PageIndex::load($this->config(), new Cache(null));
        $this->assertTrue($index->findByFile('news/2024-01-02-a/index.en.md')['pickup'], '訳文は日本語のページの pickup を引き継ぐ');
        $this->assertFalse($index->findByFile('news/2023-05-01-b/index.en.md')['pickup']);

        $pickup = (string) strstr((string) strstr($this->get('/en/')->body, 'st-home-pickup'), '</section>', true);
        $this->assertStringContainsString('New notice', $pickup, '英語のトップの Pick Up に、英語のタイトルで出る');
        $this->assertStringNotContainsString('Old notice', $pickup);

        // 訳文に pickup: false と書けば、その言語だけ外せる
        file_put_contents($this->dir . '/news/2024-01-02-a/index.en.md', "---\ntitle: New notice\npickup: false\n---\nText\n");
        $this->assertFalse(PageIndex::load($this->config(), new Cache(null))->findByFile('news/2024-01-02-a/index.en.md')['pickup']);
        $this->assertStringNotContainsString('st-home-pickup', $this->get('/en/')->body);
    }

    public function testLanguageSwitcherAndHreflang(): void
    {
        $this->japaneseSite();
        $body = $this->get('/about/')->body;
        $this->assertStringContainsString('<a href="/en/about/" hreflang="en" lang="en">English</a>', $body);
        $this->assertStringContainsString('<a href="/about/" hreflang="ja" lang="ja" aria-current="true">日本語</a>', $body);
        $this->assertStringContainsString('<link rel="alternate" hreflang="en" href="https://example.jp/en/about/">', $body);
        $this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="https://example.jp/about/">', $body);
        $this->assertStringContainsString('<meta property="og:locale" content="ja_JP">', $body);

        $only = $this->get('/en/news/2024-06-01-c/')->body;
        $this->assertStringContainsString('<a href="/" hreflang="ja" lang="ja">日本語</a>', $only, '訳がなければその言語のトップへ');
        $this->assertStringNotContainsString('rel="alternate"', $only, '訳がなければ hreflang は出さない');
        $this->assertStringContainsString('<a href="/en/news/" hreflang="en"', $this->get('/news/')->body, '一覧はどの言語にもある');
    }

    public function testUntranslatedPages(): void
    {
        $this->japaneseSite();
        $this->assertSame(404, $this->get('/en/about/privacy/')->status, '既定(hide)では出さない');
        $this->assertStringContainsString('Page not found', $this->get('/en/nope/')->body);
    }

    public function testUntranslatedFallback(): void
    {
        $this->japaneseSite('untranslated: fallback');
        $res = $this->get('/en/about/privacy/');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('This page is not available in English yet.', $res->body);
        $this->assertStringContainsString('<div lang="ja">', $res->body);
        $this->assertStringContainsString('<span class="st-nav-en">採用</span>', $this->get('/en/')->body, '補ったページでメニューも出る');
    }

    public function testHomeBodyIsShownAboveTheList(): void
    {
        $this->japaneseSite("home: { list: [news], heading: Works & News }");
        file_put_contents($this->dir . '/index.md', "---\ntitle: トップ\n---\n::: slider auto=5\n![一枚目](/shared/a.jpg)\n![二枚目](/shared/b.jpg)\n:::\n");
        $body = $this->get('/')->body;
        $intro = (string) strstr((string) strstr($body, 'st-home-intro'), '</section>', true);
        $this->assertStringContainsString('<div class="md-slider"', $intro, 'トップの本文は見出しの下・一覧の上に出す');
        $this->assertStringNotContainsString('md-listing', $intro);
        $works = (string) strstr((string) strstr($body, 'st-home-title'), '</section>', true);
        $this->assertStringContainsString('md-listing', $works);
        $this->assertStringNotContainsString('md-slider', $works);
        $this->assertSame(1, substr_count($body, '<div class="md-slider"'));

        // 本文が空なら本文の欄は出さない
        file_put_contents($this->dir . '/index.md', "---\ntitle: トップ\n---\n");
        $this->assertStringNotContainsString('st-home-intro', $this->get('/')->body);
    }

    public function testSitemapHasEveryLanguage(): void
    {
        $this->japaneseSite();
        $xml = $this->get('/sitemap.xml')->body;
        foreach (['https://example.jp/about/', 'https://example.jp/en/about/', 'https://example.jp/en/news/', 'https://example.jp/en/news/2024-06-01-c/'] as $url) {
            $this->assertStringContainsString("<loc>{$url}</loc>", $xml);
        }
        $this->assertStringNotContainsString('https://example.jp/en/about/privacy/', $xml);
    }

    public function testEnglishBaseWithCustomCode(): void
    {
        // 英語で書く人: index.md は英語、日本語訳は index.jp.md(URL は /jp/、HTML の lang は ja)
        $this->site([
            '_site.yml' => "site: { title: Example, lang: en }\nlanguages:\n  en: English\n  jp: { label: 日本語, hreflang: ja }\nsections:\n  - { dir: about, title: { en: About, jp: 会社概要 }, type: pages }\n",
            'index.md' => "# Hello\n",
            'index.jp.md' => "# こんにちは\n",
            'about/index.md' => "---\ntitle: About\n---\nText\n",
            'about/index.jp.md' => "---\ntitle: 会社概要\n---\n本文\n",
        ]);
        $this->assertStringContainsString('<html lang="en">', $this->get('/')->body);
        $jp = $this->get('/jp/about/')->body;
        $this->assertStringContainsString('<html lang="ja">', $jp);
        $this->assertStringContainsString('<span class="st-nav-en">会社概要</span>', $jp);
        $this->assertStringContainsString('トップへ戻る', $this->get('/jp/nope/')->body, '辞書は HTML の lang(ja)で選ぶ');
        $this->assertStringContainsString('<a href="/jp/about/" hreflang="ja" lang="ja">日本語</a>', $this->get('/about/')->body);
    }

    public function testExplicitBaseLanguageFileWins(): void
    {
        $this->site([
            '_site.yml' => "site: { title: Example, lang: ja }\nlanguages: { ja: 日本語, en: English }\n",
            'index.md' => "# 古い\n",
            'index.ja.md' => "# 新しい\n",
        ]);
        $body = $this->get('/')->body;
        $this->assertStringContainsString('新しい', $body);
        $this->assertStringNotContainsString('古い', $body);
    }

    public function testWithoutLanguagesFileNamesAreUnchanged(): void
    {
        $this->site([
            '_site.yml' => "site: { title: Example }\n",
            'about/index.md' => "# 会社概要\n",
            'about/index.en.md' => "# About\n",
        ]);
        $this->assertSame(200, $this->get('/about/index.en/')->status, 'languages がなければ言語の印として扱わない');
        $this->assertSame(404, $this->get('/en/about/')->status);
        $this->assertStringNotContainsString('st-langs', $this->get('/about/')->body);
    }
}
