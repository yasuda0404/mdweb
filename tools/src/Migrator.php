<?php

declare(strict_types=1);

namespace Mdweb\Migrate;

use Symfony\Component\Yaml\Yaml;

/**
 * WXR から mdweb のサイト(web/ の中身)を書き出す。1 ページ = 1 フォルダ。
 *
 *   固定ページ  /about-us/access/ → about-us/access/index.md
 *   実績        /project/foo/     → project/foo/index.md
 *   投稿        /news_xxx/        → news/news_xxx/index.md(URL は /news/news_xxx/。旧 URL から転送)
 *   画像など    1 ページだけで使うもの → そのページのフォルダ、複数ページで使うもの → shared/<年>/<月>/…
 *   サイト定義  _site.yml(カテゴリー・タグ・旧 URL からの転送)。$siteTemplate の値で上書きする
 *   移行の記録  _migration/report.md、_migration/files.tsv(取ってくる画像: 旧 uploads のパス → 置き場所)
 */
final class Migrator
{
    /** @var array<string, list<string>> 出力ファイル => 警告 */
    private array $warnings = [];

    /** @var array<string, string> uploads 内のパス => 公開ディレクトリでの置き場所 */
    private array $files = [];

    /** @var array<string, int> */
    private array $skipped = [];

    /** @var array<string, string> 出力ファイル => 旧 URL */
    private array $written = [];

    /** @var array<string, string> 旧 URL のパス => 新 URL(変わったものだけ) */
    private array $redirects = [];

    public function __construct(private readonly Wxr $wxr, private readonly string $lang = 'ja')
    {
    }

    /**
     * @param array<string, mixed> $siteTemplate 手で整えたサイト定義(_site.yml)。生成した値より優先する(redirects は足し合わせる)
     * @return array{files: int, uploads: int, warnings: int}
     */
    public function run(string $outDir, array $siteTemplate = []): array
    {
        $host = (string) parse_url($this->wxr->baseUrl, PHP_URL_HOST);
        $items = $this->contentItems();

        // 1. 変換(書き出しは、画像の置き場所が決まってから)
        $docs = [];
        foreach ($items as $item) {
            $rel = $this->outputPath($item);
            $converter = new ContentConverter($host, fn (int $id) => $this->wxr->attachedImages($id));
            $body = $converter->convert($item['content'], $item['link'], $item['id']);
            $fm = $this->frontMatter($item, $converter);
            if ($item['type'] === 'page' && $rel === 'index.md' && trim($body) === '') {
                $converter->warnings[] = 'トップページ: 旧テーマのタイル一覧は、_site.yml の home.list(実績とニュースの一覧)で表示します';
            }
            $docs[$rel] = ['fm' => $fm, 'body' => $body, 'uploads' => array_keys($converter->uploads), 'item' => $item, 'warnings' => $converter->warnings];
            $oldPath = rawurldecode((string) parse_url($item['link'], PHP_URL_PATH));
            $newUrl = $this->urlOf($rel);
            if ($oldPath !== '' && rtrim($oldPath, '/') !== rtrim($newUrl, '/')) {
                $this->redirects[$oldPath] = $newUrl;
            }
        }

        // 2. 画像などの置き場所: 1 ページだけで使うものはそのページのフォルダ、それ以外は shared/
        $usedBy = [];
        foreach ($docs as $rel => $doc) {
            foreach ($doc['uploads'] as $file) {
                $usedBy[$file][$rel] = true;
            }
        }
        ksort($usedBy);
        $taken = [];
        foreach ($usedBy as $file => $rels) {
            if (count($rels) === 1) {
                $dir = dirname((string) array_key_first($rels));
                $name = basename($file);
                // 同じフォルダで名前が重なったら、元の年月を付ける
                if (isset($taken[$dir . '/' . $name])) {
                    $name = str_replace('/', '-', dirname($file)) . '-' . $name;
                }
                $dest = ($dir === '.' ? '' : $dir . '/') . $name;
            } else {
                $dest = 'shared/' . $file;
            }
            $taken[$dest] = true;
            $this->files[$file] = $dest;
        }

        // 3. 本文の URL(画像・旧ニュースの URL)を書き換えて書き出す
        foreach ($docs as $rel => $doc) {
            $body = $this->rewriteUrls($doc['body'], $rel);
            $fm = $doc['fm'];
            if (isset($fm['thumbnail'])) {
                $fm['thumbnail'] = $this->rewriteUrls($fm['thumbnail'], $rel);
            }
            $this->write($outDir . '/' . $rel, "---\n" . Yaml::dump($fm, 2, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK) . "---\n\n" . $body);
            $this->written[$rel] = $doc['item']['link'];
            if ($doc['warnings']) {
                $this->warnings[$rel] = array_values(array_unique($doc['warnings']));
            }
        }

        $this->checkLinks($outDir);
        $this->writeSite($outDir, $siteTemplate);
        $tsv = '';
        foreach ($this->files as $file => $dest) {
            $tsv .= "{$file}\t{$dest}\n";
        }
        $this->write($outDir . '/_migration/files.tsv', $tsv);
        $this->write($outDir . '/_migration/report.md', $this->report());

        return [
            'files' => count($this->written),
            'uploads' => count($this->files),
            'warnings' => array_sum(array_map('count', $this->warnings)),
        ];
    }

