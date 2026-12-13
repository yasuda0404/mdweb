// mdweb の記法ブロック(::: name … :::)。エンジンの engine/src/Directives.php と合わせる。
// template は CodeMirror のスニペットの書き方(${…} が入力欄。Tab で次へ)。

export interface Directive {
  name: string;
  label: string;
  detail: string;
  template: string;
}

export const DIRECTIVES: Directive[] = [
  { name: 'youtube', label: 'YouTube', detail: '動画の ID(youtu.be/ の後ろ)', template: '::: youtube ${動画のID}\n:::\n' },
  { name: 'vimeo', label: 'Vimeo', detail: '動画の番号', template: '::: vimeo ${動画の番号}\n:::\n' },
  { name: 'niconico', label: 'ニコニコ動画', detail: 'sm から始まる番号', template: '::: niconico ${sm00000000}\n:::\n' },
  { name: 'map', label: '地図', detail: '住所か場所の名前で Google マップ', template: '::: map ${住所}\n:::\n' },
  { name: 'note', label: '注記', detail: '囲みの注記ボックス', template: '::: note\n${本文}\n:::\n' },
  { name: 'columns', label: '段組み', detail: '"---" の行で列を区切る。幅は 1-3 2-3 のように分数', template: '::: columns\n${左の列}\n---\n右の列\n:::\n' },
  { name: 'gallery', label: 'ギャラリー', detail: '画像を 1 行ずつ。gallery 3x2 でグリッド', template: '::: gallery\n${![](photo1.jpg)}\n![](photo2.jpg)\n:::\n' },
  { name: 'slider', label: 'スライダー', detail: '画像を 1 行ずつ。auto=5 で 5 秒ごと、ratio=4:3 で縦横比', template: '::: slider auto=5\n${![](slide1.jpg)}\n![](slide2.jpg)\n:::\n' },
  { name: 'accordion', label: 'アコーディオン', detail: '"## 見出し" ごとに開閉する項目', template: '::: accordion\n## ${質問}\n答え\n:::\n' },
  { name: 'list', label: '記事の一覧', detail: 'collection=カテゴリー limit=件数 layout=tiles pickup=true', template: '::: list collection=${news} limit=5\n:::\n' },
];
