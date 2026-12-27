<?php
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;

/**
 * Create/edit form. Shared by "New form" and "Edit form": $isNew toggles the
 * heading, the POST action and the read-only key display. The Turnstile secret
 * is write-only — it is never rendered back; $turnstileSecretSet drives a
 * set/not-set hint instead.
 *
 * @var bool        $isNew
 * @var int|null    $formId
 * @var string|null $formKey
 * @var string      $name
 * @var string      $recipient
 * @var string      $origins
 * @var bool        $storeContent
 * @var int         $retentionDays
 * @var bool        $isActive
 * @var bool        $allowNojs
 * @var string      $turnstileSitekey
 * @var bool        $turnstileSecretSet
 * @var string|null $turnstileFault Why Turnstile cannot work here, if known.
 * @var string      $error
 * @var string      $csrf
 * @var string      $contact    Public contact email, or empty.
 * @var string      $installUrl Installation base URL, or empty if unknown.
 * @var string      $snippet    The embed code; empty hides its panel.
 * @var string      $aiInstructions The embed code with instructions for an AI coding tool.
 * @var bool        $confetti
 * @var \OpenSendForm\Embed\EmbedStatus $embedStatus Existing forms only.
 * @var array{contact: string, nojs: bool, turnstile: bool} $savedForm Existing forms only: as saved.
 */
$action = $isNew ? '/admin/forms' : '/admin/forms/' . (int) $formId;

$installUrl = $installUrl ?? '';
$snippet = $snippet ?? '';
$marks = !$isNew && $snippet !== '';
$mark = '<span class="osf-badge osf-badge--info">changes embed code</span>';
?>
<h1><?= $isNew ? 'New form' : 'Edit form' ?></h1>

<?php if (($error ?? '') !== ''): ?>
    <p class="osf-flash osf-flash--error" role="alert"><strong><?= h($error) ?></strong></p>
<?php endif; ?>

<?php if ($marks) {
    require __DIR__ . '/_embed_notices.php';
} ?>

<?php if (($turnstileFault ?? null) !== null): ?>
    <div class="osf-flash osf-flash--error" role="alert">
        <?= icon('alert-triangle') ?>
        <span><strong>Turnstile is not protecting this form.</strong>
        <?= h($turnstileFault) ?> Submissions still reach you in the meantime.</span>
    </div>
<?php endif; ?>

<?php if (!$isNew && $formKey !== null): ?>
    <p>
        <strong>Form key</strong> (public identifier used by the embed snippet):<br>
        <span class="osf-copy">
            <code><?= h($formKey) ?></code>
            <button type="button" class="secondary outline" data-copy="<?= h($formKey) ?>"><?= icon('copy') ?> Copy</button>
        </span>
    </p>
<?php endif; ?>

<?php if ($marks): ?>
    <p>Settings marked <?= $mark ?> need new code on your website. All other settings apply by themselves.</p>
<?php endif; ?>

<form method="post" action="<?= h($action) ?>"<?php if ($marks): ?>

      data-embed-settings
      data-saved-contact="<?= h($savedForm['contact']) ?>"
      data-saved-nojs="<?= $savedForm['nojs'] ? '1' : '' ?>"
      data-saved-turnstile="<?= $savedForm['turnstile'] ? '1' : '' ?>"<?php endif; ?>>
    <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">

    <div class="osf-field">
        <label for="name">Name</label>
        <input type="text" id="name" name="name" value="<?= h($name) ?>" required>
    </div>

    <div class="osf-field">
        <label for="recipient">Recipient email</label>
        <input type="email" id="recipient" name="recipient" value="<?= h($recipient) ?>" required>
        <small>Where passing submissions are relayed. Never shown to submitters.</small>
    </div>

    <div class="osf-field">
        <label for="contact_email">Contact email (optional) <?= $marks ? $mark : '' ?></label>
        <input type="email" id="contact_email" name="contact_email" value="<?= h($contact) ?>">
        <p class="osf-embed-warning" data-embed-warning="contact" role="status"></p>
        <small>If the form cannot connect, visitors can write to this address instead.
            It is visible in your website's code, so it may attract spam.</small>
    </div>

    <div class="osf-field">
        <label for="origins">Allowed origins (one per line)</label>
        <textarea id="origins" name="origins" rows="3"
                  placeholder="https://example.com&#10;https://www.example.com" required><?= h($origins) ?></textarea>
        <small>Scheme + host (+ optional port), no path. A token/submit is only
            issued to a page whose origin is listed here.</small>
    </div>

    <fieldset>
        <div class="osf-field">
            <label for="store_content">
                <input type="checkbox" id="store_content" name="store_content" value="1"
                       <?= $storeContent ? 'checked' : '' ?>>
                Retain submitted content after delivery
            </label>
            <small>
                Submitted fields are always held while a message is in flight so a
                failed send can be retried. With this <strong>off</strong> (the
                default), that content is cleared once the email is delivered - only
                metadata is kept. Turn it <strong>on</strong> to keep the submitted
                content in storage after a successful delivery too.
            </small>
        </div>
    </fieldset>

    <div class="osf-field">
        <label for="retention_days">Retention (days)</label>
        <input type="number" id="retention_days" name="retention_days"
               value="<?= h((string) $retentionDays) ?>" min="1" max="3650" required>
        <small>Submissions older than this are purged. 1–3650 days.</small>
    </div>

    <div class="osf-field">
        <label for="is_active">
            <input type="checkbox" id="is_active" name="is_active" value="1" <?= $isActive ? 'checked' : '' ?>>
            Active
        </label>
        <small>Inactive forms reject token/submit requests.</small>
    </div>

    <div class="osf-field">
        <label for="confetti">
            <input type="checkbox" id="confetti" name="confetti" value="1" <?= $confetti ? 'checked' : '' ?>>
            Celebrate with confetti when a message is sent
        </label>
        <small>One short burst from the send button. Visitors who asked their device for
            less motion do not see it.</small>
    </div>

    <fieldset>
        <div class="osf-field">
            <label for="allow_nojs">
                <input type="checkbox" id="allow_nojs" name="allow_nojs" value="1"
                       <?= $allowNojs ? 'checked' : '' ?>>
                Allow submissions without JavaScript <?= $marks ? $mark : '' ?>

            </label>
            <p class="osf-embed-warning" data-embed-warning="nojs" role="status"></p>
            <small>
                Off (the default), the form says that it needs JavaScript and its
                button does nothing without it. On, visitors without JavaScript will
                be taken to the openSendForm address<?= $installUrl === '' ? '' : ' (' . h($installUrl) . ')' ?>
                when they send the form, and there is less spam protection. A form
                with Turnstile cannot be sent without JavaScript either way, so it
                gets the default embed code: turning Turnstile on or off then changes
                the embed code.
            </small>
        </div>
    </fieldset>

    <fieldset>
        <legend><strong>Cloudflare Turnstile</strong> (optional)
            <?php if ($marks): ?><span class="osf-badge osf-badge--info" data-embed-mark="turnstile"<?= $allowNojs ? '' : ' hidden' ?>>on or off changes embed code</span><?php endif; ?></legend>
        <p class="osf-embed-warning" data-embed-warning="turnstile" role="status"></p>
        <small>
            Provide <em>both</em> a site key and a secret to enable Turnstile,
            or clear the site key to disable it. A new secret is checked with
            Cloudflare when you save. It is stored server-side and never
            displayed.
        </small>

        <div class="osf-field">
            <label for="turnstile_sitekey">Site key</label>
            <input type="text" id="turnstile_sitekey" name="turnstile_sitekey"
                   value="<?= h($turnstileSitekey) ?>" autocomplete="off">
        </div>

        <div class="osf-field">
            <label for="turnstile_secret">Secret key</label>
            <input type="password" id="turnstile_secret" name="turnstile_secret"
                   autocomplete="off"
                   placeholder="<?= $turnstileSecretSet ? '•••••••• (leave blank to keep)' : 'not set' ?>">
            <small>
                <?php if ($turnstileSecretSet): ?>
                    A secret is currently <strong>set</strong>. Leave this blank
                    to keep it, or type a new one to replace it.
                <?php else: ?>
                    <strong>Not set.</strong>
                <?php endif; ?>
            </small>
        </div>
    </fieldset>

    <div class="osf-actions">
        <button type="submit"><?= $isNew ? 'Create form' : 'Save changes' ?></button>
        <a href="/admin/forms" role="button" class="secondary">Cancel</a>
    </div>
