<?php

declare(strict_types=1);

namespace Mdweb\Editor;

use Mdweb\Paths;

/**
 * エディターが扱うサイトの公開フォルダ(web/)の読み書き。
 *
 * パスはすべて公開フォルダからの相対パス(news/2026-11-01-open/index.md)で受け取り、
 * フォルダの外・"." で始まる要素(.htaccess・.git など)・シンボリックリンクで外に出るパスは扱わない。
 * "_" で始まる要素(下書き・_site.yml)は扱う。
 */
final class Workspace
{
    /** 本文をエディターで開けるファイル */
    public const TEXT_EXTENSIONS = ['md', 'yml', 'yaml', 'txt', 'css'];

    /** アップロードできるファイル */
    public const UPLOAD_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico',
        'pdf', 'zip', 'txt', 'csv',
        'mp4', 'webm', 'mov', 'mp3', 'm4a', 'wav',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
    ];

    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico'];

    private readonly string $root;

    public function __construct(string $root)
    {
        $real = realpath($root);
        if ($real === false || !is_dir($real)) {
            throw new EditorException("公開フォルダがありません: {$root}", 500);
        }
        $this->root = $real;
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * 相対パスを確かめて正規化する(先頭・末尾のスラッシュなし。公開フォルダそのものは "")。
     */
    public static function clean(string $rel): string
    {
        if (str_contains($rel, "\0") || str_contains($rel, '\\') || !mb_check_encoding($rel, 'UTF-8')) {
            throw new EditorException('使えないパスです', 400);
        }
        $normalized = Paths::normalize($rel);
        if ($normalized === null) {
            throw new EditorException('公開フォルダの外は扱えません', 400);
        }
        foreach ($normalized === '' ? [] : explode('/', $normalized) as $part) {
            if ($part[0] === '.') {
                throw new EditorException('"." で始まるファイル・フォルダは扱えません', 400);
            }
        }
        return $normalized;
    }

    /**
     * 相対パスの絶対パス。$mustExist なら実在して公開フォルダの中にあること、
     * そうでなければ親フォルダが公開フォルダの中にあることを確かめる。
     */
    public function absolute(string $rel, bool $mustExist = true): string
    {
        $rel = self::clean($rel);
        $path = $rel === '' ? $this->root : $this->root . '/' . $rel;
        $check = $mustExist ? $path : dirname($path);
        $real = realpath($check);
        if ($real === false) {
            throw new EditorException($mustExist ? "ありません: {$rel}" : "フォルダがありません: " . dirname($rel), 404);
        }
        if ($real !== $this->root && !str_starts_with($real, $this->root . DIRECTORY_SEPARATOR)) {
            throw new EditorException('公開フォルダの外は扱えません', 400);
        }
        return $path;
    }

    /**
     * フォルダの中身(入れ子)。"." で始まるものは除く。フォルダが先、"_" で始まるものは後ろ、あとは名前順。
     * @return list<array<string, mixed>>
     */
    public function tree(string $rel = ''): array
    {
        $dir = $this->absolute($rel);
        $names = array_values(array_filter(scandir($dir) ?: [], static fn ($n) => $n[0] !== '.'));
        $dirs = [];
        $files = [];
        foreach ($names as $name) {
            $childRel = ltrim($rel . '/' . $name, '/');
            $full = $dir . '/' . $name;
            if (is_link($full)) {
                continue;
            }
            $draft = $name[0] === '_';
            if (is_dir($full)) {
                $children = $this->tree($childRel);
                $index = is_file($full . '/index.md') ? $childRel . '/index.md' : null;
                $dirs[] = ['type' => 'dir', 'name' => $name, 'path' => $childRel, 'index' => $index, 'draft' => $draft, 'children' => $children];
            } elseif (is_file($full)) {
                $files[] = ['type' => 'file', 'name' => $name, 'path' => $childRel, 'kind' => self::kind($name), 'draft' => $draft, 'size' => filesize($full)];
            }
        }
        // "_" で始まるもの(下書き・設定)は後ろ。あとは名前順(数字は数として比べる)
        $byName = static fn ($a, $b) => [$a['draft'], 0] <=> [$b['draft'], 0] ?: strnatcasecmp($a['name'], $b['name']);
        usort($dirs, $byName);
        usort($files, $byName);
        return [...$dirs, ...$files];
    }

    /** ファイルの種類: page(.md)・text(エディターで開ける)・image・file。 */
    public static function kind(string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return match (true) {
            $ext === 'md' => 'page',
            in_array($ext, self::TEXT_EXTENSIONS, true) => 'text',
            in_array($ext, self::IMAGE_EXTENSIONS, true) => 'image',
            default => 'file',
        };
    }

    /** @return array{path: string, source: string, mtime: int} */
    public function read(string $rel): array
    {
        $rel = self::clean($rel);
        $this->assertText($rel);
        $file = $this->absolute($rel);
        if (!is_file($file)) {
            throw new EditorException("ファイルではありません: {$rel}", 400);
        }
        clearstatcache(true, $file);
        return ['path' => $rel, 'source' => (string) file_get_contents($file), 'mtime' => (int) filemtime($file)];
    }

    /**
     * 既存のファイルを書き換える。$baseMtime(開いたときの更新時刻)と今の更新時刻が違えば、
     * ほかで書き換えられたとみなして 409(上書きするときは null を渡す)。
     * @return int 書き込んだ後の更新時刻
     */
    public function write(string $rel, string $source, ?int $baseMtime): int
    {
        $rel = self::clean($rel);
        $this->assertText($rel);
        $file = $this->absolute($rel);
        if (!is_file($file)) {
            throw new EditorException("ファイルではありません: {$rel}", 400);
        }
        clearstatcache(true, $file);
        if ($baseMtime !== null && (int) filemtime($file) !== $baseMtime) {
            throw new EditorException('ほかのアプリでファイルが書き換えられています', 409);
        }
        // 書きかけの状態のファイルが読まれないよう、一時ファイルに書いてから置き換える
        $tmp = dirname($file) . '/.' . basename($file) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $source) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new EditorException("保存できませんでした: {$rel}", 500);
        }
        clearstatcache(true, $file);
        return (int) filemtime($file);
    }

    /**
     * アップロードされたファイルをフォルダに置く。同じ名前があれば -2, -3 … を付ける。
     * $name: 付ける名前(省略時は元の名前)。拡張子は元のファイルのものを使う(中身と拡張子が食い違わないように)。
     * $create: フォルダがなければ作る(親フォルダはあること。1 段だけ)。
     * @return string 置いたファイルの相対パス
     */
    public function upload(string $dirRel, string $originalName, string $tmpFile, ?string $name = null, bool $create = false): string
    {
        $dirRel = self::clean($dirRel);
        if ($create) {
            $this->makeDir($dirRel);
        }
        $dir = $this->absolute($dirRel);
        if (!is_dir($dir)) {
            throw new EditorException("フォルダではありません: {$dirRel}", 400);
        }
        $ext = strtolower(pathinfo(self::safeFileName($originalName), PATHINFO_EXTENSION));
        $stemFrom = $name !== null && trim($name) !== '' ? preg_replace('/\.' . preg_quote($ext, '/') . '$/i', '', trim($name)) : pathinfo($originalName, PATHINFO_FILENAME);
        $name = self::safeFileName($stemFrom . '.' . $ext);
        if (!in_array($ext, self::UPLOAD_EXTENSIONS, true)) {
            throw new EditorException("この種類のファイルは置けません: .{$ext}", 400);
        }
        $stem = pathinfo($name, PATHINFO_FILENAME);
        $final = "{$stem}.{$ext}";
        for ($i = 2; file_exists("{$dir}/{$final}"); $i++) {
            $final = "{$stem}-{$i}.{$ext}";
        }
        $ok = is_uploaded_file($tmpFile) ? move_uploaded_file($tmpFile, "{$dir}/{$final}") : rename($tmpFile, "{$dir}/{$final}");
        if (!$ok) {
            throw new EditorException('ファイルを置けませんでした', 500);
        }
        @chmod("{$dir}/{$final}", 0644);
        return ltrim("{$dirRel}/{$final}", '/');
    }

    /**
     * フォルダを作る(親フォルダはあること)。既にあれば何もしない。
     */
    public function makeDir(string $rel): void
    {
        $rel = self::clean($rel);
        if ($rel === '') {
            return;
        }
        $path = $this->absolute($rel, false);
        if (is_dir($path)) {
            return;
        }
        if (file_exists($path)) {
            throw new EditorException("同じ名前のファイルがあります: {$rel}", 409);
        }
        $name = basename($rel);
        if (!preg_match('/^[\p{L}\p{N}_][\p{L}\p{N}._-]*$/u', $name)) {
            throw new EditorException("フォルダの名前は文字・数字・-・_ で書いてください: {$name}", 400);
        }
        if (!mkdir($path, 0755)) {
            throw new EditorException("フォルダを作れませんでした: {$rel}", 500);
        }
    }

    /** URL に使いやすいファイル名にする(空白・記号を "-" に、拡張子は小文字)。 */
    public static function safeFileName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $stem = pathinfo($name, PATHINFO_FILENAME);
        if (class_exists(\Normalizer::class)) {
            $stem = \Normalizer::normalize($stem, \Normalizer::FORM_C) ?: $stem; // macOS の濁点の分かれた形をまとめる
        }
        $stem = (string) preg_replace('/[^\p{L}\p{N}_-]+/u', '-', $stem);
        $stem = trim($stem, '-_');
        if ($stem === '') {
            $stem = 'file';
        }
        return $ext === '' ? $stem : "{$stem}.{$ext}";
    }

    /**
     * 名前を変える・移す(下書きにする・公開するにも使う)。移す先が既にあれば 409。
     */
    public function rename(string $from, string $to): string
    {
        $from = self::clean($from);
        $to = self::clean($to);
        if ($from === '' || $to === '') {
            throw new EditorException('公開フォルダそのものは動かせません', 400);
        }
        $src = $this->absolute($from);
        $dst = $this->absolute($to, false);
        if (file_exists($dst)) {
            throw new EditorException("同じ名前のものがあります: {$to}", 409);
        }
        if (is_file($src) && self::kind($from) === 'page' && self::kind($to) !== 'page') {
            throw new EditorException('ページの拡張子は .md のままにしてください', 400);
        }
        if (!rename($src, $dst)) {
            throw new EditorException('名前を変えられませんでした', 500);
        }
        return $to;
    }

    /**
     * 下書きにする/公開する: パスの最後の要素の先頭の "_" を付け外しした名前。
     * ページのフォルダ(about/access/index.md)なら、フォルダの名前を変える。
     */
    public static function toggledDraftPath(string $rel): string
    {
        $rel = self::clean($rel);
        $target = preg_match('~^(.+)/index(\.[\w-]+)?\.md$~', $rel, $m) ? $m[1] : $rel;
        $parts = explode('/', $target);
        $last = array_pop($parts);
        $last = $last[0] === '_' ? ltrim($last, '_') : '_' . $last;
        if ($last === '') {
            throw new EditorException('名前が空になります', 400);
        }
        return implode('/', [...$parts, $last]);
    }

    private function assertText(string $rel): void
    {
        $kind = self::kind($rel);
        if ($kind !== 'page' && $kind !== 'text') {
            throw new EditorException('このファイルはエディターで開けません', 400);
        }
    }
}
