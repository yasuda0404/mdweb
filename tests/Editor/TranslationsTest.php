<?php

declare(strict_types=1);

namespace Mdweb\Tests\Editor;

use Anthropic\Client as AnthropicClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Mdweb\Editor\Api;
use Mdweb\Editor\ClaudeTranslator;
use Mdweb\Editor\GeminiTranslator;
use Mdweb\Editor\LlmTranslator;
use Mdweb\Editor\OpenAiTranslator;
use Mdweb\Editor\Translations;
use PHPUnit\Framework\TestCase;

/**
 * エディターの訳文(editor/src/Translations.php)と下訳(Gemini・OpenAI・Claude。API は偽物に置き換える)。
 */
final class TranslationsTest extends TestCase
{
    private string $dir;

    private const HEADERS = ['host' => '127.0.0.1:3100', 'x-mdweb-editor' => '1'];

    /** 偽の Gemini に届いたリクエスト */
    private array $requests = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mdweb-tr-' . bin2hex(random_bytes(4));
        $files = [
            '_site.yml' => <<<'YAML'
                site:
                  title: { ja: 例, en: Example }
                  lang: ja
                languages:
                  ja: { label: 日本語 }
                  en: { label: English }
                  zh: { label: 中文 }
                sections:
                  - { dir: news, title: News, type: posts }
                editor:
                  glossary:
                    例株式会社: { en: Example Inc., zh: 例公司 }
                    展示会: trade show
                YAML,
            'index.md' => "---\ntitle: ホーム\n---\n\nトップ\n",
            'news/2026-01-01-a/index.md' => <<<'MD'
                ---
                title: 展示会に出展しました
                date: 2026-01-01
                tags:
                  - event
                thumbnail: thumb.jpg   # 一覧の画像
                # excerpt: 一覧やSNSに出す短い説明
                # order: 10
                pickup: true
                links: { site: https://example.com }
                ---

                ## 概要

                ![会場](hall.jpg)

                ```php
                echo "そのまま";
                ```

                ::: note
                詳しくは[こちら](../b/)。
                :::

                MD,
            'about/index.en.md' => "---\ntitle: About\n---\n\nEnglish only\n",
            'about/access.ja.md' => "---\ntitle: アクセス\n---\n\n地図\n",
        ];
        foreach ($files as $name => $content) {
            @mkdir(dirname("{$this->dir}/{$name}"), 0777, true);
            file_put_contents("{$this->dir}/{$name}", $content);
        }
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    /** @param ?callable(array<string, mixed>): array{int, string} $gemini */
    private function call(string $method, string $endpoint, array $json = [], array $query = [], ?callable $gemini = null): array
    {
        $translator = $gemini === null ? false : new GeminiTranslator('test-key', 'test-model', 'https://gemini.test/v1beta', function (string $url, array $headers, string $body) use ($gemini): array {
            $request = json_decode($body, true);
            $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $request];
            return $gemini($request);
        });
        $api = new Api(dirname(__DIR__, 2) . '/engine', $this->dir, null, $translator);
        $res = $api->handle($method, $endpoint, self::HEADERS, $query, $method === 'POST' ? (string) json_encode($json) : '');
        return [$res->status, json_decode($res->body, true)];
    }

    /** Gemini の応答の形にする */
    private static function reply(array $fields): array
    {
        return [200, (string) json_encode(['candidates' => [['content' => ['parts' => [['text' => json_encode($fields, JSON_UNESCAPED_UNICODE)]]], 'finishReason' => 'STOP']]])];
    }

    public function testStatusListsEachLanguage(): void
    {
        [$status, $data] = $this->call('GET', 'translations', query: ['path' => 'news/2026-01-01-a/index.md']);
        $this->assertSame(200, $status);
        $this->assertSame('ja', $data['lang']);
        $byCode = array_column($data['languages'], null, 'code');
        $this->assertTrue($byCode['ja']['exists']);
        $this->assertFalse($byCode['en']['exists']);
        $this->assertSame('news/2026-01-01-a/index.en.md', $byCode['en']['path']);
        $this->assertNull($data['inherited'], '基本の言語のページでは引き継ぎはない');

        file_put_contents("{$this->dir}/news/2026-01-01-a/index.en.md", "---\ntitle: Expo\npickup: false\n---\n");
        [, $data] = $this->call('GET', 'translations', query: ['path' => 'news/2026-01-01-a/index.en.md']);
        $this->assertSame(['date' => '2026-01-01', 'tags' => ['event'], 'thumbnail' => 'thumb.jpg', 'pickup' => true], $data['inherited'], '訳文では、基本の言語のページに書いてある引き継ぎの値');
        unlink("{$this->dir}/news/2026-01-01-a/index.en.md");

        [, $data] = $this->call('GET', 'translations', query: ['path' => 'about/index.en.md']);
        $byCode = array_column($data['languages'], null, 'code');
        $this->assertSame('en', $data['lang']);
        $this->assertSame('about/index.md', $byCode['ja']['path'], '基本の言語は印のない名前');
        $this->assertFalse($byCode['ja']['exists']);
        $this->assertNull($data['inherited'], '基本の言語のページがなければ引き継ぎはない');

        [, $data] = $this->call('GET', 'translations', query: ['path' => 'about/access.ja.md']);
        $byCode = array_column($data['languages'], null, 'code');
        $this->assertSame('ja', $data['lang']);
        $this->assertSame(['about/access.ja.md', true], [$byCode['ja']['path'], $byCode['ja']['exists']], '印を付けた基本の言語のファイルも見つける');
        $this->assertSame('about/access.en.md', $byCode['en']['path']);
    }

