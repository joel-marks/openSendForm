<?php
use function OpenSendForm\Admin\h;

/**
 * @var string $error
 * @var string $installed
 * @var string $version
 * @var bool   $restoresDatabase
 * @var bool   $automaticBackup
 * @var string $upgradedAt
 * @var bool   $totpEnabled
 * @var string $csrf
 */
?>
<h1>Roll back to <?= h($version) ?></h1>

<p>This removes version <?= h($installed) ?> and puts version <?= h($version) ?> back.
    Your forms are paused for a few seconds.</p>

<?php if ($restoresDatabase): ?>
    <p role="alert"><strong>Submissions and settings changes made since the upgrade
        (<?= h($upgradedAt) ?> UTC) will be lost.</strong> The upgrade changed the
        database, so the backup made just before it is put back too. A copy of the
        current database is kept in <code>var/backups</code>.</p>
<?php elseif ($automaticBackup): ?>
    <p>The upgrade did not change your database, so your submissions and settings stay as they are.</p>
<?php else: ?>
    <p>Your MySQL database stays as it is.</p>
<?php endif; ?>

<?php if ($error !== ''): ?>
    <p class="osf-flash osf-flash--error" role="alert"><strong><?= h($error) ?></strong></p>
<?php endif; ?>

<form method="post" action="/admin/status/upgrade/rollback" data-submit-once>
    <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
    <?php require __DIR__ . '/_reauth.php'; ?>
    <div class="osf-actions">
        <button type="submit" class="osf-danger">Roll back to <?= h($version) ?></button>
        <a href="/admin/status/upgrade" role="button" class="secondary">Cancel</a>
    </div>
</form>
