<?php
use OpenSendForm\Admin\SubNav;
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;
use function OpenSendForm\Admin\updateDot;

/**
 * The left sub-navigation of the System tab. Rendered by layout.php on every page
 * that is listed in SubNav.
 *
 * @var string      $activeNav  The page being shown, such as "status/upgrade".
 * @var string|null $updateTone Set when an update is known.
 */
?>
<nav class="osf-subnav" aria-label="<?= h(SubNav::LABEL) ?>">
    <?php foreach (SubNav::GROUPS as $group => $pages): ?>
        <div class="osf-subnav-group">
            <p class="osf-subnav-heading" id="subnav-<?= h(strtolower($group)) ?>"><?= h($group) ?></p>
            <ul class="osf-subnav-list" aria-labelledby="subnav-<?= h(strtolower($group)) ?>">
                <?php foreach ($pages as $page => $item): ?>
                    <li><a class="osf-subnav-link" href="<?= h(SubNav::url($page)) ?>"<?= $page === $activeNav ? ' aria-current="page"' : '' ?>><?= icon($item['icon']) ?> <?= h($item['label']) ?><?= $page === 'status/upgrade' ? updateDot($updateTone ?? null) : '' ?></a></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endforeach; ?>
</nav>
