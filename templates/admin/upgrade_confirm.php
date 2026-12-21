<?php
use function OpenSendForm\Admin\h;

/**
 * Step two: the checked release, and what is about to happen.
 *
 * @var array{id:string, version:string, from:string, pending_migrations:int} $staged
 * @var string $notesUrl
 * @var bool   $automaticBackup
 * @var string $csrf
 */
$pending = (int) $staged['pending_migrations'];
?>
<h1>Ready to upgrade</h1>

<p>The file is a genuine openSendForm release.</p>

<section>
    <h2><?= h($staged['from']) ?> &rarr; <?= h($staged['version']) ?></h2>
    <p><a href="<?= h($notesUrl) ?>" target="_blank" rel="noopener noreferrer">Release notes</a></p>
    <p>
        <?php if ($pending === 0): ?>
            Your database does not need any changes.
        <?php else: ?>
            Your database will get <?= h((string) $pending) ?> update<?= $pending === 1 ? '' : 's' ?>.
        <?php endif; ?>
    </p>
    <p>Your forms are paused while the upgrade runs, normally for less than a minute.
        Visitors who press send are asked to try again in a minute.</p>
    <?php if ($automaticBackup): ?>
        <p>Your database is backed up first. If anything goes wrong, the current
            version and your data are put back automatically.</p>
    <?php else: ?>
        <p class="osf-flash osf-flash--error" role="note"><span><strong>Your MySQL database is not backed up automatically.</strong>
            If anything goes wrong the current version of the app is put back, but
            changes to the database can't be undone. Make a backup first: in cPanel
            open "Backup" or "phpMyAdmin" and download your database.</span></p>
    <?php endif; ?>

    <form method="post" action="/admin/status/upgrade/start">
        <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
        <?php if (!$automaticBackup): ?>
            <div class="osf-field">
                <label><input type="checkbox" name="backup_acknowledged" value="1" required>
                    I have backed up my database, or I accept that it can't be restored.</label>
            </div>
        <?php endif; ?>
        <div class="osf-actions">
            <button type="submit">Upgrade now</button>
            <a href="/admin/status/upgrade" role="button" class="secondary">Cancel</a>
        </div>
    </form>
</section>
