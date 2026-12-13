import { defineConfig } from 'vite';

// 画面のソースは ui/、ビルドしたものは public/(git に入れる。使う人は Node なしで動かせる)。
// PHP の内蔵サーバーが /_edit/ で public/index.html を、/_edit/assets/ で JS・CSS を返す。
export default defineConfig({
  root: 'ui',
  base: '/_edit/',
  build: {
    outDir: '../public',
    emptyOutDir: true,
    sourcemap: false,
    chunkSizeWarningLimit: 1500,
  },
});
