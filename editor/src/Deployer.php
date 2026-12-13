<?php

declare(strict_types=1);

namespace Mdweb\Editor;

/**
 * 公開フォルダのページや画像を、サーバーへ送る(rsync を SSH で使う)。
 *
 * 送り先は _site.yml の editor.deploy に書く。パスワードは書かない: SSH の接続は、このパソコンの
 * ~/.ssh/config と鍵(ssh-agent)をそのまま使う。エディターはパスワードを尋ねない(BatchMode)。
 *
 *   editor:
 *     deploy:
 *       - name: 本番                       # 画面に出す名前
 *         host: heteml                     # ssh で使う名前(~/.ssh/config の Host)か user@host
 *         path: web/example.com/md1        # サーバーの公開フォルダ(ホームからの相対か、/ から)
 *       - name: デモ
 *         host: heteml
 *         path: web/demo.example.com/mdweb
 *         site_yml: true                   # _site.yml も送る(既定は送らない)
 *
 * 送るもの・送らないもの:
 *   - 中身が違うファイルだけを送る(rsync -c。更新時刻ではなく中身で比べる)
 *   - サーバーのファイルは消さない(--delete は使わない)。手元で消したファイルは、サーバーでは手で消す
 *   - "." で始まるもの(.htaccess・.htpasswd・.DS_Store など)は送らない(サーバーごとの設定を上書きしない)
 *   - "_" で始まるもの(下書き・_migration など)は送らない。ただし、エンジンが使う _404.md・_404.<言語>.md・
 *     _theme/・_site/tags.yml は送る
 *   - _site.yml(と _site/config.yml)は、site_yml: true のときだけ送る(サーバーの _site.yml には
 *     base_path などサーバー用の値が入っていることが多いため)
 */
final class Deployer
{
    /** 送る前に、どのファイルが送られるかだけを調べる */
    public const DRY_RUN = true;

    /** @var callable(list<string>): array{int, string, string} */
    private $run;

    /**
     * @param ?callable(list<string>): array{int, string, string} $run テスト用: コマンドを受け取り [終了コード, 標準出力, 標準エラー] を返す
     */
    public function __construct(private readonly string $root, ?callable $run = null)
    {
        $this->run = $run ?? self::exec(...);
    }

    /**
     * _site.yml の editor.deploy から送り先を読む(1 つだけなら配列にしなくてよい)。
     * @param mixed $config editor.deploy の値
     * @return list<array{name: string, host: string, path: string, siteYml: bool, dest: string}>
     */
    public static function targets(mixed $config): array
    {
        if (!is_array($config)) {
            return [];
        }
        if (isset($config['path'])) {
            $config = [$config];
        }
        $targets = [];
        foreach ($config as $i => $t) {
            if (!is_array($t)) {
                continue;
            }
            $host = trim((string) ($t['host'] ?? ''));
            $path = trim((string) ($t['path'] ?? ''));
            if ($path === '' || ($host !== '' && !self::validHost($host)) || !self::validPath($path, $host === '')) {
                // 書き方が正しくない送り先は出さない(画面で選べない)
                continue;
            }
            $targets[] = [
                'name' => trim((string) ($t['name'] ?? '')) ?: ($host !== '' ? "{$host}:{$path}" : $path),
                'host' => $host,
                'path' => $path,
                'siteYml' => ($t['site_yml'] ?? false) === true,
                'dest' => ($host !== '' ? "{$host}:" : '') . $path,
            ];
        }
        return $targets;
    }

    /**
     * 送る(DRY_RUN なら、送られるファイルを調べるだけ)。
     * @param array{host: string, path: string, siteYml: bool} $target
     * @return array{files: list<array{path: string, status: 'new'|'changed'}>, notSent: list<string>}
     */
    public function deploy(array $target, bool $dryRun = false): array
    {
        $command = ['rsync', '-rc', '--itemize-changes'];
        if ($dryRun) {
            $command[] = '--dry-run';
        }
        if ($target['host'] !== '') {
            // パスワードを尋ねずに失敗させる(エディターのサーバーは端末を持たないので、尋ねると止まってしまう)
            $command[] = '--rsh=ssh -o BatchMode=yes -o ConnectTimeout=15';
        }
        array_push($command, ...self::filters($target['siteYml']));
        $command[] = rtrim($this->root, '/') . '/';
        $command[] = ($target['host'] !== '' ? "{$target['host']}:" : '') . rtrim($target['path'], '/') . '/';

        [$code, $out, $err] = ($this->run)($command);
        if ($code !== 0) {
            throw new EditorException(self::errorMessage($code, $err, $target['host']), 502);
        }
        return ['files' => self::parse($out), 'notSent' => $this->notSent($target['siteYml'])];
    }

