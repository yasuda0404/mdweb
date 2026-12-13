# サイトの書き方リファレンス

[README に戻る](../README.md)

サイト定義(`_site.yml`)・ページの書き方・記法ブロック・多言語・テーマ・サーバーでの運用の詳しい説明です。

## サイト定義 `web/_site.yml`

フォルダが正で、このファイルはフォルダに表示名・種類・並び順を付けるだけです。全項目の例は [starter/web/_site.yml](../starter/web/_site.yml)。

```yaml
site:
  title: サンプル株式会社
  description: サイトの説明(検索結果や SNS に出る)
  url: https://example.com       # 公開する URL(OGP・sitemap.xml に使う)
  color: "#2563eb"               # 基調色
  logo_text: SAMPLE              # 文字のロゴ。画像なら logo: /shared/logo.svg
  company: { name: サンプル株式会社, address: …, tel: … }   # フッターの会社情報

home:                            # トップページ
  title: 大見出し
  links: [{ title: 実績を見る, url: /works/ }]
  list: [works, news]            # トップに並べるカテゴリー
  pickup: { heading: Pick Up, subheading: 注目記事 }   # 注目記事(下の「注目記事(Pick Up)」)

sections:                        # カテゴリー = web/ 直下のフォルダ。書いた順にメニューに並ぶ
  - dir: works
    title: Works
    type: posts                  # 記事: 日付の新しい順の一覧を /works/ に自動で作る
    view: tiles                  # 一覧の見せ方(tiles: サムネイル / list: 日付とタイトル)
    per_page: 12                 # 「もっと見る」で増やす件数
    tags: { web: Web, print: Print }   # 絞り込みボタン
    submenu: true                # 記事をサブメニューに出す(新しい順。submenu: 5 なら 5 件まで)
  - dir: about
    title: About
    type: pages                  # 固定ページ: 中のページがサブメニューになる
    order: [access, privacy]     # サブメニューの並び(省略時は front matter の order → タイトル順)

redirects:                       # 旧 URL からの転送(301)
  /old-page/: /about/
```

カテゴリーのその他の項目: `sub`(メニューの小見出し)、`top_link`(サブメニューの先頭にカテゴリーのトップを出すときの名前)、
`submenu`(記事型で記事をサブメニューに出す。下の「メニューのサブ項目」)、`footer_posts`(記事型で、フッターの欄に最新の記事をその件数だけ出す。下の「フッターの欄」)、`badge`(トップの一覧でサムネイルに付ける目印)、`menu: false`(メニューに出さない)、`layout`(レイアウト名)。

記事型カテゴリーに `index.md` を置くと、その本文の下に一覧が付きます。置かなければ一覧だけのページになります。
一覧は `/works/?tag=web` のように URL でタグを指定して開けます。`/sitemap.xml` も自動で出ます。

### メニューのサブ項目(ドロップダウン)

メニューの各カテゴリーの下に出るサブ項目は、カテゴリーの種類で決まります。

| カテゴリー | サブ項目 |
| --- | --- |
| 固定ページ型(`type: pages`) | 中のページ(設定は不要。並びは `order`) |
| 記事型(`type: posts`) | `submenu` を書いたときだけ、記事を新しい順に出す |

記事型の `submenu` の書き方:

| 書き方 | サブ項目に出るもの |
| --- | --- |
| `submenu: true` | すべての記事(新しい順) |
| `submenu: 5` | 新しい順に 5 件まで |
| 書かない | 出さない |

例: Works はすべての実績、News は新しい 5 件と一覧ページへのリンクを出す。

```yaml
sections:
  - dir: works
    title: Works
    type: posts
    submenu: true
  - dir: news
    title: News
    type: posts
    submenu: 5                   # 記事が増えてもメニューが長くなりすぎないよう件数を決める
    top_link: お知らせ一覧         # サブ項目の先頭に一覧ページ(/news/)へのリンクを出す
```

