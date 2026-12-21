<?php
use function OpenSendForm\Admin\h;

/**
 * Status, Updates: what the last check for a newer release found.
 *
 * @var array<string, mixed> $updates
 * @var string               $csrf
 */
?>
<h1>Updates</h1>

<section>
    <p>
        <strong>Installed version:</strong> <?= h((string) $updates['installed']) ?><br>
        <strong>Latest known version:</strong>
        <?php if ($updates['latest_version'] === null): ?>
            Not known yet
        <?php else: ?>
            <?= h((string) $updates['latest_version']) ?>
            <?php if (!$updates['available']): ?>
                <?php // Only on a fresh answer: an old one cannot rule out a newer release. ?>
                <?php if ($updates['current']): ?>
                    <span class="osf-badge osf-badge--ok">Up to date</span>
                <?php endif; ?>
            <?php elseif ($updates['security']): ?>
                <span class="osf-badge osf-badge--danger">Security update available</span>
            <?php else: ?>
                <span class="osf-badge osf-badge--warn">Update available</span>
            <?php endif; ?>
        <?php endif; ?><br>
        <strong>Last checked:</strong>
        <?= $updates['checked_at'] === null ? 'Never' : h((string) $updates['checked_at']) . ' UTC' ?>
        <?php if ($updates['last_error'] !== null): ?>
            <br><strong>Last error:</strong> <?= h((string) $updates['last_error']) ?>
        <?php endif; ?>
    </p>
    <p><a href="/admin/status/upgrade" role="button" class="<?= $updates['available'] ? '' : 'secondary' ?>">Upgrade openSendForm</a></p>
    <?php if ($updates['enabled']): ?>
        <form method="post" action="/admin/status/updates/check">
            <input type="hidden" name="_csrf" value="<?= h($csrf ?? '') ?>">
            <button type="submit" class="secondary">Check now</button>
        </form>
        <p><small>Checked every 6 hours by the <code>monitor:run</code> cron job, and when you
            open this page or the Upgrade page, by asking GitHub for the latest release. GitHub sees this server's IP address and
            the installed version, nothing else.</small></p>
    <?php else: ?>
        <p><small>Update checks are turned off (<code>UPDATE_CHECK_ENABLED</code>).</small></p>
    <?php endif; ?>
</section>
