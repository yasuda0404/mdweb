<?php

declare(strict_types=1);

namespace Mdweb;

use Symfony\Component\Yaml\Yaml;

/**
 * エンジンの設定。
 *
 * - エンジン自身の場所に関わる値(content_dir, cache_dir など)は環境変数か引数で決める
 * - サイトごとの値は公開ディレクトリの _site.yml(サイト定義)に書く
 *   (エンジンを上書き更新してもサイト設定が消えないようにするため)
 *   旧形式の _site/config.yml・menu.yml・tags.yml も読める
 */
final class Config
{
    public const VERSION = '0.10.0';

    private const SITE_DEFAULTS = [
        'site_title' => 'mdweb',
        'description' => '',
        'lang' => 'ja',
        // ナビ・一覧に出さないディレクトリ(公開ディレクトリからの相対パス)
        'exclude' => ['assets', 'uploads'],
        // true にすると URL を末尾スラッシュ付きにする(about.md → /about/)。WordPress からの移行用
        'trailing_slash' => false,
        // コレクション(旧形式。ニュース・実績など、一覧にするページのまとまり)
        //   name: { dir: news, url: /{slug}/ }   url を省くとファイルの場所どおりの URL
        'collections' => [],
        // カテゴリー(_site.yml の sections。web/ 直下のフォルダ)
        'sections' => [],
        // 旧 URL => 新 URL(301 で転送)
        'redirects' => [],
        // 同梱テーマ(engine/themes/<名前>)。_theme/ に置いたファイルが優先
        'theme' => 'docs',
        // 多言語(_site.yml の languages)。空なら 1 言語のサイト
        'languages' => [],
        // 訳がないページ: hide(その言語では出さない)/ fallback(基本の言語の本文を出す)
        'untranslated' => 'hide',
        // テーマの文言の上書き(キー => 文言)
        'strings' => [],
    ];

    /** _site.yml(新形式)の既定値。旧形式と違うものだけ。 */
    private const SITE_YML_DEFAULTS = [
        'trailing_slash' => true,
        'theme' => 'standard',
        'exclude' => ['assets', 'shared', 'theme'],
    ];

    /** @param array<string, mixed> $values */
    private function __construct(private array $values)
    {
    }

    /**
     * @param string $engineDir エンジンのディレクトリ(本番では _mdweb/)
     * @param array<string, mixed> $overrides
     */
    public static function load(string $engineDir, array $overrides = []): self
    {
        $contentDir = $overrides['content_dir']
            ?? (getenv('MDWEB_CONTENT_DIR') ?: dirname($engineDir));
        $contentDir = realpath($contentDir) ?: $contentDir;
        unset($overrides['content_dir']); // realpath 済みの値を使う(シンボリックリンク経由でも外部判定が正しく効くように)

        $values = [
            'engine_dir' => $engineDir,
            'content_dir' => $contentDir,
            'cache_dir' => getenv('MDWEB_CACHE_DIR') ?: $engineDir . '/cache',
            'cache' => getenv('MDWEB_CACHE') !== '0',
            // テーマにどのレイアウトもないときに使う最小のレイアウト
            'template' => $engineDir . '/themes/docs/layouts/default.php',
            // サイトの URL パス(サブディレクトリに置いたとき "/mdweb" など)。
            // 未指定ならリクエストから自動判定した detected_base_path を使う
            'base_path' => getenv('MDWEB_BASE_PATH') !== false ? getenv('MDWEB_BASE_PATH') : null,
        ];

        $siteFile = $contentDir . '/_site.yml';
        if (is_file($siteFile)) {
            $site = array_merge(self::SITE_YML_DEFAULTS, self::fromSiteYml(Yaml::parseFile($siteFile)));
        } else {
            $siteFile = $contentDir . '/_site/config.yml';
            $site = is_file($siteFile) ? Yaml::parseFile($siteFile) : [];
        }
        if (!is_array($site)) {
            $site = [];
        }

        $config = new self(array_merge($values, self::SITE_DEFAULTS, $site, $overrides));
        $config->values['site_config_file'] = is_file($siteFile) ? $siteFile : null;
        // 基本の言語(site.lang)。言語別の設定(forLanguage)では lang が hreflang に変わるので、別に覚えておく
        $config->values['base_language'] = (string) $config->values['lang'];
        return $config;
    }