- 記事の表示名は、その記事の front matter の `title` です
- 記事を足す・消すと、サブ項目も自動で変わります
- `submenu` は mdweb 0.5.2 から使えます。古い版のエンジンでは無視されます(エラーにはならず、サブ項目が出ないだけ)
- `mise run new-site` で前に作ったサイトフォルダの `_site.yml` には、`submenu` は入っていません。使うときは上のように足してください

### フッターの欄

フッターには、メニューと同じカテゴリーが欄として並び、各欄の下にはヘッダーのサブ項目と同じものが出ます。
記事型のカテゴリーに `footer_posts` を書くと、その欄にはサブ項目の代わりに、最新の記事をその件数だけ並べます(0.7.0 から)。

```yaml
  - dir: news
    title: News
    type: posts
    submenu: true                # ヘッダーのサブ項目はすべての記事
    footer_posts: 3              # フッターの News 欄は最新の 3 件
```

### 注目記事(Pick Up)

記事の front matter に `pickup: true` を書くと注目記事になります。`_site.yml` の `home.pickup` を書くと、トップページの
Works & News(`home.list` の一覧)の上に「Pick Up」の欄ができ、注目記事だけを同じ見せ方で並べます(0.7.0 から)。

```yaml
home:
  list: [works, news]
  pickup:
    heading: Pick Up             # 欄の見出し(省略時は Pick Up)
    subheading: 注目記事
    list: [works]                # 対象のカテゴリー(省略時は home.list と同じ)
    per_page: 6                  # 「もっと見る」で増やす件数(省略時はすべて表示)
  heading: Works & News
```

- 注目記事が 1 つもなければ、Pick Up の欄は出ません
- 注目記事は Works & News の一覧にも、今までどおり出ます
- 訳文(`index.en.md`)には `pickup` を書かなくても、基本の言語のページの `pickup: true` を引き継ぎます。その言語だけ外すときは訳文に `pickup: false` と書きます
- トップ以外のページでは、本文に `::: list collection=works,news layout=tiles pickup=true` と書くと注目記事の一覧を出せます

## ページの書き方

front matter(先頭の `---` で囲んだ部分)に、ページの情報を書きます。

```markdown
---
title: 展示会に出展しました
date: 2026-11-23          # 記事は必須(一覧の並び順)
tags: [web]               # 記事のタグ(絞り込みに使う)
thumbnail: thumb.jpg      # 一覧・SNS に出す画像(ページのフォルダからの相対)
excerpt: 一覧や SNS に出す短い説明
description: 検索結果に出す説明(省略時は excerpt)
order: 10                 # 固定ページのメニューでの並び(小さいほど前)
nav: false                # メニュー・サイドメニューに出さない
pickup: true              # 注目記事(トップの Pick Up に出す)
---

本文(Markdown)
```

- 本文に `#` 見出しがなければ、`title` を見出しとして表示します
- リンクは `.md` ファイルへの相対パスでも書けます(`[アクセス](../access/index.md)`)
- GFM(表・タスクリスト・取り消し線)に対応。コードはブラウザ側で色付けします
- Markdown 内の生 HTML はそのまま出力されます。信頼できる人が書いたページだけを置いてください

**記法ブロック**(`:::` で始まり `:::` で終わる):

