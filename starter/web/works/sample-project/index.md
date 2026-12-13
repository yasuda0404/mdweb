---
title: サンプルの実績
date: 2026-10-15
tags: [web]
thumbnail: thumb.svg
excerpt: 実績ページの例です。
pickup: true             # 注目記事: トップの Pick Up に出す
---

実績のページです。サムネイル `thumb.svg` は同じフォルダにあり、front matter の `thumbnail: thumb.svg` で一覧に出ます。

![画面の例](thumb.svg)

## 動画

YouTube の動画は、動画の ID(`https://youtu.be/` の後ろの部分)を書いて埋め込みます。

::: youtube urHjLIhr94s
:::

## ギャラリー

`::: gallery 2x2` と書くと、画像を横 2 枚 x 縦 2 段のグリッドで並べます(スマートフォンでは横 1 枚)。画像をクリックすると拡大表示になります。

::: gallery 2x2
![写真 1](photo1.svg)
![写真 2](photo2.svg)
![写真 3](photo3.svg)
![写真 4](photo4.svg)
:::
