<?php

declare(strict_types=1);

namespace Mdweb\Editor;

/**
 * LLM の API でページの下訳を作る(Gemini・OpenAI・Claude に共通の部分)。
 *
 * API キーは環境変数から読む。サイトのフォルダには書かせない(公開されたり git に入ったりしないように)。
 * キーはこのサーバーの中だけで使い、ブラウザへは送らない。
 *
 * Markdown の形を崩さないよう、コードブロックは目印に置き換えてから送り、戻ってきたら元に戻す。
 * 訳したあと、::: の行・リンクや画像の行き先が元と同じかを調べ、違えば warnings で知らせる。
 * 各社の API の違い(リクエストの形・応答の読み方・エラーの文言)は、それぞれのクラスの complete() に書く。
 */
abstract class LlmTranslator
{
    /** 一度に訳す本文の長さの上限(文字数) */
    public const MAX_CHARS = 100000;

    public function __construct(public readonly string $model)
    {
    }

    /** エディターの中での呼び名(gemini・openai・claude)。画面で選んだものを API に伝えるのに使う */
    abstract public function id(): string;

    /** 画面に出す名前 */
    abstract public function name(): string;

    /**
     * 指示(system)と入力(JSON の文字列)を送り、訳文の JSON の文字列を受け取る。
     * @param list<string> $keys 入力の JSON のキー(応答も同じキーの JSON にさせる)
     */
    abstract protected function complete(string $instruction, string $input, array $keys): string;

    /**
     * @param array<string, string> $fields 訳す front matter の値(title・excerpt・description)
     * @param array{code: string, label: string} $from
     * @param array{code: string, label: string} $to
     * @param array<string, string> $glossary 用語集(元の言葉 => 訳語)
     * @return array{fields: array<string, string>, body: string, warnings: list<string>}
     */
    public function translate(array $fields, string $body, array $from, array $to, array $glossary = []): array
    {
        if (mb_strlen($body) > self::MAX_CHARS) {
            throw new EditorException('本文が長すぎて一度に訳せません(' . self::MAX_CHARS . ' 文字まで)', 400);
        }
        [$protected, $blocks] = self::protectCode($body);
        $input = $fields + ['body' => $protected];

        $text = $this->complete(
            self::instruction($from, $to, $glossary),
            (string) json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
            array_keys($input),
        );
        $result = json_decode(self::stripFence($text), true);
        if (!is_array($result) || !isset($result['body']) || !is_string($result['body'])) {
            throw new EditorException($this->name() . ' の訳文を読み取れませんでした。もう一度試してください', 502);
        }

        $translated = self::restoreCode($result['body'], $blocks);
        $outFields = [];
        foreach (array_keys($fields) as $key) {
            $outFields[$key] = isset($result[$key]) && is_string($result[$key]) && trim($result[$key]) !== '' ? trim($result[$key]) : $fields[$key];
        }
        // 元の本文の末尾の改行に合わせる
        $translated = rtrim($translated) . (preg_match('/\R\z/', $body) ? "\n" : '');
        if (preg_match('/\A\R/', $body) && !preg_match('/\A\R/', $translated)) {
            $translated = "\n" . $translated;
        }
        return ['fields' => $outFields, 'body' => $translated, 'warnings' => self::check($body, $translated, $blocks)];
    }