```markdown
::: youtube 8EIX7yYiOKw       (vimeo / niconico も同様)
:::

::: map 兵庫県神戸市中央区元町通5丁目3-16
:::

::: note
注記ボックス(中は Markdown)
:::

::: columns 1-3 2-3
左の列
---
右の列
:::

::: gallery                             (画像のギャラリー。幅に合わせて並べる)
![](photo1.jpg)
![](photo2.jpg)
:::

::: gallery 3x2                         (横 3 枚 x 縦 2 段のグリッド。最初の 6 枚を表示し、スマートフォンでは横 1 枚で縦に並べる)
![説明](photo1.jpg)
…
:::

::: slider                              (スライダー。画像を 1 枚ずつ表示し、「前へ」「次へ」ボタンで切り替える。0.10.0 から)
![説明](slide1.jpg)
![説明](slide2.jpg)
:::

::: slider auto=5                       (5 秒ごとに自動で切り替える。「前へ」「次へ」ボタンでも切り替えられる。ratio=4:3 で縦横比(既定は 16:9))
![説明](slide1.jpg)
…
:::

::: accordion                           (アコーディオン。見出しごとに、クリックで縦に開閉する項目になる。0.9.0 から)
## 営業時間は？
平日 9 時から 18 時です。
## 駐車場はありますか？
ありません。近くのコインパーキングをご利用ください。
:::

::: accordion 詳しく見る                 (見出しを書かなければ、引数を見出しにした 1 項目)
折りたたんでおく本文
:::

::: accordion                           (本文には画像・表・動画・地図・ギャラリーなども書ける)
## アクセス
![外観](photo.jpg)
### 電車で来るとき                        (いちばん浅い見出しより深い見出しは、本文の小見出しになる)
| 駅 | 徒歩 |
| --- | --- |
| 元町 | 5 分 |
::: map 兵庫県神戸市中央区元町通5丁目3-16
:::
:::

::: list collection=news limit=5        (記事の一覧。layout=tiles でサムネイル付き、tag=xxx で絞り込み、pickup=true で注目記事だけ)
:::
```

ギャラリーの画像をクリックすると拡大表示になり(`3x2` などの枚数の指定と拡大表示は 0.8.0 から)、「閉じる」ボタン(英語のページでは「Close」)・Esc キー・背景のクリックで元に戻ります。
画像の説明(`![説明](…)` の説明)は、拡大表示の下に出ます。

スライダーは、画像の下の点の印でも切り替えられ、スマートフォンではスワイプでも動きます。画像の説明は画像の下に重ねて出ます。
自動で切り替えるとき(`auto=秒数`)は、点の印の横に一時停止ボタンが出ます。マウスを載せている間・キーボードで操作している間も止まり、
「前へ」「次へ」を押すと、そこから数え直します。画像は枠(既定は 16:9)に合わせて切り抜くので、同じ縦横比の画像をそろえるときれいです。

トップページ(`web/index.md`)の本文は、見出しの下・注目記事(Pick Up)の上に出ます。スライダーを置くのに向いています(スターターのトップに見本があります)。

## 多言語のサイト

ページの訳文を、元のページと同じフォルダに、ファイル名に言語の印を付けて置きます。画像などは各言語で共通です。

```
web/
├── index.md              基本の言語(site.lang)  → /
├── index.en.md           英語                    → /en/
└── about/
    ├── index.md          → /about/
    ├── index.en.md       → /en/about/
    ├── privacy.md        → /about/privacy/(英語版がなければ、英語のメニュー・一覧には出ない)
    └── access/
        ├── index.md      → /about/access/
        ├── index.en.md   → /en/about/access/
        └── map.png       各言語で共通の画像(本文には ![地図](map.png) と書く)
```

### 設定

```yaml
site:
  title: { ja: サンプル株式会社, en: Sample Inc. }   # 値は言語ごとに書ける(書かなければ全言語で同じ)
  lang: ja                         # 基本の言語。ファイル名に言語の印がないページの言語で、URL に印を付けない

languages:                         # 書いた順に言語の切り替えに並ぶ
  ja: { label: 日本語 }
  en:
    label: English
    home: { title: Welcome }       # その言語だけ値を上書きする(site・home・strings)

untranslated: hide                 # 訳がないページ: hide(その言語では出さない)/ fallback(基本の言語の本文を、案内を付けて出す)

sections:
  - dir: about
    title: { ja: 会社概要, en: About }
    type: pages
```

