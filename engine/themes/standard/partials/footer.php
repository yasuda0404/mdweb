<?php
/**
 * サイトのフッター(会社情報、メニュー)と </body></html>。会社情報は _site.yml の site.company。
 * メニューの欄はヘッダーのサブメニューと同じ。記事型のカテゴリーに footer_posts を書くと、その欄は最新の記事をその件数だけ並べる。
 */
$company = (array) $cfg('company', []);
$address = trim(($company['postal'] ?? '') . ' ' . ($company['address'] ?? ''));
?>
<footer class="st-footer">
  <div class="st-container st-footer-inner">
    <div class="st-footer-company">
      <?= $partial('logo', ['footer' => true]) ?>
<?php if ($cfg('tagline')): ?>
      <p class="st-footer-tagline"><?= $e($cfg('tagline')) ?></p>
<?php endif ?>
<?php if ($address !== '' || !empty($company['tel'])): ?>
      <address>
<?php if ($address !== ''): ?>
        <?= $e($address) ?><br>
<?php endif ?>
<?php if (!empty($company['tel'])): ?>
        TEL <a href="tel:<?= $e(preg_replace('/[^\d+]/', '', (string) $company['tel'])) ?>"><?= $e($company['tel']) ?></a>
<?php endif ?>
      </address>
<?php endif ?>
    </div>
    <nav class="st-footer-nav" aria-label="<?= $e($t('footer_menu')) ?>">
<?php foreach ($menu as $item): $children = $item['footer_children'] ?? $item['children'] ?? []; ?>
      <div class="st-footer-col">
        <a class="st-footer-head" href="<?= $url($item['url']) ?>"><?= $e($item['title']) ?><?php if (!empty($item['sub'])): ?><span><?= $e($item['sub']) ?></span><?php endif ?></a>
<?php if ($children): ?>
        <ul>
<?php foreach ($children as $child): ?>
          <li><a href="<?= $url($child['url']) ?>"><?= $e($child['title']) ?></a></li>
<?php endforeach ?>
        </ul>
<?php endif ?>
      </div>
<?php endforeach ?>
    </nav>
  </div>
  <div class="st-container st-footer-bottom">
    <small>&copy; <?= $e(isset($company['founded']) ? $company['founded'] . '–' . date('Y') : date('Y')) ?> <?= $e($company['name_en'] ?? $company['name'] ?? $siteTitle) ?></small>
  </div>
</footer>
<script src="<?= $asset('highlight.min.js') ?>" defer></script>
<script src="<?= $asset('mdweb.js') ?>" defer></script>
<script src="<?= $asset('standard.js') ?>" defer></script>
</body>
</html>
