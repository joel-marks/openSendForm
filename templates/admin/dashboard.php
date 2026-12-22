<?php
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\truncate;
use function OpenSendForm\Admin\statusBadgeClass;
use function OpenSendForm\Admin\statCardToneClass;
use function OpenSendForm\Admin\icon;

/**
 * @var int   $activeForms
 * @var int   $todayCount
 * @var int   $failedCount
 * @var int   $deadCount
 * @var bool  $totpEnabled
 * @var array<int, array{id:int, name:string, fault:string}> $turnstileFaults
 * @var array{version:string, installed:string, zip_url:?string, release_url:?string, security:bool}|null $updateNotice
 * @var array<int, array<string, mixed>> $recent
 */
?>
<h1>Dashboard</h1>

<?php if (($pendingMigrations ?? 0) > 0): ?>
    <?php /* Not dismissible: this stays until the admin actually runs the
             migration, unlike the 2FA/mail nudges below. */ ?>
    <div class="osf-flash osf-flash--error" role="alert">
        <?= icon('alert-triangle') ?>
        <span><strong>Database update required</strong> - run <code>bin/osf migrate</code>
        (<?= h((string) $pendingMigrations) ?> pending migration<?= $pendingMigrations === 1 ? '' : 's' ?>).</span>
    </div>
<?php endif; ?>

<?php if (($mbstringMissing ?? false) === true): ?>
    <?php /* Not dismissible: no form email can be built without it. */ ?>
    <div class="osf-flash osf-flash--error" role="alert">
        <?= icon('alert-triangle') ?>
        <span><strong>The PHP "mbstring" extension is missing</strong>, so submissions
        are saved but not emailed to you. Turn it on in your hosting control panel, or
        ask your host to. The waiting submissions are then sent by the hourly retry
        job, or at once with <strong>Retry all due now</strong> on the
        <a href="/admin/submissions">Submissions</a> page.</span>
    </div>
<?php endif; ?>

<?php if (($monitorFailures ?? []) !== []): ?>
    <?php /* Not dismissible: a real submission has failed to deliver (or been
             given up on) for these forms and has not since recovered - the
             owner may be missing messages. Driven by real traffic (passive
             per-form monitoring); it clears itself once a later delivery for
             the form succeeds. */ ?>
    <div class="osf-flash osf-flash--error" role="alert">
        <?= icon('alert-triangle') ?>
        <span><strong>Form delivery is failing</strong> -
        <?php
        $names = array_map(static fn (array $f): string => h((string) $f['form_name']), $monitorFailures);
        ?>
        recent submissions did not reach you for
        <?= count($names) === 1 ? 'form' : 'forms' ?> <?= implode(', ', $names) ?>.
        See the <a href="/admin/status/monitoring">Monitoring</a> page, or
        <code>bin/osf monitor:status</code>, for detail.</span>
    </div>
<?php endif; ?>

<?php foreach ($turnstileFaults ?? [] as $form): ?>
    <?php /* Not dismissible: a mistake in the set-up, not an outage. Submissions
             still arrive, unfiltered by Turnstile, until it is fixed. */ ?>
    <div class="osf-flash osf-flash--error" role="alert">
        <?= icon('alert-triangle') ?>
        <span><strong>Turnstile is not protecting</strong>
        <a href="/admin/forms/<?= h((string) $form['id']) ?>/edit"><?= h($form['name']) ?></a>.
        <?= h($form['fault']) ?> Submissions still reach you in the meantime.</span>
    </div>
<?php endforeach; ?>

<?php if (($updateNotice ?? null) !== null): ?>
    <?php /* A newer release exists. Dismissible per version, except a security
             release, which stays until it is installed. */ ?>
    <div class="osf-flash <?= $updateNotice['security'] ? 'osf-flash--error' : 'osf-flash--info' ?> osf-nudge" role="<?= $updateNotice['security'] ? 'alert' : 'note' ?>">
        <span>
            <?= icon($updateNotice['security'] ? 'alert-triangle' : 'info') ?>
            <strong>openSendForm <?= h($updateNotice['version']) ?> is available</strong>
            (you have <?= h($updateNotice['installed']) ?>).
            <?php if ($updateNotice['security']): ?>
                This update fixes a security problem - please install it soon.
            <?php endif; ?>
            <a href="/admin/status/upgrade" role="button" class="osf-btn-sm">Upgrade</a>
            <?php if ($updateNotice['zip_url'] !== null): ?>
                <a href="<?= h($updateNotice['zip_url']) ?>" rel="noopener noreferrer">Download</a>
            <?php endif; ?>
            <?= $updateNotice['zip_url'] !== null && $updateNotice['release_url'] !== null ? '-' : '' ?>
            <?php if ($updateNotice['release_url'] !== null): ?>
                <a href="<?= h($updateNotice['release_url']) ?>" target="_blank" rel="noopener noreferrer">Release notes</a>
            <?php endif; ?>
        </span>
        <?php if (!$updateNotice['security']): ?>
            <form method="post" action="/admin/update/dismiss" class="osf-inline-form">
                <input type="hidden" name="_csrf" value="<?= h($csrf ?? '') ?>">
                <input type="hidden" name="version" value="<?= h($updateNotice['version']) ?>">
                <button type="submit" class="secondary outline osf-btn-sm" aria-label="Dismiss">
                    <?= icon('x') ?>
                </button>
            </form>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if (($showNudge ?? false) === true): ?>
    <?php /* Dismissible-per-session nudge urging 2FA enrolment. Dismissing
             sets a session flag (see AdminController::dismissNudge); it
             returns after 2FA is disabled again. */ ?>
    <div class="osf-flash osf-flash--info osf-nudge" role="note">
        <span>
            <?= icon('info') ?>
            <strong>Protect your account.</strong>
            Two-factor authentication is not enabled.
            <a href="/admin/totp/setup">Set it up now</a>.
        </span>
        <form method="post" action="/admin/nudge/dismiss" class="osf-inline-form">
            <input type="hidden" name="_csrf" value="<?= h($csrf ?? '') ?>">
            <button type="submit" class="secondary outline osf-btn-sm" aria-label="Dismiss">
                <?= icon('x') ?>
            </button>
        </form>
    </div>
