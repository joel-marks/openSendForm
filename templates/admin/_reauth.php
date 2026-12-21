<?php
use function OpenSendForm\Admin\h;

/**
 * Current password, plus a code when two-factor authentication is on.
 *
 * @var bool   $totpEnabled
 * @var string $reauthId    Optional id prefix, for a page with more than one.
 */
$reauthId ??= '';
?>
<div class="osf-field">
    <label for="<?= h($reauthId) ?>current_password">Your current password</label>
    <input type="password" id="<?= h($reauthId) ?>current_password" name="current_password"
           autocomplete="current-password" required>
</div>
<?php if ($totpEnabled): ?>
    <div class="osf-field">
        <label for="<?= h($reauthId) ?>code">6-digit code from your authenticator app</label>
        <input type="text" id="<?= h($reauthId) ?>code" name="code" inputmode="numeric"
               autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" required>
    </div>
<?php endif; ?>
