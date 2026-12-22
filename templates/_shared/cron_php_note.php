<?php
use OpenSendForm\Install\CronCommands;
use function OpenSendForm\Admin\h;

/**
 * Where the PHP path in the two cron commands comes from. Shared by the
 * installer's Scheduled tasks step and the Email settings page.
 *
 * @var CronCommands $cron
 */
$cronGuide = '<a href="https://opensendform.com/guides/install" target="_blank" rel="noopener">install guide</a>';
?>
<?php if ($cron->detected()): ?>
    <p><small>If cron reports that the PHP path (<code><?= h($cron->phpBinary()) ?></code>)
        does not work, ask your host for the path of their command-line PHP and
        replace the start of each command with it. The <?= $cronGuide ?> explains
        how to find it.</small></p>
<?php else: ?>
    <div class="osf-flash osf-flash--info" role="note">
        <p><strong>Confirm the PHP path first.</strong> openSendForm could not find
            your host’s command-line PHP, so these commands use the usual cPanel
            path, <code><?= h($cron->phpBinary()) ?></code>. Ask your host whether it
            is right for your account, and replace the start of each command if it
            is not. The <?= $cronGuide ?> explains more.</p>
    </div>
<?php endif; ?>