    /** @return list<array<string, mixed>> 公開中の固定ページ・投稿・実績(対象言語のみ) */
    private function contentItems(): array
    {
        $items = [];
        foreach ($this->wxr->items as $item) {
            if (!in_array($item['type'], ['page', 'post', 'project'], true)) {
                continue;
            }
            if ($item['status'] !== 'publish') {
                $key = "{$item['type']}({$item['status']})";
                $this->skipped[$key] = ($this->skipped[$key] ?? 0) + 1;
                continue;
            }
            if ($item['lang'] !== $this->lang) {
                $key = "{$item['type']}(言語 {$item['lang']})";
                $this->skipped[$key] = ($this->skipped[$key] ?? 0) + 1;
                continue;
            }
            $items[] = $item;
        }
        usort($items, static fn ($a, $b) => [$a['type'], $a['path']] <=> [$b['type'], $b['path']]);
        return $items;
    }

    private function outputPath(array $item): string
    {
        $prefix = $this->lang === 'en' ? 'en/' : '';
        $path = rawurldecode(trim($item['path'], '/'));
        if ($this->lang === 'en') {
            $path = preg_replace('~^en/?~', '', $path) ?? $path;
        }
        return $prefix . match ($item['type']) {
            'post' => 'news/' . $this->safeName($item['slug'] !== '' ? $item['slug'] : (string) $item['id']) . '/index.md',
            'project' => 'project/' . $this->safeName($item['slug']) . '/index.md',
            default => $path === '' ? 'index.md' : $path . '/index.md',
        };
    }

    /** 出力ファイルの URL(news/a/index.md → /news/a/)。 */
    private function urlOf(string $rel): string
    {
        return $rel === 'index.md' ? '/' : '/' . substr($rel, 0, -strlen('index.md'));
    }

