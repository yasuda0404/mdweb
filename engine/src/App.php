<?php

declare(strict_types=1);

namespace Mdweb;

/**
 * リクエストを受けて Markdown ページを返す。
 *
 * 画像・CSS など実在するファイルは本番では .htaccess が、ローカルでは router.php が先に返すので、
 * ここに来るのは「ページの URL」と「存在しないファイル」だけ。
 *
 * 多言語のサイトでは、URL の先頭の言語の印(/en/…)で表示する言語を決め、印を除いた URL(/…)で
 * その言語のページを探す。基本の言語は印なし。
 */
final class App
{
    private readonly Cache $cache;
    private ?PageIndex $index = null;

    /** 表示する言語の設定(Config::forLanguage) */
    private Config $site;

    /** 表示する言語のページだけの索引(PageIndex::forLanguage) */
    private ?PageIndex $view = null;

    /** 表示する言語の URL の印("" または "/en") */
    private string $prefix = '';

    public function __construct(private readonly Config $config, ?Cache $cache = null)
    {
        $this->cache = $cache ?? Cache::fromConfig($config);
        $this->site = $config;
    }

    /** 表示する言語を決める。 */
    private function useLanguage(string $code): void
    {
        $this->site = $this->config->forLanguage($code);
        $this->prefix = $this->config->languagePrefix($code);
        $this->view = $this->config->isMultilingual()
            ? $this->index()->forLanguage($code, $this->config->baseLanguage(), $this->config->get('untranslated') === 'fallback')
            : $this->index();
    }

    /** @param array<string, string> $headers リクエストヘッダー(名前は小文字) */
    public function handle(string $method, string $uri, array $headers = []): Response
    {
        if ($method !== 'GET' && $method !== 'HEAD') {
            return new Response(405, 'Method Not Allowed', ['Allow' => 'GET, HEAD', 'Content-Type' => 'text/plain; charset=utf-8']);
        }
        $path = parse_url($uri, PHP_URL_PATH);
        $this->useLanguage($this->config->baseLanguage());
        if (!is_string($path) || $path === '' || $path[0] !== '/') {
            return $this->notFound('/');
        }

        // サブディレクトリに置いたときは、その部分(/mdweb)を取り除いてサイト内のパスにする
        $base = $this->config->basePath();
        if ($base !== '') {
            if ($path === $base) {
                return Response::redirect($base . '/');
            }
            if (!str_starts_with($path, $base . '/')) {
                return $this->notFound($path);
            }
            $path = substr($path, strlen($base));
        }

        // "_" や "." で始まるパス、ディレクトリの外を指すパスは扱わない
        if (Paths::toRelative($path) === null) {
            return $this->notFound($path);
        }
        $fullUrl = rawurldecode($path);
        $url = $fullUrl;

        // 言語の印(/en/…)。印を除いた URL で、その言語のページを探す
        if ($this->config->isMultilingual() && preg_match('~^/([^/]+)(/.*)?$~s', $fullUrl, $m)) {
            $language = $this->config->languages()[$m[1]] ?? null;
            if ($language !== null && !$language['base']) {
                if (!isset($m[2])) {
                    return Response::redirect($base . '/' . rawurlencode($m[1]) . '/');
                }
                $this->useLanguage($m[1]);
                $url = $m[2];
            }
        }
        $index = $this->view;

        // foo.md / dir/index.md / dir/index.en.md へのアクセスは、そのページのきれいな URL へ
        if (str_ends_with($url, '.md')) {
            $file = ltrim($url, '/');
            $page = $index->findByFile($file) ?? $index->findByGroup($file) ?? $index->all()->findByFile($file);
            return $page !== null ? Response::redirect($base . self::encodeUrl($page['path'] ?? $page['url'])) : $this->notFound($path);
        }

        $page = $index->findByUrl($url);
        if ($page !== null && $this->isInsideContentDir($page['relFile'])) {
            return $this->withEtag($this->renderPage($page, $url), $headers);
        }

        // 記事型カテゴリーの index.md がなければ、一覧ページを自動で作る
        $section = $this->postsSectionAt($url);
        if ($section !== null) {
            return $this->withEtag($this->renderSectionList($section, $url), $headers);
        }

        // 末尾スラッシュの有無だけが違う URL は、正しい方へ 301
        $alternative = str_ends_with($url, '/') ? rtrim($url, '/') : $url . '/';
        if ($alternative !== '' && ($index->findByUrl($alternative) !== null || $this->postsSectionAt($alternative) !== null)) {
            return Response::redirect($base . self::encodeUrl($this->prefix . $alternative));
        }

        // _site.yml の redirects(旧 URL からの転送)。言語の印も含めた URL で探す
        $redirects = $this->config->redirects();
        $fullAlternative = str_ends_with($fullUrl, '/') ? rtrim($fullUrl, '/') : $fullUrl . '/';
        $target = $redirects[$fullUrl] ?? ($fullAlternative !== '' ? $redirects[$fullAlternative] ?? null : null);
        if ($target !== null) {
            $query = parse_url($uri, PHP_URL_QUERY);
            // 転送先は parse_url を使わずに分ける(parse_url は ASCII 以外の文字を壊す)
            [$targetPath, $targetQuery] = explode('?', $target, 2) + [1 => null];
            $location = preg_match('~^[a-z][a-z\d+.-]*:~i', $target) ? $target : $base . self::encodeUrl(rawurldecode(strtok($targetPath, '#') ?: '/')) . ($targetQuery !== null ? '?' . $targetQuery : ($query ? '?' . $query : ''));
            return Response::redirect($location);
        }

        if ($fullUrl === '/sitemap.xml') {
            return $this->sitemap($headers);
        }
        if ($url === '/') {
            return $this->withEtag(Response::html(200, $this->renderIndexPage()), $headers);
        }
        return $this->notFound($path);
    }

