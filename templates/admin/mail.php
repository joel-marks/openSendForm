<?php
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;

/**
 * The mail-setup page: SMTP settings, the enable switch and a test send. The
 * SPF/DKIM/DMARC checker now lives on its own Deliverability page. Non-technical
 * audience — plain language, copy-paste values. No inline scripts/handlers
 * (strict CSP); the enhancements (password show/hide, port auto-fill, From
 * suggestion) reuse admin.js.
 *
 * @var string $error
 * @var string $smtpHost
 * @var string $smtpPort
 * @var string $smtpEncryption
 * @var string $smtpUser
 * @var bool   $passwordSet
 * @var string $typedPassword A new SMTP password, as typed, after a refusal.
 * @var bool   $askPassword   Settings change, so the admin's own password is needed.
 * @var string $fromAddress
 * @var string $fromName
 * @var bool   $mailEnabled
 * @var bool   $smtpReady   An SMTP host is in use.
 * @var bool   $sending     Sending is on.
 * @var array<int, string> $shadowed
 * @var bool   $offerEnable
 * @var string $testRecipient
 * @var string $serviceAddress The saved From address.
 * @var string $csrf
 * @var string $cronMonitorCmd
 * @var string $cronRetryCmd
 * @var OpenSendForm\Install\CronCommands $cron
 * @var bool   $cronDone
 */
?>
<h1>Email settings</h1>

<p>
    <span class="osf-badge <?= $smtpReady ? 'osf-badge--ok' : 'osf-badge--muted' ?>"><?= $smtpReady ? 'Yes' : 'No' ?></span> SMTP configured &nbsp;
    <span class="osf-badge <?= $sending ? 'osf-badge--ok' : 'osf-badge--muted' ?>"><?= $sending ? 'On' : 'Off' ?></span> Sending
    <?= $sending ? '' : '(messages are deleted after 1 to 5 days, as set for the form)' ?>
</p>

<p>
    Set up how openSendForm sends the emails your forms produce. Enter your
    mailbox’s SMTP details, turn sending on, then send yourself a test - the
    email arriving is the proof it all works. The DNS records that keep your
    messages out of spam live on the <a href="/admin/email/deliverability">Deliverability</a> page.
</p>

<?php if (($error ?? '') !== ''): ?>
    <p class="osf-flash osf-flash--error" role="alert"><strong><?= h($error) ?></strong></p>
<?php endif; ?>

<?php if ($shadowed !== []): ?>
    <div class="osf-flash osf-flash--info" role="status">
        <strong>Heads up:</strong> the following
        <?= count($shadowed) === 1 ? 'setting is' : 'settings are' ?> currently set
        by a server environment variable, which overrides what you save here:
        <strong><?= h(implode(', ', $shadowed)) ?></strong>.
        Editing them below has no effect until that override is removed.
    </div>
<?php endif; ?>

<!-- ================= SMTP settings ================= -->
<section>
    <h2>Sending account (SMTP)</h2>
    <p><small>Your host or mailbox provider gives you these details. They are the
        same settings an email program uses to send mail.</small></p>

    <form method="post" action="/admin/email/settings">
        <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">

        <?php
        require dirname(__DIR__) . '/_shared/mail_fields.php';
        ?>

        <div class="osf-field">
            <label class="osf-switch-field">
                <input type="checkbox" class="osf-switch" name="mail_enabled" value="1"
                       role="switch" <?= $mailEnabled ? 'checked' : '' ?>>
                <span>Send emails for new submissions</span>
            </label>
            <small>On, passing submissions are emailed to the form’s recipient.
                Off, they are not emailed, and each message is deleted after the
                period set for its form (1 to 5 days). Turn it on before your
                forms go live.</small>
        </div>

        <?php
        $confirmFields = 'smtp_user smtp_pass smtp_host smtp_encryption smtp_port mail_from_address mail_from_name';
        $confirmHelp = 'Needed because you are changing the sending account or the From details.';
        require __DIR__ . '/_confirm_password.php';
        ?>

        <div class="osf-actions">
            <button type="submit">Save email settings</button>
        </div>
    </form>
