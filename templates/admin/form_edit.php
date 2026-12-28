<?php
use OpenSendForm\Form\PrivacySettings;
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;

/**
 * Create/edit form. Shared by "New form" and "Edit form": $isNew toggles the
 * heading, the POST action and the read-only key display. The Turnstile secret
 * is write-only — a stored one is never rendered; $turnstileSecretSet drives a
 * set/not-set hint instead.
 *
 * @var bool        $isNew
 * @var int|null    $formId
 * @var string|null $formKey
 * @var string      $name
 * @var string      $recipient
 * @var string      $origins
 * @var string      $keepDays
 * @var bool        $isActive
 * @var bool        $allowNojs
 * @var string      $turnstileSitekey
 * @var bool        $turnstileSecretSet
 * @var string      $typedSecret A new secret, as typed, after a refusal.
 * @var bool        $askPassword The recipient changes, so the password is needed.
 * @var string|null $turnstileFault Why Turnstile cannot work here, if known.
 * @var string      $error
 * @var string      $csrf
 * @var string      $contact    Public contact email, or empty.
 * @var string      $installUrl Installation base URL, or empty if unknown.
 * @var string      $snippet    The embed code; empty hides its panel.
 * @var string      $aiInstructions The embed code with instructions for an AI coding tool.
 * @var bool        $confetti
 * @var \OpenSendForm\Embed\EmbedStatus $embedStatus Existing forms only.
 * @var string      $owner        Website owner, as visitors know it, or empty.
 * @var string      $privacyUrl   Address of the privacy policy, or empty.
 * @var bool        $consent      Whether the embed code has a consent tick box.
 * @var string      $consentLabel Its text, or empty for the standard one.
 * @var array{contact: string, nojs: bool, turnstile: bool, owner: string, privacy: string, consent: bool, consentLabel: string} $savedForm Existing forms only: as saved.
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
      data-saved-turnstile="<?= $savedForm['turnstile'] ? '1' : '' ?>"
      data-saved-owner="<?= h($savedForm['owner']) ?>"
      data-saved-privacy="<?= h($savedForm['privacy']) ?>"
      data-saved-consent="<?= $savedForm['consent'] ? '1' : '' ?>"
      data-saved-consent-label="<?= h($savedForm['consentLabel']) ?>"<?php endif; ?>>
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
<?php if (!$isNew) {
    $askPassword ??= false;
    $confirmFields = 'recipient';
    $confirmHelp = 'Needed because you are changing the recipient.';
    require __DIR__ . '/_confirm_password.php';
} ?>

    <div class="osf-field">
        <label for="contact_email">Contact email (optional) <?= $marks ? $mark : '' ?></label>
        <input type="email" id="contact_email" name="contact_email" value="<?= h($contact) ?>">
        <p class="osf-embed-warning" data-embed-warning="contact" role="status"></p>
        <small>If the form cannot connect, visitors can write to this address instead.
            It is visible in your website's code, so it may attract spam.</small>
    </div>

    <div class="osf-field">
        <label for="website_owner">Website owner (optional) <?= $marks ? $mark : '' ?></label>
        <input type="text" id="website_owner" name="website_owner" value="<?= h($owner) ?>"
               maxlength="<?= PrivacySettings::OWNER_MAX ?>">
        <p class="osf-embed-warning" data-embed-warning="owner" role="status"></p>
        <small>The name that visitors know, such as your company. The form says who will use
            their details. Without a name it says "We".</small>
    </div>

    <div class="osf-field">
        <label for="privacy_url">Privacy policy address (optional) <?= $marks ? $mark : '' ?></label>
        <input type="url" id="privacy_url" name="privacy_url" value="<?= h($privacyUrl) ?>"
               placeholder="https://example.com/privacy">
        <p class="osf-embed-warning" data-embed-warning="privacy" role="status"></p>
        <?php if ($privacyUrl === ''): ?>
            <p><small><strong>Recommended:</strong> add the address of your privacy policy, so that
                visitors can read it before they send the form.</small></p>
        <?php endif; ?>
        <small>The full address, starting with https://. The form links to it.</small>
    </div>

    <div class="osf-field">
        <label for="consent">
            <input type="checkbox" id="consent" name="consent" value="1" <?= $consent ? 'checked' : '' ?>>
            Ask for consent with a tick box <?= $marks ? $mark : '' ?>

        </label>
        <p class="osf-embed-warning" data-embed-warning="consent" role="status"></p>
        <small>Most contact forms do not need this. Use it only if you rely on consent, for
            example for sensitive details.</small>
    </div>

    <div class="osf-field">
        <label for="consent_label">Text beside the tick box (optional)</label>
        <input type="text" id="consent_label" name="consent_label" value="<?= h($consentLabel) ?>"
               maxlength="<?= PrivacySettings::LABEL_MAX ?>"
               placeholder="<?= h(PrivacySettings::defaultConsentText($owner)) ?>">
        <small>Only used with the tick box. Leave it empty for the standard text.</small>
    </div>

    <div class="osf-field">
        <label for="origins">Allowed origins (one per line)</label>
        <textarea id="origins" name="origins" rows="3"
                  placeholder="https://example.com&#10;https://www.example.com" required><?= h($origins) ?></textarea>
        <small>Scheme + host (+ optional port), no path. A token/submit is only
            issued to a page whose origin is listed here.</small>
    </div>

    <div class="osf-field">
        <label for="retention_days">Keep undelivered messages for (days)</label>
        <input type="number" id="retention_days" name="retention_days"
               value="<?= h($keepDays) ?>" min="1" max="5" required>
        <small>We keep trying to deliver for this long, then delete the message.
            1 to 5 days. A change also applies to messages that are waiting now.
            Delivered messages are deleted at once.</small>
        <p><small><a href="https://opensendform.com/guides/data-protection/" target="_blank" rel="noopener">What is stored, and for how long</a></small></p>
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
            <?php if ($marks): ?><span class="osf-badge osf-badge--info" data-embed-mark="turnstile">on or off changes embed code</span><?php endif; ?></legend>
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
                   autocomplete="off" value="<?= h($typedSecret ?? '') ?>"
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
            <code>type</code> and the script must stay as they are. You may style and
            translate the notice about personal details, but do not remove it.</p>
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
