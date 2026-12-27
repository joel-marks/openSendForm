<?php
/**
 * "Keep me signed in". Shown above the code on the two-factor page: the code boxes
 * send the form on the last digit.
 *
 * @var bool $remember
 */
?>
<div class="osf-field">
    <label for="remember">
        <input type="checkbox" id="remember" name="remember" value="1"
               aria-describedby="remember_help" <?= ($remember ?? false) ? 'checked' : '' ?>>
        Keep me signed in on this device for <?= \OpenSendForm\Auth\RememberedDevices::DAYS ?> days
    </label>
    <small id="remember_help">Do not use this on a shared computer.</small>
</div>
