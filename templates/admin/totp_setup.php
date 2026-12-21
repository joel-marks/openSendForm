<?php
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;
?>
<h1>Two-factor authentication</h1>

<?php if (($enabled ?? false) === true): ?>

    <p>Two-factor authentication is <strong>enabled</strong> on your account.</p>

    <h2>Recovery codes</h2>
    <?php if ($remainingCodes <= 2): ?>
        <p class="osf-flash osf-flash--warning" role="alert">
            <?= icon('alert-triangle') ?>
            <span><strong><?= $remainingCodes === 0
                ? 'You have no unused recovery codes left.'
                : 'You have only ' . h((string) $remainingCodes) . ' unused recovery ' . ($remainingCodes === 1 ? 'code' : 'codes') . ' left.' ?></strong>
            Generate a new set now, so that you can still sign in if you lose your authenticator.</span>
        </p>
    <?php else: ?>
        <p>You have <strong><?= h((string) $remainingCodes) ?></strong> unused recovery codes left.</p>
    <?php endif; ?>
    <p>
        Recovery codes are shown only when created. If you have lost them,
        generate a new set; the old ones stop working.
    </p>
    <?php if ($error !== ''): ?>
        <p class="osf-flash osf-flash--error" role="alert"><strong><?= h($error) ?></strong></p>
    <?php endif; ?>
    <?php $totpEnabled = true; ?>
    <form method="post" action="/admin/totp/recovery-codes/regenerate" data-submit-once>
        <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
        <?php $reauthId = 'regenerate_'; require __DIR__ . '/_reauth.php'; ?>
        <button type="submit">Regenerate recovery codes</button>
    </form>

    <?php /* Clearly separated destructive action: disabling 2FA. */ ?>
    <section class="osf-danger-zone">
        <h2>Disable two-factor authentication</h2>
        <p>
            Turning off two-factor authentication removes your authenticator
            secret and all recovery codes.
        </p>
        <?php if ($disableError !== ''): ?>
            <p class="osf-flash osf-flash--error" role="alert"><strong><?= h($disableError) ?></strong></p>
        <?php endif; ?>
        <form method="post" action="/admin/totp/disable" data-submit-once>
            <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
            <?php $reauthId = 'disable_'; require __DIR__ . '/_reauth.php'; ?>
            <button type="submit" class="osf-danger">Disable two-factor authentication</button>
        </form>
    </section>

<?php else: ?>

    <p>
        Scan the QR code below with your authenticator app, or enter the key
        manually. Then confirm with the 6-digit code the app shows.
    </p>

    <?php /* JS renders an SVG QR from data-qr client-side; the secret never
             leaves the page. With JS off, the otpauth URI below is the fallback. */ ?>
    <div class="osf-qr" data-qr="<?= h($otpauthUri) ?>">
        <noscript><small>Enable JavaScript to see a QR code, or use the key below.</small></noscript>
    </div>

    <p><small>Provisioning URI (if you cannot scan the QR):</small></p>
    <p><code><?= h($otpauthUri) ?></code></p>

    <p>Manual entry key:</p>
    <p>
        <span class="osf-copy">
            <code><?= h($manualKey) ?></code>
            <button type="button" class="secondary outline" data-copy="<?= h($manualKey) ?>"><?= icon('copy') ?> Copy</button>
        </span>
    </p>

    <?php if (($error ?? '') !== ''): ?>
        <p class="osf-flash osf-flash--error" role="alert"><strong><?= h($error) ?></strong></p>
    <?php endif; ?>

    <form method="post" action="/admin/totp/setup" data-submit-once>
        <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
        <div class="osf-field">
            <label for="code">Authentication code</label>
            <input type="text" id="code" name="code" inputmode="numeric"
                   autocomplete="one-time-code" pattern="[0-9]*" maxlength="6"
                   autofocus required data-totp-code>
        </div>
        <button type="submit">Enable two-factor authentication</button>
    </form>

<?php endif; ?>

<p><a href="/admin">Back to dashboard</a></p>
