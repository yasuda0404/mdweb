<?php

declare(strict_types=1);

namespace Mdweb\Tests;

use Mdweb\FrontMatter;
use Mdweb\Markdown;
use Mdweb\Paths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownTest extends TestCase
{
    public function testHeadingsGetIdsAndTitleComesFromH1(): void
    {
        $page = Markdown::render("# Hello **World**\n\n## 日本語の見出し\n\n## 日本語の見出し");
        $this->assertSame('Hello World', $page['title']);
        $this->assertStringContainsString('<h1 id="hello-world">', $page['html']);
        $this->assertSame(['hello-world', '日本語の見出し', '日本語の見出し-1'], array_column($page['headings'], 'id'));
        $this->assertSame('日本語の見出し', $page['headings'][1]['text']);
    }

    public function testFrontMatterTitleWins(): void
    {
        $page = Markdown::render("---\ntitle: \"FM Title\"\norder: 3\ndate: 2019-09-20\n---\n# H1");
        $this->assertSame('FM Title', $page['title']);
        $this->assertSame(3, $page['data']['order']);
        $this->assertSame('2019-09-20', $page['data']['date']);
        $this->assertStringNotContainsString('order: 3', $page['html']);
    }

    public function testInvalidFrontMatterIsIgnored(): void
    {
        $parsed = FrontMatter::parse("---\ntitle: [broken\n---\n# Body");
        $this->assertSame([], $parsed['data']);
        $this->assertSame('# Body', $parsed['body']);
        $this->assertSame(['data' => [], 'body' => '# hi'], FrontMatter::parse('# hi'));
    }

    public function testCodeBlockKeepsLanguageClassForHighlighter(): void
    {
        $page = Markdown::render("```js\nconst a = 1 < 2;\n```");
        $this->assertStringContainsString('<code class="language-js">const a = 1 &lt; 2;', $page['html']);
    }

    public function testGfmFeatures(): void
    {
        $html = Markdown::render("| a | b |\n|---|---|\n| 1 | 2 |\n\n- [x] done\n\n~~del~~")['html'];
        $this->assertStringContainsString('<table>', $html);
        $this->assertStringContainsString('type="checkbox"', $html);
        $this->assertStringContainsString('<del>del</del>', $html);
    }

    public function testExternalLinksOpenInNewTab(): void
    {
        $html = Markdown::render('[x](https://example.com) [y](about.md)')['html'];
        $this->assertMatchesRegularExpression('~<a rel="noopener noreferrer" target="_blank" href="https://example.com">x</a>~', $html);
        $this->assertStringContainsString('<a href="/about">y</a>', $html);
    }

    public function testRelativeLinksAndImagesAreResolved(): void
    {
        $html = Markdown::render("[a](setup.md#install)\n\n![img](images/a.png)", 'guide/index.md')['html'];
        $this->assertStringContainsString('href="/guide/setup#install"', $html);
        $this->assertStringContainsString('<img loading="lazy" src="/guide/images/a.png" alt="img" />', $html);
    }

    #[DataProvider('hrefs')]
    public function testResolveHref(string $href, string $relFile, string $expected): void
    {
        $this->assertSame($expected, Markdown::resolveHref($href, $relFile));
    }

    public static function hrefs(): iterable
    {
        yield ['setup.md#install', 'guide/index.md', '/guide/setup#install'];
        yield ['../index.md', 'guide/setup.md', '/'];
        yield ['sub/index.md', 'index.md', '/sub/'];
        yield ['images/a.png', 'guide/setup.md', '/guide/images/a.png'];
        yield ['画像/写真.png', 'index.md', '/%E7%94%BB%E5%83%8F/%E5%86%99%E7%9C%9F.png'];
        yield ['https://example.com/a.md', 'index.md', 'https://example.com/a.md'];
        yield ['#top', 'guide/setup.md', '#top'];
        yield ['/abs', 'guide/setup.md', '/abs'];
        yield ['mailto:a@example.com', 'index.md', 'mailto:a@example.com'];
        yield ['../../outside.md', 'guide/setup.md', '../../outside.md'];
    }

    public function testResolveHrefWithBasePath(): void
    {
        $this->assertSame('/mdweb/guide/setup#a', Markdown::resolveHref('setup.md#a', 'guide/index.md', '/mdweb'));
        $this->assertSame('/mdweb/about', Markdown::resolveHref('/about', 'index.md', '/mdweb'));
        $this->assertSame('//cdn.example.com/a.js', Markdown::resolveHref('//cdn.example.com/a.js', 'index.md', '/mdweb'));
        $this->assertSame('https://example.com/', Markdown::resolveHref('https://example.com/', 'index.md', '/mdweb'));
        $this->assertSame('#top', Markdown::resolveHref('#top', 'index.md', '/mdweb'));
    }

    #[DataProvider('relativePaths')]
    public function testPathsToRelative(string $url, ?string $expected): void
    {
        $this->assertSame($expected, Paths::toRelative($url));
    }

    public static function relativePaths(): iterable
    {
        yield ['/', ''];
        yield ['/guide/', 'guide/'];
        yield ['/guide/setup', 'guide/setup'];
        yield ['/%E3%81%82', 'あ'];
        yield ['/../etc/passwd', null];
        yield ['/%2e%2e/x', null];
        yield ['/_drafts/a', null];
        yield ['/.git/config', null];
        yield ['/a%00b', null];
        yield ['/a%5Cb', null];
    }
}
