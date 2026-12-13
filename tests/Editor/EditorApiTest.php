<?php

declare(strict_types=1);

namespace Mdweb\Tests\Editor;

use Mdweb\Editor\Api;
use Mdweb\Editor\EditorException;
use Mdweb\Editor\Workspace;
use Mdweb\Response;
use PHPUnit\Framework\TestCase;

/**
 * エディターの API(editor/src): 呼び出し元の確認、ファイルの読み書き、プレビュー、新しいページ、アップロード、下書き。
 */
final class EditorApiTest extends TestCase
{
    private string $dir;
    private string $outside;

    private const HEADERS = ['host' => '127.0.0.1:3100', 'x-mdweb-editor' => '1'];

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/mdweb-editor-' . bin2hex(random_bytes(4));
        $this->dir = $base . '/web';
        $this->outside = $base . '/secret.md';
        $files = [
            '_site.yml' => <<<'YAML'
                site:
                  title: Example
                sections:
                  - { dir: news, title: News, type: posts, tags: { event: イベント } }
                  - { dir: about, title: About, type: pages }
                YAML,
            'index.md' => "---\ntitle: ホーム\n---\n\nトップ\n",
            'news/2026-01-01-a/index.md' => "---\ntitle: 記事 A\ndate: 2026-01-01\n---\n\n本文 A\n",
            'news/2026-01-01-a/photo.jpg' => 'jpg',
            'about/index.md' => "---\ntitle: 会社概要\n---\n\n概要\n",
            'about/_draft/index.md' => "---\ntitle: 下書きのページ\n---\n\n![図](figure.png)\n",
            'about/_draft/figure.png' => 'png',
        ];
        foreach ($files as $name => $content) {
            @mkdir(dirname("{$this->dir}/{$name}"), 0777, true);
            file_put_contents("{$this->dir}/{$name}", $content);
        }
        file_put_contents($this->outside, 'secret');
    }

    protected function tearDown(): void
    {
        $base = dirname($this->dir);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($base);
    }

    private function api(): Api
    {
        return new Api(dirname(__DIR__, 2) . '/engine', $this->dir, null, false);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function call(string $method, string $endpoint, array $json = [], array $query = [], array $headers = self::HEADERS): array
    {
        $res = $this->api()->handle($method, $endpoint, $headers, $query, $method === 'POST' ? (string) json_encode($json) : '');
        return [$res->status, json_decode($res->body, true)];
    }

    public function testRejectsRequestsFromOtherSites(): void
    {
        [$status] = $this->call('GET', 'site', headers: ['host' => '127.0.0.1:3100']);
        $this->assertSame(403, $status, '独自ヘッダーがなければ断る(ほかのサイトのフォームからの送信)');
        [$status] = $this->call('GET', 'site', headers: self::HEADERS + ['origin' => 'http://evil.example']);
        $this->assertSame(403, $status, 'ほかのサイトの Origin は断る');
        [$status] = $this->call('GET', 'site', headers: ['host' => 'evil.example:3100', 'x-mdweb-editor' => '1']);
        $this->assertSame(403, $status, 'ループバック以外の Host は断る(DNS リバインディング)');
        [$status] = $this->call('GET', 'site', headers: self::HEADERS + ['origin' => 'http://127.0.0.1:3100']);
        $this->assertSame(200, $status);
    }

    public function testSiteInfo(): void
    {
        [$status, $data] = $this->call('GET', 'site');
        $this->assertSame(200, $status);
        $this->assertSame('Example', $data['title']);
        $this->assertSame(realpath($this->dir), $data['contentDir']);
        $this->assertSame(['dir' => 'news', 'title' => 'News', 'type' => 'posts', 'tags' => ['event' => 'イベント']], $data['sections'][0]);
    }

    public function testTreeListsFoldersFirstAndMarksDrafts(): void
    {
        [, $data] = $this->call('GET', 'tree');
        $names = array_column($data['tree'], 'name');
        $this->assertSame(['about', 'news', 'index.md', '_site.yml'], $names);
        $about = $data['tree'][0];
        $this->assertSame('about/index.md', $about['index']);
        $draft = $about['children'][0];
        $this->assertSame(['_draft', true, 'about/_draft/index.md'], [$draft['name'], $draft['draft'], $draft['index']]);
        $this->assertSame('image', $data['tree'][1]['children'][0]['children'][1]['kind']);
    }

    public function testReadAndSaveWithConflictCheck(): void
    {
        [$status, $file] = $this->call('GET', 'file', query: ['path' => 'news/2026-01-01-a/index.md']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('本文 A', $file['source']);

        [$status, $saved] = $this->call('POST', 'file', ['path' => $file['path'], 'source' => "---\ntitle: 新\n---\n", 'mtime' => $file['mtime']]);
        $this->assertSame(200, $status);
        $this->assertSame("---\ntitle: 新\n---\n", file_get_contents("{$this->dir}/news/2026-01-01-a/index.md"));

        // ほかのアプリで書き換えられたら 409。mtime: null なら上書きする
        touch("{$this->dir}/news/2026-01-01-a/index.md", $saved['mtime'] + 10);
        [$status] = $this->call('POST', 'file', ['path' => $file['path'], 'source' => 'x', 'mtime' => $saved['mtime']]);
        $this->assertSame(409, $status);
        [$status] = $this->call('POST', 'file', ['path' => $file['path'], 'source' => 'x', 'mtime' => null]);
        $this->assertSame(200, $status);
        $this->assertSame('x', file_get_contents("{$this->dir}/news/2026-01-01-a/index.md"));
        $this->assertSame([], glob("{$this->dir}/news/2026-01-01-a/.*.tmp"), '一時ファイルが残らない');
    }

    public function testRefusesPathsOutsideTheSiteAndNonTextFiles(): void
    {
        foreach (['../secret.md', 'news/../../secret.md', '/../secret.md', '.htaccess', "index.md\0"] as $path) {
            [$status] = $this->call('GET', 'file', query: ['path' => $path]);
            $this->assertContains($status, [400, 404], $path);
        }
        [$status] = $this->call('POST', 'file', ['path' => '../secret.md', 'source' => 'hacked', 'mtime' => null]);
        $this->assertSame(400, $status);
        $this->assertSame('secret', file_get_contents($this->outside));
        [$status] = $this->call('GET', 'file', query: ['path' => 'news/2026-01-01-a/photo.jpg']);
        $this->assertSame(400, $status, '画像はエディターで開かない');
        [$status] = $this->call('POST', 'file', ['path' => 'news/new.md', 'source' => 'x', 'mtime' => null]);
        $this->assertSame(404, $status, '保存で新しいファイルは作らない(新しいページは page で作る)');
    }

    public function testRefusesSymlinkLeadingOutside(): void
    {
        symlink(dirname($this->outside), "{$this->dir}/link");
        [$status] = $this->call('GET', 'file', query: ['path' => 'link/secret.md']);
        $this->assertSame(400, $status);
        [, $data] = $this->call('GET', 'tree');
        $this->assertNotContains('link', array_column($data['tree'], 'name'), 'シンボリックリンクは一覧に出さない');
    }

    public function testPreviewRendersUnsavedSourceWithTheSiteLayout(): void
    {
        [$status, $data] = $this->call('POST', 'preview', ['path' => 'news/2026-01-01-a/index.md', 'source' => "---\ntitle: 保存前のタイトル\ndate: 2026-01-01\n---\n\n![写真](photo.jpg)\n"]);
        $this->assertSame(200, $status);
        $html = $data['html'];
        $this->assertStringContainsString('<base target="_blank">', $html, 'プレビューの中のリンクは新しいタブで開く');
        $this->assertStringContainsString('保存前のタイトル', $html);
        $this->assertStringContainsString('src="/news/2026-01-01-a/photo.jpg"', $html);
        $this->assertStringContainsString('2026.01.01', $html, '記事のレイアウト(日付)で描画する');
        $this->assertStringContainsString('本文 A', file_get_contents("{$this->dir}/news/2026-01-01-a/index.md"), 'ファイルは書き換えない');
    }

    public function testPreviewOfDraftUsesItsFutureUrlButRealAssetPaths(): void
    {
        [$status, $data] = $this->call('POST', 'preview', ['path' => 'about/_draft/index.md', 'source' => "---\ntitle: 下書き\n---\n\n![図](figure.png)\n"]);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('src="/about/_draft/figure.png"', $data['html']);
        $this->assertStringContainsString('下書き', $data['html']);
    }

    public function testCreatePage(): void
    {
        [$status, $page] = $this->call('POST', 'page', ['dir' => 'about', 'title' => 'Access Map', 'name' => '']);
        $this->assertSame(200, $status);
        $this->assertSame('about/access-map/index.md', $page['path']);
        $this->assertStringContainsString('title: "Access Map"', file_get_contents("{$this->dir}/about/access-map/index.md"));

        [, $page] = $this->call('POST', 'page', ['dir' => 'news', 'title' => '展示会', 'name' => 'expo', 'draft' => true]);
        $this->assertMatchesRegularExpression('~^news/_\d{4}-\d{2}-\d{2}-expo/index\.md$~', $page['path']);
        $this->assertMatchesRegularExpression('~^/news/\d{4}-\d{2}-\d{2}-expo/$~', $page['url']);
        $source = file_get_contents("{$this->dir}/{$page['path']}");
        $this->assertStringContainsString('tags: []                # event', $source);

        [$status, $error] = $this->call('POST', 'page', ['dir' => '../x', 'title' => 'x']);
        $this->assertSame(400, $status);
        $this->assertNotEmpty($error['error']);
    }

    public function testUpload(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, 'image');
        $files = ['file' => ['name' => 'My Photo (1).JPG', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => 5]];
        $res = $this->api()->handle('POST', 'upload', self::HEADERS, [], '', ['dir' => 'news/2026-01-01-a'], $files);
        $data = json_decode($res->body, true);
        $this->assertSame(200, $res->status, $res->body);
        $this->assertSame('news/2026-01-01-a/My-Photo-1.jpg', $data['path']);

        // 同じ名前があれば -2
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        $files['file']['tmp_name'] = $tmp;
        $data = json_decode($this->api()->handle('POST', 'upload', self::HEADERS, [], '', ['dir' => 'news/2026-01-01-a'], $files)->body, true);
        $this->assertSame('My-Photo-1-2.jpg', $data['name']);

        // プログラムは置けない
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        $files['file'] = ['name' => 'shell.php', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => 1];
        $res = $this->api()->handle('POST', 'upload', self::HEADERS, [], '', ['dir' => 'news'], $files);
        $this->assertSame(400, $res->status);
        $this->assertFileDoesNotExist("{$this->dir}/news/shell.php");
        @unlink($tmp);
    }

    public function testUploadWithNewNameIntoNewSubfolder(): void
    {
        $upload = function (array $post, string $original = 'IMG_0001.JPG'): array {
            $tmp = tempnam(sys_get_temp_dir(), 'up');
            file_put_contents($tmp, 'image');
            $files = ['file' => ['name' => $original, 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => 5]];
            $res = $this->api()->handle('POST', 'upload', self::HEADERS, [], '', $post, $files);
            @unlink($tmp);
            return [$res->status, json_decode($res->body, true)];
        };

        // 名前を変えて、新しいサブフォルダに置く
        [$status, $data] = $upload(['dir' => 'news/2026-01-01-a/images', 'name' => '会場の様子', 'mkdir' => '1']);
        $this->assertSame(200, $status, json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertSame('news/2026-01-01-a/images/会場の様子.jpg', $data['path']);

        // 拡張子は元のファイルのもの(名前に別の拡張子を書いても変わらない)
        [, $data] = $upload(['dir' => 'news/2026-01-01-a/images', 'name' => 'hall.png']);
        $this->assertSame('news/2026-01-01-a/images/hall-png.jpg', $data['path']);
        [, $data] = $upload(['dir' => 'news/2026-01-01-a/images', 'name' => 'stage.jpg']);
        $this->assertSame('news/2026-01-01-a/images/stage.jpg', $data['path']);

        // mkdir がなければ、ないフォルダには置かない。作るのは 1 段だけ
        [$status] = $upload(['dir' => 'news/2026-01-01-a/other']);
        $this->assertSame(404, $status);
        [$status] = $upload(['dir' => 'news/2026-01-01-a/x/y', 'mkdir' => '1']);
        $this->assertSame(404, $status);
        [$status] = $upload(['dir' => 'news/2026-01-01-a/.hidden', 'mkdir' => '1']);
        $this->assertSame(400, $status);
        [$status] = $upload(['dir' => '../outside', 'mkdir' => '1']);
        $this->assertSame(400, $status);
        $this->assertDirectoryDoesNotExist(dirname($this->dir) . '/outside');
    }

    public function testToggleDraftRenamesThePageFolder(): void
    {
        [$status, $data] = $this->call('POST', 'draft', ['path' => 'about/_draft/index.md']);
        $this->assertSame(200, $status);
        $this->assertSame(['path' => 'about/draft/index.md', 'draft' => false], $data);
        $this->assertFileExists("{$this->dir}/about/draft/figure.png");

        [, $data] = $this->call('POST', 'draft', ['path' => 'about/draft/index.md']);
        $this->assertSame(['path' => 'about/_draft/index.md', 'draft' => true], $data);

        // 移す先が既にあれば 409
        mkdir("{$this->dir}/about/draft");
        [$status] = $this->call('POST', 'draft', ['path' => 'about/_draft/index.md']);
        $this->assertSame(409, $status);
    }

    public function testSafeFileName(): void
    {
        $this->assertSame('写真-1.png', Workspace::safeFileName('写真 1.PNG'));
        $this->assertSame('file.jpg', Workspace::safeFileName('../.jpg'));
        $this->assertSame('a-b', Workspace::safeFileName('a?b'));
    }

    public function testCleanRejectsHiddenAndParentPaths(): void
    {
        $this->assertSame('news/a/index.md', Workspace::clean('/news//a/./index.md'));
        $this->expectException(EditorException::class);
        Workspace::clean('news/.git/config');
    }

    public function testResponseIsJson(): void
    {
        $res = $this->api()->handle('GET', 'nothing', self::HEADERS);
        $this->assertInstanceOf(Response::class, $res);
        $this->assertSame(404, $res->status);
        $this->assertSame('application/json; charset=utf-8', $res->headers['Content-Type']);
    }
}
