<?php

declare(strict_types=1);

namespace Mdweb\Editor;

use Mdweb\App;
use Mdweb\Cache;
use Mdweb\Config;
use Mdweb\Response;

/**
 * エディターの API(/_edit/api/…)。JSON で受け取り、JSON で返す。
 *
 *   GET  site                     サイトの情報(名前・公開フォルダ・カテゴリー・言語)
 *   GET  tree                     公開フォルダの中身(入れ子)
 *   GET  file?path=…              テキストファイルを読む
 *   POST file    {path, source, mtime}   保存する(mtime が今の更新時刻と違えば 409。null で上書き)
 *   POST preview {path, source}          保存していない本文でページを描画した HTML
 *   POST page    {dir, title, name, draft}  新しいページを作る
 *   POST upload  (multipart: dir, file, name, mkdir)  ファイルを置く(name で名前を変える。mkdir=1 でフォルダを作る)
 *   POST rename  {from, to}               名前を変える
 *   POST draft   {path}                   下書きにする / 公開する("_" を付け外しする)
 *   GET  sites                    切り替えられるサイトの一覧と、今のサイト
 *   POST sites   {dir}                   サイトを切り替える(一覧にあるフォルダだけ)
 *   GET  translations?path=…      多言語のサイトで、ページの各言語版があるか
 *   POST translation {path, lang, copyBody}  ページの訳文のファイルを作る
 *   POST translate   {path, lang, source?, provider?}   LLM(Gemini・OpenAI・Claude)で下訳を作る(保存はしない。訳文のファイルの中身を返す)
 *   POST deploy      {target, dryRun}       サーバーへ送る(_site.yml の editor.deploy の何番目か。dryRun なら送るファイルを調べるだけ)
 *
 * ローカル専用(mise run edit)。ほかのサイトのページからの呼び出し(CSRF)と DNS リバインディングを防ぐため、
 * Host がループバックであること、Origin があれば同じ Host であること、X-Mdweb-Editor ヘッダーがあることを確かめる
 * (独自ヘッダーがあると、ブラウザはほかのサイトからのリクエストの前に CORS の確認をし、それが通らないので送られない)。
 */
final class Api
{
    private const LOOPBACK_HOSTS = ['127.0.0.1', 'localhost', '[::1]'];

    private readonly Workspace $workspace;

    /** @var array<string, LlmTranslator> 下訳に使える LLM(id => 翻訳)。API キーがあるものだけ */
    private readonly array $translators;

    /**
     * @param LlmTranslator|list<LlmTranslator>|false|null $translators 下訳に使う LLM。null なら環境変数から作る。false なら使わない
     */
    public function __construct(private readonly string $engineDir, private readonly string $contentDir, private readonly ?Sites $sites = null, LlmTranslator|array|false|null $translators = null)
    {
        $this->workspace = new Workspace($contentDir);
        $list = match (true) {
            $translators === false => [],
            $translators === null => Translators::fromEnv(),
            $translators instanceof LlmTranslator => [$translators],
            default => $translators,
        };
        $byId = [];
        foreach ($list as $t) {
            $byId[$t->id()] = $t;
        }
        $this->translators = $byId;
    }