    /** @return array<string, mixed> */
    private function frontMatter(array $item, ContentConverter $converter): array
    {
        $fm = ['title' => html_entity_decode($item['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')];
        if ($item['type'] !== 'page') {
            $fm['date'] = substr($item['date'], 0, 10);
        }
        if ($item['type'] === 'post') {
            $categories = array_values(array_filter($item['terms']['category'] ?? [], static fn ($c) => $c !== '%e6%9c%aa%e5%88%86%e9%a1%9e'));
            if ($categories) {
                $fm['categories'] = $categories;
            }
        }
        if ($item['type'] === 'project' && !empty($item['terms']['tagportfolio'])) {
            $fm['tags'] = array_values(array_unique($item['terms']['tagportfolio']));
        }
        $thumbId = (int) ($item['meta']['_thumbnail_id'] ?? 0);
        if ($thumbId > 0) {
            $thumb = $this->wxr->attachmentPath($thumbId);
            if ($thumb !== null) {
                $fm['thumbnail'] = $thumb;
                $converter->recordUpload($thumb);
            } else {
                $converter->warnings[] = "アイキャッチ画像(ID {$thumbId})が見つかりません";
            }
        }
        $excerpt = trim(strip_tags($item['excerpt']));
        if ($excerpt !== '') {
            $fm['excerpt'] = html_entity_decode($excerpt, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $description = $item['meta']['_aioseop_description'] ?? '';
        if ($description !== '') {
            $fm['description'] = $description;
        }
        $fm['wp_id'] = $item['id'];
        $fm['wp_url'] = $item['link'];
        return $fm;
    }

    /**
     * /uploads/… を画像の新しい置き場所に、旧ニュースの URL を新しい URL に書き換える。
     * 同じフォルダのファイルは、ファイル名だけ(相対パス)にする。
     */
    private function rewriteUrls(string $text, string $rel): string
    {
        $pageDir = dirname($rel);
        $encode = static fn (string $p): string => implode('/', array_map('rawurlencode', explode('/', $p)));
        $text = (string) preg_replace_callback('~/uploads/([^)\s"\'<>?#]+)~', function ($m) use ($pageDir, $encode) {
            $dest = $this->files[rawurldecode($m[1])] ?? null;
            if ($dest === null) {
                return $m[0];
            }
            return dirname($dest) === $pageDir ? $encode(basename($dest)) : '/' . $encode($dest);
        }, $text);
        // 本文中のサイト内リンク(Markdown のリンクと href)のうち、URL が変わったもの
        return (string) preg_replace_callback('~(\]\(|href=")(/[^)\s"]*)~', function ($m) {
            $path = rawurldecode((string) parse_url($m[2], PHP_URL_PATH));
            $rest = substr($m[2], strlen((string) parse_url($m[2], PHP_URL_PATH)));
            $new = $this->redirects[$path] ?? $this->redirects[rtrim($path, '/') . '/'] ?? null;
            return $new === null ? $m[0] : $m[1] . $new . $rest;
        }, $text);
    }

    /**
     * 本文中のサイト内リンクが、移行後に存在するページを指しているか確かめる。
     * 英語版(当面は静的コピー)、カテゴリーの自動一覧、転送先のある旧 URL は対象外。
     */
    private function checkLinks(string $outDir): void
    {
        $known = ['/news' => true, '/project' => true];
        foreach (array_keys($this->written) as $rel) {
            $known[rtrim($this->urlOf($rel), '/')] = true;
        }
        $generated = '~^/(en|feed|page|shared)(/|$)|^/category/news$|^/tag-portfolio/[^/]+$~';
        foreach (array_keys($this->written) as $rel) {
            $body = (string) file_get_contents($outDir . '/' . $rel);
            preg_match_all('~\]\((/[^)\s]*)~', $body, $m);
            foreach (array_unique($m[1]) as $href) {
                $path = rtrim(rawurldecode((string) parse_url($href, PHP_URL_PATH)), '/');
                if ($path === '' || isset($known[$path]) || preg_match($generated, $path) || preg_match('~\.\w{2,4}$~', $path)) {
                    continue;
                }
                $this->warnings[$rel][] = "移行後に存在しないページへのリンク: {$href}";
            }
        }
    }

    /** サイト定義 _site.yml。生成した値に $template を重ねる。 */
    private function writeSite(string $outDir, array $template): void
    {
        $tags = [];
        foreach ($this->wxr->terms['tagportfolio'] ?? [] as $slug => $term) {
            $tags[rawurldecode((string) $slug)] = html_entity_decode($term['name'], ENT_QUOTES, 'UTF-8');
        }
        // 固定ページのうち、子ページを持つ最上位のフォルダをカテゴリーにする
        $pageSections = [];
        foreach (array_keys($this->written) as $rel) {
            $parts = explode('/', $rel);
            if (count($parts) >= 3 && !in_array($parts[0], ['news', 'project', 'en'], true)) {
                $pageSections[$parts[0]] = true;
            }
        }
        ksort($pageSections);
        $sections = [['dir' => 'project', 'title' => 'Works', 'type' => 'posts', 'view' => 'tiles', 'per_page' => 24, 'tags' => $tags]];
        foreach (array_keys($pageSections) as $dir) {
            $index = $outDir . '/' . $dir . '/index.md';
            $title = is_file($index) && preg_match('/^title: (.+)$/m', (string) file_get_contents($index), $m) ? trim($m[1], "'\"") : $dir;
            $sections[] = ['dir' => $dir, 'title' => $title, 'type' => 'pages'];
        }
        $sections[] = ['dir' => 'news', 'title' => 'News', 'type' => 'posts', 'view' => 'list', 'per_page' => 20, 'badge' => 'News'];

        // 旧サイトの一覧ページ(ニュース一覧、実績タグ)は、自動の一覧ページへ
        $redirects = $this->redirects + ['/category/news/' => '/news/'];
        foreach (array_keys($tags) as $slug) {
            $redirects["/tag-portfolio/{$slug}/"] = '/project/?tag=' . rawurlencode($slug);
        }
        ksort($redirects);

        $site = [
            'site' => [
                'title' => html_entity_decode($this->wxr->title, ENT_QUOTES, 'UTF-8'),
                'description' => html_entity_decode($this->wxr->description, ENT_QUOTES, 'UTF-8'),
                'url' => rtrim($this->wxr->baseUrl, '/'),
                'lang' => $this->lang,
            ],
            'home' => ['list' => ['project', 'news'], 'per_page' => 24],
            'sections' => $sections,
            'exclude' => ['assets', 'shared', 'theme', 'en'],
        ];
        foreach ($template as $key => $value) {
            if ($key !== 'redirects') {
                $site[$key] = $value;
            }
        }
        $site['redirects'] = array_merge($redirects, (array) ($template['redirects'] ?? []));

        $head = "# サイト定義(移行ツールが生成。手で整えた値は移行元の _site.yml テンプレートに書く)\n";
        $this->write($outDir . '/_site.yml', $head . Yaml::dump($site, 4, 2));
    }

    private function report(): string
    {
        $count = [];
        foreach (array_keys($this->written) as $rel) {
            $kind = str_starts_with($rel, 'news/') ? 'ニュース' : (str_starts_with($rel, 'project/') ? '実績' : '固定ページ');
            $count[$kind] = ($count[$kind] ?? 0) + 1;
        }
        $shared = count(array_filter($this->files, static fn ($d) => str_starts_with($d, 'shared/')));
        $lines = ['# 移行レポート', '', '生成: ' . date('Y-m-d H:i') . ' / 言語: ' . $this->lang, '', '## 出力', ''];
        foreach ($count as $kind => $n) {
            $lines[] = "- {$kind}: {$n}";
        }
        $lines[] = '- 画像など(files.tsv): ' . count($this->files) . '(ページのフォルダ ' . (count($this->files) - $shared) . '、shared/ ' . $shared . ')';
        $lines[] = '- 旧 URL からの転送: ' . count($this->redirects) . '(_site.yml の redirects)';
        $lines[] = '';
        $lines[] = '## 対象外';
        $lines[] = '';
        foreach ($this->skipped as $key => $n) {
            $lines[] = "- {$key}: {$n}";
        }
        $lines[] = '';
        $lines[] = '## 確認が必要なページ';
        $lines[] = '';
        if (!$this->warnings) {
            $lines[] = 'なし';
        }
        ksort($this->warnings);
        foreach ($this->warnings as $rel => $warnings) {
            $lines[] = "- `{$rel}`(" . $this->written[$rel] . ')';
            foreach ($warnings as $w) {
                $lines[] = "  - {$w}";
            }
        }
        return implode("\n", $lines) . "\n";
    }

    private function safeName(string $slug): string
    {
        $name = str_replace(['/', '\\', "\0"], '-', rawurldecode($slug));
        return ltrim($name, '._') ?: 'untitled';
    }

    private function write(string $file, string $content): void
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($file, $content);
    }
}
