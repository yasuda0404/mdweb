#!/usr/bin/env bash
# heteml に置くリリース zip を作る。
#
#   mise run package   → build/mdweb-<版>.zip         初回設置用
#                        build/mdweb-<版>-update.zip  更新用
#
# 初回設置用の中身(mdweb を置くディレクトリに展開する):
#   .htaccess      振り分けルール(先頭に Basic 認証などサイトごとの設定を書く欄がある)
#   _mdweb/        エンジン(本番用の vendor 込み、cache/ は空)
#   assets/        標準テーマ・記法ブロックの CSS・JS
#   _site.yml.example  サイト定義の例(サイトフォルダを mise run new-site で作った場合は不要)
#
# 更新用は _mdweb/ と assets/ だけ。.htaccess と _site.yml を含まないので、
# 展開してもサイトごとの設定(Basic 認証など)は消えない。
# .htaccess を変えた版では、更新手順でその旨を伝え、手で差し替えてもらう。
#
# Markdown のページは含めない(サイトごとにアップロードする)。
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
version="$(sed -n "s/.*VERSION = '\(.*\)';/\1/p" "$root/engine/src/Config.php")"
work="$root/build/package"
out="$root/build/mdweb-$version.zip"
out_update="$root/build/mdweb-$version-update.zip"

rm -rf "$work" "$out" "$out_update"
mkdir -p "$work/_mdweb/cache"

# エンジン(テストや開発用ルーターは除く)
cp "$root/engine/.htaccess" "$root/engine/index.php" "$work/_mdweb/"
cp -R "$root/engine/src" "$root/engine/themes" "$root/engine/i18n" "$work/_mdweb/"
cp "$root/composer.json" "$root/composer.lock" "$work/_mdweb/"
cp "$root/LICENSE" "$work/_mdweb/"   # MIT ライセンスの文面(配布物に含める)

# 本番用の依存だけを入れ直す
(
  cd "$work/_mdweb"
  COMPOSER_VENDOR_DIR=vendor composer install --no-dev --optimize-autoloader --classmap-authoritative \
    --no-interaction --no-progress --quiet
  # composer.json の autoload パス(engine/src/)を _mdweb 内の配置(src/)に合わせる
  sed -i.bak 's#engine/src/#src/#' composer.json && rm composer.json.bak
  COMPOSER_VENDOR_DIR=vendor composer dump-autoload --no-dev --classmap-authoritative --quiet
  rm composer.json composer.lock
)

# _mdweb/.htaccess は index.php という名前のファイルへのアクセスを許可するため、
# vendor 内に同名ファイルがあると外から実行できてしまう。含まれていないことを確認する。
if find "$work/_mdweb/vendor" -name index.php | grep -q .; then
  echo "error: vendor/ に index.php が含まれています。_mdweb/.htaccess の見直しが必要です" >&2
  exit 1
fi

cp "$root/public/.htaccess" "$work/"
cp -R "$root/public/assets" "$work/"
cp "$root/starter/web/_site.yml" "$work/_site.yml.example"
touch "$work/_mdweb/cache/.keep"
find "$work" -name .DS_Store -delete   # macOS が作る隠しファイルは入れない

# 本番の PHP(8.3 以上)で構文エラーにならないことを確認
find "$work/_mdweb/src" "$work/_mdweb/themes" "$work/_mdweb/index.php" -name '*.php' -print0 \
  | xargs -0 -n1 php -l >/dev/null

(cd "$work" && zip -qr "$out" .htaccess _mdweb assets _site.yml.example)
(cd "$work" && zip -qr "$out_update" _mdweb assets)
echo "作成: ${out#"$root"/}(初回設置用)"
echo "作成: ${out_update#"$root"/}(更新用。.htaccess と _site.yml を含まない)"
