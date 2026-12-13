<?php

/**
 * ローカル開発の環境を確かめる(mise run dev・test の前に自動で動く)。
 *
 *   php tools/env-check.php
 *
 * - PHP 8.4 以上か
 * - mbstring 拡張が入っているか
 * - engine/vendor/(composer install)があるか
 *
 * 古い PHP でもメッセージを出せるよう、新しい文法は使わない。
 */

$errors = array();

if (PHP_VERSION_ID < 80400) {
    $errors[] = 'PHP 8.4 以上が必要です(いま使われているのは PHP ' . PHP_VERSION . ': ' . PHP_BINARY . ')。'
        . "\n  macOS: brew install php@8.4(または brew install php)"
        . "\n  Windows: https://windows.php.net/download/ から 8.4 以上を入れて PATH に足す";
}

if (!extension_loaded('mbstring')) {
    $errors[] = 'PHP の mbstring 拡張がありません(php.ini で extension=mbstring を有効にする)。';
}

$autoload = dirname(__DIR__) . '/engine/vendor/autoload.php';
if (!is_file($autoload)) {
    $errors[] = 'engine/vendor/ がありません。mdweb のフォルダで composer install を実行してください。'
        . "\n  macOS: mise exec -- composer install";
}

if ($errors) {
    fwrite(STDERR, "mdweb の開発環境が整っていません:\n");
    foreach ($errors as $e) {
        fwrite(STDERR, '- ' . $e . "\n");
    }
    exit(1);
}