    /**
     * @param array<string, string> $headers リクエストヘッダー(名前は小文字)
     * @param array<string, string> $query
     * @param array<string, mixed> $post multipart のときのフォームの値
     * @param array<string, array<string, mixed>> $files $_FILES
     */
    public function handle(string $method, string $endpoint, array $headers, array $query = [], string $body = '', array $post = [], array $files = []): Response
    {
        try {
            $this->checkRequest($headers);
            $result = match ([$method, $endpoint]) {
                ['GET', 'site'] => $this->site(),
                ['GET', 'tree'] => ['tree' => $this->workspace->tree()],
                ['GET', 'file'] => $this->workspace->read((string) ($query['path'] ?? '')),
                ['POST', 'file'] => $this->save(self::json($body)),
                ['POST', 'preview'] => $this->preview(self::json($body)),
                ['POST', 'page'] => $this->createPage(self::json($body)),
                ['POST', 'upload'] => $this->upload($post, $files),
                ['POST', 'rename'] => $this->rename(self::json($body)),
                ['POST', 'draft'] => $this->toggleDraft(self::json($body)),
                ['GET', 'sites'] => $this->sites(),
                ['POST', 'sites'] => ['dir' => $this->requireSites()->select(self::string(self::json($body), 'dir'))],
                ['GET', 'translations'] => $this->translations()->status((string) ($query['path'] ?? '')),
                ['POST', 'translation'] => $this->createTranslation(self::json($body)),
                ['POST', 'translate'] => $this->translate(self::json($body)),
                ['POST', 'deploy'] => $this->deploy(self::json($body)),
                default => throw new EditorException('ありません', 404),
            };
            return self::respond(200, $result);
        } catch (EditorException $e) {
            return self::respond($e->getCode() ?: 400, ['error' => $e->getMessage()]);
        }
    }

    /** @param array<string, string> $headers */
    private function checkRequest(array $headers): void
    {
        $host = strtolower($headers['host'] ?? '');
        $hostname = preg_replace('/:\d+$/', '', $host);
        if (!in_array($hostname, self::LOOPBACK_HOSTS, true)) {
            throw new EditorException('エディターは 127.0.0.1 か localhost で開いてください', 403);
        }
        if (isset($headers['origin']) && strtolower($headers['origin']) !== 'http://' . $host) {
            throw new EditorException('ほかのサイトからは使えません', 403);
        }
        if (($headers['x-mdweb-editor'] ?? '') !== '1') {
            throw new EditorException('エディターの画面から使ってください', 403);
        }
    }

    /** @return array<string, mixed> */
    private function site(): array
    {
        // 多言語のサイトでは、名前などを基本の言語で出す
        $config = $this->config();
        $config = $config->forLanguage($config->baseLanguage());
        $languages = [];
        if ($config->isMultilingual()) {
            foreach ($config->languages() as $code => $l) {
                $languages[] = ['code' => $code, 'label' => $l['label'] ?? $code, 'base' => $l['base']];
            }
        }
        $deployTargets = [];
        foreach ($this->deployTargets() as $i => $t) {
            $deployTargets[] = ['id' => $i, 'name' => $t['name'], 'dest' => $t['dest'], 'siteYml' => $t['siteYml']];
        }
        return [
            'title' => (string) $config->get('site_title'),
            'contentDir' => $this->workspace->root(),
            'version' => Config::VERSION,
            'languages' => $languages,
            // 下訳に使える LLM。API キーが設定されているものだけ(多言語のサイトでないときは空)
            'translators' => $languages === [] ? [] : array_values(array_map(static fn (LlmTranslator $t) => ['id' => $t->id(), 'name' => $t->name(), 'model' => $t->model], $this->translators)),
            // サーバーへ送る先(_site.yml の editor.deploy)。なければ空で、画面に「サーバーへ送る」を出さない
            'deployTargets' => $deployTargets,
            'sections' => array_map(static fn ($s) => [
                'dir' => $s['dir'],
                'title' => $s['title'],
                'type' => $s['type'],
                'tags' => $s['tags'],
            ], $config->sections()),
        ];
    }

    /** @param array<string, mixed> $in */
    private function save(array $in): array
    {
        $mtime = $in['mtime'] ?? null;
        $mtime = $this->workspace->write(self::string($in, 'path'), self::string($in, 'source'), is_int($mtime) ? $mtime : null);
        return ['mtime' => $mtime];
    }

    /** @param array<string, mixed> $in */
    private function preview(array $in): array
    {
        $path = Workspace::clean(self::string($in, 'path'));
        if (Workspace::kind($path) !== 'page') {
            throw new EditorException('プレビューできるのは .md のページだけです', 400);
        }
        $this->workspace->absolute($path);
        $app = new App($this->config(), new Cache(null));
        $html = $app->preview($path, self::string($in, 'source'))->body;
        // プレビューの中のリンクは新しいタブで開く
        $html = preg_replace('~<head([^>]*)>~i', '<head$1><base target="_blank">', $html, 1) ?? $html;
        return ['html' => $html];
    }

