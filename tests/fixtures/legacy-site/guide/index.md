# ガイド

mdweb の使い方です。

## 起動

```bash
mise exec -- composer install
mise run dev
```

`http://127.0.0.1:3001/` を開きます。

## front matter

ファイル先頭に `---` で囲んだ設定を書けます。

```markdown
---
title: ナビに表示するタイトル
description: meta description
order: 1
---
```

- `title` … 省略すると最初の `# 見出し` を使います
- `order` … 同じディレクトリ内での並び順(小さいほど上)

## 非公開にする

ファイル名やディレクトリ名を `_` か `.` で始めると、一覧にも URL にも出ません(下書き用)。

詳しい記法は [記法サンプル](syntax.md) を参照してください。
