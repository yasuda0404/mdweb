<?php

declare(strict_types=1);

namespace Mdweb\Editor;

use Mdweb\Config;

/**
 * エディターで切り替えられるサイト。
 *
 * 候補は次のフォルダにある mdweb のサイト(公開フォルダに _site.yml があるもの)。
 *   - mdweb と同じ階層のフォルダ(../example-site なら ../example-site/web、または _site.yml を直接持つフォルダ)
 *   - 雛形(starter/web)
 *   - 起動したときに指定したフォルダ(どこにあってもよい)
 *
 * 選んでいるサイトは状態ファイル(JSON)に書く。router.php がリクエストのたびに読み、MDWEB_CONTENT_DIR にする。
 * 切り替えられるのは候補のフォルダだけ(画面から任意のパスは指定できない)。
 */
final class Sites
{
    public function __construct(private readonly string $mdwebRoot, private readonly ?string $stateFile)
    {
    }

    /**
     * 状態ファイルを作る(tools/edit.php が起動時に呼ぶ)。
     */
    public static function writeState(string $file, string $current, string $initial): void
    {
        file_put_contents($file, (string) json_encode(['current' => $current, 'initial' => $initial], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * 状態ファイルにある、今選んでいるサイトの公開フォルダ。なければ null。
     */
    public static function currentFrom(string $file): ?string
    {
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $dir = is_array($state) && is_string($state['current'] ?? null) ? $state['current'] : null;
        return $dir !== null && is_dir($dir) ? $dir : null;
    }

    /**
     * 候補(名前順。雛形は最後)。
     * @return list<array{dir: string, name: string, title: string}>
     */
    public function all(): array
    {
        $dirs = [];
        $parent = dirname($this->mdwebRoot);
        foreach (scandir($parent) ?: [] as $name) {
            if ($name[0] === '.' || $name[0] === '_' || !is_dir("{$parent}/{$name}")) {
                continue;
            }
            $web = self::webDir("{$parent}/{$name}");
            if ($web !== null) {
                $dirs[] = $web;
            }
        }
        usort($dirs, static fn ($a, $b) => strnatcasecmp(self::name($a), self::name($b)));
        $starter = realpath($this->mdwebRoot . '/starter/web');
        if ($starter !== false) {
            $dirs[] = $starter;
        }
        $initial = $this->state()['initial'] ?? null;
        if (is_string($initial) && ($real = realpath($initial)) !== false) {
            $dirs[] = $real;
        }

        $out = [];
        foreach (array_unique($dirs) as $dir) {
            $out[] = ['dir' => $dir, 'name' => self::name($dir), 'title' => self::title($dir)];
        }
        return $out;
    }

    /**
     * サイトを選ぶ。候補にないフォルダは断る。
     */
    public function select(string $dir): string
    {
        if ($this->stateFile === null) {
            throw new EditorException('このエディターではサイトを切り替えられません(mise run edit で起動してください)', 400);
        }
        $real = realpath($dir);
        if ($real === false || !in_array($real, array_column($this->all(), 'dir'), true)) {
            throw new EditorException('選べないフォルダです', 400);
        }
        self::writeState($this->stateFile, $real, (string) ($this->state()['initial'] ?? $real));
        return $real;
    }

    public function canSwitch(): bool
    {
        return $this->stateFile !== null;
    }

    /**
     * フォルダが mdweb のサイトなら、その公開フォルダ(web/ があればそちら)。
     */
    public static function webDir(string $dir): ?string
    {
        foreach ([$dir . '/web', $dir] as $candidate) {
            if (is_file($candidate . '/_site.yml')) {
                return realpath($candidate) ?: null;
            }
        }
        return null;
    }

    /** 表示用の名前(example-site/web → example-site、starter/web → starter)。 */
    public static function name(string $webDir): string
    {
        return basename($webDir) === 'web' ? basename(dirname($webDir)) : basename($webDir);
    }

    private static function title(string $webDir): string
    {
        try {
            $config = Config::load(dirname(__DIR__, 2) . '/engine', ['content_dir' => $webDir, 'cache' => false]);
            return (string) $config->forLanguage($config->baseLanguage())->get('site_title');
        } catch (\Throwable) {
            return self::name($webDir); // _site.yml の書き間違いなど
        }
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        if ($this->stateFile === null || !is_file($this->stateFile)) {
            return [];
        }
        $state = json_decode((string) file_get_contents($this->stateFile), true);
        return is_array($state) ? $state : [];
    }
}