    /**
     * rsync の送るもの・送らないものの決まり(先に書いたものが優先)。
     * @return list<string>
     */
    public static function filters(bool $siteYml): array
    {
        $rules = [
            '--include=/_404.md',
            '--include=/_404.*.md',
            '--include=/_theme/',
            '--include=/_theme/**',
            '--include=/_site/',
            '--include=/_site/tags.yml',
        ];
        if ($siteYml) {
            array_push($rules, '--include=/_site.yml', '--include=/_site/config.yml');
        }
        array_push($rules, '--exclude=/_site/*', '--exclude=_*', '--exclude=.*');
        return $rules;
    }

    /**
     * rsync --itemize-changes の出力から、送った(送る)ファイルを取り出す。
     * 例: ">f+++++++ news/a/index.md"(新しいファイル)、"<fc...... about/index.md"(中身が変わった)
     * @return list<array{path: string, status: 'new'|'changed'}>
     */
    public static function parse(string $output): array
    {
        $files = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (!preg_match('/^[<>]f(\S+) (.+)$/', $line, $m)) {
                continue;
            }
            $files[] = ['path' => $m[2], 'status' => trim($m[1], '+') === '' ? 'new' : 'changed'];
        }
        usort($files, static fn ($a, $b) => strcmp($a['path'], $b['path']));
        return $files;
    }

    /**
     * 手元にあるが、決まりで送らない設定ファイル(画面で知らせる)。
     * @return list<string>
     */
    private function notSent(bool $siteYml): array
    {
        if ($siteYml) {
            return [];
        }
        return array_values(array_filter(['_site.yml', '_site/config.yml'], fn (string $f) => is_file($this->root . '/' . $f)));
    }

    private static function validHost(string $host): bool
    {
        // ssh のオプションと間違われないよう、"-" で始まるものや記号を含むものは受け付けない
        return (bool) preg_match('/^[A-Za-z0-9_][A-Za-z0-9._@-]*$/', $host);
    }

    private static function validPath(string $path, bool $local): bool
    {
        // サーバー側のシェルに渡るので、空白や記号は受け付けない。手元のフォルダ(host なし)は / からのパスだけ
        if (!preg_match('#^[A-Za-z0-9._/~+@-]+$#', $path) || str_starts_with($path, '-')) {
            return false;
        }
        return !$local || str_starts_with($path, '/');
    }

    private static function errorMessage(int $code, string $err, string $host): string
    {
        $detail = trim(mb_substr(trim($err), -300));
        return match (true) {
            $code === 127 && $host === '' => 'rsync が見つかりません。rsync を入れてください',
            str_contains($err, 'Permission denied') => "サーバーに入れませんでした(鍵が使えません)。ターミナルで ssh {$host} を試し、パスワードなしで入れるようにしてください(ssh-add で鍵を登録するなど)",
            str_contains($err, 'Host key verification failed') => "サーバーの鍵を確かめられませんでした。一度ターミナルで ssh {$host} を実行して、接続を承認してください",
            str_contains($err, 'Could not resolve hostname') => "サーバーの名前が見つかりません({$host})。_site.yml の host か ~/.ssh/config を確かめてください",
            str_contains($err, 'command not found') || str_contains($err, 'rsync: not found') => 'サーバーに rsync がありません: ' . $detail,
            $code === 255 => "サーバーにつながりません(ssh {$host})。" . $detail,
            default => "送れませんでした(rsync の終了コード {$code})。" . $detail,
        };
    }

    /**
     * @param list<string> $command
     * @return array{int, string, string}
     */
    private static function exec(array $command): array
    {
        // 標準エラーはファイルに受ける(2 つのパイプを順に読むと、片方があふれたときに止まることがある)
        $errFile = tmpfile();
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $errFile], $pipes);
        if (!is_resource($process)) {
            return [127, '', 'rsync を起動できませんでした'];
        }
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        rewind($errFile);
        $err = (string) stream_get_contents($errFile);
        fclose($errFile);
        return [$code, $out, $err];
    }
}
