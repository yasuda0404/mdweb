<?php
/** 記事型カテゴリーの自動の一覧ページ(/news/ など)。 */
?>
<?= $partial('head') ?>
<?= $partial('header') ?>
<main id="main" class="st-main">
  <?= $partial('page-head', ['forceTitle' => true]) ?>
  <div class="st-container">
    <div class="markdown-body st-body st-body-wide">
      <?= $content ?>
    </div>
  </div>
</main>
<?= $partial('footer') ?>
