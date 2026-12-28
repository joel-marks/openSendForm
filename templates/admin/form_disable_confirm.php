<?php
use function OpenSendForm\Admin\h;

/**
 * @var int    $formId
 * @var string $formName
 * @var string $from   'edit' when the switch on the form's page was used.
 * @var string $back   Where Cancel goes.
 * @var string $csrf
 */
?>
<h1>Pause form</h1>

<p>You are about to pause the form <strong><?= h($formName) ?></strong>.</p>

<p role="alert">
    <strong>This stops the form on your website.</strong> Nobody can send a message with it until you
    turn it on again. Messages that you already received, and the code on your website, stay as they are.
</p>

<form method="post" action="/admin/forms/<?= h((string) $formId) ?>/disable">
    <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="from" value="<?= h($from) ?>">
    <div class="osf-actions">
        <button type="submit" class="osf-danger">Pause <?= h($formName) ?></button>
        <a href="<?= h($back) ?>" role="button" class="secondary">Cancel</a>
    </div>
</form>