</section>

<!-- ================= Test send ================= -->
<section>
    <h2>Send a test email</h2>
    <p><small>Sends one email using the settings you have <strong>saved</strong>
        (save first if you just changed them). The email arriving is the proof
        it all works.</small></p>

    <form method="post" action="/admin/email/settings/test">
        <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
        <div class="osf-field">
            <label for="test_recipient">Send test to</label>
            <input type="email" id="test_recipient" name="test_recipient"
                   value="<?= h($testRecipient) ?>" placeholder="you@example.com" autocomplete="off">
        </div>
        <button type="submit" class="secondary">Send test email</button>
    </form>

    <?php if ($offerEnable): ?>
        <div class="osf-flash osf-flash--info" role="status">
            <p>Your test worked, but email sending is still <strong>off</strong>.
                Turn it on so real submissions get emailed.</p>
            <form method="post" action="/admin/email/settings/enable" class="osf-inline-form">
                <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
                <button type="submit">Enable sending now</button>
            </form>
        </div>
    <?php endif; ?>
</section>

<!-- ================= Service mailbox ================= -->
<section>
    <h2>Check the From address</h2>
    <p><small>The hourly self-check sends a test message to
        <strong><?= h($serviceAddress) ?></strong>, so it must be a real mailbox that
        accepts mail. This asks your mail server whether it does; no message is
        sent. It also runs each time you save the settings above.</small></p>
    <form method="post" action="/admin/email/settings/check">
        <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
        <button type="submit" class="secondary">Check</button>
    </form>
</section>

<!-- ================= Scheduled tasks (cron) ================= -->
<section id="cron">
    <h2>Scheduled tasks (cron)</h2>
    <p><small>Two small jobs keep openSendForm running: hourly monitoring of your
        forms, and an hourly retry of any emails that failed the first time. Add
        each as a cron job in cPanel (<strong>Cron Jobs</strong> → Once Per Hour),
        setting the second job’s Minute to <code>5</code> so they don’t overlap.
        Hourly is recommended; a lower-powered host can run monitoring less often.</small></p>

    <p><small>Both commands end in <code>--quiet</code>: cPanel emails whatever a
        cron job prints, so a quiet run that finds nothing wrong prints nothing
        and sends no mail - an email from one of these jobs means something needs
        attention. Monitoring is zero-noise: it sends nothing while your forms
        are healthy, and never emails the people who submit them.</small></p>

    <h3>Job 1 - monitoring</h3>
    <p class="osf-copy">
        <code><?= h($cronMonitorCmd) ?></code>
        <button type="button" class="secondary outline" data-copy="<?= h($cronMonitorCmd) ?>"><?= icon('copy') ?> Copy</button>
    </p>

    <h3>Job 2 - retry failed emails</h3>
    <p class="osf-copy">
        <code><?= h($cronRetryCmd) ?></code>
        <button type="button" class="secondary outline" data-copy="<?= h($cronRetryCmd) ?>"><?= icon('copy') ?> Copy</button>
    </p>

    <?php require __DIR__ . '/../_shared/cron_php_note.php'; ?>

    <?php if ($cronDone): ?>
        <p class="osf-flash osf-flash--success" role="status">
            <?= icon('check') ?> <span>You’ve marked your scheduled tasks as set up.</span>
        </p>
    <?php else: ?>
        <p><small>Once you’ve added both cron jobs, mark them as set up to clear the
            dashboard reminder.</small></p>
        <form method="post" action="/admin/email/settings/cron-done">
            <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
            <div class="osf-actions">
                <button type="submit" class="secondary"><?= icon('check') ?> I’ve set these up</button>
            </div>
        </form>
    <?php endif; ?>
</section>