    /** URL が記事型カテゴリーのフォルダ(/news/)そのものなら、そのカテゴリー。 */
    private function postsSectionAt(string $url): ?array
    {
        if (!preg_match('~^/([^/]+)/$~', $url, $m)) {
            return null;
        }
        $section = $this->config->section($m[1]);
        return $section !== null && $section['type'] === 'posts' ? $section : null;
    }

    /** 記事型カテゴリーの一覧ブロック(Markdown の記法)。$extra は ::: list に足すオプション(pickup=true など)。 */
    private static function listMarkdown(array $section, string $extra = ''): string
    {
        return sprintf(
            "\n::: list collection=%s layout=%s%s%s%s\n:::\n",
            $section['dir'],
            $section['view'],
            $section['tags'] ? ' filter=tags' : '',
            $section['per_page'] > 0 ? ' page=' . $section['per_page'] : '',
            $extra,
        );
    }

    /**
     * トップの注目記事(Pick Up)の一覧の HTML。_site.yml の home.pickup があり、注目記事が 1 つ以上あるときだけ。
     *   home:
     *     pickup:
     *       heading: Pick Up         見出し(テーマが表示する)
     *       list: [works, news]      対象のカテゴリー(省略時は home.list)
     *       per_page: 6              「もっと見る」で増やす件数(省略時はすべて表示)
     * 見せ方(view)は home.view(Works & News と同じ)。
     */
    private function pickupHtml(string $relFile): string
    {
        $home = (array) $this->site->get('home', []);
        if (empty($home['pickup'])) {
            return '';
        }
        $pickup = is_array($home['pickup']) ? $home['pickup'] : [];
        $names = array_values(array_map('strval', (array) ($pickup['list'] ?? $home['list'] ?? [])));
        $pages = array_filter($this->view->collection($names), static fn ($p) => $p['pickup'] ?? false);
        if (!$names || !$pages) {
            return '';
        }
        $markdown = self::listMarkdown([
            'dir' => implode(',', $names),
            'view' => ($home['view'] ?? 'tiles') === 'list' ? 'list' : 'tiles',
            'tags' => [],
            'per_page' => max(0, (int) ($pickup['per_page'] ?? 0)),
        ], ' pickup=true');
        return Markdown::render($markdown, $relFile, $this->renderContext())['html'];
    }

    /** 記事型カテゴリーの自動の一覧ページ。 */
    private function renderSectionList(array $section, string $url): Response
    {
        $section = $this->site->section($section['dir']) ?? $section;
        $page = Markdown::render(self::listMarkdown($section), $section['dir'] . '/index.md', $this->renderContext());
        return Response::html(200, Layout::render($this->site, $this->view, [
            'title' => $section['title'],
            'content' => $page['html'],
            'currentUrl' => $url,
            'hasH1' => false,
            'layout' => 'list',
            'description' => null,
        ]));
    }

