<?php

declare(strict_types=1);

namespace Mdweb\Tests\Migrate;

use Mdweb\FrontMatter;
use Mdweb\Migrate\Migrator;
use Mdweb\Migrate\Wxr;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class MigratorTest extends TestCase
{
    private static string $out;
    private static array $result;

    public static function setUpBeforeClass(): void
    {
        self::$out = sys_get_temp_dir() . '/mdweb-migrate-' . bin2hex(random_bytes(4));
        self::$result = (new Migrator(Wxr::load(dirname(__DIR__) . '/fixtures/mini.wxr.xml')))->run(self::$out);
    }

    public static function tearDownAfterClass(): void
    {
        exec('rm -rf ' . escapeshellarg(self::$out));
    }

    private function read(string $rel): array
    {
        $this->assertFileExists(self::$out . '/' . $rel);
        return FrontMatter::parse((string) file_get_contents(self::$out . '/' . $rel));
    }

    public function testOutputPaths(): void
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::$out, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $files[] = substr($f->getPathname(), strlen(self::$out) + 1);
        }
        sort($files);
        $this->assertSame([
            '_migration/files.tsv',
            '_migration/report.md',
            '_site.yml',
            'about-us/access/index.md',   // 1 ページ = 1 フォルダ
            'about-us/index.md',
            'index.md',
            'news/news_231225_expo/index.md',
            'project/portrait-maker/index.md',
        ], $files, '英語版・下書きは出力しない。一覧ページは書き出さない(エンジンが自動で作る)');
        $this->assertSame(5, self::$result['files']);
    }

    public function testNewsFrontMatterAndImagesBesideThePage(): void
    {
        ['data' => $data, 'body' => $body] = $this->read('news/news_231225_expo/index.md');
        $this->assertSame('展示会に出展しました & 感謝', $data['title']);
        $this->assertSame('2023-12-25', $data['date']);
        $this->assertArrayNotHasKey('slug', $data, 'URL はフォルダで決まる');
        $this->assertSame(['news'], $data['categories']);
        $this->assertSame('expo.jpg', $data['thumbnail'], '1 ページだけで使う画像はページのフォルダに');
        $this->assertSame('https://example.co.jp/news_231225_expo/', $data['wp_url']);
        $this->assertSame("\n出展しました。\n\n::: gallery\n![展示の様子](expo.jpg)\n:::\n", $body);
        $this->assertSame("2023/12/expo.jpg\tnews/news_231225_expo/expo.jpg\n", file_get_contents(self::$out . '/_migration/files.tsv'));
    }

    public function testProjectAndPages(): void
    {
        ['data' => $data, 'body' => $body] = $this->read('project/portrait-maker/index.md');
        $this->assertSame(['movie'], $data['tags']);
        $this->assertSame('顔が動く肖像画', $data['excerpt']);
        $this->assertSame("\n::: youtube 8EIX7yYiOKw\n:::\n", $body);

        $this->assertStringContainsString('[アクセス](/about-us/access/)', $this->read('about-us/index.md')['body']);
        $this->assertSame('', trim($this->read('index.md')['body']), 'トップの一覧は _site.yml の home.list');
    }

    public function testSiteDefinition(): void
    {
        $site = Yaml::parseFile(self::$out . '/_site.yml');
        $this->assertSame(['project', 'about-us', 'news'], array_column($site['sections'], 'dir'));
        $this->assertSame(['movie' => 'Movie'], $site['sections'][0]['tags']);
        $this->assertSame('pages', $site['sections'][1]['type']);
        $this->assertSame([
            '/category/news/' => '/news/',
            '/news_231225_expo/' => '/news/news_231225_expo/',
            '/tag-portfolio/movie/' => '/project/?tag=movie',
        ], $site['redirects']);

        $report = (string) file_get_contents(self::$out . '/_migration/report.md');
        $this->assertStringContainsString('- post(draft): 1', $report);
        $this->assertStringContainsString('- page(言語 en): 1', $report);
    }

    public function testTemplateOverridesGeneratedValues(): void
    {
        $out = self::$out . '-tpl';
        (new Migrator(Wxr::load(dirname(__DIR__) . '/fixtures/mini.wxr.xml')))->run($out, [
            'site' => ['title' => '手で整えた名前'],
            'redirects' => ['/old/' => '/about-us/', '/category/news/' => '/news/?x'],
        ]);
        $site = Yaml::parseFile($out . '/_site.yml');
        exec('rm -rf ' . escapeshellarg($out));
        $this->assertSame(['title' => '手で整えた名前'], $site['site']);
        $this->assertSame('/about-us/', $site['redirects']['/old/']);
        $this->assertSame('/news/?x', $site['redirects']['/category/news/'], 'テンプレートの転送が優先');
        $this->assertSame('/news/news_231225_expo/', $site['redirects']['/news_231225_expo/'], '生成した転送も残る');
    }
}
