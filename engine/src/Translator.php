<?php

declare(strict_types=1);

namespace Mdweb;

use Symfony\Component\Yaml\Yaml;

/**
 * テーマ・エンジンが出す文言(「一覧へ」「もっと見る」など)の辞書。
 *
 * 次の順に重ねる(後のものが優先)。
 *   1. engine/i18n/en.yml(すべてのキーがある。辞書のない言語ではこれを使う)
 *   2. engine/i18n/<言語>.yml(言語は HTML の lang。zh-Hans → zh-Hans.yml → zh.yml の順に探す)
 *   3. テーマの i18n/<言語>.yml(engine/themes/<テーマ>/i18n/、サイトの _theme/i18n/)
 *   4. _site.yml の strings(languages.<言語>.strings、{ ja: …, en: … } の書き方も使える)
 *
 * 文言の中の {name} は、t('key', ['name' => …]) で渡した値に置き換える。
 */
final class Translator
{
    /** @var array<string, array<string, string>> */
    private static array $files = [];

    /** @param array<string, string> $strings */
    public function __construct(private readonly array $strings)
    {
    }

    public static function forConfig(Config $config): self
    {
        $strings = self::layered((string) $config->get('lang'), [
            dirname(__DIR__) . '/i18n',
            $config->themeDir() . '/i18n',
            $config->contentDir() . '/_theme/i18n',
        ]);
        foreach ((array) $config->get('strings', []) as $key => $value) {
            if (is_scalar($value)) {
                $strings[(string) $key] = (string) $value;
            }
        }
        return new self($strings);
    }

    /** エンジンの辞書だけを使う(サイトの設定がないとき。既定は日本語)。 */
    public static function forLanguage(string $lang = 'ja'): self
    {
        return new self(self::layered($lang, [dirname(__DIR__) . '/i18n']));
    }

    /**
     * @param list<string> $dirs
     * @return array<string, string>
     */
    private static function layered(string $lang, array $dirs): array
    {
        $names = array_values(array_unique([$lang, strtolower(explode('-', $lang)[0])]));
        $strings = self::file(dirname(__DIR__) . '/i18n/en.yml');
        foreach ($dirs as $dir) {
            foreach (array_reverse($names) as $name) {
                if (preg_match('/^[A-Za-z][A-Za-z0-9-]*$/', $name)) {
                    $strings = array_replace($strings, self::file("{$dir}/{$name}.yml"));
                }
            }
        }
        return $strings;
    }

    /** @param array<string, scalar|null> $params */
    public function t(string $key, array $params = []): string
    {
        $text = $this->strings[$key] ?? $key;
        if ($params) {
            $text = strtr($text, array_combine(
                array_map(static fn ($k) => '{' . $k . '}', array_keys($params)),
                array_map(static fn ($v) => (string) $v, array_values($params)),
            ));
        }
        return $text;
    }

    /** @return array<string, string> */
    private static function file(string $path): array
    {
        if (!array_key_exists($path, self::$files)) {
            $data = is_file($path) ? Yaml::parseFile($path) : [];
            self::$files[$path] = is_array($data) ? array_map('strval', array_filter($data, 'is_scalar')) : [];
        }
        return self::$files[$path];
    }
}
