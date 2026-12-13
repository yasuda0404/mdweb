<?php

declare(strict_types=1);

namespace Mdweb\Editor;

/**
 * 下訳に使える LLM の一覧。API キーが環境変数にあるものだけを、この順で並べる。
 *
 *   Gemini   GEMINI_API_KEY(または GOOGLE_API_KEY)   モデル: GEMINI_MODEL
 *   OpenAI   OPENAI_API_KEY                           モデル: OPENAI_MODEL
 *   Claude   ANTHROPIC_API_KEY                        モデル: CLAUDE_MODEL
 */
final class Translators
{
    /** 使うときに設定する環境変数(案内の文に使う) */
    public const ENV_HINT = 'GEMINI_API_KEY・OPENAI_API_KEY・ANTHROPIC_API_KEY のどれか';

    /** @return list<LlmTranslator> */
    public static function fromEnv(): array
    {
        return array_values(array_filter([
            GeminiTranslator::fromEnv(),
            OpenAiTranslator::fromEnv(),
            ClaudeTranslator::fromEnv(),
        ]));
    }
}
