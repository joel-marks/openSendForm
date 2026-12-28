<?php use function OpenSendForm\Admin\h; ?>
<?php use function OpenSendForm\Admin\asset; ?>
<?php use function OpenSendForm\Admin\appbar; ?>
<?php
use OpenSendForm\Admin\SubNav;

// "forms" is a tab; "status/upgrade" is a page of the System tab.
$activeNav = (string) ($activeNav ?? '');
$inSystem = isset(SubNav::pages()[$activeNav]);
$hasSubNav = ($showNav ?? false) === true && $inSystem;
?>
<!DOCTYPE html>
<html lang="en" data-palette="github">
<head>
    <?php /* First in <head>, blocking: applies the stored theme to <html>
             before first paint so there is no flash of the wrong theme. */ ?>
    <script src="<?= h(asset('/assets/theme-init.js')) ?>"></script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>osf - <?= h($title ?? 'Admin') ?></title>
    <link rel="stylesheet" href="<?= h(asset('/assets/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= h(asset('/assets/admin.css')) ?>">
</head>
<body>
<?php /* The ONE header component (src/Admin/appbar.php): both rows, one wrapper.
         Signed-in screens get the full variant (tabs + account menu); the
         pre-auth login/TOTP screens get the chrome-only variant — same header,
         no session-specific items. There is no chrome-free page. */ ?>
<?php if (($showNav ?? false) === true): ?>
    <?= appbar([
        'variant'    => 'full',
        'active'     => $inSystem ? 'system' : $activeNav,
        'adminName'  => $adminName ?? '',
        'csrf'       => $csrf ?? '',
        'updateTone' => $updateTone ?? null,
    ]) ?>
<?php else: ?>
    <?= appbar(['variant' => 'chrome-only']) ?>
<?php endif; ?>
<main class="container">
    <?php require __DIR__ . '/_flash.php'; ?>
    <?php if ($hasSubNav): ?>
        <div class="osf-subnav-layout">
            <?php require __DIR__ . '/_subnav.php'; ?>
            <div class="osf-subnav-content">
                <?= $content /* already-escaped view output */ ?>
            </div>
        </div>
    <?php else: ?>
        <?= $content /* already-escaped view output */ ?>
    <?php endif; ?>
</main>
<?php foreach (($extraScripts ?? []) as $src): ?>
    <script src="<?= h(asset($src)) ?>" defer></script>
<?php endforeach; ?>
<script src="<?= h(asset('/assets/admin.js')) ?>" defer></script>
</body>
</html>