    public function testCreatesTranslationWithoutInheritedFields(): void
    {
        [$status, $data] = $this->call('POST', 'translation', ['path' => 'news/2026-01-01-a/index.md', 'lang' => 'en', 'copyBody' => true]);
        $this->assertSame(200, $status, json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertSame('news/2026-01-01-a/index.en.md', $data['path']);
        $source = (string) file_get_contents("{$this->dir}/news/2026-01-01-a/index.en.md");
        $this->assertSame($source, $data['source']);
        $this->assertStringStartsWith("---\n" . Translations::NOTE . "\ntitle: 展示会に出展しました\n", $source);
        foreach (['date:', 'tags:', '- event', 'thumbnail:', 'pickup:', '# order:'] as $gone) {
            $this->assertStringNotContainsString($gone, $source, "{$gone} は書かない(基本の言語のページから引き継ぐ)");
        }
        $this->assertStringContainsString('# excerpt: 一覧やSNSに出す短い説明', $source);
        $this->assertStringContainsString('links: { site: https://example.com }', $source, '引き継がない項目は写す');
        $this->assertStringContainsString("## 概要\n", $source);

        [$status] = $this->call('POST', 'translation', ['path' => 'news/2026-01-01-a/index.md', 'lang' => 'en']);
        $this->assertSame(409, $status, 'あれば作らない');

        [$status, $data] = $this->call('POST', 'translation', ['path' => 'about/index.en.md', 'lang' => 'zh', 'copyBody' => false]);
        $this->assertSame(200, $status);
        $this->assertSame("---\ntitle: About\n---\n\n", file_get_contents("{$this->dir}/about/index.zh.md"), '訳文から作るときは front matter をそのまま写す');

        [$status, $data] = $this->call('POST', 'translation', ['path' => 'about/index.en.md', 'lang' => 'ja']);
        $this->assertSame([200, 'about/index.md'], [$status, $data['path']]);
    }

    public function testRejectsBadRequests(): void
    {
        $this->assertSame(400, $this->call('POST', 'translation', ['path' => 'index.md', 'lang' => 'fr'])[0], '知らない言語');
        $this->assertSame(400, $this->call('POST', 'translation', ['path' => 'index.md', 'lang' => 'ja'])[0], '同じ言語');
        $this->assertSame(400, $this->call('POST', 'translation', ['path' => '_site.yml', 'lang' => 'en'])[0], '.md 以外');
        $this->assertSame(400, $this->call('POST', 'translation', ['path' => '../index.md', 'lang' => 'en'])[0], '外のファイル');
        $this->assertSame(404, $this->call('POST', 'translation', ['path' => 'none.md', 'lang' => 'en'])[0]);
        $this->assertSame(400, $this->call('POST', 'translate', ['path' => 'index.md', 'lang' => 'en'])[0], 'API キーがなければ下訳はできない');

        file_put_contents("{$this->dir}/_site.yml", "site:\n  title: One\n");
        [$status, $data] = $this->call('GET', 'translations', query: ['path' => 'index.md']);
        $this->assertSame(400, $status, '1 言語のサイト');
        $this->assertStringContainsString('languages', $data['error']);
    }

    public function testTranslateWithGemini(): void
    {
        [$status, $data] = $this->call('POST', 'translate', ['path' => 'news/2026-01-01-a/index.md', 'lang' => 'en'], gemini: function (array $request): array {
            $input = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $this->assertSame(['title', 'body'], array_keys($input));
            $this->assertStringNotContainsString('echo', $input['body'], 'コードブロックは送らない');
            $this->assertStringContainsString('[[MDWEB-CODE-1]]', $input['body']);
            return self::reply([
                'title' => 'Exhibited at a trade show',
                'body' => "\n## Overview\n\n![Hall](hall.jpg)\n\n[[MDWEB-CODE-1]]\n\n::: note\nSee [here](../b/).\n:::\n",
            ]);
        });
        $this->assertSame(200, $status, json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertSame('news/2026-01-01-a/index.en.md', $data['path']);
        $this->assertFalse($data['exists']);
        $this->assertSame([], $data['warnings']);
        $this->assertStringContainsString("title: 'Exhibited at a trade show'", $data['source']);
        $this->assertStringContainsString("```php\necho \"そのまま\";\n```", $data['source'], 'コードブロックを戻す');
        $this->assertStringNotContainsString('date:', $data['source']);
        $this->assertFileDoesNotExist("{$this->dir}/news/2026-01-01-a/index.en.md", '下訳は保存しない');

        $request = $this->requests[0];
        $this->assertSame('https://gemini.test/v1beta/models/test-model:generateContent', $request['url']);
        $this->assertSame('test-key', $request['headers']['x-goog-api-key']);
        $instruction = $request['body']['systemInstruction']['parts'][0]['text'];
        $this->assertStringContainsString('from 日本語 (ja) into English (en)', $instruction);
        $this->assertStringContainsString('- 例株式会社 => Example Inc.', $instruction, '言語ごとの用語集');
        $this->assertStringContainsString('- 展示会 => trade show', $instruction);
        $this->assertSame('application/json', $request['body']['generationConfig']['responseMimeType']);
    }

    public function testTranslateKeepsExistingFrontMatterAndWarns(): void
    {
        [$status, $data] = $this->call('POST', 'translate', ['path' => 'about/index.md', 'lang' => 'en', 'source' => "---\ntitle: 会社概要\n---\n\n::: note\n[地図](map/)\n:::\n"], gemini: static fn () => self::reply([
            'title' => 'About us',
            'body' => "\n[Map](access/)\n",
        ]));
        $this->assertSame(404, $status, 'about/index.md がなければ 404');

        file_put_contents("{$this->dir}/about/index.md", "---\ntitle: 会社概要\n---\n\n概要\n");
        [$status, $data] = $this->call('POST', 'translate', ['path' => 'about/index.md', 'lang' => 'en', 'source' => "---\ntitle: 会社概要\n---\n\n::: note\n[地図](map/)\n:::\n"], gemini: static fn () => self::reply([
            'title' => 'About us',
            'body' => "\n[Map](access/)\n",
        ]));
        $this->assertSame(200, $status, json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($data['exists']);
        $this->assertSame("---\ntitle: 'About us'\n---\n\n[Map](access/)\n", $data['source'], '今の訳文の front matter に、訳した title を入れる');
        $this->assertCount(2, $data['warnings'], '::: の行とリンクの行き先が合わない');
    }

    public function testGeminiErrors(): void
    {
        [$status, $data] = $this->call('POST', 'translate', ['path' => 'index.md', 'lang' => 'en'], gemini: static fn () => [400, '{"error":{"message":"API key not valid. Please pass a valid API key."}}']);
        $this->assertSame(502, $status);
        $this->assertStringContainsString('API キーが正しくありません', $data['error']);

        [, $data] = $this->call('POST', 'translate', ['path' => 'index.md', 'lang' => 'en'], gemini: static fn () => [429, '{}']);
        $this->assertStringContainsString('上限', $data['error']);

        [, $data] = $this->call('POST', 'translate', ['path' => 'index.md', 'lang' => 'en'], gemini: static fn () => [200, '{"candidates":[{"content":{"parts":[{"text":"not json"}]}}]}']);
        $this->assertStringContainsString('読み取れません', $data['error']);

        [$status, $data] = $this->call('GET', 'site', gemini: static fn () => [500, '']);
        $this->assertSame([['id' => 'gemini', 'name' => 'Gemini', 'model' => 'test-model']], $data['translators']);
    }

    /** @param list<LlmTranslator> $translators */
    private function callWith(array $translators, string $method, string $endpoint, array $json = []): array
    {
        $api = new Api(dirname(__DIR__, 2) . '/engine', $this->dir, null, $translators);
        $res = $api->handle($method, $endpoint, self::HEADERS, [], $method === 'POST' ? (string) json_encode($json) : '');
        return [$res->status, json_decode($res->body, true)];
    }

    /** @param callable(array<string, mixed>): array{int, string} $reply */
    private function openAi(callable $reply): OpenAiTranslator
    {
        return new OpenAiTranslator('sk-test', 'gpt-test', 'https://openai.test/v1', function (string $url, array $headers, string $body) use ($reply): array {
            $request = json_decode($body, true);
            $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $request];
            return $reply($request);
        });
    }

    /** OpenAI(Responses API)の応答の形にする */
    private static function openAiReply(array $fields): array
    {
        return [200, (string) json_encode(['status' => 'completed', 'output' => [
            ['type' => 'reasoning', 'summary' => []],
            ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => json_encode($fields, JSON_UNESCAPED_UNICODE)]]],
        ]])];
    }

    /**
     * 偽の HTTP 応答を返す Claude(公式 SDK の HTTP クライアントだけを偽物にする)。
     * @param list<Psr7Response> $responses
     * @param array<int, array<string, mixed>> $history 届いたリクエスト
     */
    private static function claude(array $responses, array &$history): ClaudeTranslator
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));
        $client = new AnthropicClient(apiKey: 'sk-ant-test', baseUrl: 'https://claude.test', requestOptions: [
            'streamingTransporter' => new GuzzleClient(['handler' => $stack]),
            'maxRetries' => 0,
        ]);
        return new ClaudeTranslator('sk-ant-test', 'claude-test', null, $client);
    }

    /** Claude のストリーミング(SSE)の応答の形にする */
    private static function claudeStream(string $text, string $stopReason = 'end_turn'): Psr7Response
    {
        $events = [
            ['message_start', ['type' => 'message_start', 'message' => ['id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]]]],
            ['content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]],
            ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]]],
            ['content_block_stop', ['type' => 'content_block_stop', 'index' => 0]],
            ['message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null], 'usage' => ['output_tokens' => 20]]],
            ['message_stop', ['type' => 'message_stop']],
        ];
        $body = '';
        foreach ($events as [$name, $data]) {
            $body .= "event: {$name}\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
        }
        return new Psr7Response(200, ['Content-Type' => 'text/event-stream'], $body);
    }

    public function testSiteListsOnlyConfiguredTranslators(): void
    {
        $history = [];
        [, $data] = $this->callWith([$this->openAi(static fn () => [500, '']), self::claude([], $history)], 'GET', 'site');
        $this->assertSame([
            ['id' => 'openai', 'name' => 'OpenAI', 'model' => 'gpt-test'],
            ['id' => 'claude', 'name' => 'Claude', 'model' => 'claude-test'],
        ], $data['translators'], 'API キーがあるものだけ。Gemini は入らない');

        [, $data] = $this->callWith([], 'GET', 'site');
        $this->assertSame([], $data['translators']);
        [$status, $data] = $this->callWith([], 'POST', 'translate', ['path' => 'index.md', 'lang' => 'en']);
        $this->assertSame(400, $status);
        $this->assertStringContainsString('OPENAI_API_KEY', $data['error']);
    }

    public function testChoosesTranslatorByProvider(): void
    {
        $gemini = new GeminiTranslator('g', 'gemini-test', 'https://gemini.test', static fn () => self::reply(['title' => 'From Gemini', 'body' => "\nGemini\n"]));
        $openAi = $this->openAi(static fn () => self::openAiReply(['title' => 'From OpenAI', 'body' => "\nOpenAI\n"]));

        [$status, $data] = $this->callWith([$gemini, $openAi], 'POST', 'translate', ['path' => 'index.md', 'lang' => 'en', 'provider' => 'openai']);
        $this->assertSame(200, $status, json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('From OpenAI', $data['source']);
        $this->assertSame(['openai', 'OpenAI', 'gpt-test'], [$data['provider'], $data['name'], $data['model']]);

        [, $data] = $this->callWith([$gemini, $openAi], 'POST', 'translate', ['path' => 'index.md', 'lang' => 'en']);
        $this->assertStringContainsString('From Gemini', $data['source'], 'provider がなければ一覧の最初のもの');

        [$status, $data] = $this->callWith([$gemini], 'POST', 'translate', ['path' => 'index.md', 'lang' => 'en', 'provider' => 'claude']);
        $this->assertSame(400, $status, 'API キーがない LLM は選べない');
        $this->assertStringContainsString('claude', $data['error']);
    }

    public function testTranslateWithOpenAi(): void
    {
        $translator = $this->openAi(function (array $request): array {
            $input = json_decode($request['input'][1]['content'], true);
            $this->assertSame(['title', 'body'], array_keys($input));
            $this->assertStringContainsString('[[MDWEB-CODE-1]]', $input['body']);
            return self::openAiReply([
                'title' => 'Exhibited at a trade show',
                'body' => "\n## Overview\n\n![Hall](hall.jpg)\n\n[[MDWEB-CODE-1]]\n\n::: note\nSee [here](../b/).\n:::\n",
            ]);
        });
        [$status, $data] = $this->callWith([$translator], 'POST', 'translate', ['path' => 'news/2026-01-01-a/index.md', 'lang' => 'en', 'provider' => 'openai']);
        $this->assertSame(200, $status, json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $data['warnings']);
        $this->assertStringContainsString("title: 'Exhibited at a trade show'", $data['source']);
        $this->assertStringContainsString("```php\necho \"そのまま\";\n```", $data['source']);

        $request = $this->requests[0];
        $this->assertSame('https://openai.test/v1/responses', $request['url']);
        $this->assertSame('Bearer sk-test', $request['headers']['Authorization']);
        $this->assertSame('system', $request['body']['input'][0]['role']);
        $this->assertStringContainsString('- 例株式会社 => Example Inc.', $request['body']['input'][0]['content']);
        $format = $request['body']['text']['format'];
        $this->assertSame(['json_schema', true], [$format['type'], $format['strict']]);
        $this->assertSame(['title', 'body'], $format['schema']['required']);
        $this->assertFalse($format['schema']['additionalProperties']);
    }

    public function testOpenAiErrors(): void
    {
        $cases = [
            [[401, '{"error":{"message":"Incorrect API key"}}'], 'API キーが正しくありません'],
            [[404, '{}'], 'モデルが見つかりません(gpt-test)'],
            [[200, '{"status":"incomplete","incomplete_details":{"reason":"max_output_tokens"},"output":[]}'], '途中で切れました'],
            [[200, '{"status":"completed","output":[{"type":"message","content":[{"type":"refusal","refusal":"no"}]}]}'], '断りました'],
        ];
        foreach ($cases as [$reply, $expected]) {
            [$status, $data] = $this->callWith([$this->openAi(static fn () => $reply)], 'POST', 'translate', ['path' => 'index.md', 'lang' => 'en']);
            $this->assertSame(502, $status);
            $this->assertStringContainsString($expected, $data['error']);
        }
    }

    public function testTranslateWithClaude(): void
    {
        $history = [];
        $fields = ['title' => 'Home', 'body' => "\nTop\n"];
        $translator = self::claude([self::claudeStream((string) json_encode($fields))], $history);
        [$status, $data] = $this->callWith([$translator], 'POST', 'translate', ['path' => 'index.md', 'lang' => 'en', 'provider' => 'claude']);
        $this->assertSame(200, $status, json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString("title: Home\n---\n\nTop\n", $data['source']);
        $this->assertSame(['claude', 'Claude', 'claude-test'], [$data['provider'], $data['name'], $data['model']]);

        $this->assertCount(1, $history);
        $http = $history[0]['request'];
        $this->assertSame('https://claude.test/v1/messages', preg_replace('/\?.*$/', '', (string) $http->getUri()));
        $this->assertSame('Bearer sk-ant-test', $http->getHeaderLine('Authorization'));
        $this->assertStringContainsString('server-side-fallback-2026-07-01', $http->getHeaderLine('anthropic-beta'));
        $body = json_decode((string) $http->getBody(), true);
        $this->assertSame('claude-test', $body['model']);
        $this->assertTrue($body['stream']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertStringContainsString('from 日本語 (ja) into English (en)', $body['system']);
        $this->assertSame('medium', $body['output_config']['effort']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertSame(['title', 'body'], $body['output_config']['format']['schema']['required']);
        $this->assertSame(['title', 'body'], array_keys(json_decode($body['messages'][0]['content'], true)));
    }

    public function testClaudeErrors(): void
    {
        $cases = [
            [new Psr7Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}'), 'API キーが正しくありません'],
            [new Psr7Response(404, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"not_found_error","message":"model"}}'), 'モデルが見つかりません(claude-test)'],
            [new Psr7Response(429, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"rate_limit_error","message":"slow down"}}'), '上限'],
            [self::claudeStream('{"title":"x","body":"', 'max_tokens'), '途中で切れました'],
            [self::claudeStream('', 'refusal'), '断りました'],
        ];
        foreach ($cases as [$response, $expected]) {
            $history = [];
            [$status, $data] = $this->callWith([self::claude([$response], $history)], 'POST', 'translate', ['path' => 'index.md', 'lang' => 'en']);
            $this->assertSame(502, $status, $expected);
            $this->assertStringContainsString($expected, $data['error']);
        }
    }
}
