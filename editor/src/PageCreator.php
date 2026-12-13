<?php

declare(strict_types=1);

namespace Mdweb\Editor;

use Mdweb\Config;

/**
 * 新しいページのフォルダと index.md を雛形から作る(tools/new.php とエディターで共通)。
 *
 *   記事型(type: posts)  → <カテゴリー>/<今日の日付>-<名前>/index.md(title・date 入り)
 *   固定ページ型など     → <カテゴリー>/<名前>/index.md
 *
 * 名前を省くと、タイトルが英数字ならそこから作り、日本語なら記事は日付だけ、固定ページは page。
 * 同じ名前のフォルダがあれば -2, -3 … を付ける。$draft なら名前の先頭に "_" を付ける(公開されない)。
 */
final class PageCreator
{
    public function __construct(private readonly Config $config, private readonly ?string $today = null)
    {
    }

    /**
     * @return array{path: string, url: string, inSection: bool} path は作った index.md の相対パス
     */
    public function create(string $dir, string $title, ?string $name = null, bool $draft = false): array
    {
        $web = $this->config->contentDir();
        $dir = trim($dir, '/');
        if ($dir !== '' && (!preg_match('~^[\w.-]+(/[\w.-]+)*$~', $dir) || preg_match('~(^|/)[_.]~', $dir))) {
            throw new EditorException("カテゴリーのフォルダ名は英数字・-・_ で書いてください(先頭に _ や . は使えません): {$dir}", 400);
        }
        if (trim($title) === '') {
            throw new EditorException('タイトルを書いてください', 400);
        }
        $section = $dir === '' ? null : $this->config->section(explode('/', $dir)[0]);
        $isPost = $section !== null && $section['type'] === 'posts';

        $name = $name !== null && trim($name) !== '' ? $name : null;
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) ($name ?? $title)), '-'));
        if ($name !== null && $slug === '') {
            throw new EditorException('名前は英数字で書いてください', 400);
        }
        $today = $this->today ?? date('Y-m-d');
        $base = ($draft ? '_' : '') . ($isPost ? $today . ($slug !== '' ? '-' . $slug : '') : ($slug !== '' ? $slug : 'page'));

        $prefix = $dir === '' ? '' : "{$dir}/";
        $folder = "{$prefix}{$base}";
        for ($i = 2; file_exists("{$web}/{$folder}") || file_exists("{$web}/{$folder}.md"); $i++) {
            $folder = "{$prefix}{$base}-{$i}";
        }

        $yaml = static fn (string $s): string => '"' . addcslashes($s, "\"\\") . '"';
        $front = ['title: ' . $yaml(trim($title))];
        if ($isPost) {
            $front[] = "date: {$today}";
            if ($section['tags']) {
                $front[] = 'tags: []                # ' . implode(', ', array_keys($section['tags']));
            }
            $front[] = '# thumbnail: thumb.jpg  # 一覧に出す画像(このフォルダに置く)';
            $front[] = '# excerpt: 一覧やSNSに出す短い説明';
        } else {
            $front[] = '# order: 10             # メニューでの並び(小さいほど前)';
        }

        if (!is_dir("{$web}/{$folder}") && !mkdir("{$web}/{$folder}", 0755, true)) {
            throw new EditorException("フォルダを作れませんでした: {$folder}", 500);
        }
        file_put_contents("{$web}/{$folder}/index.md", "---\n" . implode("\n", $front) . "\n---\n\nここに本文を書きます。画像などはこのフォルダに置いて `![説明](photo.jpg)` のように書けます。\n");

        return ['path' => "{$folder}/index.md", 'url' => '/' . $prefix . ltrim(basename($folder), '_') . '/', 'inSection' => $section !== null];
    }
}