    /** @param array<string, mixed> $in */
    private function createPage(array $in): array
    {
        $name = isset($in['name']) && is_string($in['name']) ? $in['name'] : null;
        return (new PageCreator($this->config()))->create(self::string($in, 'dir'), self::string($in, 'title'), $name, ($in['draft'] ?? false) === true);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, array<string, mixed>> $files
     */
    private function upload(array $post, array $files): array
    {
        $file = $files['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $error = is_array($file) ? (int) ($file['error'] ?? 0) : UPLOAD_ERR_NO_FILE;
            throw new EditorException(match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'ファイルが大きすぎます',
                UPLOAD_ERR_NO_FILE => 'ファイルがありません',
                default => 'アップロードに失敗しました',
            }, 400);
        }
        $name = isset($post['name']) && is_string($post['name']) ? $post['name'] : null;
        $path = $this->workspace->upload((string) ($post['dir'] ?? ''), (string) $file['name'], (string) $file['tmp_name'], $name, ($post['mkdir'] ?? '') === '1');
        return ['path' => $path, 'name' => basename($path)];
    }

    /** @param array<string, mixed> $in */
    private function rename(array $in): array
    {
        return ['path' => $this->workspace->rename(self::string($in, 'from'), self::string($in, 'to'))];
    }

    /** @param array<string, mixed> $in */
    private function toggleDraft(array $in): array
    {
        $path = Workspace::clean(self::string($in, 'path'));
        $target = preg_match('~^(.+)/(index(\.[\w-]+)?\.md)$~', $path, $m) ? $m[1] : $path;
        $to = Workspace::toggledDraftPath($path);
        $this->workspace->rename($target, $to);
        // 開いていたファイルの新しい場所
        $opened = $target === $path ? $to : $to . '/' . $m[2];
        return ['path' => $opened, 'draft' => str_starts_with(basename($to), '_')];
    }

    private function translations(): Translations
    {
        return new Translations($this->config(), $this->workspace);
    }

    /** @param array<string, mixed> $in */
    private function createTranslation(array $in): array
    {
        return $this->translations()->create(self::string($in, 'path'), self::string($in, 'lang'), ($in['copyBody'] ?? true) !== false);
    }

    /**
     * 下訳: path のページ(source があれば保存していない本文)を lang に訳し、訳文のファイルの中身を返す。
     * 訳文のファイルがすでにあれば、その front matter を残し、title などの値と本文だけを置き換える。
     * @param array<string, mixed> $in
     */
    private function translate(array $in): array
    {
        if ($this->translators === []) {
            throw new EditorException('下訳を使うには、環境変数(' . Translators::ENV_HINT . ')に API キーを設定して、エディターを起動し直してください', 400);
        }
        // provider がなければ一覧の最初のもの
        $provider = isset($in['provider']) && is_string($in['provider']) && $in['provider'] !== '' ? $in['provider'] : (string) array_key_first($this->translators);
        $translator = $this->translators[$provider] ?? throw new EditorException("この LLM({$provider})は使えません。API キーが設定されているものを選んでください", 400);
        $translations = $this->translations();
        $status = $translations->status(self::string($in, 'path'));
        $lang = self::string($in, 'lang');
        $from = $to = null;
        foreach ($status['languages'] as $l) {
            if ($l['code'] === $status['lang']) {
                $from = $l;
            }
            if ($l['code'] === $lang) {
                $to = $l;
            }
        }
        if ($from === null || $to === null || $from === $to) {
            throw new EditorException('訳す言語を選んでください', 400);
        }
        $source = isset($in['source']) && is_string($in['source']) ? $in['source'] : $this->workspace->read($status['path'])['source'];
        $parts = Translations::split($source);
        $config = $this->config();
        $result = $translator->translate(Translations::fields($source), $parts['body'], $from, $to, $this->glossary($lang));

        $base = $config->baseLanguage();
        if ($to['exists']) {
            // 今の訳文の front matter を残す
            $yaml = Translations::split($this->workspace->read($to['path'])['source'])['yaml'];
            $out = Translations::build($yaml, $result['body'], false, $result['fields']);
        } else {
            $out = Translations::build($parts['yaml'], $result['body'], $from['code'] === $base, $result['fields']);
        }
        return ['path' => $to['path'], 'exists' => $to['exists'], 'source' => $out, 'warnings' => $result['warnings'], 'provider' => $translator->id(), 'name' => $translator->name(), 'model' => $translator->model];
    }

