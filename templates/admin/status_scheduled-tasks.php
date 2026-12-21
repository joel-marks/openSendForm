<?php
use function OpenSendForm\Admin\h;

/**
 * Status, Scheduled tasks: whether the cron jobs are marked as set up.
 *
 * @var string $cron 'done', 'later' or anything else for unknown.
 */
?>
<h1>Scheduled tasks</h1>

<section>
    <p>
        <?php if ($cron === 'done'): ?>
            <span class="osf-badge osf-badge--ok">Set up</span>
            Cron jobs are marked as set up.
        <?php elseif ($cron === 'later'): ?>
            <span class="osf-badge osf-badge--warn">Deferred</span>
            Cron setup was deferred. See the <a href="/admin/email/settings#cron">Email settings</a>
            for the commands.
        <?php else: ?>
            <span class="osf-badge osf-badge--muted">Unknown</span>
            Cron setup state is not recorded. See the
            <a href="/admin/email/settings#cron">Email settings</a> for the commands.
        <?php endif; ?>
    </p>
</section>
