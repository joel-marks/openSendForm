<?php
use OpenSendForm\Install\Requirements;
use OpenSendForm\Update\Upgrader;
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;

/**
 * Step one of an upgrade: is this host ready, and which file?
 *
 * @var string      $error
 * @var string      $installed
 * @var array<int, array{key:string, label:string, status:string, remedy:string}> $checks
 * @var bool        $blocked
 * @var bool        $totpEnabled
 * @var array<string, mixed> $updates
 * @var string      $releasesUrl
 * @var string|null $rollbackVersion
 * @var bool        $rollbackExpired
 * @var bool        $rollbackNeedsCopy Whether going back restores the database copy.
 * @var string      $csrf
 */
$badge = [
    Requirements::PASS => ['osf-badge--ok', 'OK'],
    Requirements::WARN => ['osf-badge--warn', 'Heads up'],
    Requirements::FAIL => ['osf-badge--danger', 'Action needed'],
];
?>
<h1>Upgrade openSendForm</h1>

<p>You have version <strong><?= h($installed) ?></strong>.
    Download the new release, then upload the zip here. Your settings, forms and
    submissions are kept.</p>

<?php if ($error !== ''): ?>
    <p class="osf-flash osf-flash--error" role="alert"><?= icon('alert-triangle') ?> <strong><?= h($error) ?></strong></p>
<?php endif; ?>

<section>
    <h2>1. Is your site ready?</h2>
    <?php if ($blocked): ?>
        <p>Something needs fixing before you can upgrade. Follow the steps marked
            "Action needed", then reload this page.</p>
    <?php endif; ?>
    <div class="osf-table-wrap">
        <table class="osf-table">
            <thead>
                <tr>
                    <th scope="col">Check</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($checks as $check): ?>
                <?php [$class, $label] = $badge[$check['status']]; ?>
                <tr>
                    <td data-label="Check">
                        <?= h($check['label']) ?>
                        <?php if ($check['remedy'] !== ''): ?>
                            <br><small><?= h($check['remedy']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td data-label="Status"><span class="osf-badge <?= h($class) ?>"><?= h($label) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section>
    <h2>2. Download the release</h2>
    <?php
    // A result older than the installed version is left over from before an upgrade.
    $latest = $updates['latest_version'];
    $latest = $latest !== null && version_compare($latest, $installed, '>=') ? $latest : null;
    ?>
    <?php if ($latest !== null): ?>
        <p>The file you need is <code>osf-php-v<?= h($latest) ?>.zip</code>.
            <?php if ($latest === $installed && $updates['current']): ?>
                You already have this version, so there is nothing to upgrade right now.
            <?php elseif ($latest === $installed): ?>
                You already have this version, but we could not check for a newer one just now. Look on the
                <a href="<?= h($releasesUrl) ?>" target="_blank" rel="noopener noreferrer">releases page</a>.
            <?php endif; ?></p>
    <?php else: ?>
        <p>Get the newest <code>osf-php-vX.Y.Z.zip</code> from the releases page.</p>
    <?php endif; ?>
    <?php if ($latest !== null && $updates['zip_url'] !== null): ?>
        <p><a href="<?= h($updates['zip_url']) ?>" role="button" class="secondary" rel="noopener noreferrer"><?= icon('download') ?> Download osf-php-v<?= h($latest) ?>.zip</a></p>
    <?php else: ?>
        <?php // Without a zip address: that release's own page when it is known. ?>
        <p><a href="<?= h(($latest !== null ? $updates['release_url'] : null) ?? $releasesUrl) ?>" role="button" class="secondary" target="_blank" rel="noopener noreferrer"><?= icon('download') ?> Open the releases page</a></p>
    <?php endif; ?>
    <p><strong>Do not use the 'Source code' downloads on GitHub.</strong></p>
    <p>
        Save the file on your computer. Do not unzip it. If your browser unzips
        downloads by itself (Safari does), turn that off or use another browser.
    </p>
</section>

<section>
    <h2>3. Upload it</h2>
    <form method="post" action="/admin/status/upgrade" enctype="multipart/form-data" data-submit-once>
        <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
        <fieldset<?= $blocked ? ' disabled' : '' ?>>
            <div class="osf-field">
                <label for="release">Release zip</label>
                <input type="file" id="release" name="release" accept=".zip,application/zip" required>
            </div>
            <?php require __DIR__ . '/_reauth.php'; ?>
            <button type="submit">Upload and check</button>
        </fieldset>
    </form>
    <p><small>Nothing changes yet. The file is checked first, then you are asked to confirm.</small></p>
</section>

<?php if ($rollbackVersion !== null): ?>
    <section>
        <h2>Go back to the previous version</h2>
        <?php if ($rollbackExpired): ?>
            <p><?= h(Upgrader::ROLLBACK_EXPIRED) ?></p>
        <?php else: ?>
            <p>Something not right since the last upgrade? You can go back until you upgrade again<?=
                $rollbackNeedsCopy ? ', but for 30 days at most: after that, the copy of the database that it needs is deleted' : '' ?>.</p>
            <p><a href="/admin/status/upgrade/rollback" role="button" class="secondary">Roll back to <?= h($rollbackVersion) ?></a></p>
        <?php endif; ?>
    </section>
<?php endif; ?>
