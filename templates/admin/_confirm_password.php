<?php
use function OpenSendForm\Admin\h;

/**
 * The current password, needed only when one of some settings changes. Hidden and
 * switched off at first; admin.js shows it as soon as one of them is edited. Without
 * JavaScript the server asks after the first press of Save.
 *
 * @var bool   $askPassword     Show it now.
 * @var string $confirmFields   Names of the settings, separated by spaces.
 * @var string $confirmHelp
 */
?>
<div class="osf-field" data-confirm-password="<?= h($confirmFields) ?>"<?= $askPassword ? '' : ' hidden' ?>>
    <label for="current_password">Your current password</label>
    <input type="password" id="current_password" name="current_password"
           autocomplete="current-password" required<?= $askPassword ? '' : ' disabled' ?>>
    <small><?= h($confirmHelp) ?></small>
</div>
