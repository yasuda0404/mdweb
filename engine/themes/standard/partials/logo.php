<?php
/** ロゴ。site.logo(画像)があれば画像、なければ site.logo_text の文字ロゴ。横に会社名(サイト名)。 */
$logo = (string) $cfg('logo', '');
$logoText = (string) $cfg('logo_text', '');
$name = (string) (((array) $cfg('company', []))['name'] ?? $siteTitle);
?>
<a class="st-logo<?= !empty($footer) ? ' st-logo-footer' : '' ?>" href="<?= $url('/') ?>"<?= empty($footer) ? ' aria-label="' . $e($t('logo_label', ['site' => $siteTitle])) . '"' : '' ?>>
<?php if ($logo !== ''): ?>
  <img class="st-logo-img" src="<?= $e($url($logo)) ?>" alt="<?= $e($siteTitle) ?>">
<?php elseif ($logoText !== ''): ?>
  <span class="st-logo-mark"><?= $e($logoText) ?></span>
  <span class="st-logo-name"><?= $e($name) ?></span>
<?php else: ?>
  <span class="st-logo-mark"><?= $e($name) ?></span>
<?php endif ?>
</a>