<?php endif; ?>

<?php if (($showMailNudge ?? false) === true): ?>
    <?php /* Second dismissible nudge, mirroring the 2FA one: email sending is
             off, so submissions are saved but not delivered. Points at the
             mail-setup wizard. Returns if sending is turned off again. */ ?>
    <div class="osf-flash osf-flash--info osf-nudge" role="note">
        <span>
            <?= icon('info') ?>
            <strong>Email sending is not set up yet.</strong>
            Submissions are being saved but not emailed to you.
            <a href="/admin/email/settings">Set up email now</a>.
        </span>
        <form method="post" action="/admin/nudge/mail/dismiss" class="osf-inline-form">
            <input type="hidden" name="_csrf" value="<?= h($csrf ?? '') ?>">
            <button type="submit" class="secondary outline osf-btn-sm" aria-label="Dismiss">
                <?= icon('x') ?>
            </button>
        </form>
    </div>
<?php endif; ?>

<?php if (($showCronBanner ?? false) === true): ?>
    <?php /* Scheduled-tasks reminder: shown while the installer choice is still
             "later" and no monitor run has been observed. Not session-dismissible
             — it clears by marking the tasks set up on the Email settings page (where the
             commands live) or automatically once the monitor cron has run. */ ?>
    <div class="osf-flash osf-flash--info osf-nudge" role="note">
        <span>
            <?= icon('clock') ?>
            <strong>Scheduled tasks aren’t set up yet.</strong>
            openSendForm needs two hourly cron jobs to monitor your forms and
            retry failed emails. <a href="/admin/email/settings#cron">Set them up now</a>.
        </span>
    </div>
<?php endif; ?>

<?php /* Tone per card is decided in PHP (see statCardToneClass): a zero value
         is always info/blue; a non-zero value is success, except the two
         failure-measuring stats (Failed, Dead) which go danger. -subtle family
         only — a restrained accent, no coloured numerals. Each card links to
         its obvious destination; the filtered submissions links reuse the
         existing status= query parameter (see SubmissionsController). */ ?>
<section class="osf-stats">
    <a href="/admin/forms" class="osf-stat <?= h(statCardToneClass($activeForms, false)) ?>">
        <div class="osf-stat-value"><?= h((string) $activeForms) ?></div>
        <div class="osf-stat-label">Active forms</div>
    </a>
    <a href="/admin/submissions" class="osf-stat <?= h(statCardToneClass($todayCount, false)) ?>">
        <div class="osf-stat-value"><?= h((string) $todayCount) ?></div>
        <div class="osf-stat-label">Submissions today</div>
    </a>
    <a href="/admin/submissions?status=failed" class="osf-stat <?= h(statCardToneClass($failedCount, true)) ?>">
        <div class="osf-stat-value"><?= h((string) $failedCount) ?></div>
        <div class="osf-stat-label">Failed (retrying)</div>
    </a>
    <a href="/admin/submissions?status=dead" class="osf-stat <?= h(statCardToneClass($deadCount, true)) ?>">
        <div class="osf-stat-value"><?= h((string) $deadCount) ?></div>
        <div class="osf-stat-label">Dead (gave up)</div>
    </a>
</section>

<h2>Recent delivery problems</h2>
<?php if ($recent === []): ?>
    <p>No failed or dead submissions. 🎉</p>
<?php else: ?>
    <div class="osf-table-wrap">
        <table class="osf-table">
            <thead>
                <tr>
                    <th scope="col">Form</th>
                    <th scope="col">Created</th>
                    <th scope="col">Status</th>
                    <th scope="col">Attempts</th>
                    <th scope="col">Last error</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($recent as $row): ?>
                <?php
                $status = (string) $row['status'];
                $error = (string) ($row['last_error'] ?? '');
                ?>
                <tr>
                    <td data-label="Form">
                        <a href="/admin/submissions?status=<?= h($status) ?>&amp;form=<?= h((string) $row['form_id']) ?>">
                            <?= h((string) ($row['form_name'] ?? ('#' . $row['form_id']))) ?>
                        </a>
                    </td>
                    <td data-label="Created"><?= h((string) $row['created_at']) ?></td>
                    <td data-label="Status"><span class="osf-badge <?= h(statusBadgeClass($status)) ?>"><?= h($status) ?></span></td>
                    <td data-label="Attempts"><?= h((string) $row['attempts']) ?></td>
                    <td data-label="Last error">
                        <?php if ($error === ''): ?>
                            <span aria-hidden="true">-</span>
                        <?php elseif (truncate($error, 80) === $error): ?>
                            <?= h($error) ?>
                        <?php else: ?>
                            <details class="osf-error-detail">
                                <summary><?= h(truncate($error, 80)) ?></summary>
                                <pre><?= h($error) ?></pre>
                            </details>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<p>
    <?php if ($totpEnabled === false): ?>
        <a href="/admin/totp/setup">Set up two-factor authentication</a>
    <?php else: ?>
        <a href="/admin/totp/setup">Manage two-factor authentication</a>
    <?php endif; ?>
</p>

<p><small><a href="https://opensendform.com/guides/reinstall" target="_blank" rel="noopener">Instructions
    to reinstall app</a><span class="osf-visually-hidden"> (opens in a new tab)</span></small></p>
