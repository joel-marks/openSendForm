<?php
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;

/**
 * The upgrade itself: a checklist that upgrade.js works through, then the
 * result. Reloading at any time shows the true state and carries on.
 *
 * @var array<string, mixed>  $state           See Update\UpgradeState.
 * @var array<string, string> $labels
 * @var string|null           $nextStep
 * @var string|null           $rollbackVersion
 * @var bool                  $rollbackExpired
 * @var string                $csrf
 */
$status = (string) $state['status'];
$from = (string) $state['from_version'];
$to = (string) $state['to_version'];
$error = $state['error'];
$active = $status === 'running' || $status === 'rolling_back';
$words = ['pending' => 'Waiting', 'running' => 'Working', 'done' => 'Done', 'failed' => 'Failed'];
$tones = ['pending' => 'muted', 'running' => 'info', 'done' => 'ok', 'failed' => 'danger'];
?>
<?php if ($active): ?>
    <h1><?= $status === 'running' ? 'Upgrading to ' . h($to) : 'Putting ' . h($from) . ' back' ?></h1>
    <p>Keep this page open. It normally takes less than a minute.</p>
<?php elseif ($status === 'done'): ?>
    <h1>openSendForm is now <?= h($to) ?></h1>
    <p class="osf-flash osf-flash--success" role="status"><?= icon('check') ?>
        <span>The upgrade is finished and your forms are working again.</span></p>
<?php elseif ($status === 'rolled_back'): ?>
    <h1>openSendForm is back to <?= h($from) ?></h1>
    <p class="osf-flash osf-flash--success" role="status"><?= icon('check') ?>
        <span>Version <?= h($to) ?> was removed and your forms are working again.</span></p>
<?php else: ?>
    <h1>The upgrade did not work</h1>
    <div class="osf-flash osf-flash--error" role="alert">
        <?= icon('alert-triangle') ?>
        <span>
            <?php if ($error !== null): ?>
                <?php if (isset($labels[$error['step']])): ?>
                    It stopped at "<?= h($labels[$error['step']]) ?>".
                <?php endif; ?>
                <?= h($error['message']) ?>
                <?php if (($error['detail'] ?? null) !== null): ?>
                    <br><small>Detail: <?= h($error['detail']) ?></small>
                <?php endif; ?>
            <?php endif; ?>
        </span>
    </div>
    <?php if (($error['rollback_problem'] ?? null) !== null): ?>
        <p><strong>The previous version could not be put back completely.</strong>
            <?= h($error['rollback_problem']) ?></p>
        <p>To finish by hand, open cPanel's File Manager, turn on "Show Hidden
            Files". For each item in the <code>.osf-previous</code> folder, except
            its <code>.htaccess</code>, delete the item with the same name in the
            folder above and move the old one there. Leave the <code>var</code>
            folder alone.</p>
    <?php else: ?>
        <p>
            <?php if ($state['rolled_back'] === true): ?>
                Version <?= h($from) ?> was put back automatically<?= $state['migrations_applied'] !== [] && $state['database'] === 'sqlite' ? ', with your database backup' : '' ?>.
            <?php else: ?>
                Nothing was changed: you still have version <?= h($from) ?>.
            <?php endif; ?>
            Your forms are working again.
        </p>
        <?php if ($state['database'] === 'mysql' && $state['migrations_applied'] !== []): ?>
            <p><strong>Your MySQL database had already been changed.</strong> If
                something looks wrong, restore the backup you made in cPanel.</p>
        <?php endif; ?>
        <h2>What to do next</h2>
        <ul>
            <li>If the message above names something you can fix, such as disk space
                or folder permissions, fix it and try again.</li>
            <li>Otherwise <a href="https://github.com/joel-marks/openSendForm/issues" target="_blank" rel="noopener noreferrer">report the problem</a>
                with the message above. You can keep using version <?= h($from) ?>.</li>
        </ul>
    <?php endif; ?>
<?php endif; ?>

<?php if ($status !== 'rolled_back'): ?>
    <ol class="osf-checklist"<?php if ($active): ?> data-upgrade="<?= h($status) ?>" data-next="<?= h($nextStep) ?>" data-csrf="<?= h($csrf) ?>"<?php endif; ?>>
        <?php foreach ($labels as $step => $label): ?>
            <?php $is = (string) ($state['steps'][$step] ?? 'pending'); ?>
            <li data-step="<?= h($step) ?>">
                <span><?= h($label) ?></span>
                <span class="osf-badge osf-badge--<?= h($tones[$is] ?? 'muted') ?>"><?= h($words[$is] ?? $is) ?></span>
            </li>
        <?php endforeach; ?>
    </ol>
<?php endif; ?>

<?php if ($active): ?>
    <p class="osf-flash osf-flash--error" role="alert" data-upgrade-problem hidden></p>
    <noscript>
        <form method="post" action="/admin/status/upgrade/step">
            <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="page" value="1">
            <p>JavaScript is off, so press this button once for each step.</p>
            <button type="submit">Run the next step</button>
        </form>
    </noscript>
<?php else: ?>
    <div class="osf-actions">
        <a href="/admin/status/environment" role="button">Go to Status</a>
        <?php if ($status === 'failed'): ?>
            <a href="/admin/status/upgrade" role="button" class="secondary">Try again</a>
        <?php elseif ($rollbackVersion !== null && !$rollbackExpired): ?>
            <a href="/admin/status/upgrade/rollback" role="button" class="secondary">Roll back to <?= h($rollbackVersion) ?></a>
        <?php endif; ?>
    </div>
<?php endif; ?>