    /**
     * 応答を JSON にさせるときのスキーマ(JSON Schema。すべて文字列で、すべて必須)。
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    protected static function jsonSchema(array $keys): array
    {
        $properties = [];
        foreach ($keys as $key) {
            $properties[$key] = ['type' => 'string'];
        }
        return ['type' => 'object', 'properties' => $properties, 'required' => $keys, 'additionalProperties' => false];
    }

    /** @param array<string, string> $glossary */
    private static function instruction(array $from, array $to, array $glossary): string
    {
        $lines = [
            "You translate a page of a website from {$from['label']} ({$from['code']}) into {$to['label']} ({$to['code']}).",
            'The input is a JSON object. Return a JSON object with exactly the same keys, each value translated.',
            '"title", "excerpt" and "description" are plain text. "body" is Markdown.',
            'Write natural text for visitors of the website. Do not add explanations, notes or anything that is not in the original.',
            'Keep the Markdown structure exactly: headings, lists, tables, block quotes, emphasis, line breaks and blank lines.',
            'Lines starting with ":::" open or close a block. Keep them exactly as they are, except for human-readable text in quoted values. Also keep lines that are just "---" inside blocks.',
            'Keep URLs, link targets, image file names, file paths, HTML tags and attributes, and `inline code` unchanged. Translate link text and image alt text.',
            'Keep placeholders like [[MDWEB-CODE-1]] unchanged, each on its own line.',
            'Keep proper nouns such as company, product and personal names in their usual form in the target language.',
        ];
        if ($glossary) {
            $lines[] = 'Use these translations for the following terms:';
            foreach ($glossary as $term => $translation) {
                $lines[] = "- {$term} => {$translation}";
            }
        }
        return implode("\n", $lines);
    }

    /**
     * コードブロック(``` か ~~~ で囲んだ部分)を目印に置き換える。
     * @return array{string, list<string>}
     */
    private static function protectCode(string $body): array
    {
        $blocks = [];
        $out = preg_replace_callback('/^(`{3,}|~{3,})[^\n]*\n.*?^\1[ \t]*$/ms', static function (array $m) use (&$blocks): string {
            $blocks[] = $m[0];
            return '[[MDWEB-CODE-' . count($blocks) . ']]';
        }, $body);
        return [$out ?? $body, $blocks];
    }

    /** @param list<string> $blocks */
    private static function restoreCode(string $body, array $blocks): string
    {
        foreach ($blocks as $i => $block) {
            $body = str_replace('[[MDWEB-CODE-' . ($i + 1) . ']]', $block, $body);
        }
        return $body;
    }

    /**
     * 訳文で Markdown の形が崩れていないかを調べる。
     * @param list<string> $blocks
     * @return list<string>
     */
    public static function check(string $original, string $translated, array $blocks = []): array
    {
        $warnings = [];
        $directives = static fn (string $s): array => preg_match_all('/^:::[ \t]*([\w-]*)/m', $s, $m) ? $m[1] : [];
        if ($directives($original) !== $directives($translated)) {
            $warnings[] = '「:::」の行が原文と合いません。ブロックの始まりと終わりを確かめてください';
        }
        $targets = static function (string $s): array {
            preg_match_all('/\]\(\s*<?([^)\s>]+)/', $s, $m);
            $list = $m[1];
            sort($list);
            return $list;
        };
        if ($targets($original) !== $targets($translated)) {
            $warnings[] = 'リンクや画像の行き先が原文と違います。確かめてください';
        }
        foreach ($blocks as $i => $block) {
            if (!str_contains($translated, $block)) {
                $warnings[] = 'コードブロックが原文と違います(' . ($i + 1) . ' つ目)';
            }
        }
        if (str_contains($translated, '[[MDWEB-CODE-')) {
            $warnings[] = 'コードブロックを戻せなかったところがあります';
        }
        return $warnings;
    }

    /** モデルが ```json … ``` で囲んで返したときに外す。 */
    private static function stripFence(string $text): string
    {
        $text = trim($text);
        if (preg_match('/\A```(?:json)?\s*\n(.*)\n```\z/s', $text, $m)) {
            return $m[1];
        }
        return $text;
    }

    /** 環境変数の値(空なら null)。 */
    protected static function env(string ...$names): ?string
    {
        foreach ($names as $name) {
            $value = getenv($name);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }
        return null;
    }

    /**
     * JSON を POST する(Gemini・OpenAI 用)。
     * @param array<string, string> $headers
     * @return array{int, string}
     */
    protected static function curl(string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 300,
        ]);
        $response = curl_exec($ch);
        if ($response === false) {
            $error = curl_error($ch);
            return [0, $error];
        }
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) $response];
    }
}
