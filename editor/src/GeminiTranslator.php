<?php

declare(strict_types=1);

namespace Mdweb\Editor;

/**
 * Gemini API でページの下訳を作る。
 *
 * API キーは環境変数 GEMINI_API_KEY(なければ GOOGLE_API_KEY)から読む。
 * モデルは GEMINI_MODEL で変えられる(既定は gemini-4-hydrogen)。
 */
final class GeminiTranslator extends LlmTranslator
{
    public const DEFAULT_MODEL = 'gemini-4-hydrogen';
    public const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta';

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
        $key = self::env('GEMINI_API_KEY', 'GOOGLE_API_KEY');
        if ($key === null) {
            return null;
        }
        // MDWEB_GEMINI_ENDPOINT は動作確認用(本物の API の代わりに手元のサーバーを使う)
        $endpoint = self::env('MDWEB_GEMINI_ENDPOINT');
        return new self($key, self::env('GEMINI_MODEL') ?? self::DEFAULT_MODEL, $endpoint !== null ? rtrim($endpoint, '/') : self::ENDPOINT);
    }

    public function id(): string
    {
        return 'gemini';
    }

    public function name(): string
    {
        return 'Gemini';
    }

    protected function complete(string $instruction, string $input, array $keys): string
    {
        $properties = [];
        foreach ($keys as $key) {
            $properties[$key] = ['type' => 'STRING'];
        }
        $request = [
            'systemInstruction' => ['parts' => [['text' => $instruction]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $input]]]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => ['type' => 'OBJECT', 'properties' => $properties, 'required' => $keys],
            ],
        ];
        $url = $this->endpoint . '/models/' . rawurlencode($this->model) . ':generateContent';
        [$status, $response] = ($this->http)($url, [
            'Content-Type' => 'application/json',
            'x-goog-api-key' => $this->apiKey,
        ], (string) json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $data = json_decode($response, true);
        if ($status !== 200) {
            $message = is_array($data) && isset($data['error']['message']) ? (string) $data['error']['message'] : mb_substr($response, 0, 200);
            throw new EditorException(match (true) {
                $status === 0 => 'Gemini API につながりません: ' . $message,
                $status === 400 && str_contains($message, 'API key') => 'Gemini の API キーが正しくありません(GEMINI_API_KEY を確かめてください)',
                $status === 403 => 'Gemini API を使う権限がありません: ' . $message,
                $status === 404 => "Gemini のモデルが見つかりません({$this->model})。GEMINI_MODEL を確かめてください",
                $status === 429 => 'Gemini API の利用の上限に達しました。しばらくしてからもう一度試してください',
                default => "Gemini API のエラー({$status}): {$message}",
            }, 502);
        }
        $candidate = is_array($data) ? ($data['candidates'][0] ?? null) : null;
        if (!is_array($candidate)) {
            $reason = is_array($data) ? (string) ($data['promptFeedback']['blockReason'] ?? '') : '';
            throw new EditorException('Gemini から訳文が返りませんでした' . ($reason !== '' ? "({$reason})" : ''), 502);
        }
        if (($candidate['finishReason'] ?? '') === 'MAX_TOKENS') {
            throw new EditorException('本文が長すぎて、訳文が途中で切れました。ページを分けて訳してください', 502);
        }
        $text = '';
        foreach ((array) ($candidate['content']['parts'] ?? []) as $part) {
            if (is_array($part) && isset($part['text']) && empty($part['thought'])) {
                $text .= $part['text'];
            }
        }
        return $text;
    }
}
