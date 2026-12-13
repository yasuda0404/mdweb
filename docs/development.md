# mdweb エンジンの開発

## 準備

PHP 8.4 以上(おすすめは php@8.4)と Composer は Homebrew で入れ、mise のタスクで操作します(Windows の手順や詳しい説明は [README の「インストールと環境設定」](../README.md#インストールと環境設定))。

```bash
brew install php@8.4 composer
mise trust
mise exec -- composer install
```

| コマンド | 内容 |
| --- | --- |
| `mise run dev` | 雛形サイト(`starter/web/`)を http://127.0.0.1:3001/ で表示(キャッシュなし、保存してリロードで反映) |
| `mise run test` | テスト(PHPUnit) |
| `mise run package` | サーバーに置く zip を `build/` に作る(初回設置用 `mdweb-<版>.zip` と更新用 `mdweb-<版>-update.zip`) |
| `mise run new-site <フォルダ>` | 雛形から新しいサイトフォルダを作る |
| `mise run edit [サイトのフォルダ]` | エディターを http://127.0.0.1:3100/_edit/ で開く(省略時は `starter/web`。例: `../example-site`) |
| `mise run editor-build` | エディターの画面(`editor/ui/`)をビルドして `editor/public/` に書き出す(Node 22。mise が入れる) |
| `mise run editor-watch` | 画面のソースを保存するたびにビルドし直す(`mise run edit` と一緒に動かし、ブラウザをリロード) |

版は `engine/src/Config.php` の `VERSION`。キャッシュのキーに含まれるので、版を上げると本番のキャッシュも作り直されます。

## 構成

```
engine/              エンジン(本番では _mdweb/ として置く)
  index.php          入口
  router.php         ローカル用ルーター(本番の .htaccess と同じ振り分け。本番には置かない)
  src/
    App.php          リクエスト → ページ・自動一覧・転送・sitemap.xml・404
    Config.php       サイト定義(_site.yml、旧形式の _site/config.yml)
    PageIndex.php    全ページの索引(URL・タイトル・日付・タグ・サムネイル)。ファイルの更新で作り直す
    SiteNav.php      メニュー・パンくず・子ページ
    Layout.php       テーマのレイアウトを探して描画
    Markdown.php     Markdown → HTML(リンク・画像のパスをページからの相対で解決)
    Directives.php   記法ブロック(::: youtube など)
  themes/standard/   標準テーマ(_site.yml の形式の既定)
  themes/docs/       ドキュメント風レイアウト(旧形式の既定、どのテーマにもレイアウトがないときの最後の手段)
public/              公開フォルダに置くもの(.htaccess、assets/ = 標準テーマ・記法ブロックの CSS・JS)
starter/             新しいサイトの雛形(web/ と mise.toml)
tools/               サイトフォルダから呼ぶコマンド(new・check・changes・new-site)と、WordPress からの移行
editor/              エディター(ローカル専用。リリース zip には入れない)
  server.php         入口。router.php が MDWEB_EDITOR=1(mise run edit)のときだけ /_edit/ をここに回す
  src/               API(Api.php)、web/ の読み書き(Workspace.php)、新しいページ(PageCreator.php。tools/new.php と共通)、サイトの切り替え(Sites.php)
  ui/                画面のソース(TypeScript + Vite + CodeMirror 6)
  public/            ビルドした画面(git に入れる。エディターを使うだけなら Node は要らない)
tests/               テスト(tests/fixtures/legacy-site は旧形式のサイト、tests/Editor はエディターの API)
scripts/package.sh   リリース zip の作成
```

## エディターのしくみ

- `tools/edit.php` が、指定されたフォルダ(サイトフォルダなら中の `web/`)を `MDWEB_CONTENT_DIR` にして PHP の内蔵サーバーを起動する。
  `MDWEB_EDITOR=1` のときだけ、`engine/router.php` が `/_edit/` を `editor/server.php` に回す(`mise run dev` では出ない)
- 画面でのサイトの切り替え(`editor/src/Sites.php`): 候補は mdweb と同じ階層の `_site.yml` を持つサイト・`starter/web`・起動時のフォルダ。
  選んだサイトは状態ファイル(`MDWEB_EDITOR_STATE`。一時フォルダの `mdweb-editor-<ポート>.json`)に書き、router.php がリクエストのたびに読んで `MDWEB_CONTENT_DIR` にする。
  画面からは候補のフォルダしか選べない
- プレビューは `App::preview()` で、保存していない本文をそのままエンジンで描画する(キャッシュは使わない)。
  下書き(`_` で始まるフォルダ)は `_` を外した場所に公開したものとして描画し、画像は実際の場所から読む
  (エディターのときだけ、router.php が `_` の付くパスの画像なども返す)
- API はループバックの Host・同じ Origin・`X-Mdweb-Editor` ヘッダーを確かめる(ほかのサイトのページからの書き込みと DNS リバインディングを防ぐ)。
  ファイルは公開フォルダの中だけ(`..`・`.` で始まる要素・外を指すシンボリックリンクは断る)。保存は開いたときの更新時刻と比べ、違えば 409
- 訳文(`editor/src/Translations.php`): ファイル名の言語の印は `PageIndex::languageOf()` と同じ決まりで読む。
  基本の言語のページから作る訳文では、`PageIndex::inherit()` が引き継ぐ項目(`Translations::INHERITED`)を front matter から除く。
  この 2 つの一覧を変えるときは、`App::preview()` の一覧もそろえる
- 下訳: 共通の部分(指示文・コードブロックの退避と復元・訳文の確かめ)は `editor/src/LlmTranslator.php`。
  `{title, excerpt, description, body}` を同じ形の JSON で受け取る。コードブロックは `[[MDWEB-CODE-n]]` に置き換えて送り、戻ってきたら元に戻す。
  各社の違いはサブクラスの `complete()` に書き、`editor/src/Translators.php` が API キーのあるものだけを並べる(画面の選択肢はこの一覧)。
  - Gemini(`GeminiTranslator`): `models/<モデル>:generateContent` を `responseMimeType: application/json` と `responseSchema` で呼ぶ(curl)。
    キーは `GEMINI_API_KEY`(なければ `GOOGLE_API_KEY`)、モデルは `GEMINI_MODEL`、偽のサーバーは `MDWEB_GEMINI_ENDPOINT`
  - OpenAI(`OpenAiTranslator`): Responses API(`/v1/responses`)を `text.format` の `json_schema`(strict)で呼ぶ(curl)。
    キーは `OPENAI_API_KEY`、モデルは `OPENAI_MODEL`、偽のサーバーは `MDWEB_OPENAI_ENDPOINT`
  - Claude(`ClaudeTranslator`): 公式の PHP SDK(`anthropic-ai/sdk`。開発用の依存なのでリリースの zip には入らない)で、
    ストリーミング・`output_config.format` の `json_schema`・effort `medium`・server-side fallback(`fallbacks: "default"`)で呼ぶ。
    キーは `ANTHROPIC_API_KEY`、モデルは `CLAUDE_MODEL`、偽のサーバーは `MDWEB_CLAUDE_ENDPOINT`。テストは SDK に Guzzle の MockHandler を持たせる
  訳すあいだもプレビューに答えられるよう、`tools/edit.php` は `PHP_CLI_SERVER_WORKERS=4` で起動する
- サーバーへ送る(`editor/src/Deployer.php`): `rsync -rc --itemize-changes` を `proc_open` で配列のまま呼ぶ(シェルを通さない)。
  送り先は `_site.yml` の `editor.deploy`(`host`・`path`・`site_yml`)。host と path は記号や空白を断る(ssh のオプションやサーバー側のシェルに解釈されないように)。
  SSH は `-o BatchMode=yes` でパスワードを尋ねない。`--delete` は使わない。送る・送らないの決まりは `Deployer::filters()`(rsync の include/exclude。先に書いたものが優先)。
  macOS の rsync(openrsync)で動くことを確かめている。テストは送り先を手元のフォルダにして本物の rsync を使う
- 画面のソースを変えたら `mise run editor-build` を実行し、`editor/public/` もコミットする
- 将来サーバーで動かす(オンライン編集)ときは、`checkRequest()` をログインと CSRF トークンに置き換え、保存前の版を残す仕組みを足す

## テーマのテンプレートで使える変数

| 変数 | 中身 |
| --- | --- |
| `$content` | 本文の HTML |
| `$title`、`$showTitle` | ページのタイトル、本文に # 見出しがないか(テンプレートが見出しを出すべきか) |
| `$date` | 記事の日付 |
| `$page` | 索引の項目(`url`・`collection`・`tags`・`thumbnail` …)と front matter(`$page['data']`) |
| `$menu` | メニュー `[{title, url, sub?, children: [{title, url}]}]` |
| `$langSwitch` | 言語切り替え `{title, url}` または null |
| `$breadcrumbs` | パンくず `[{title, url}]`(トップから現在のページまで) |
| `$section`、`$sections` | 現在のカテゴリー、全カテゴリー(`_site.yml` の sections) |
| `$childrenOf('/about/')` | そのページのすぐ下のページ(カテゴリーの order の順) |
| `$index` | ページ索引(`$index->collection(['news'])` で記事を新しい順に) |
| `$tagLabels` | タグの表示名 |
| `$cfg('キー')` | サイト設定(`site:` の中身は `site_title`・`site_url`・`color` などとして平らに入っている) |
| `$url('/path/')`、`$e()`、`$isCurrent('/path/')`、`$partial('名前', [変数])` | URL(base 付き)、エスケープ、現在地の判定、部品の読み込み |

## リリース

1. `Config::VERSION` を上げる
2. `mise run test`
3. `mise run package` → `build/mdweb-<版>.zip`、`build/mdweb-<版>-update.zip`
4. `.htaccess`(`public/.htaccess`)を変えた版は、更新手順でその旨を伝える
