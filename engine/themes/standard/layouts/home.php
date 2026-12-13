<?php
/**
 * トップページ。_site.yml の home(見出し・リード文・ボタン)と、本文(一覧)。
 *   home:
 *     kicker: XOOMS co., ltd.        見出しの上の小さな文字
 *     title: Connect Technology...   大見出し(省略時は site.tagline → サイト名)
 *     lead: ...                      リード文(省略時は site.description)
 *     links: [{ title: ソリューション, url: /solutions/ }]
 *     pickup:                        注目記事(front matter に pickup: true を書いた記事)。本文の一覧の上に出す
 *       heading: Pick Up
 *       subheading: 注目記事
 *     heading: Works & News          一覧の見出し
 *     subheading: 実績とニュース
 * 本文(web/index.md。スライダー ::: slider など)は、見出しの下・注目記事の上に出す。
 */
$home = (array) $cfg('home', []);
$links = array_filter((array) ($home['links'] ?? []), 'is_array');
$pick = is_array($home['pickup'] ?? null) ? $home['pickup'] : [];
?>
<?= $partial('head') ?>
<?= $partial('header') ?>
<main id="main" class="st-main">
  <section class="st-hero">
    <div class="st-container">
<?php if (!empty($home['kicker'])): ?>
      <p class="st-hero-tagline"><?= $e($home['kicker']) ?></p>
<?php endif ?>
      <h1 class="st-hero-title"><?= $e($home['title'] ?? $cfg('tagline') ?? $siteTitle) ?></h1>
      <p class="st-hero-lead"><?= $e($home['lead'] ?? $cfg('description')) ?></p>
<?php if ($links): ?>
      <p class="st-hero-links">
<?php foreach (array_values($links) as $i => $link): ?>
        <a class="st-button<?= $i > 0 ? ' st-button-ghost' : '' ?>" href="<?= $url((string) ($link['url'] ?? '/')) ?>"><?= $e($link['title'] ?? '') ?></a>
<?php endforeach ?>
      </p>
<?php endif ?>
    </div>
  </section>
<?php if ($homeIntro !== null && trim($homeIntro) !== ''): ?>
  <section class="st-container st-home-intro">
    <div class="markdown-body st-body st-body-wide">
      <?= $homeIntro ?>
    </div>
  </section>
<?php endif ?>
<?php if ($pickup !== ''): ?>
  <section class="st-container st-home-works st-home-pickup" aria-labelledby="st-pickup-title">
    <h2 id="st-pickup-title" class="st-section-title"><span><?= $e($pick['heading'] ?? 'Pick Up') ?></span><?= $e($pick['subheading'] ?? '') ?></h2>
    <div class="markdown-body st-body st-body-wide">
      <?= $pickup ?>
    </div>
  </section>
<?php endif ?>
  <section class="st-container st-home-works"<?= !empty($home['heading']) ? ' aria-labelledby="st-home-title"' : '' ?>>
<?php if (!empty($home['heading'])): ?>
    <h2 id="st-home-title" class="st-section-title"><span><?= $e($home['heading']) ?></span><?= $e($home['subheading'] ?? '') ?></h2>
<?php endif ?>
    <div class="markdown-body st-body st-body-wide">
      <?= $homeList ?? $content ?>
    </div>
  </section>
</main>
<?= $partial('footer') ?>
