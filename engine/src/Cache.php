<?php

declare(strict_types=1);

namespace Mdweb;

/**
 * ファイルベースのキャッシュ。書き込めない環境では何もしない(表示は止めない)。
 * 同じ名前のエントリは上書きするので、キャッシュが際限なく増えることはない。
 */
final class Cache
{
    public function __construct(private readonly ?string $dir)
    {
    }

    public static function fromConfig(Config $config): self
    {
        return new self($config->get('cache') ? $config->get('cache_dir') : null);
    }

    /** name のエントリを読む。保存時の key と一致しなければ null。 */
    public function get(string $name, string $key): ?string
    {
        if ($this->dir === null) {
            return null;
        }
        $file = $this->path($name);
        $content = is_file($file) ? @file_get_contents($file) : false;
        if ($content === false) {
            return null;
        }
        $newline = strpos($content, "\n");
        if ($newline === false || substr($content, 0, $newline) !== $key) {
            return null;
        }
        return substr($content, $newline + 1);
    }

    public function put(string $name, string $key, string $value): void
    {
        if ($this->dir === null) {
            return;
        }
        $file = $this->path($name);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }
        // 一時ファイルに書いてから rename(同時アクセスでも壊れたファイルを読ませない)
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $key . "\n" . $value) !== false) {
            @rename($tmp, $file);
        }
        @unlink($tmp);
    }

    private function path(string $name): string
    {
        return $this->dir . '/' . $name;
    }
}
