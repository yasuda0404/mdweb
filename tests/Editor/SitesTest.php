<?php

declare(strict_types=1);

namespace Mdweb\Tests\Editor;

use Mdweb\Editor\Api;
use Mdweb\Editor\EditorException;
use Mdweb\Editor\Sites;
use PHPUnit\Framework\TestCase;

/**
 * エディターのサイトの切り替え: mdweb と同じ階層のサイトを候補にし、候補のフォルダだけ選べる。
 */
final class SitesTest extends TestCase
{
    private string $base;
    private string $state;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/mdweb-sites-' . bin2hex(random_bytes(4));
        $files = [
            'mdweb/starter/web/_site.yml' => "site:\n  title: 雛形\n",
            'b-site/web/_site.yml' => "site:\n  title: { ja: ビーの会社, en: B Inc. }\nlanguages:\n  ja: { label: 日本語 }\n  en: { label: English }\n",
            'b-site/web/index.md' => "# B\n",
            'a-site/_site.yml' => "site:\n  title: エーの会社\n",
            'not-a-site/index.md' => "# x\n",
            'far/away/web/_site.yml' => "site:\n  title: 外の会社\n",
        ];
        foreach ($files as $name => $content) {
            @mkdir(dirname("{$this->base}/{$name}"), 0777, true);
            file_put_contents("{$this->base}/{$name}", $content);
        }
        $this->state = "{$this->base}/state.json";
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->base);
    }

    private function sites(string $initial): Sites
    {
        Sites::writeState($this->state, $initial, $initial);
        return new Sites("{$this->base}/mdweb", $this->state);
    }

    public function testListsSiblingSitesStarterAndInitialFolder(): void
    {
        $list = $this->sites("{$this->base}/far/away/web")->all();
        $this->assertSame([
            ['dir' => "{$this->base}/a-site", 'name' => 'a-site', 'title' => 'エーの会社'],
            ['dir' => "{$this->base}/b-site/web", 'name' => 'b-site', 'title' => 'ビーの会社'],
            ['dir' => "{$this->base}/mdweb/starter/web", 'name' => 'starter', 'title' => '雛形'],
            ['dir' => "{$this->base}/far/away/web", 'name' => 'away', 'title' => '外の会社'],
        ], $list, '_site.yml のないフォルダは候補にしない。多言語のサイト名は基本の言語');
    }

    public function testSelectWritesStateForTheRouter(): void
    {
        $sites = $this->sites("{$this->base}/a-site");
        $this->assertSame("{$this->base}/a-site", Sites::currentFrom($this->state));
        $sites->select("{$this->base}/b-site/web");
        $this->assertSame("{$this->base}/b-site/web", Sites::currentFrom($this->state));
        // 起動したときのフォルダは候補に残る
        $this->assertContains("{$this->base}/a-site", array_column($sites->all(), 'dir'));
    }

    public function testRefusesFoldersThatAreNotCandidates(): void
    {
        $sites = $this->sites("{$this->base}/a-site");
        $this->expectException(EditorException::class);
        $sites->select("{$this->base}/not-a-site");
    }

    public function testApiEndpoints(): void
    {
        $sites = $this->sites("{$this->base}/a-site");
        $api = new Api(dirname(__DIR__, 2) . '/engine', "{$this->base}/a-site", $sites, false);
        $headers = ['host' => '127.0.0.1:3100', 'x-mdweb-editor' => '1'];

        $res = $api->handle('GET', 'sites', $headers);
        $data = json_decode($res->body, true);
        $this->assertSame("{$this->base}/a-site", $data['current']);
        $this->assertTrue($data['canSwitch']);
        $this->assertCount(3, $data['sites']);

        $res = $api->handle('POST', 'sites', $headers, [], (string) json_encode(['dir' => "{$this->base}/b-site/web"]));
        $this->assertSame(200, $res->status, $res->body);
        $this->assertSame("{$this->base}/b-site/web", Sites::currentFrom($this->state));

        $res = $api->handle('POST', 'sites', $headers, [], (string) json_encode(['dir' => '/etc']));
        $this->assertSame(400, $res->status);
    }
}
