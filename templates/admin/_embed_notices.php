<?php
use OpenSendForm\Embed\EmbedStatus;
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;

/**
 * What is known about the embed code on the website, at the top of the edit page.
 * Everything works without JavaScript; admin.js also records a copy (data-copied-form
 * names the form it sends) and then removes the notices. "My website is up to date"
 * is for people who have already replaced the code.
 *
 * @var EmbedStatus $embedStatus
 * @var int         $formId
 * @var string      $installUrl
 * @var string      $embedFingerprint
 * @var string      $csrf
 */
$embedAction = '/admin/forms/' . (int) $formId . '/embed';
ob_start();
?>
<form id="embed-up-to-date" method="post" action="<?= h($embedAction) ?>/copied">
    <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="fingerprint" value="<?= h($embedStatus->fingerprint ?: $embedFingerprint) ?>">
    <button type="submit" class="secondary osf-btn-sm">My website is up to date</button>
</form>
<?php $upToDate = (string) ob_get_clean(); ?>
<p class="osf-embed-status" data-embed-status role="status" tabindex="-1"></p>

<?php if ($embedStatus->notice === EmbedStatus::CHANGED): ?>
    <section id="embed-notice" class="osf-flash osf-flash--warning" data-embed-notice aria-labelledby="embed-notice-heading">
        <?= icon('alert-triangle') ?>
        <strong id="embed-notice-heading">The embed code on your website is out of date.</strong>
        <p>It has changed since you last copied it. Update these parts on your website:</p>
        <ul class="osf-embed-parts">
            <?php foreach ($embedStatus->parts as $part): ?>
                <li>
                    <span><strong><?= h($part['name']) ?></strong> (<?= h($part['why']) ?>)</span>
                    <span class="osf-copy">
                        <button type="button" class="secondary outline" aria-label="Copy: <?= h($part['name']) ?>"
                                data-copy="<?= h($part['code']) ?>" data-copied-form="embed-up-to-date" data-copied-part><?= icon('copy') ?> Copy</button>
                    </span>
                    <pre tabindex="0"><code><?= h($part['code']) ?></code></pre>
                </li>
            <?php endforeach; ?>
            <?php foreach ($embedStatus->removed as $line): ?>
                <li>
                    <span><strong>Remove this line</strong></span>
                    <pre tabindex="0"><code><?= h($line) ?></code></pre>
                </li>
            <?php endforeach; ?>
        </ul>
        <p>If you changed the fields on your website, replace only these parts. Replacing everything with
            the <a href="#embed">full embed code</a> would overwrite your own fields.
            If you translated a text, translate the new one too.</p>
        <?= $upToDate ?>
    </section>
<?php elseif ($embedStatus->notice === EmbedStatus::NEWER): ?>
    <div class="osf-flash osf-flash--info" data-embed-notice role="note">
        <?= icon('info') ?>
        <span>Newer embed code is available. Your current code keeps working.
            <a href="#embed">Go to the embed code</a></span>
        <?= $upToDate ?>
    </div>
<?php elseif ($embedStatus->notice === EmbedStatus::LEGACY): ?>
    <div class="osf-flash osf-flash--info osf-nudge" data-embed-notice role="note">
        <div>
            <?= icon('info') ?>
            Embed code was improved in version 0.6.0. Copy it again to protect visitors when the connection fails.
            <a href="#embed">Go to the embed code</a>
            <?= $upToDate ?>
        </div>
        <form method="post" action="<?= h($embedAction) ?>/dismiss" class="osf-inline-form">
            <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
            <button type="submit" class="secondary outline osf-btn-sm" aria-label="Dismiss"><?= icon('x') ?></button>
        </form>
    </div>
<?php endif; ?>

<?php if ($embedStatus->copiedUrl !== ''): ?>
    <div class="osf-flash osf-flash--info" data-embed-notice role="note">
        <?= icon('info') ?>
        <span>You opened this page at <strong><?= h($installUrl) ?></strong>. The embed code that you last copied
            uses <strong><?= h($embedStatus->copiedUrl) ?></strong>. Your website keeps using that address, so you do
            not have to change anything. The embed code below uses <?= h($installUrl) ?>: copy it only if your website
            should use this address.</span>
    </div>
<?php endif; ?>