    /**
     * _site.yml を設定値にする。site: の中身は site_title などの値として平らに並べる。
     * @return array<string, mixed>
     */
    private static function fromSiteYml(mixed $yml): array
    {
        if (!is_array($yml)) {
            return [];
        }
        $out = $yml;
        unset($out['site']);
        foreach ((array) ($yml['site'] ?? []) as $key => $value) {
            $out[match ($key) {
                'title' => 'site_title',
                'url' => 'site_url',
                default => (string) $key,
            }] = $value;
        }
        return $out;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function contentDir(): string
    {
        return $this->values['content_dir'];
    }

    /**
     * サイトの URL パス。ドメイン直下なら ""、サブディレクトリなら "/mdweb" のように末尾スラッシュなし。
     */
    public function basePath(): string
    {
        $base = $this->values['base_path'] ?? $this->values['detected_base_path'] ?? '';
        $base = trim((string) $base, '/');
        return $base === '' ? '' : '/' . $base;
    }

    /**
     * エンジンの入口スクリプトの URL(例: /mdweb/_mdweb/index.php)からサイトの URL パスを求める。
     */
    public static function detectBasePath(string $scriptName): string
    {
        $base = dirname($scriptName, 2);
        return ($base === '/' || $base === '.' || $base === '\\') ? '' : $base;
    }

    public function trailingSlash(): bool
    {
        return (bool) $this->values['trailing_slash'];
    }

    /**
     * カテゴリー(_site.yml の sections)。書いた順。
     *
     *   type: pages  固定ページ。子ページがサブメニューになる
     *   type: posts  記事(ニュース・実績など)。日付の新しい順の一覧を /<dir>/ に出す。
     *                submenu を書くと、記事をサブメニューに出す(true: すべて、数: 新しい順にその件数)
     *                footer_posts を書くと、フッターのその欄に最新の記事をその件数だけ出す
     *
     * @return list<array{dir: string, title: string, type: string, per_page: int, view: string, tags: array<string, string>, order: list<string>, menu: bool, layout: ?string, badge: ?string, sub: ?string, top_link: ?string, submenu: int, footer_posts: int}>
     */
    public function sections(): array
    {
        if (isset($this->values['sections_normalized'])) {
            return $this->values['sections_normalized'];
        }
        $out = [];
        foreach ((array) $this->values['sections'] as $s) {
            if (!is_array($s) || trim((string) ($s['dir'] ?? ''), '/') === '') {
                continue;
            }
            $dir = trim((string) $s['dir'], '/');
            $tags = [];
            foreach ((array) ($s['tags'] ?? []) as $slug => $label) {
                // tags: [movie, device] と tags: { movie: Movie } のどちらでも書ける
                is_int($slug) ? $tags[self::text($label)] = self::text($label) : $tags[(string) $slug] = self::text($label);
            }
            $out[] = [
                'dir' => $dir,
                'title' => self::text($s['title'] ?? $dir),
                'type' => ($s['type'] ?? 'pages') === 'posts' ? 'posts' : 'pages',
                'per_page' => max(0, (int) ($s['per_page'] ?? 0)),
                'view' => ($s['view'] ?? 'tiles') === 'list' ? 'list' : 'tiles',
                'tags' => $tags,
                'order' => array_values(array_map(static fn ($v) => trim((string) $v, '/'), (array) ($s['order'] ?? []))),
                'menu' => ($s['menu'] ?? true) !== false,
                'layout' => isset($s['layout']) ? (string) $s['layout'] : null,
                // 複数のカテゴリーを混ぜた一覧で、サムネイルに付ける目印(News など)
                'badge' => isset($s['badge']) ? self::text($s['badge']) : null,
                // メニューの小見出し(英語のメニュー名の下に出す日本語など)
                'sub' => isset($s['sub']) ? self::text($s['sub']) : null,
                // サブメニューの先頭に、カテゴリーのトップページへのリンクをこの名前で出す(例: 会社概要)
                'top_link' => isset($s['top_link']) ? self::text($s['top_link']) : null,
                // 記事型で、サブメニューに出す記事の数(true: すべて、数: 新しい順にその件数、省略: 出さない)
                'submenu' => match (true) {
                    ($s['submenu'] ?? null) === true => PHP_INT_MAX,
                    is_int($s['submenu'] ?? null) => max(0, $s['submenu']),
                    default => 0,
                },
                // 記事型で、フッターの欄に出す最新の記事の数(省略: サブメニューと同じものを出す)
                'footer_posts' => max(0, (int) ($s['footer_posts'] ?? 0)),
            ];
        }
        return $this->values['sections_normalized'] = $out;
    }

    /** フォルダ名(dir)のカテゴリー。なければ null。 */
    public function section(string $dir): ?array
    {
        foreach ($this->sections() as $s) {
            if ($s['dir'] === $dir) {
                return $s;
            }
        }
        return null;
    }

    /**
     * 旧 URL => 新 URL。キーはデコード済みのサイト内パス。
     * @return array<string, string>
     */
    public function redirects(): array
    {
        $out = [];
        foreach ((array) $this->values['redirects'] as $from => $to) {
            $out[rawurldecode('/' . ltrim((string) $from, '/'))] = (string) $to;
        }
        return $out;
    }

    /** 同梱テーマのディレクトリ。 */
    public function themeDir(): string
    {
        $name = preg_match('/^[\w-]+$/', (string) $this->values['theme']) ? (string) $this->values['theme'] : 'docs';
        return $this->values['engine_dir'] . '/themes/' . $name;
    }

    /**
     * コレクション(一覧にするページのまとまり)。記事型のカテゴリーと、旧形式の collections。
     * @return array<string, array{dir: string, url: ?string, layout: ?string}> コレクション名 => 設定
     */
    public function collections(): array
    {
        $out = [];
        foreach ($this->sections() as $s) {
            if ($s['type'] === 'posts') {
                $out[$s['dir']] = ['dir' => $s['dir'], 'url' => null, 'layout' => $s['layout']];
            }
        }
        foreach ((array) $this->values['collections'] as $name => $c) {
            $c = (array) $c;
            $out[(string) $name] = [
                'dir' => trim((string) ($c['dir'] ?? $name), '/'),
                'url' => isset($c['url']) ? (string) $c['url'] : null,
                'layout' => isset($c['layout']) ? (string) $c['layout'] : null,
            ];
        }
        return $out;
    }

    /**
     * タグの表示名(slug => 表示名)。カテゴリーの tags と、旧形式の _site/tags.yml。
     * @return array<string, string>
     */
    public function tagLabels(): array
    {
        if (!array_key_exists('tag_labels', $this->values)) {
            $file = $this->contentDir() . '/_site/tags.yml';
            $labels = is_file($file) ? Yaml::parseFile($file) : [];
            $labels = is_array($labels) ? array_map('strval', $labels) : [];
            foreach ($this->sections() as $s) {
                $labels += $s['tags'];
            }
            $this->values['tag_labels'] = $labels;
        }
        return $this->values['tag_labels'];
    }

    /** @return list<string> */
    public function exclude(): array
    {
        return array_values(array_map(
            static fn ($dir) => trim((string) $dir, '/'),
            (array) $this->values['exclude'],
        ));
    }

    /**
     * 出力 HTML に影響する設定ファイル・テンプレートの更新時刻と版をまとめた値。
     * キャッシュのキーに使う。
     */
    public function fingerprint(): string
    {
        if (isset($this->values['fingerprint'])) {
            return $this->values['fingerprint'];
        }
        $values = $this->values;
        unset($values['tag_labels'], $values['sections_normalized'], $values['fingerprint']);
        $parts = [self::VERSION, json_encode($values)];
        // theme/site.css は更新時刻を URL に付けるので、変わったらページを作り直す
        $files = [$this->values['template'], $this->contentDir() . '/_site.yml', $this->contentDir() . '/theme/site.css'];
        // サイト設定(_site/)・テーマのテンプレート(_theme/)・同梱テーマが変わったら作り直す
        foreach ([$this->contentDir() . '/_site', $this->contentDir() . '/_theme', $this->themeDir()] as $path) {
            if (is_dir($path)) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $f) {
                    $files[] = $f->getPathname();
                }
            }
        }
        sort($files);
        foreach ($files as $file) {
            if (is_file($file)) {
                $parts[] = $file . ':' . filemtime($file);
            }
        }
        return $this->values['fingerprint'] = sha1(implode('|', $parts));
    }
    /**
     * 文字列にする。言語ごとの値({ja: …, en: …})がまだ選ばれていなければ、最初の値を使う。
     */
    private static function text(mixed $value): string
    {
        while (is_array($value)) {
            $value = $value === [] ? '' : reset($value);
        }
        return (string) $value;
    }

    /** 多言語のサイトか(_site.yml に languages がある)。 */
    public function isMultilingual(): bool
    {
        return is_array($this->values['languages']) && $this->values['languages'] !== [];
    }

    /** 基本の言語(site.lang)。ファイル名に言語の印がないページの言語で、URL に印を付けない。 */
    public function baseLanguage(): string
    {
        return (string) ($this->values['base_language'] ?? $this->values['lang']);
    }

    /** いま表示している言語(forLanguage で選んだ言語)。 */
    public function language(): string
    {
        return (string) ($this->values['language'] ?? $this->baseLanguage());
    }

    /**
     * 言語の一覧(_site.yml の languages の順。基本の言語がなければ先頭に足す)。
     *
     *   languages:
     *     ja: { label: 日本語 }
     *     en: English                     表示名だけなら文字列でもよい
     *     jp: { label: 日本語, hreflang: ja }   ファイル名・URL の印(jp)と、HTML の lang(ja)を分けるとき
     *
     * @return array<string, array{code: string, label: string, hreflang: string, prefix: string, base: bool}>
     */
    public function languages(): array
    {
        if (isset($this->values['languages_normalized'])) {
            return $this->values['languages_normalized'];
        }
        $base = $this->baseLanguage();
        $out = [];
        foreach ($this->isMultilingual() ? (array) $this->values['languages'] : [] as $code => $l) {
            $code = (string) $code;
            if (!preg_match('/^[A-Za-z][A-Za-z0-9-]*$/', $code)) {
                continue;
            }
            $l = is_array($l) ? $l : ['label' => $l];
            $out[$code] = [
                'code' => $code,
                'label' => isset($l['label']) ? self::text($l['label']) : $code,
                'hreflang' => isset($l['hreflang']) ? (string) $l['hreflang'] : $code,
                'prefix' => $code === $base ? '' : '/' . $code,
                'base' => $code === $base,
            ];
        }
        if (!isset($out[$base])) {
            $hreflang = $this->isMultilingual() ? $base : (string) $this->values['lang'];
            $out = [$base => ['code' => $base, 'label' => $base, 'hreflang' => $hreflang, 'prefix' => '', 'base' => true]] + $out;
        }
        return $this->values['languages_normalized'] = $out;
    }

    /** 言語の URL の印(基本の言語は ""、ほかは "/en")。 */
    public function languagePrefix(?string $code = null): string
    {
        return $this->languages()[$code ?? $this->language()]['prefix'] ?? '';
    }

    /**
     * その言語で表示するための設定。
     *   - 値を { ja: …, en: … } のように言語ごとに書いた箇所は、その言語の値を選ぶ(なければ基本の言語 → 最初の値)
     *   - languages.<言語>.site・home・strings で、その言語だけ値を上書きする
     *   - lang は HTML の lang 属性の値(hreflang)になる
     */
    public function forLanguage(string $code): self
    {
        if (!$this->isMultilingual() || !isset($this->languages()[$code])) {
            return $this;
        }
        $values = $this->values;
        unset($values['sections_normalized'], $values['tag_labels'], $values['fingerprint'], $values['languages_normalized']);
        $codes = array_keys($this->languages());
        $base = $this->baseLanguage();
        foreach ($values as $key => $value) {
            if (is_array($value) && !in_array($key, ['languages', 'redirects'], true)) {
                $values[$key] = self::pickLanguage($value, $code, $base, $codes);
            }
        }
        $own = $this->values['languages'][$code] ?? null;
        if (is_array($own)) {
            foreach (self::fromSiteYml(['site' => (array) ($own['site'] ?? [])]) as $key => $value) {
                $values[$key] = self::pickLanguage($value, $code, $base, $codes);
            }
            foreach (['home', 'strings'] as $key) {
                if (isset($own[$key]) && is_array($own[$key])) {
                    $values[$key] = array_replace((array) ($values[$key] ?? []), self::pickLanguage($own[$key], $code, $base, $codes));
                }
            }
        }
        $values['language'] = $code;
        $values['lang'] = $this->languages()[$code]['hreflang'];
        return new self($values);
    }

    /**
     * 言語ごとに書いた値({ja: …, en: …}。キーがすべて言語の名前の連想配列)から、その言語の値を選ぶ。入れ子も見る。
     * @param list<string> $codes
     */
    private static function pickLanguage(mixed $value, string $code, string $base, array $codes): mixed
    {
        if (!is_array($value) || $value === []) {
            return $value;
        }
        if (!array_is_list($value) && !array_diff(array_map('strval', array_keys($value)), $codes)) {
            $value = $value[$code] ?? $value[$base] ?? reset($value);
            return self::pickLanguage($value, $code, $base, $codes);
        }
        foreach ($value as $k => $v) {
            $value[$k] = self::pickLanguage($v, $code, $base, $codes);
        }
        return $value;
    }
}
