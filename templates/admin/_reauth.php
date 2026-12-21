<?php
/**
 * Current password, plus a code when two-factor authentication is on.
 *
 * @var bool $totpEnabled
 */
?>
<div class="osf-field">
    <label for="current_password">Your current password</label>
    <input type="password" id="current_password" name="current_password"
           autocomplete="current-password" required>
</div>
<?php if ($totpEnabled): ?>
    <div class="osf-field">
        <label for="code">Authentication code</label>
        <input type="text" id="code" name="code" inputmode="numeric"
               autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" required>
    </div>
<?php endif; ?>