    /** sitemap.xml(全ページ)。URL は _site.yml の site.url、なければリクエストのホストから作る。 */
    private function sitemap(array $headers): Response
    {
        $origin = rtrim((string) $this->config->get('site_url', ''), '/');
        if ($origin === '') {
            $host = preg_replace('/[^\w.:\[\]-]/', '', $headers['host'] ?? 'localhost');
            $origin = 'https://' . $host . $this->config->basePath();
        }
        $urls = [];
        $base = $this->config->baseLanguage();
        foreach ($this->config->languages() as $code => $language) {
            $view = $this->config->isMultilingual() ? $this->index()->forLanguage($code, $base) : $this->index();
            foreach ($view->pages as $p) {
                $urls[$p['path'] ?? $p['url']] = $p['mtime'] ?? null;
            }
            foreach ($this->config->sections() as $s) {
                // 基本の言語以外は、その言語の記事があるときだけ
                if ($s['type'] === 'posts' && ($language['base'] || $view->collection([$s['dir']]) !== [])) {
                    $urls[$language['prefix'] . '/' . $s['dir'] . '/'] ??= null;
                }
            }
        }
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach ($urls as $u => $mtime) {
            $xml .= '  <url><loc>' . htmlspecialchars($origin . self::encodeUrl($u), ENT_XML1) . '</loc>'
                . ($mtime ? '<lastmod>' . gmdate('Y-m-d', (int) $mtime) . '</lastmod>' : '') . "</url>\n";
        }
        $xml .= "</urlset>\n";
        return $this->withEtag(new Response(200, $xml, ['Content-Type' => 'application/xml; charset=utf-8']), $headers);
    }

    /** URL に対応する .md の相対パス。なければ null。 */
    public function resolve(string $urlPath): ?string
    {
        if (Paths::toRelative($urlPath) === null) {
            return null;
        }
        return $this->index()->findByUrl(rawurldecode($urlPath))['relFile'] ?? null;
    }

    /** シンボリックリンクなどで公開ディレクトリの外に出ていないか。 */
    private function isInsideContentDir(string $relFile): bool
    {
        $root = $this->config->contentDir();
        $real = realpath($root . '/' . $relFile);
        return $real !== false && is_file($real) && str_starts_with($real, $root . DIRECTORY_SEPARATOR);
    }

