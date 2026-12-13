<?php

declare(strict_types=1);

namespace Mdweb\Editor;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use GuzzleHttp\Client as GuzzleClient;

/**
 * Anthropic の Claude API でページの下訳を作る(公式の PHP SDK を使う)。
 *
 * API キーは環境変数 ANTHROPIC_API_KEY から読む。
 * モデルは CLAUDE_MODEL で変えられる(既定は claude-opus-5-5)。
 *
 * 訳文が長くなってもタイムアウトしないよう、ストリーミングで受け取る。
 * 応答は Structured Outputs(output_config.format)で決まった形の JSON にさせる。
 * 安全のための判定でモデルが断ったときは、サーバー側で別のモデルに切り替えて続ける(server-side fallback)。
 */
final class ClaudeTranslator extends LlmTranslator
{
    public const DEFAULT_MODEL = 'claude-opus-5-5';
    /** 訳文の長さの上限(トークン数)。ストリーミングなので大きくしてよい */
    private const MAX_TOKENS = 64000;
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private readonly Client $client;

    /**
     * @param ?Client $client テスト用: 偽の HTTP クライアントを持たせた SDK のクライアント
     */
    public function __construct(
        #[\SensitiveParameter]
        string $apiKey,
        string $model = self::DEFAULT_MODEL,
        ?string $baseUrl = null,
        ?Client $client = null,
    ) {
        parent::__construct($model);
        $this->client = $client ?? new Client(apiKey: $apiKey, baseUrl: $baseUrl, requestOptions: [
            // 訳文の流れが途中で止まったときに、いつまでも待たないようにする
            'streamingTransporter' => new GuzzleClient(['stream' => true, 'connect_timeout' => 15, 'read_timeout' => 300]),
        ]);
    }

    /** 環境変数に API キーがあれば作る。なければ null(選べる LLM に出さない)。 */
    public static function fromEnv(): ?self
    {
        $key = self::env('ANTHROPIC_API_KEY');
        if ($key === null) {
            return null;
        }
        // MDWEB_CLAUDE_ENDPOINT は動作確認用(本物の API の代わりに手元のサーバーを使う)
        return new self($key, self::env('CLAUDE_MODEL') ?? self::DEFAULT_MODEL, self::env('MDWEB_CLAUDE_ENDPOINT'));
    }

    public function id(): string
    {
        return 'claude';
    }

    public function name(): string
    {
        return 'Claude';
    }

    protected function complete(string $instruction, string $input, array $keys): string
    {
        try {
            $stream = $this->client->beta->messages->createStream(
                model: $this->model,
                maxTokens: self::MAX_TOKENS,
                system: $instruction,
                messages: [['role' => 'user', 'content' => $input]],
                outputConfig: [
                    // 訳すのに深い推論はいらないので、速さと費用を抑える
                    'effort' => 'medium',
                    'format' => ['type' => 'json_schema', 'schema' => self::jsonSchema($keys)],
                ],
                // モデルが断ったとき、そのモデルに合った別のモデルでサーバーが訳し直す(対応しないモデルでは何もしない)
                fallbacks: 'default',
                betas: [self::FALLBACK_BETA],
            );
            $accumulator = MessageAccumulator::forBetaMessages();
            foreach ($stream as $event) {
                $accumulator->accumulate($event);
            }
            $message = $accumulator->message();
        } catch (AuthenticationException) {
            throw new EditorException('Claude の API キーが正しくありません(ANTHROPIC_API_KEY を確かめてください)', 502);
        } catch (PermissionDeniedException $e) {
            throw new EditorException('Claude API を使う権限がありません: ' . $e->getMessage(), 502);
        } catch (NotFoundException) {
            throw new EditorException("Claude のモデルが見つかりません({$this->model})。CLAUDE_MODEL を確かめてください", 502);
        } catch (RateLimitException) {
            throw new EditorException('Claude API の利用の上限に達しました。しばらくしてからもう一度試してください', 502);
        } catch (OverloadedException) {
            throw new EditorException('Claude API が混み合っています。しばらくしてからもう一度試してください', 502);
        } catch (APIStatusException $e) {
            throw new EditorException('Claude API のエラー: ' . $e->getMessage(), 502);
        } catch (APIConnectionException $e) {
            throw new EditorException('Claude API につながりません: ' . $e->getMessage(), 502);
        } catch (APIException $e) {
            throw new EditorException('Claude API のエラー: ' . $e->getMessage(), 502);
        }

        $stop = $message->stopReason instanceof \BackedEnum ? $message->stopReason->value : (string) $message->stopReason;
        if ($stop === 'refusal') {
            throw new EditorException('Claude が訳すのを断りました。内容を確かめるか、ほかの LLM で試してください', 502);
        }
        if ($stop === 'max_tokens') {
            throw new EditorException('本文が長すぎて、訳文が途中で切れました。ページを分けて訳してください', 502);
        }
        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }
        if ($text === '') {
            throw new EditorException('Claude から訳文が返りませんでした', 502);
        }
        return $text;
    }
}
