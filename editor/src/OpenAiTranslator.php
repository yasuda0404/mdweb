<?php

declare(strict_types=1);

namespace Mdweb\Editor;

/**
 * OpenAI API(GPT)でページの下訳を作る。Responses API の Structured Outputs で、決まった形の JSON を返させる。
 *
 * API キーは環境変数 OPENAI_API_KEY から読む。
 * モデルは OPENAI_MODEL で変えられる(既定は gpt-6.3-astra)。
 */
final class OpenAiTranslator extends LlmTranslator
{
    public const DEFAULT_MODEL = 'gpt-6.3-astra';
    public const ENDPOINT = 'https://api.openai.com/v1';
    /** 訳文の長さの上限(トークン数)。本文の上限 MAX_CHARS の訳文が収まる大きさ */
    private const MAX_OUTPUT_TOKENS = 64000;

    /** @var callable(string, array<string, string>, string): array{int, string} */
    private $http;

    /**
     * @param ?callable(string, array<string, string>, string): array{int, string} $http テスト用: URL・ヘッダー・本文を受け取り [状態コード, 応答] を返す
     */
    public function __construct(
        private readonly string $apiKey,
        string $model = self::DEFAULT_MODEL,
        private readonly string $endpoint = self::ENDPOINT,
        ?callable $http = null,
    ) {
        parent::__construct($model);
        $this->http = $http ?? self::curl(...);
    }

    /** 環境変数に API キーがあれば作る。なければ null(選べる LLM に出さない)。 */
    public static function fromEnv(): ?self
    {
        $key = self::env('OPENAI_API_KEY');
        if ($key === null) {
            return null;
        }
        // MDWEB_OPENAI_ENDPOINT は動作確認用(本物の API の代わりに手元のサーバーを使う)
        $endpoint = self::env('MDWEB_OPENAI_ENDPOINT');
        return new self($key, self::env('OPENAI_MODEL') ?? self::DEFAULT_MODEL, $endpoint !== null ? rtrim($endpoint, '/') : self::ENDPOINT);
    }

    public function id(): string
    {
        return 'openai';
    }

    public function name(): string
    {
        return 'OpenAI';
    }

    protected function complete(string $instruction, string $input, array $keys): string
    {
        $request = [
            'model' => $this->model,
            'max_output_tokens' => self::MAX_OUTPUT_TOKENS,
            'input' => [
                ['role' => 'system', 'content' => $instruction],
                ['role' => 'user', 'content' => $input],
            ],
            'text' => [
                'format' => ['type' => 'json_schema', 'name' => 'translation', 'schema' => self::jsonSchema($keys), 'strict' => true],
            ],
        ];
        [$status, $response] = ($this->http)($this->endpoint . '/responses', [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . $this->apiKey,
        ], (string) json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $data = json_decode($response, true);
        if ($status !== 200) {
            $message = is_array($data) && isset($data['error']['message']) ? (string) $data['error']['message'] : mb_substr($response, 0, 200);
            throw new EditorException(match (true) {
                $status === 0 => 'OpenAI API につながりません: ' . $message,
                $status === 401 => 'OpenAI の API キーが正しくありません(OPENAI_API_KEY を確かめてください)',
                $status === 403 => 'OpenAI API を使う権限がありません: ' . $message,
                $status === 404 => "OpenAI のモデルが見つかりません({$this->model})。OPENAI_MODEL を確かめてください",
                $status === 429 => 'OpenAI API の利用の上限に達しました。しばらくしてからもう一度試してください',
                default => "OpenAI API のエラー({$status}): {$message}",
            }, 502);
        }
        if (!is_array($data)) {
            throw new EditorException('OpenAI から訳文が返りませんでした', 502);
        }
        if (($data['status'] ?? '') === 'incomplete') {
            $reason = (string) ($data['incomplete_details']['reason'] ?? '');
            throw new EditorException($reason === 'max_output_tokens'
                ? '本文が長すぎて、訳文が途中で切れました。ページを分けて訳してください'
                : 'OpenAI の訳文が途中で止まりました' . ($reason !== '' ? "({$reason})" : ''), 502);
        }
        // output の中の message の、output_text をつなげる。断られたときは refusal が入る
        $text = '';
        foreach ((array) ($data['output'] ?? []) as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'message') {
                continue;
            }
            foreach ((array) ($item['content'] ?? []) as $part) {
                if (!is_array($part)) {
                    continue;
                }
                if (($part['type'] ?? '') === 'refusal') {
                    throw new EditorException('OpenAI が訳すのを断りました: ' . (string) ($part['refusal'] ?? ''), 502);
                }
                if (($part['type'] ?? '') === 'output_text' && isset($part['text'])) {
                    $text .= $part['text'];
                }
            }
        }
        if ($text === '') {
            throw new EditorException('OpenAI から訳文が返りませんでした', 502);
        }
        return $text;
    }
}
