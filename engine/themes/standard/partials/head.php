<?php
/**
 * <!doctype> から <body> まで。OGP、CSS、Google アナリティクス。
 *
 * CSS の読み込み順: assets/mdweb.css(本文・記法ブロック)→ assets/standard.css(標準テーマの見た目)
 *   → 基調色(site.color)→ 公開ディレクトリの theme/site.css(サイト独自の見た目。あれば)
 * site.standard_css: false にすると assets/standard.css を読み込まず、theme/site.css だけで見た目を決められる。
 * Web フォントを使うときは theme/site.css の先頭で @import する。
 */
$siteUrl = rtrim((string) $cfg('site_url', ''), '/');
$ogImage = $page['thumbnail'] ?? null;
$ga4 = (string) $cfg('ga4_id', '');
$color = (string) $cfg('color', '');
$siteCss = is_file($cfg('content_dir') . '/theme/site.css');
$standardCss = $cfg('standard_css', true) !== false;
?>
<!doctype html>
<html lang="<?= $e($lang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $e($pageTitle) ?></title>
  <meta name="description" content="<?= $e($description) ?>">
  <meta property="og:site_name" content="<?= $e($siteTitle) ?>">
  <meta property="og:title" content="<?= $e($title ?: $siteTitle) ?>">
  <meta property="og:description" content="<?= $e($description) ?>">
  <meta property="og:type" content="<?= $currentUrl === '/' ? 'website' : 'article' ?>">
  <meta property="og:locale" content="<?= $e($t('og_locale')) ?>">
<?php if ($siteUrl !== '' && $layout !== '404'): ?>
  <meta property="og:url" content="<?= $e($siteUrl . $url($currentUrl)) ?>">
  <link rel="canonical" href="<?= $e($siteUrl . $url($currentUrl)) ?>">
<?php if (count($alternates) > 1): ?>
<?php foreach ($alternates as $alt): ?>
  <link rel="alternate" hreflang="<?= $e($alt['hreflang']) ?>" href="<?= $e($siteUrl . $alt['href']) ?>">
<?php endforeach ?>
<?php foreach ($alternates as $alt): if ($alt['base']): ?>
  <link rel="alternate" hreflang="x-default" href="<?= $e($siteUrl . $alt['href']) ?>">
<?php endif; endforeach ?>
<?php endif ?>
<?php endif ?>
<?php if ($ogImage): ?>
  <meta property="og:image" content="<?= $e(($siteUrl !== '' && str_starts_with($ogImage, '/') ? $siteUrl : '') . $url($ogImage)) ?>">
<?php endif ?>
  <meta name="twitter:card" content="summary_large_image">
  <link rel="stylesheet" href="<?= $asset('mdweb.css') ?>">
  <link rel="stylesheet" href="<?= $asset('highlight.css') ?>">
<?php if ($standardCss): ?>
  <link rel="stylesheet" href="<?= $asset('standard.css') ?>">
<?php endif ?>
<?php if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $color)): ?>
  <style>:root { --brand: <?= $color ?>; }</style>
<?php endif ?>
<?php if ($siteCss): ?>
  <link rel="stylesheet" href="<?= $url('/theme/site.css') ?>?v=<?= filemtime($cfg('content_dir') . '/theme/site.css') ?>">
<?php endif ?>
<?php if ($ga4 !== '' && preg_match('/^G-[A-Z0-9]+$/', $ga4)): ?>
  <script async src="https://www.googletagmanager.com/gtag/js?id=<?= $e($ga4) ?>"></script>
  <script>
    window.dataLayer = window.dataLayer || [];
    function gtag(){dataLayer.push(arguments);}
    gtag('js', new Date());
    gtag('config', '<?= $e($ga4) ?>');
  </script>
<?php endif ?>
</head>
<body class="layout-<?= $e($layout) ?>">
<a class="st-skip" href="#main"><?= $e($t('skip_to_content')) ?></a>
