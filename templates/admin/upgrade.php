<?php
use OpenSendForm\Install\Requirements;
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
    <p>
        <?php if ($updates['zip_url'] !== null && version_compare((string) $updates['latest_version'], $installed, '>')): ?>
            <a href="<?= h((string) $updates['zip_url']) ?>" rel="noopener noreferrer">Download openSendForm <?= h((string) $updates['latest_version']) ?></a>
        <?php else: ?>
            Get the newest <code>osf-php-v...zip</code> from the
            <a href="<?= h($releasesUrl) ?>" target="_blank" rel="noopener noreferrer">releases page</a>
        <?php endif; ?>
        and save it on your computer. Do not unzip it. If your browser unzips
        downloads by itself (Safari does), turn that off or use another browser.
    </p>
</section>

<section>
    <h2>3. Upload it</h2>
    <form method="post" action="/admin/upgrade" enctype="multipart/form-data">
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
        <p>Something not right since the last upgrade? You can go back until you upgrade again.</p>
        <p><a href="/admin/upgrade/rollback" role="button" class="secondary">Roll back to <?= h($rollbackVersion) ?></a></p>
    </section>
<?php endif; ?>

<p><a href="/admin/status">Back to Status</a></p>
