<?php

declare(strict_types=1);

namespace Mdweb\Editor;

use Mdweb\Config;
use Mdweb\FrontMatter;
use Mdweb\PageIndex;
use Symfony\Component\Yaml\Yaml;

/**
 * 多言語のサイトで、ページの訳文(同じフォルダの index.en.md など)を調べ、作る。
 *
 *   about/index.md    の英語 → about/index.en.md
 *   about/index.en.md の基本の言語 → about/index.md(印を付けない名前で作る)
 *
 * 基本の言語のページから訳文を作るときは、訳文が引き継ぐ項目(date・tags など)を front matter に書かない。
 * 書かなければ基本の言語のページの値が使われるので、基本の言語のページを直せば訳文にも反映される。
 */
final class Translations
{
    /** 訳文で省くと基本の言語のページから引き継ぐ項目(PageIndex::inherit・App::preview と同じ) */
    public const INHERITED = ['date', 'tags', 'thumbnail', 'order', 'nav', 'layout', 'pickup'];

    /** 訳す front matter の項目 */
    public const TRANSLATED_FIELDS = ['title', 'excerpt', 'description'];

    public const NOTE = '# 訳文: date・tags・thumbnail などは基本の言語のページの値を使います(この言語だけ変えるときは書きます)';

    public function __construct(private readonly Config $config, private readonly Workspace $workspace)
    {
    }

    /**
     * ページの各言語版があるか。
     * @return array{path: string, lang: string, languages: list<array{code: string, label: string, base: bool, path: string, exists: bool}>, inherited: ?object}
     */
    public function status(string $rel): array
    {
        $rel = $this->page($rel);
        [, $lang] = $this->languageOf($rel);
        $out = [];
        foreach ($this->config->languages() as $code => $l) {
            $existing = $this->existing($rel, $code);
            $out[] = [
                'code' => $code,
                'label' => (string) ($l['label'] ?? $code),
                'base' => (bool) $l['base'],
                'path' => $existing ?? $this->pathFor($rel, $code),
                'exists' => $existing !== null,
            ];
        }
        return ['path' => $rel, 'lang' => $lang, 'languages' => $out, 'inherited' => $this->inherited($rel, $lang)];
    }

    /**
     * 訳文が基本の言語のページから引き継ぐ値(基本の言語のページの front matter に書いてあるもの)。
     * 基本の言語のページを開いているとき・基本の言語のページがないときは null。
     */
    private function inherited(string $rel, string $lang): ?object
    {
        $base = $this->config->baseLanguage();
        $basePath = $lang === $base ? null : $this->existing($rel, $base);
        if ($basePath === null) {
            return null;
        }
        $data = FrontMatter::parse($this->workspace->read($basePath)['source'])['data'];
        return (object) array_intersect_key($data, array_flip(self::INHERITED));
    }

    /**
     * 訳文のファイルを作る。$copyBody なら本文を写し、そうでなければ本文は空にする。
     * @return array{path: string, source: string}
     */
    public function create(string $rel, string $lang, bool $copyBody): array
    {
        $rel = $this->page($rel);
        [, $from] = $this->languageOf($rel);
        $this->assertLanguage($lang);
        if ($lang === $from) {
            throw new EditorException('同じ言語のページです', 400);
        }
        $existing = $this->existing($rel, $lang);
        if ($existing !== null) {
            throw new EditorException("この言語のページはもうあります: {$existing}", 409);
        }
        $target = $this->pathFor($rel, $lang);
        $source = $this->workspace->read($rel)['source'];
        $parts = self::split($source);
        $body = $copyBody ? $parts['body'] : "\n";
        $out = self::build($parts['yaml'], $body, $from === $this->config->baseLanguage() && $lang !== $from);

        $file = $this->workspace->absolute($target, false);
        if (file_exists($file)) {
            throw new EditorException("同じ名前のファイルがあります: {$target}", 409);
        }
        if (file_put_contents($file, $out) === false) {
            throw new EditorException("作れませんでした: {$target}", 500);
        }
        return ['path' => $target, 'source' => $out];
    }