    /** パスの各部分をパーセントエンコードする(日本語を含む URL のリダイレクト用)。 */
    private static function encodeUrl(string $url): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $url)));
    }

    /**
     * エディターのプレビュー: 保存していない本文($source)で、ページを公開したときの HTML を作る(キャッシュは使わない)。
     * 下書き(名前が "_" で始まるフォルダ・ファイル)は、"_" を外した場所に公開したものとして描画する。
     * 画像などのパスは実際の場所($relFile)からの相対で解決する。
     */
    public function preview(string $relFile, string $source): Response
    {
        $urlFile = implode('/', array_map(static fn ($p) => ltrim($p, '_'), explode('/', $relFile)));
        $entry = PageIndex::entry($this->config, $relFile, $source, time(), $urlFile);
        $this->useLanguage($this->config->isMultilingual() ? $entry['lang'] : $this->config->baseLanguage());
        // 訳文で front matter に書いていない項目は、基本の言語のページから引き継ぐ(PageIndex::inherit と同じ)
        $original = $entry['lang'] !== $this->config->baseLanguage() ? $this->index()->all()->findByGroup($entry['group']) : null;
        if ($original !== null && $original['lang'] === $this->config->baseLanguage()) {
            $own = array_keys(FrontMatter::parse($source)['data']);
            foreach (['date', 'tags', 'thumbnail', 'order', 'nav', 'layout', 'pickup'] as $key) {
                if (!in_array($key, $own, true)) {
                    $entry[$key] = $original[$key];
                }
            }
        }
        return $this->renderPage($entry, $entry['url'], $source);
    }

    /**
     * @param array<string, mixed> $entry ページ索引の項目
     * @param ?string $source 本文(エディターのプレビュー)。省略時はファイルを読み、キャッシュを使う
     */
    private function renderPage(array $entry, string $url, ?string $source = null): Response
    {
        $relFile = $entry['relFile'];
        $group = $entry['group'] ?? $relFile; // 言語の印を除いたパス(about/index.en.md → about/index.md)
        $file = $this->config->contentDir() . '/' . $relFile;
        $index = $this->view;
        $base = $this->config->basePath();
        $preview = $source !== null;
        $key = $preview ? '' : sha1(implode('|', [$relFile, $url, $base, filemtime($file), $index->hash, $this->site->fingerprint()]));
        $name = 'pages/' . sha1($relFile . '|' . $this->prefix . $url) . '.html';

        $html = $preview ? null : $this->cache->get($name, $key);
        if ($html === null) {
            $source ??= (string) file_get_contents($file);
            $homeList = null;
            // 記事型カテゴリーの index.md とトップ(_site.yml の home.list)は、本文の下に一覧を付ける
            // (本文に ::: list を書いた場合はそちらを使う)
            if (!preg_match('/^:::\s*list\b/m', $source)) {
                $section = $group === dirname($group) . '/index.md' ? $this->postsSectionAt('/' . dirname($group) . '/') : null;
                $home = (array) $this->site->get('home', []);
                if ($section !== null) {
                    $source = rtrim($source) . "\n" . self::listMarkdown($section);
                } elseif ($group === 'index.md' && !empty($home['list'])) {
                    $names = array_values(array_map('strval', (array) $home['list']));
                    $homeList = self::listMarkdown([
                        'dir' => implode(',', $names),
                        'view' => ($home['view'] ?? 'tiles') === 'list' ? 'list' : 'tiles',
                        'tags' => array_filter(array_map(fn ($n) => $this->site->section($n)['tags'] ?? [], $names)),
                        'per_page' => max(0, (int) ($home['per_page'] ?? 0)),
                    ]);
                    $source = rtrim($source) . "\n" . $homeList;
                }
            }
            $page = Markdown::render($source, $relFile, $this->renderContext());
            // トップのテーマ(home)は、本文(スライダーなど)と一覧を分けて表示できるよう、別々にも変換して渡す
            $home = $homeList === null ? null : [
                'intro' => Markdown::render(substr($source, 0, -strlen($homeList)), $relFile, $this->renderContext())['html'],
                'list' => Markdown::render($homeList, $relFile, $this->renderContext())['html'],
            ];
            $html = Layout::render($this->site, $index, [
                'title' => $page['title'],
                'content' => $page['html'],
                'currentUrl' => $url,
                'headings' => $page['headings'],
                'description' => isset($page['data']['description']) ? (string) $page['data']['description'] : null,
                'date' => $entry['collection'] !== null ? $entry['date'] : null,
                'hasH1' => (bool) array_filter($page['headings'], static fn ($h) => $h['depth'] === 1),
                'entry' => $entry,
                'data' => $page['data'],
                'pickup' => $group === 'index.md' ? $this->pickupHtml($relFile) : '',
                'home' => $home,
            ]);
            if (!$preview) {
                $this->cache->put($name, $key, $html);
            }
        }
        return Response::html(200, $html);
    }

    /** index.md がないときのトップページ(ページ一覧)。 */
    private function renderIndexPage(): string
    {
        $pages = $this->view->pages;
        $ctx = $this->renderContext();
        if ($pages) {
            $items = array_map(
                static fn ($p) => sprintf('<li><a href="%s">%s</a></li>', Layout::escape($ctx->href($p['url'])), Layout::escape($p['title'])),
                $pages,
            );
            $content = '<h1>' . Layout::escape($ctx->t('page_list')) . "</h1>\n<ul>\n" . implode("\n", $items) . "\n</ul>";
        } else {
            $content = '<h1>' . Layout::escape($ctx->t('no_pages')) . "</h1>\n<p>" . Layout::escape($ctx->t('no_pages_hint')) . '</p>';
        }
        return Layout::render($this->site, $this->view, ['title' => null, 'content' => $content, 'currentUrl' => '/']);
    }

    private function notFound(string $path): Response
    {
        // 言語ごとの _404.en.md があればそれ、なければ _404.md
        $dir = $this->config->contentDir();
        $language = $this->site->language();
        $custom = $this->config->isMultilingual() && is_file("{$dir}/_404.{$language}.md") ? "_404.{$language}.md" : '_404.md';
        $base = $this->config->basePath();
        $ctx = $this->renderContext();
        if (is_file("{$dir}/{$custom}")) {
            $page = Markdown::render((string) file_get_contents("{$dir}/{$custom}"), $custom, $ctx);
            $content = $page['html'];
            $title = $page['title'] ?? 'Not Found';
        } else {
            $content = sprintf(
                "<h1>%s</h1>\n<p>%s</p>\n<p><a href=\"%s\">%s</a></p>",
                Layout::escape($ctx->t('not_found_title')),
                $ctx->t('not_found_path', ['path' => Layout::escape(rawurldecode($base . $path))]),
                Layout::escape($ctx->href('/')),
                Layout::escape($ctx->t('back_to_top')),
            );
            $title = 'Not Found';
        }
        return Response::html(404, Layout::render($this->site, $this->view, [
            'title' => $title,
            'content' => $content,
            'currentUrl' => $path,
            'layout' => '404',
        ]));
    }

    /** @param array<string, string> $headers */
    private function withEtag(Response $response, array $headers): Response
    {
        $etag = '"' . substr(sha1($response->body), 0, 20) . '"';
        $responseHeaders = $response->headers + ['ETag' => $etag, 'Cache-Control' => 'no-cache'];
        $ifNoneMatch = $headers['if-none-match'] ?? '';
        if ($ifNoneMatch !== '' && in_array($etag, array_map('trim', explode(',', $ifNoneMatch)), true)) {
            return new Response(304, '', $responseHeaders);
        }
        return new Response($response->status, $response->body, $responseHeaders);
    }

    private function renderContext(): RenderContext
    {
        return RenderContext::forSite($this->site, $this->view);
    }

    private function index(): PageIndex
    {
        return $this->index ??= PageIndex::load($this->config, $this->cache);
    }
}
