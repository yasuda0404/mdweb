# mdweb

**フォルダに Markdown ファイルを置くだけで、ふつうのウェブサイトになる** PHP のエンジンです。
データベースも管理画面のインストールも要りません。PHP が動く共有レンタルサーバー(heteml など)に置いて使います。

- ページは Markdown のファイル。フォルダの構成が、そのまま URL とメニューになります
- 記事の一覧・メニュー・パンくず・サイトマップ・OGP は自動で作ります
- YouTube・地図・ギャラリー・スライダー・アコーディオンなどを、短い記法で埋め込めます
- 日本語・英語など、多言語のサイトも作れます
- 自分のパソコンで動く**エディター**で、仕上がりをプレビューしながら書けます
- (オプション)エディターから LLM(Gemini・OpenAI・Claude)の API で訳文の下書きを作れます

## 目次

- [しくみ](#しくみ)
- [インストールと環境設定](#インストールと環境設定)
- [基本の使い方](#基本の使い方)
- [オプション: LLM API で訳文の下書きを作る](#オプション-llm-api-で訳文の下書きを作る)
- [オプション: エディターからサーバーへ送る](#オプション-エディターからサーバーへ送る)
- [詳しい資料](#詳しい資料)
- [ライセンス](#ライセンス)

## しくみ

mdweb は、**エンジン**(このリポジトリ)と、**サイトフォルダ**(サイトごとに 1 つ)に分けて使います。

```
作業用のフォルダ/
├── mdweb/              エンジン(このリポジトリ)
└── example-site/       サイトフォルダ(mise run new-site で作る。サイトごとに git で管理するとよい)
    ├── web/            ★ サーバーの公開フォルダと同じ中身。ここにページを書く
    └── mise.toml       作業用のコマンド
```

`web/` の中は、**フォルダの構成 = URL = メニューの構成** です。

```
web/
├── _site.yml               サイトの設定(サイト名・メニューの並び・色など)
├── index.md                トップページ               → /
├── about/                  カテゴリー「About」(固定ページ)
│   ├── index.md            → /about/
│   └── access/
│       ├── index.md        → /about/access/
│       └── map.png         このページの画像。本文では ![地図](map.png)
├── news/                   カテゴリー「News」(記事。日付の新しい順に一覧ができる)
│   └── 2026-11-01-open/
│       ├── index.md        → /news/2026-11-01-open/
│       └── photo.jpg
└── shared/                 複数のページで使う画像・PDF など → /shared/logo.svg
```

覚えておくルールは 4 つだけです。

1. **1 ページ = 1 フォルダ**。フォルダの中に `index.md` と、そのページで使う画像・PDF などを置きます。
   本文からはファイル名だけで参照できます(`![説明](photo.jpg)`)
2. 複数のページで使うファイルは `shared/` に置き、`/shared/ファイル名` で参照します
3. ページを置けば、すぐに公開されます。メニュー・一覧・パンくずも自動で変わります
4. `_` で始まるファイル・フォルダは公開されません(下書きや設定に使います)

## インストールと環境設定

自分のパソコンでサイトを作って確かめるための準備です。サーバーへの設置は[サーバーに公開する](#サーバーに公開する)で説明します。

### 必要なもの

| ソフト | 用途 |
| --- | --- |
| **PHP 8.4 以上**(`mbstring` 拡張) | ページの表示・エディター。サーバー側は PHP 8.3 以上で動きます |
| **[Composer](https://getcomposer.org/)** | エンジンが使うライブラリを入れる |
| **[mise](https://mise.jdx.dev/)** | `mise run dev` などのコマンドを動かす |
| **Git** | mdweb を取得する |

> mise は、フォルダごとのコマンドや環境変数をまとめるツールです。mdweb のコマンドはすべて `mise run ○○` の形で動かします。

### macOS

[Homebrew](https://brew.sh/) で入れます。

```bash
brew install git mise composer   # composer と一緒に PHP(最新版)も入ります
brew install php@8.4             # (おすすめ)サーバーに近い PHP 8.4 で確かめたいとき
```

mdweb を取得して、ライブラリを入れます。

```bash
git clone https://github.com/yasuda0404/mdweb.git
cd mdweb
mise trust                       # このフォルダの mise.toml を信頼する(初回だけ)
mise exec -- php -v              # 使われる PHP の版を確かめる(8.4 以上ならよい)
mise exec -- composer install    # engine/vendor/ ができる
```

- Homebrew の `php@8.4` が入っていればそれを、なければ PATH にある `php` を使います
- `composer` は `mise exec --` を付けて実行すると、`mise run dev` と同じ PHP で動きます

### Windows

> Windows の手順は、実機ではまだ確かめていません。

**1. Git と mise を入れる**(PowerShell)

```powershell
winget install Git.Git
winget install jdx.mise
```

**2. PHP 8.4 以上を入れる**

1. https://windows.php.net/download/ から PHP 8.4 以上の **VS17 x64 Non Thread Safe** の zip をダウンロードし、`C:\php84` に展開します
2. `C:\php84\php.ini-development` を複製して `C:\php84\php.ini` にし、次の行の先頭の `;` を消します

   ```ini
   extension_dir = "ext"
   extension=mbstring
   extension=openssl
   extension=zip
   ```

3. `C:\php84` を環境変数 PATH に足します(次の Composer のインストーラーでも足せます)

**3. Composer を入れる**

https://getcomposer.org/download/ の `Composer-Setup.exe` を実行し、PHP の場所に `C:\php84\php.exe` を指定します。

**4. mise のコマンドを Git の bash で動かす**

mdweb のコマンドは bash の書き方で書いてあります。mise の全体設定(`%USERPROFILE%\.config\mise\config.toml`)に次を書きます。

```toml
[settings]
windows_default_inline_shell_args = '"C:/Program Files/Git/bin/bash.exe" -o errexit -c'
```

(`bash` とだけ書くと WSL の `bash.exe` が使われることがあるので、Git の bash の場所を書きます)

**5. mdweb を取得して、ライブラリを入れる**(新しく開いたターミナルで)

```bash
git clone https://github.com/yasuda0404/mdweb.git
cd mdweb
php -v               # PHP 8.4 以上と出ることを確かめる
mise trust
composer install
```

- PATH を変えずに、このフォルダだけで PHP の場所を決めたいときは、`mise.local.toml` に `[env]` と `_.path = ["C:/php84"]` を書きます
- `mise run package`(サーバーに置く zip を作る)は `zip` コマンドを使うため、Git for Windows だけでは動きません

### 動作を確かめる

```bash
mise run dev         # http://127.0.0.1:3001/ を開くと、見本のサイトが表示される
```

止めるときは Ctrl+C です。環境が足りないとき(PHP が古い、`mbstring` がない、`composer install` をしていない)は、直し方を表示して止まります。

## 基本の使い方

### サイトを作る

mdweb のフォルダで、新しいサイトフォルダを作ります。見本のページが入った雛形が写されます。

```bash
cd mdweb
mise run new-site ../example-site
cd ../example-site
mise trust
mise run dev         # http://127.0.0.1:3001/ で表示
```

まず `web/_site.yml` を開いて、サイト名・説明・基調色などを書き換えます。

```yaml
site:
  title: サンプル株式会社
  description: サイトの説明(検索結果や SNS に出る)
  url: https://example.com       # 公開する URL
  color: "#2563eb"               # 基調色
  logo_text: SAMPLE              # 文字のロゴ。画像なら logo: /shared/logo.svg

sections:                        # カテゴリー = web/ の直下のフォルダ。書いた順にメニューに並ぶ
  - dir: news
    title: News
    type: posts                  # 記事: 日付の新しい順の一覧を /news/ に自動で作る
  - dir: about
    title: About
    type: pages                  # 固定ページ: 中のページがサブメニューになる
```

すべての項目は [サイトの書き方リファレンス](docs/reference.md#サイト定義-web_siteyml) にあります。

### ページを書く

ページは、先頭に**ページの情報**(front matter。`---` で囲んだ部分)を書いた Markdown ファイルです。

```markdown
---
title: 展示会に出展しました
date: 2026-11-23          # 記事では必須(一覧の並び順)
thumbnail: photo.jpg      # 一覧や SNS に出す画像
---

11 月 20 日から 3 日間、展示会に出展しました。

![会場の様子](photo.jpg)

::: youtube 8EIX7yYiOKw
:::
```

- ページのフォルダと雛形は、コマンドでも作れます: `mise run new news "展示会に出展しました" expo`
  (記事なら `news/<今日の日付>-expo/index.md` ができます)
- `:::` で始まる**記法ブロック**で、YouTube・地図・ギャラリー・スライダー・アコーディオン・列の分割・記事の一覧などを入れられます。
  書き方は [ページの書き方](docs/reference.md#ページの書き方) にあります
- `mise run dev` で表示しているあいだは、ファイルを保存してブラウザを再読み込みすると、すぐ反映されます

### エディターで書く

テキストエディターで直接書いてもかまいませんが、ブラウザで使う専用のエディターもあります。
ページの情報を入力欄で書き、公開したときの見た目をプレビューで確かめながら本文を書けます。

```bash
mise run edit        # サイトフォルダの中で実行する。http://127.0.0.1:3100/_edit/ を開く
```

- 自分のパソコンの中だけで動きます(サーバーには置きません)
- 新しいページの作成、画像の追加(ドラッグ&ドロップ)、下書き・公開の切り替え、多言語の訳文の作成ができます
- mdweb のフォルダから `mise run edit ../example-site` としても起動できます

使い方の詳細は [エディターの使い方](docs/editor.md) にあります。

### 点検する

公開する前に、リンク切れなどを点検できます。

```bash
mise run check
```

存在しない画像やリンク、同じ URL になるページ、ほかのページのフォルダの画像を使っている箇所、どこからも使われていないファイルを知らせます。

### サーバーに公開する

サーバーには、**エンジンの zip** と、サイトフォルダの **`web/` の中身** を置きます。

**サーバーの条件**: PHP 8.3 以上と `.htaccess`(Apache の mod_rewrite)が使えること。

**初めて置くとき**

1. mdweb のフォルダで、サーバーに置く zip を作ります

   ```bash
   mise run package   # build/mdweb-<版>.zip(初回用)と build/mdweb-<版>-update.zip(更新用)ができる
   ```

2. サーバーのコントロールパネルで、公開するドメインの PHP を 8.3 以上にします
3. 初回用の zip(`.htaccess`・`_mdweb/`・`assets/` が入っています)を、サーバーの公開フォルダに展開します
4. サイトフォルダの `web/` の**中身**を、同じ公開フォルダにアップロードします(FTP など)

**ページを更新したとき**

```bash
mise run changes     # 前回アップロードしてから変わったファイルを表示する
# 表示されたファイルをアップロードしたら
mise run uploaded    # アップロードが済んだ印を付ける(次の changes はここから)
```

手元で消したファイルは、サーバーからも手で消してください。
エディターから直接送ることもできます([オプション: エディターからサーバーへ送る](#オプション-エディターからサーバーへ送る))。

**エンジンを更新したとき**

更新用の zip(`mdweb-<版>-update.zip`)を公開フォルダに展開して上書きします。
`_mdweb/` と `assets/` だけが入っていて、`.htaccess` や `_site.yml` は含まないので、サイトの設定は消えません。

上書きできないとき、Basic 認証のかけ方、サブフォルダに置いて別の URL で見せる方法、安全のための注意は
[サーバーでの運用](docs/reference.md#サーバーでの運用) にあります。

### コマンド一覧

サイトフォルダで使うコマンド:

| コマンド | 内容 |
| --- | --- |
| `mise run dev` | `web/` を http://127.0.0.1:3001/ で表示する |
| `mise run edit` | エディターを http://127.0.0.1:3100/_edit/ で開く |
| `mise run new <カテゴリー> "<タイトル>" [名前]` | ページのフォルダと雛形を作る |
| `mise run check` | リンク切れ・画像切れなどを点検する |
| `mise run changes` | 前回アップロードしてから変わったファイルを表示する |
| `mise run uploaded` | アップロードが済んだ印を付ける |

mdweb のフォルダで使うコマンド:

| コマンド | 内容 |
| --- | --- |
| `mise run new-site <フォルダ>` | 雛形から新しいサイトフォルダを作る |
| `mise run edit [サイトフォルダ]` | エディターを開く(省略すると見本のサイト) |
| `mise run package` | サーバーに置く zip を `build/` に作る |
| `mise run dev` | 見本のサイト(`starter/web/`)を表示する |

## オプション: LLM API で訳文の下書きを作る

多言語のサイトでは、エディターで訳文(`index.en.md` など)を作るときに、LLM の API で**下訳**(訳文の下書き)を入れられます。
使えるのは **Gemini・OpenAI(GPT)・Claude** で、API キーを設定したものだけがエディターの選択肢に出ます。設定しなくても、エディターのほかの機能はすべて使えます。

### 準備 1: サイトを多言語にする

`_site.yml` に `languages` を書きます(詳しくは [多言語のサイト](docs/reference.md#多言語のサイト))。

```yaml
site:
  lang: ja                         # 基本の言語(index.md の言語)
languages:
  ja: { label: 日本語 }
  en: { label: English }
```

### 準備 2: API キーを作る

使いたい LLM の API キーを作ります。1 つだけでも、いくつでもかまいません。API の利用料は、それぞれの会社から請求されます。

| LLM | API キーを作るところ | キーの環境変数 | モデルを変える環境変数(既定のモデル) |
| --- | --- | --- | --- |
| Gemini | [Google AI Studio](https://aistudio.google.com/apikey) | `GEMINI_API_KEY` | `GEMINI_MODEL`(`gemini-4-hydrogen`) |
| OpenAI(GPT) | [OpenAI Platform](https://platform.openai.com/api-keys) | `OPENAI_API_KEY` | `OPENAI_MODEL`(`gpt-6.3-astra`) |
| Claude | [Claude Console](https://platform.claude.com/settings/keys) | `ANTHROPIC_API_KEY` | `CLAUDE_MODEL`(`claude-opus-5-5`) |

### 準備 3: API キーを設定する

mdweb のフォルダで見本を複製し、使うキーの行の `#` を外して、本物のキーに書き換えます。

```bash
cp mise.local.toml.example mise.local.toml
```

```toml
# mdweb/mise.local.toml
[env]
GEMINI_API_KEY = "取得したキー"
# OPENAI_API_KEY = "取得したキー"        # 使わない LLM は # を付けたままにする
ANTHROPIC_API_KEY = "取得したキー"
# CLAUDE_MODEL = "claude-sonnet-5-5"     # モデルを変えるとき
```

- `mise.local.toml` はこのパソコンだけの設定で、git には入りません(`.gitignore` 済み)
- サイトフォルダの中で `mise run edit` するときは、**サイトフォルダ**の `mise.local.toml` に書きます。
  そのフォルダの `.gitignore` に `mise.local.toml` があるか確かめてください(今の雛形には入っています)
- 書いたら、エディターを起動し直します。起動したときの表示の「下訳」の行に、使える LLM が出ます
- キーは**絶対に `_site.yml` に書かないでください**(サイトと一緒に公開されてしまいます)

### 使い方

1. エディターで、基本の言語のページを開きます
2. ファイル名の横の言語のボタン(`＋ EN` など、訳文がまだない言語)を押します
3. 「下訳を入れる」を選び、使う LLM を選んで「作る」を押します
4. 訳した本文と `title`・`excerpt`・`description` がエディターに入ります(まだ保存されていません)。読んで直してから保存します

- 訳文を開いているときは、「↻ 下訳」で基本の言語のページから訳し直せます(⌘Z / Ctrl+Z で戻せます)
- `date`・`tags`・`thumbnail` などは訳文に書かず、基本の言語のページの値を引き継ぎます
- コードブロックは LLM に送らず、そのまま残します。`:::` の行やリンク・画像の行き先が原文と合わないときは知らせます

**用語集**: 決まった訳し方をさせたい言葉は、`_site.yml` に書きます。

```yaml
editor:
  glossary:
    サンプル株式会社: { en: Sample Inc., zh: 样本股份公司 }   # 言語ごとの訳語
    展示会: trade show                                    # 1 つだけ書けば全言語で同じ
```

### 注意

- 訳す本文は、選んだ LLM の会社(Google・OpenAI・Anthropic)に送られます。公開前の情報を扱うときは、各社の利用規約とデータの扱い
  (たとえば Gemini の無料枠では、入力がサービスの改善に使われることがあります)を確かめてください
- API キーは、エディターのサーバー(自分のパソコン)の中だけで使います。ブラウザやサイトのファイルには書き出しません
- 下訳は下書きです。必ず人が読んで直してから公開してください

### うまくいかないとき

| こんなとき | 確かめること |
| --- | --- |
| 言語のボタンが出ない | `_site.yml` に `languages` があるか |
| 「下訳を入れる」が出ない・使いたい LLM が選択肢にない | その LLM の API キーを設定してから、エディターを起動し直したか(起動時の表示の「下訳」の行で分かります) |
| 「API キーが正しくありません」「モデルが見つかりません」「上限に達しました」と出る | キーの値、モデルの環境変数、各社の管理画面の利用状況や支払い設定 |

## オプション: エディターからサーバーへ送る

FTP でアップロードする代わりに、エディターの「**サーバーへ送る ⇪**」ボタンで、変わったファイルだけをサーバーへ送れます。
SSH で接続できるサーバーで使えます(rsync を使います)。

**1. パスワードなしで SSH 接続できるようにする**

エディターはパスワードを尋ねません。`~/.ssh/config` に接続先を書き、鍵を使って、ターミナルで `ssh myserver` と打つだけで入れるようにしておきます。

```
# ~/.ssh/config の例(接続情報はサーバーのコントロールパネルで確かめます)
Host myserver
  HostName ssh.example.net
  Port 2222
  User yourname
  IdentityFile ~/.ssh/id_ed25519
```

- 鍵にパスフレーズがあるときは、macOS では `ssh-add --apple-use-keychain ~/.ssh/id_ed25519` で登録しておきます
- 初めて接続するサーバーは、一度ターミナルで `ssh myserver` を実行して、接続を承認しておきます
- サーバーにも rsync が必要です

**2. 送り先を `_site.yml` に書く**

```yaml
editor:
  deploy:
    - name: 本番                        # 画面に出す名前
      host: myserver                    # ~/.ssh/config の Host の名前か user@host
      path: web/example.com             # サーバーの公開フォルダ(ホームからの相対か、/ から)
    - name: テスト
      host: myserver
      path: web/test.example.com
      site_yml: true                    # _site.yml も送る(既定は送らない)
```

パスワードや鍵は `_site.yml` に書きません。書くのは `~/.ssh/config` の名前とフォルダだけです。

**3. 送る**

エディターを読み込み直すと、上の帯に「サーバーへ送る ⇪」が出ます。押すと、まずサーバーと比べて**送るファイルの一覧**を出すので、確かめてから「送る」を押します。

- 中身が変わったファイルだけを送ります。保存していない変更があれば、先に保存するかを尋ねます
- **送らないもの**: 下書き(`_` で始まるもの)、`.htaccess` など `.` で始まるもの、エンジン(`_mdweb/`・`assets/`)。
  `_site.yml` は、サーバー用の値が入っていることが多いので、`site_yml: true` のときだけ送ります
- **サーバーのファイルは消しません**。手元で消したり名前を変えたりしたファイルは、サーバーでも消してください

| こんなとき | 確かめること |
| --- | --- |
| 「サーバーへ送る」が出ない | `_site.yml` の `editor.deploy` に `path` があるか(`host`・`path` に空白や記号があると使えません)。書いたら画面を読み込み直す |
| 「鍵が使えません」「接続を承認してください」と出る | ターミナルで `ssh <host>` を実行し、パスワードなしで入れるか |

## 詳しい資料

| 資料 | 内容 |
| --- | --- |
| [サイトの書き方リファレンス](docs/reference.md) | `_site.yml` の全項目、ページの書き方と記法ブロック、多言語、テーマ、サーバーでの運用 |
| [エディターの使い方](docs/editor.md) | エディターの画面と操作の詳細 |
| [エンジンの開発](docs/development.md) | エンジン・エディターの構成、テスト、リリースの作り方(開発者向け) |

## ライセンス

[MIT License](LICENSE) です。商用・非商用を問わず、自由に使用・改変・再配布できます。再配布するときは、著作権表示とライセンスの文面を残してください。
