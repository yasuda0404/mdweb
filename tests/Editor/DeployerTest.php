<?php

declare(strict_types=1);

namespace Mdweb\Tests\Editor;

use Mdweb\Editor\Api;
use Mdweb\Editor\Deployer;
use Mdweb\Editor\EditorException;
use PHPUnit\Framework\TestCase;

/**
 * サーバーへ送る(editor/src/Deployer.php)。送り先は手元のフォルダにして、本物の rsync で確かめる。
 */
final class DeployerTest extends TestCase
{
    private const HEADERS = ['host' => '127.0.0.1:3100', 'x-mdweb-editor' => '1'];

    private string $base;
    private string $site;
    private string $server;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/mdweb-deploy-' . bin2hex(random_bytes(4));
        $this->site = $this->base . '/web';
        $this->server = $this->base . '/server';
        $files = [
            '_site.yml' => "site:\n  title: 例\neditor:\n  deploy:\n    - { name: 本番, host: '', path: '{$this->server}' }\n    - { name: デモ, path: '{$this->server}', site_yml: true }\n",
            'index.md' => "---\ntitle: ホーム\n---\n\nトップ\n",
            'about/index.md' => "---\ntitle: 会社概要\n---\n\n概要\n",
            'about/map.png' => 'PNG',
            'news/_draft/index.md' => "下書き\n",
            'news/a/index.md' => "記事\n",
            '_404.md' => "見つかりません\n",
            '_404.en.md' => "Not found\n",
            '_theme/layouts/home.php' => '<?php // home',
            '_site/tags.yml' => "web: Web\n",
            '_site/config.yml' => "site: {}\n",
            '_migration/report.md' => "移行の記録\n",
            '.htaccess' => "Require all denied\n",
            '.DS_Store' => 'x',
        ];
        foreach ($files as $name => $content) {
            @mkdir(dirname("{$this->site}/{$name}"), 0777, true);
            file_put_contents("{$this->site}/{$name}", $content);
        }
        // サーバー: 同じ中身のファイル・違う中身のファイル・サーバーだけのファイル
        @mkdir($this->server . '/about', 0777, true);
        file_put_contents($this->server . '/index.md', "---\ntitle: ホーム\n---\n\nトップ\n");
        touch($this->server . '/index.md', 946684800); // 更新時刻が違っても、中身が同じなら送らない
        file_put_contents($this->server . '/about/index.md', "古い\n");
        file_put_contents($this->server . '/.htaccess', "# サーバーの設定\n");
        file_put_contents($this->server . '/_site.yml', "base_path: ''\n");
        file_put_contents($this->server . '/server-only.txt', "サーバーだけ\n");
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->base);
    }

    private function requireRsync(): void
    {
        exec('command -v rsync', $out, $code);
        if ($code !== 0) {
            $this->markTestSkipped('rsync がありません');
        }
    }

    public function testTargetsReadsListOrSingleAndRejectsUnsafeValues(): void
    {
        $single = Deployer::targets(['host' => 'heteml', 'path' => 'web/example.com/md1']);
        $this->assertSame([['name' => 'heteml:web/example.com/md1', 'host' => 'heteml', 'path' => 'web/example.com/md1', 'siteYml' => false, 'dest' => 'heteml:web/example.com/md1']], $single);

        $list = Deployer::targets([
            ['name' => '本番', 'host' => 'user@example.com', 'path' => '/home/u/web', 'site_yml' => true],
            ['name' => 'オプションに見える host', 'host' => '-oProxyCommand=evil', 'path' => 'web'],
            ['name' => '空白を含む path', 'host' => 'heteml', 'path' => 'web; rm -rf ~'],
            ['name' => '- で始まる path', 'host' => 'heteml', 'path' => '--delete'],
            ['name' => '手元の相対パス', 'path' => 'relative/dir'],
            ['name' => 'path がない', 'host' => 'heteml'],
            'not an array',
        ]);
        $this->assertCount(1, $list, '危ない書き方の送り先は出さない');
        $this->assertSame(['本番', 'user@example.com:/home/u/web', true], [$list[0]['name'], $list[0]['dest'], $list[0]['siteYml']]);

        $this->assertSame([], Deployer::targets(null));
        $this->assertSame([], Deployer::targets('heteml:web'));
    }

    public function testDryRunListsOnlyChangedFilesAndFollowsTheRules(): void
    {
        $this->requireRsync();
        $target = Deployer::targets(['path' => $this->server])[0];
        $result = (new Deployer($this->site))->deploy($target, Deployer::DRY_RUN);

        $this->assertSame([
            ['path' => '_404.en.md', 'status' => 'new'],
            ['path' => '_404.md', 'status' => 'new'],
            ['path' => '_site/tags.yml', 'status' => 'new'],
            ['path' => '_theme/layouts/home.php', 'status' => 'new'],
            ['path' => 'about/index.md', 'status' => 'changed'],
            ['path' => 'about/map.png', 'status' => 'new'],
            ['path' => 'news/a/index.md', 'status' => 'new'],
        ], $result['files'], '中身が同じ index.md・下書き・_migration・.htaccess・.DS_Store・_site.yml・_site/config.yml は送らない');
        $this->assertSame(['_site.yml', '_site/config.yml'], $result['notSent']);
        $this->assertFileDoesNotExist($this->server . '/news/a/index.md', 'dry run では送らない');
        $this->assertSame("古い\n", file_get_contents($this->server . '/about/index.md'));
    }

    public function testDeployCopiesFilesAndKeepsServerOnlyFiles(): void
    {
        $this->requireRsync();
        $target = Deployer::targets(['path' => $this->server])[0];
        $result = (new Deployer($this->site))->deploy($target);
        $this->assertCount(7, $result['files']);
        $this->assertSame("---\ntitle: 会社概要\n---\n\n概要\n", file_get_contents($this->server . '/about/index.md'));
        $this->assertFileExists($this->server . '/news/a/index.md');
        $this->assertFileDoesNotExist($this->server . '/news/_draft/index.md');
        $this->assertFileDoesNotExist($this->server . '/_migration/report.md');
        $this->assertSame("# サーバーの設定\n", file_get_contents($this->server . '/.htaccess'), 'サーバーの .htaccess は上書きしない');
        $this->assertSame("base_path: ''\n", file_get_contents($this->server . '/_site.yml'), 'サーバーの _site.yml は上書きしない');
        $this->assertFileExists($this->server . '/server-only.txt', 'サーバーのファイルは消さない');

        $again = (new Deployer($this->site))->deploy($target, Deployer::DRY_RUN);
        $this->assertSame([], $again['files'], '送ったあとは、送るものがない');
    }

    public function testSiteYmlIsSentOnlyWhenAllowed(): void
    {
        $this->requireRsync();
        $target = Deployer::targets(['path' => $this->server, 'site_yml' => true])[0];
        $result = (new Deployer($this->site))->deploy($target, Deployer::DRY_RUN);
        $paths = array_column($result['files'], 'path');
        $this->assertContains('_site.yml', $paths);
        $this->assertContains('_site/config.yml', $paths);
        $this->assertSame([], $result['notSent']);
    }

    public function testRemoteCommandUsesSshWithoutPasswordPrompt(): void
    {
        $commands = [];
        $deployer = new Deployer($this->site, function (array $command) use (&$commands): array {
            $commands[] = $command;
            return [0, "<f+++++++ news/a/index.md\n<fc...... about/index.md\ncd+++++++ news/a/\n.f..T.... index.md\n", ''];
        });
        $result = $deployer->deploy(Deployer::targets(['host' => 'heteml', 'path' => 'web/example.com/md1'])[0], Deployer::DRY_RUN);

        $this->assertSame([['path' => 'about/index.md', 'status' => 'changed'], ['path' => 'news/a/index.md', 'status' => 'new']], $result['files'], 'フォルダや更新時刻だけの行は数えない');
        $command = $commands[0];
        $this->assertSame(['rsync', '-rc', '--itemize-changes', '--dry-run'], array_slice($command, 0, 4));
        $this->assertContains('--rsh=ssh -o BatchMode=yes -o ConnectTimeout=15', $command);
        $this->assertNotContains('--delete', $command);
        $this->assertSame(['heteml:web/example.com/md1/'], array_slice($command, -1));
        $this->assertSame($this->site . '/', $command[count($command) - 2]);
    }

    public function testErrorsAreExplained(): void
    {
        $cases = [
            [255, "user@heteml: Permission denied (publickey).\n", '鍵が使えません'],
            [255, "Host key verification failed.\n", '接続を承認'],
            [255, "ssh: Could not resolve hostname heteml: nodename nor servname provided\n", '名前が見つかりません'],
            [127, "bash: rsync: command not found\n", 'サーバーに rsync がありません'],
            [255, "ssh: connect to host heteml port 22: Operation timed out\n", 'つながりません'],
            [23, "rsync: some files could not be transferred\n", '終了コード 23'],
        ];
        $target = Deployer::targets(['host' => 'heteml', 'path' => 'web'])[0];
        foreach ($cases as [$code, $err, $expected]) {
            try {
                (new Deployer($this->site, static fn () => [$code, '', $err]))->deploy($target);
                $this->fail('エラーにならない: ' . $expected);
            } catch (EditorException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
    }

    public function testApi(): void
    {
        $this->requireRsync();
        $api = new Api(dirname(__DIR__, 2) . '/engine', $this->site, null, false);
        $call = static function (string $method, string $endpoint, array $json = []) use ($api): array {
            $res = $api->handle($method, $endpoint, self::HEADERS, [], $method === 'POST' ? (string) json_encode($json) : '');
            return [$res->status, json_decode($res->body, true)];
        };

        [, $site] = $call('GET', 'site');
        $this->assertSame([
            ['id' => 0, 'name' => '本番', 'dest' => $this->server, 'siteYml' => false],
            ['id' => 1, 'name' => 'デモ', 'dest' => $this->server, 'siteYml' => true],
        ], $site['deployTargets']);

        [$status, $data] = $call('POST', 'deploy', ['target' => 0, 'dryRun' => true]);
        $this->assertSame(200, $status, json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertCount(7, $data['files']);
        $this->assertSame('本番', $data['target']['name']);
        $this->assertFileDoesNotExist($this->server . '/news/a/index.md');

        [$status, $data] = $call('POST', 'deploy', ['target' => 0]);
        $this->assertSame(200, $status);
        $this->assertFileExists($this->server . '/news/a/index.md');

        [$status, $data] = $call('POST', 'deploy', ['target' => 5, 'dryRun' => true]);
        $this->assertSame(400, $status);
        $this->assertStringContainsString('送り先', $data['error']);
    }
}