    /**
     * 用語集(_site.yml の editor.glossary)。言語ごとの訳語は { en: …, zh: … } と書ける。
     *   editor:
     *     glossary:
     *       株式会社ズームス: { en: Xooms Inc. }
     *       展示会: trade show
     * @return array<string, string>
     */
    private function glossary(string $lang): array
    {
        $out = [];
        foreach ((array) ($this->editorSettings()['glossary'] ?? []) as $term => $value) {
            if (is_array($value)) {
                $value = $value[$lang] ?? null;
            }
            if (is_scalar($value) && (string) $value !== '') {
                $out[(string) $term] = (string) $value;
            }
        }
        return $out;
    }

    /** _site.yml の editor: の中身(エディターだけが使う設定。エンジンは読まない)。 */
    private function editorSettings(): array
    {
        $file = $this->workspace->root() . '/_site.yml';
        try {
            $data = is_file($file) ? \Symfony\Component\Yaml\Yaml::parseFile($file) : [];
        } catch (\Throwable) {
            return [];
        }
        return is_array($data) && is_array($data['editor'] ?? null) ? $data['editor'] : [];
    }

    /** @return list<array{name: string, host: string, path: string, siteYml: bool, dest: string}> */
    private function deployTargets(): array
    {
        return Deployer::targets($this->editorSettings()['deploy'] ?? null);
    }

    /**
     * サーバーへ送る。dryRun なら、送られるファイルの一覧を返すだけ。
     * @param array<string, mixed> $in
     */
    private function deploy(array $in): array
    {
        $targets = $this->deployTargets();
        $index = $in['target'] ?? 0;
        if (!is_int($index) || !isset($targets[$index])) {
            throw new EditorException($targets === [] ? '送り先がありません。_site.yml の editor.deploy に書いてください' : '送り先を選んでください', 400);
        }
        $result = (new Deployer($this->workspace->root()))->deploy($targets[$index], ($in['dryRun'] ?? false) === true);
        return $result + ['target' => ['id' => $index, 'name' => $targets[$index]['name'], 'dest' => $targets[$index]['dest']]];
    }

    /** @return array<string, mixed> */
    private function sites(): array
    {
        $current = $this->workspace->root();
        if ($this->sites === null) {
            return ['current' => $current, 'canSwitch' => false, 'sites' => [['dir' => $current, 'name' => Sites::name($current), 'title' => $this->site()['title']]]];
        }
        return ['current' => $current, 'canSwitch' => $this->sites->canSwitch(), 'sites' => $this->sites->all()];
    }

    private function requireSites(): Sites
    {
        return $this->sites ?? throw new EditorException('このエディターではサイトを切り替えられません', 400);
    }

    private function config(): Config
    {
        return Config::load($this->engineDir, ['content_dir' => $this->contentDir, 'cache' => false]);
    }

    /** @return array<string, mixed> */
    private static function json(string $body): array
    {
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new EditorException('JSON で送ってください', 400);
        }
        return $data;
    }

    /** @param array<string, mixed> $in */
    private static function string(array $in, string $key): string
    {
        if (!isset($in[$key]) || !is_string($in[$key])) {
            throw new EditorException("{$key} がありません", 400);
        }
        return $in[$key];
    }

    private static function respond(int $status, array $data): Response
    {
        return new Response($status, (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
