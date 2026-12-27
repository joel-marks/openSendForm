<?php
use function OpenSendForm\Admin\h;

/**
 * Status, Mail: whether sending is set up, and the shared DNS record results.
 *
 * @var array{configured: bool, sending: bool, selector: string, report: array<string, mixed>} $mail
 * @var array<string, mixed> $report   For _deliverability.php.
 * @var string               $selector For _deliverability.php.
 */
?>
<h1>Mail</h1>

<section>
    <p>
        <span class="osf-badge <?= $mail['configured'] ? 'osf-badge--ok' : 'osf-badge--muted' ?>">
            <?= $mail['configured'] ? 'Yes' : 'No' ?></span> SMTP configured &nbsp;
        <span class="osf-badge <?= $mail['sending'] ? 'osf-badge--ok' : 'osf-badge--muted' ?>">
            <?= $mail['sending'] ? 'On' : 'Off' ?></span> Sending
        <?= $mail['sending'] ? '' : '(messages are deleted after 1 to 5 days, as set for the form)' ?>
    </p>

    <?php require __DIR__ . '/_deliverability.php'; ?>
</section>
