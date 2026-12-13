<?php
/** ページが見つからないとき。公開ディレクトリに _404.md があれば、その本文を出す。 */
?>
<?= $partial('head') ?>
<?= $partial('header') ?>
<main id="main" class="st-main">
  <div class="st-page-head">
    <div class="st-container">
      <p class="st-kicker">404 Not Found</p>
      <h1 class="st-page-title"><?= $e($t('not_found_title')) ?></h1>
    </div>
  </div>
  <div class="st-container">
    <div class="markdown-body st-body">
<?php if ($title !== 'Not Found'): ?>
      <?= $content ?>
<?php else: ?>
      <p><?= $e($t('not_found_text')) ?></p>
      <p><a class="st-button" href="<?= $url('/') ?>"><?= $e($t('back_to_top')) ?></a></p>
<?php endif ?>
    </div>
  </div>
</main>
<?= $partial('footer') ?>
