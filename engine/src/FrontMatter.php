<?php

declare(strict_types=1);

namespace Mdweb;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * 先頭の "---" で囲まれた YAML(front matter)を取り出す。
 */
final class FrontMatter
{
    /** @return array{data: array<string, mixed>, body: string} */
    public static function parse(string $source): array
    {
        $source = preg_replace('/^\xEF\xBB\xBF/', '', $source) ?? $source; // BOM
        if (!preg_match('/\A---\r?\n(.*?)\r?\n---[ \t]*(?:\r?\n|\z)/s', $source, $m)) {
            return ['data' => [], 'body' => $source];
        }
        try {
            $data = Yaml::parse($m[1], Yaml::PARSE_DATETIME);
        } catch (ParseException) {
            $data = [];
        }
        // 日付は文字列で扱う(キャッシュに JSON で保存できるように)
        if (is_array($data)) {
            array_walk_recursive($data, static function (&$value): void {
                if ($value instanceof \DateTimeInterface) {
                    $value = $value->format('H:i:s') === '00:00:00' ? $value->format('Y-m-d') : $value->format(DATE_ATOM);
                }
            });
        }
        return [
            'data' => is_array($data) ? $data : [],
            'body' => substr($source, strlen($m[0])),
        ];
    }
}
