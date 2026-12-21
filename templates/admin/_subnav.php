<?php
use OpenSendForm\Admin\SubNav;
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;
use function OpenSendForm\Admin\updateDot;

/**
 * The left sub-navigation of a section. Rendered by layout.php on every page
 * whose section is listed in SubNav.
 *
 * @var string      $section    A key of SubNav::SECTIONS.
 * @var string      $activeSub  The slug of the page being shown.
 * @var string|null $updateTone Set when an update is known.
 */
$sub = SubNav::SECTIONS[$section];
?>
<nav class="osf-subnav" aria-label="<?= h($sub['label']) ?>">
    <ul class="osf-subnav-list">
        <?php foreach ($sub['pages'] as $slug => $page): ?>
            <li><a class="osf-subnav-link" href="<?= h(SubNav::url($section, $slug)) ?>"<?= $slug === $activeSub ? ' aria-current="page"' : '' ?>><?= icon($page['icon']) ?> <?= h($page['label']) ?><?= $section === 'status' && $slug === 'upgrade' ? updateDot($updateTone ?? null) : '' ?></a></li>
        <?php endforeach; ?>
    </ul>
</nav>