- **基本の言語は自由に決められます**。英語で書く人なら `lang: en` にして、`index.md` を英語、日本語訳を `index.ja.md` にします
- `languages` に書く名前は、ファイル名の印と URL の印(`/en/`)です。HTML の `lang` と違う名前にしたいときは `hreflang` を書きます
  (例: `jp: { label: 日本語, hreflang: ja }` → `index.jp.md`、`/jp/`、`<html lang="ja">`)。言語のコードとしては `ja` が正しい書き方です
- 基本の言語でも、印を付けたファイル名(`index.ja.md`)で書けます。`index.md` と両方あると `index.ja.md` を使います(`mise run check` でエラーになります)
- `languages` を書かなければ、今までどおり 1 つの言語のサイトです(`index.en.md` も普通のページ名として扱います)
- 値を `{ ja: …, en: … }` と書くと言語ごとの値になるのは、キーがすべて `languages` の名前のときです。
  タグの名前などに言語と同じ名前(`en` など)を使うと、言語ごとの値と見分けられないので避けてください
- 言語と同じ名前のフォルダ(`web/en/`)は作らないでください。その言語の URL と重なります

### ページの書き方

訳文では、front matter の `date`・`tags`・`thumbnail`・`order`・`nav`・`layout`・`pickup` を省くと、基本の言語のページの値を使います。
`title`・`excerpt`・`description` と本文だけ書けば済みます。

```markdown
---
title: Our website is now open
---
本文…
```

- 本文のリンクは、その言語のページがあれば自動でその言語の URL になります(英語のページの `/about/` → `/en/about/`、`../access/index.md` → `/en/about/access/`)。
  訳がなければ基本の言語のページを指します。ほかの言語のページを指したいときは `/ja/about/` のように印を付けて書きます
- 画像・PDF などのファイルへのリンクには印を付けません
- 基本の言語にない記事(英語だけのお知らせ)も置けます: `news/2026-11-20-expo/index.en.md`
- ページが見つからないときの本文は、言語ごとに `_404.en.md` を置けます

### 表示されるもの

- メニュー・一覧・パンくず・サブメニューは、その言語のページだけで作ります。その言語のページが 1 つもないカテゴリーはメニューに出しません
- ヘッダーに言語の切り替えが出ます。いま見ているページの各言語版へのリンクで、訳がない言語ではその言語のトップへのリンクになります
- `<html lang>`・`og:locale`、訳がある言語の `<link rel="alternate" hreflang>`(`site.url` があるとき)、`/sitemap.xml` の各言語の URL を出します
- テーマ・エンジンの文言(「一覧へ」「もっと見る」など)は、言語ごとの辞書から選びます(`engine/i18n/ja.yml`・`en.yml`)。
  辞書がない言語は英語になります。サイトごとに変えたいときは `_site.yml` の `strings`(例: `strings: { more: { ja: さらに表示, en: Load more } }`)。
  ほかの言語の辞書は `web/_theme/i18n/<言語>.yml` に置けます(キーは `engine/i18n/en.yml` を参照)

## 見た目(テーマ)

エンジンには、飾りの少ない標準テーマ(`standard`)が入っています。`_site.yml` の色・ロゴ・会社情報・トップの見出しで調整できます。

- サイト独自の見た目にしたいとき: `web/theme/site.css` を置くと、標準テーマの CSS(`assets/standard.css`)の後に読み込まれます。
  Web フォントは `site.css` の先頭で `@import` します
- 標準テーマの CSS を使わず、`site.css` だけで見た目を決めたいとき: `_site.yml` の `site:` に `standard_css: false` を書きます
  (HTML の構造とクラス名は標準テーマのテンプレートのもの)
- `assets/` の中の CSS はエンジンの更新で上書きされるので、直接書き換えないでください
- レイアウトを変えたいとき: `web/_theme/layouts/<名前>.php` や `web/_theme/partials/<名前>.php` を置くと、
  同じ名前の標準テーマのファイルの代わりに使われます(元にするファイルは `engine/themes/standard/`)

