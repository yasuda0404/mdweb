<?php

declare(strict_types=1);

namespace Mdweb;

/**
 * URL と公開ディレクトリ内のファイルの対応づけ。
 */
final class Paths
{
    /**
     * URL パスを公開ディレクトリからの相対パスに変換する。
     * 外を指すパス・不正なパス・"_" や "." で始まる要素を含むパスは null。
     * 戻り値は先頭スラッシュなし("guide/setup"、ディレクトリなら "guide/"、トップは "")。
     */
    public static function toRelative(string $urlPath): ?string
    {
        $decoded = rawurldecode($urlPath);
        if (str_contains($decoded, "\0") || str_contains($decoded, '\\') || !mb_check_encoding($decoded, 'UTF-8')) {
            return null;
        }

        $trailingSlash = str_ends_with($decoded, '/');
        $parts = [];
        foreach (explode('/', $decoded) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..' || $part[0] === '.' || $part[0] === '_') {
                return null;
            }
            $parts[] = $part;
        }

        $rel = implode('/', $parts);
        return ($trailingSlash && $rel !== '') ? $rel . '/' : $rel;
    }

    /**
     * 相対ファイルパス(guide/setup.md)を公開 URL(/guide/setup、末尾スラッシュ指定なら /guide/setup/)に変換する。
     */
    public static function fileToUrl(string $relFile, bool $trailingSlash = false): string
    {
        if ($relFile === 'index.md') {
            return '/';
        }
        if (str_ends_with($relFile, '/index.md')) {
            return '/' . substr($relFile, 0, -strlen('index.md'));
        }
        return '/' . substr($relFile, 0, -strlen('.md')) . ($trailingSlash ? '/' : '');
    }

    /** "_" や "." で始まる要素を含むか(下書き・隠しファイル)。 */
    public static function isHidden(string $relPath): bool
    {
        foreach (explode('/', $relPath) as $part) {
            if ($part !== '' && ($part[0] === '_' || $part[0] === '.')) {
                return true;
            }
        }
        return false;
    }

    /** posix 形式の相対パスを正規化する。親ディレクトリより上に出る場合は null。 */
    public static function normalize(string $path): ?string
    {
        $out = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if (!$out) {
                    return null;
                }
                array_pop($out);
                continue;
            }
            $out[] = $part;
        }
        return implode('/', $out);
    }
}
