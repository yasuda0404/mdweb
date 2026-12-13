<?php

/**
 * エディターを起動する(PHP の内蔵サーバー)。
 *
 *   php tools/edit.php [サイトのフォルダ] [--port=3100]
 *
 * サイトのフォルダには、公開フォルダ(web/)そのものか、web/ を含むサイトフォルダを指定する。
 *   php tools/edit.php                   → starter/web(雛形)
 *   php tools/edit.php ../example-site     → ../example-site/web
 *   php tools/edit.php ../example-site/web → 同じ
 * 相対パスは、今いるフォルダ(mise run edit なら mise.toml のあるフォルダ)から。
 * ポートは --port か環境変数 MDWEB_EDIT_PORT(既定 3100)。
 *
 * 画面は http://127.0.0.1:<ポート>/_edit/、サイトの表示は http://127.0.0.1:<ポート>/。
 * 画面の上の帯で、mdweb と同じ階層にあるほかのサイトに切り替えられる(editor/src/Sites.php)。
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$target = null;
$port = (int) (getenv('MDWEB_EDIT_PORT') ?: 3100);
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--port=(\d+)$/', $arg, $m)) {
        $port = (int) $m[1];
    } elseif ($arg === '-h' || $arg === '--help') {
        fwrite(STDOUT, "使い方: mise run edit [サイトのフォルダ] [--port=3100]\n  例: mise run edit ../example-site\n");
        exit(0);
    } elseif ($target === null) {
        $target = $arg;
    } else {
        fwrite(STDERR, "error: サイトのフォルダは 1 つだけ指定してください\n");
        exit(1);
    }
}

$target ??= $root . '/starter/web';
$dir = realpath($target);
if ($dir === false || !is_dir($dir)) {
    fwrite(STDERR, "error: フォルダがありません: {$target}\n");
    exit(1);
}
// サイトフォルダ(web/ を含む)を指定したときは web/ を使う
if (!is_file($dir . '/_site.yml') && is_dir($dir . '/web')) {
    $dir = $dir . '/web';
}
if (!is_file($dir . '/_site.yml') && !is_file($dir . '/index.md') && !is_dir($dir . '/_site')) {
    fwrite(STDERR, "error: mdweb のサイトの公開フォルダではないようです(_site.yml も index.md もありません): {$dir}\n");
    exit(1);
}
if (!is_file($root . '/editor/public/index.html')) {
    fwrite(STDERR, "error: エディターの画面がビルドされていません。mdweb のフォルダで mise run editor-build を実行してください\n");
    exit(1);
}

require $root . '/engine/vendor/autoload.php';

// 選んでいるサイトを覚えておく状態ファイル(画面の上の帯でサイトを切り替えると書き換わる)
$state = sys_get_temp_dir() . "/mdweb-editor-{$port}.json";
\Mdweb\Editor\Sites::writeState($state, $dir, $dir);

$env = getenv() + [];
$env['MDWEB_EDITOR_STATE'] = $state;
$env['MDWEB_CONTENT_DIR'] = $dir;
$env['MDWEB_EDITOR'] = '1';
$env['MDWEB_CACHE'] = '0';
$env['MDWEB_BASE_PATH'] = '';
// 下訳(LLM の API)を待つあいだも、プレビューなどの呼び出しに答えられるようにする
$env['PHP_CLI_SERVER_WORKERS'] = $env['PHP_CLI_SERVER_WORKERS'] ?? '4';

echo "サイト  : {$dir}\n";
echo "エディター: http://127.0.0.1:{$port}/_edit/\n";
echo "サイト表示: http://127.0.0.1:{$port}/\n";
$translators = \Mdweb\Editor\Translators::fromEnv();
echo '下訳    : ' . ($translators !== []
    ? implode('、', array_map(static fn ($t) => "{$t->name()}({$t->model})", $translators))
    : 'なし(使うときは環境変数 ' . \Mdweb\Editor\Translators::ENV_HINT . ' を設定)') . "\n";
echo "(止めるときは Ctrl+C)\n\n";

$command = [
    PHP_BINARY,
    '-d', 'upload_max_filesize=64M',
    '-d', 'post_max_size=64M',
    '-S', "127.0.0.1:{$port}",
    $root . '/engine/router.php',
];
$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $root, $env);
if (!is_resource($process)) {
    fwrite(STDERR, "error: サーバーを起動できませんでした\n");
    exit(1);
}
$code = proc_close($process);
@unlink($state);
exit($code);