レイアウトの名前: `home`(トップ)、`default`(固定ページ)、`post`(記事)、`list`(カテゴリーの自動一覧)、`404`。
カテゴリー名のレイアウト(`news.php` など)を置くと、そのカテゴリーの記事に使われます。

## サーバーでの運用

設置と更新の基本の手順は README の[サーバーに公開する](../README.md#サーバーに公開する)にあります。ここでは、その補足です。

**更新用 zip がサーバー上で上書き展開できないとき**: サーバーのファイルマネージャーなどで展開しても、
既にあるファイルが置き換わらないことがあります。その場合は次のどちらかで更新します。

- 既存の `_mdweb/` と `assets/` のフォルダを削除してから、更新用 zip を展開する。
  削除するのはこの 2 つだけです。`.htaccess`、`_site.yml`、`_theme/`、`theme/`、`shared/`、ページのフォルダは消さないでください。
  `_mdweb/cache/` も一緒に消えますが、次のアクセスで作り直されます。削除から展開までの間はサイトが表示されません。
- SSH が使える場合は、zip を置いたフォルダで `unzip -o mdweb-<版>-update.zip` を実行する(`-o` で確認なしに上書き)。

更新後、表示が変わらないときはブラウザで再読み込み(Mac は Command + Shift + R)して、古い CSS・JS を読み直してください。

**Basic 認証**: `.htaccess` の先頭の「サイトごとの設定」欄にある 4 行の `# ` を外し、パスワードファイルの場所を書きます。
パスワードファイルは `htpasswd -nB <ユーザー名>` で作れます。

**別の URL として見せる**: サブフォルダ(例: `example.com/md1/`)に置いて `example.com/` として見せるときは、次のようにします。
今のサイトを残したまま `md1/` で作り込み、最後にドメイン直下の .htaccess を書き換えて切り替える、という使い方ができます。

1. `md1/` の `_site.yml` に `base_path: ""` を書きます(リンクを `/md1/…` ではなく `/…` で作るようにします)
2. `md1/_mdweb/cache/` の中身を消します
3. ドメイン直下の .htaccess で、すべてのリクエストを `md1/` に回します

   ```apache
   RewriteEngine On
   RewriteCond %{REQUEST_URI} !^/md1/
   RewriteRule ^(.*)$ /md1/$1 [L]
   ```

   ドメイン直下に残したいファイル(`favicon.ico`、`robots.txt`、所有権の確認ファイルなど)やフォルダは、`md1/` に移すか、
   `RewriteCond %{REQUEST_URI} !^/残したいパス` を足して書き換えの対象から外します。元に戻すときは、元の .htaccess に戻すだけです

キャッシュは `_mdweb/cache/` にあり、中身を消せば作り直されます。

**安全のために**

- Markdown 内の生 HTML(`<script>` を含む)はそのまま出力されます。ページを書くのは信頼できる人だけにしてください
- 公開フォルダに置いた `.php` などのプログラムは実行されず、`.yml`・`.bak`・`~` で終わるバックアップなども 404 になります(0.5.1 から)。
  それ以外のファイル(画像・PDF・zip など)はそのまま公開されるので、アップロードに使った zip や作業用のファイルは置いたままにしないでください
- `_` や `.` で始まるファイル・フォルダ(`_site.yml`、`.htpasswd` など)は外から見えません
- 0.5.1 で `.htaccess` を変えました。0.5.0 以前から更新するときは、新しい `.htaccess` の「サイトごとの設定」欄に
  今の設定(Basic 認証など)を写してから差し替えてください

**旧形式のサイト**: `_site.yml` の代わりに `_site/config.yml`(と `menu.yml`・`tags.yml`)を置いたサイトも、そのまま表示できます
(URL は末尾スラッシュなし、エンジン同梱のドキュメント風レイアウト)。