    /**
     * 訳文の本文を組み立てる。$toTranslation なら引き継ぐ項目を除き、先頭に案内を入れる。
     * $fields は訳した title などの値(LLM の下訳)で、今の値と置き換える。
     * @param array<string, string> $fields
     */
    public static function build(string $yaml, string $body, bool $toTranslation, array $fields = []): string
    {
        $lines = $yaml === '' ? [] : preg_split('/\r?\n/', $yaml);
        $out = [];
        $skip = false;
        $done = [];
        foreach ($lines as $line) {
            if (preg_match('/^([A-Za-z_][\w-]*)\s*:/', $line, $m)) {
                $key = $m[1];
                $skip = $toTranslation && in_array($key, self::INHERITED, true);
                if ($skip) {
                    continue;
                }
                if (isset($fields[$key]) && !isset($done[$key])) {
                    $out[] = $key . ': ' . self::scalar($fields[$key]);
                    $done[$key] = true;
                    $skip = true; // 続きの行(複数行の値)は捨てる
                    continue;
                }
                $out[] = $line;
                continue;
            }
            // 字下げした行・"- " の行は、直前の項目の続き
            if ($skip && ($line === '' || preg_match('/^[ \t]|^-(\s|$)/', $line))) {
                continue;
            }
            if (!preg_match('/^[ \t]|^-(\s|$)/', $line)) {
                $skip = false;
            }
            // コメントアウトした引き継ぎ項目(# thumbnail: …)は、訳文では紛らわしいので除く
            if ($toTranslation && preg_match('/^#\s*(' . implode('|', self::INHERITED) . ')\s*:/', $line)) {
                continue;
            }
            $out[] = $line;
        }
        foreach ($fields as $key => $value) {
            if (!isset($done[$key]) && $value !== '') {
                $out[] = $key . ': ' . self::scalar($value);
            }
        }
        if ($toTranslation) {
            array_unshift($out, self::NOTE);
        }
        return "---\n" . implode("\n", $out) . "\n---\n" . $body;
    }

    /**
     * front matter と本文に分ける。front matter がなければ yaml は空。
     * @return array{yaml: string, body: string}
     */
    public static function split(string $source): array
    {
        $source = preg_replace('/^\xEF\xBB\xBF/', '', $source) ?? $source;
        if (!preg_match('/\A---\r?\n(.*?)\r?\n---[ \t]*(?:\r?\n|\z)/s', $source, $m)) {
            if (preg_match('/\A---\r?\n---[ \t]*(?:\r?\n|\z)/', $source, $e)) {
                return ['yaml' => '', 'body' => substr($source, strlen($e[0]))];
            }
            return ['yaml' => '', 'body' => $source];
        }
        return ['yaml' => $m[1], 'body' => substr($source, strlen($m[0]))];
    }

    /**
     * 訳す front matter の項目の値(文字列のものだけ)。
     * @return array<string, string>
     */
    public static function fields(string $source): array
    {
        $data = FrontMatter::parse($source)['data'];
        $out = [];
        foreach (self::TRANSLATED_FIELDS as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '') {
                $out[$key] = $data[$key];
            }
        }
        return $out;
    }

    /** 言語の印を付け替えたパス。基本の言語は印を付けない名前にする。 */
    public function pathFor(string $rel, string $lang): string
    {
        $this->assertLanguage($lang);
        [$group] = $this->languageOf($rel);
        return $lang === $this->config->baseLanguage() ? $group : substr($group, 0, -3) . '.' . $lang . '.md';
    }

    /** その言語のページがあれば、そのパス(基本の言語は index.md と index.ja.md の両方を見る)。 */
    private function existing(string $rel, string $lang): ?string
    {
        [$group] = $this->languageOf($rel);
        $candidates = [substr($group, 0, -3) . '.' . $lang . '.md'];
        if ($lang === $this->config->baseLanguage()) {
            array_unshift($candidates, $group);
        }
        foreach ($candidates as $path) {
            if (is_file($this->workspace->root() . '/' . $path)) {
                return $path;
            }
        }
        return null;
    }

    /** @return array{string, string, bool} */
    private function languageOf(string $rel): array
    {
        return PageIndex::languageOf($rel, $this->config->languages(), $this->config->baseLanguage());
    }

    private function page(string $rel): string
    {
        if (!$this->config->isMultilingual()) {
            throw new EditorException('このサイトは多言語ではありません(_site.yml に languages がありません)', 400);
        }
        $rel = Workspace::clean($rel);
        if (Workspace::kind($rel) !== 'page') {
            throw new EditorException('訳文を作れるのは .md のページだけです', 400);
        }
        $this->workspace->absolute($rel);
        return $rel;
    }

    private function assertLanguage(string $lang): void
    {
        if (!isset($this->config->languages()[$lang])) {
            throw new EditorException("_site.yml の languages にない言語です: {$lang}", 400);
        }
    }

    private static function scalar(string $value): string
    {
        return Yaml::dump(str_replace(["\r\n", "\r", "\n"], ' ', trim($value)));
    }
}