</form>

<?php if ($snippet !== ''): ?>
    <hr>
    <section id="embed" aria-labelledby="embed-heading">
        <h2 id="embed-heading">Embed code</h2>
        <p>Paste this into any page you want the form on. It is two parts: a plain
            HTML form and a small script. The script connects the form to this
            installation, and looks after the visitor's message if that fails.
            Edit the fields between the <code>&lt;label&gt;</code> tags to suit -
            the <code>&lt;form&gt;</code> tag, the hidden field, the button's
            <code>type</code> and the script must stay as they are.</p>
        <p><strong>Without JavaScript:</strong>
            <?php if ($turnstileSitekey !== '' && $turnstileSecretSet): ?>
                visitors cannot send this form, because Turnstile needs JavaScript.
                <em>Allow submissions without JavaScript</em> has no effect while
                Turnstile is on, and this is the default embed code. Turning
                Turnstile off changes it, so copy it again then.
            <?php elseif (!$allowNojs): ?>
                visitors cannot send this form: it says that it needs JavaScript,
                and its button is off. To accept their messages,
                turn on <em>Allow submissions without JavaScript</em> above.
            <?php else: ?>
                visitors can send this form too, with less spam protection, and are
                taken to the openSendForm address, because
                <em>Allow submissions without JavaScript</em> is on.
            <?php endif; ?></p>
        <p class="osf-copy">
            <button type="button" class="secondary outline" data-copy="<?= h($snippet) ?>" data-copied-form="embed-copied"><?= icon('copy') ?> Copy embed code</button>
            <button type="button" class="secondary outline" data-copy="<?= h($aiInstructions) ?>" data-copied-form="embed-copied"><?= icon('copy') ?> Copy AI instructions</button>
        </p>
        <p>The AI instructions are for an AI coding tool that adds this form to your website: they contain
            this embed code and the rules for using it.
            <a href="https://opensendform.com/guides/build-with-ai/" target="_blank" rel="noopener">How to use them</a></p>
        <form id="embed-copied" method="post" action="/admin/forms/<?= (int) $formId ?>/embed/copied">
            <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="fingerprint" value="<?= h($embedFingerprint) ?>">
            <button type="submit" class="secondary osf-btn-sm">I have copied it</button>
            <small>For when you select the code or the AI instructions by hand. openSendForm then tells you when it changes.</small>
        </form>
        <pre><code><?= h($snippet) ?></code></pre>
        <details class="osf-ai-instructions">
            <summary>Show the AI instructions</summary>
            <pre tabindex="0"><code><?= h($aiInstructions) ?></code></pre>
        </details>
        <small>Theme it with CSS variables (<code>--osf-accent</code>,
            <code>--osf-error</code>, <code>--osf-radius</code>, …) and listen for
            <code>osf:ready</code> / <code>osf:success</code> / <code>osf:error</code> events. See the
            project README for the full list.</small>
    </section>
<?php endif; ?>
