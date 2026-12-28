<?php
use OpenSendForm\Embed\CodeColours;
use OpenSendForm\Form\FormRepository;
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
 * @var string      $savedName The name as saved, for the title.
 * @var string      $recipient
 * @var string      $origins
 * @var string      $keepDays
 * @var bool        $isActive
 * @var bool        $allowNojs
 * @var bool        $turnstileOn
 * @var string      $turnstileSitekey
 * @var bool        $turnstileSecretSet
 * @var string      $typedSecret A new secret, as typed, after a refusal.
 * @var bool        $askPassword The recipient changes, so the password is needed.
 * @var string|null $turnstileFault Why Turnstile cannot work here, if known.
 * @var string      $error
 * @var string      $csrf
 * @var string      $snippet    The embed code; empty hides its panel.
 * @var string      $aiInstructions The embed code with instructions for an AI coding tool.
 * @var string      $embedFingerprint Says which code the page shows.
 * @var bool        $confetti
 * @var \OpenSendForm\Embed\EmbedStatus $embedStatus Existing forms only.
 * @var string      $owner        Website owner, as visitors know it, or empty.
 * @var string      $privacyUrl   The privacy policy: a path, a full address, or empty.
 * @var bool        $consent      Whether the embed code has a consent tick box.
 * @var string      $consentLabel Its text, or empty for the standard one.
 * @var array{nojs: bool, turnstile: bool, owner: string, privacy: string, consent: bool, consentLabel: string} $savedForm Existing forms only: as saved.
 */
$action = $isNew ? '/admin/forms' : '/admin/forms/' . (int) $formId;

$snippet = $snippet ?? '';
$marks = !$isNew && $snippet !== '';
$mark = '<span class="osf-badge osf-badge--info">changes embed code</span>';
// The first website address, shown in front of the privacy policy.
$website = trim((string) strtok($origins, "\r\n"));
$website = $website === '' || str_contains($website, '://') ? $website : 'https://' . $website;
$guide = static fn (string $url, string $text): string
    => '<a href="' . $url . '" target="_blank" rel="noopener">' . $text . '</a>';
?>
<?php if ($isNew): ?>
<h1>New form</h1>
<?php else: ?>
<div class="osf-title-row">
    <h1><?= h($savedName) ?></h1>
    <?php // Turning it off asks first, on a page of its own. ?>
    <form class="osf-active-switch" method="<?= $isActive ? 'get' : 'post' ?>" action="<?= h($action) ?>/<?= $isActive ? 'disable' : 'enable' ?>">
        <?php if (!$isActive): ?><input type="hidden" name="_csrf" value="<?= h($csrf) ?>"><?php endif; ?>

        <input type="hidden" name="from" value="edit">
        <button type="submit" class="osf-switch" role="switch" aria-checked="<?= $isActive ? 'true' : 'false' ?>" aria-label="Active"></button>
        <span><?= $isActive ? 'Active' : 'Paused' ?></span>
    </form>
</div>
<?php endif; ?>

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

<?php if ($marks): ?>
    <p>Only settings marked <?= $mark ?> need new code on your website.</p>
<?php endif; ?>

<form method="post" action="<?= h($action) ?>"<?php if ($marks): ?>

      data-embed-settings
      data-saved-nojs="<?= $savedForm['nojs'] ? '1' : '' ?>"
      data-saved-turnstile="<?= $savedForm['turnstile'] ? '1' : '' ?>"
      data-saved-owner="<?= h($savedForm['owner']) ?>"
      data-saved-privacy="<?= h($savedForm['privacy']) ?>"
      data-saved-consent="<?= $savedForm['consent'] ? '1' : '' ?>"
      data-saved-consent-label="<?= h($savedForm['consentLabel']) ?>"<?php endif; ?>>
    <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">

    <?php // Two independent stacks, so that uneven cards leave no gaps. The order here is the tab order. ?>
    <div class="osf-columns">
        <div class="osf-column">
            <section aria-labelledby="group-form">
                <h2 id="group-form">The form</h2>

                <div class="osf-field">
                    <label for="name">Name</label>
                    <input type="text" id="name" name="name" value="<?= h($name) ?>" required>
                </div>

                <div class="osf-field">
                    <label for="origins">Website addresses</label>
                    <textarea id="origins" name="origins" rows="3"
                              placeholder="example.com&#10;www.example.com" required><?= h($origins) ?></textarea>
                    <small>The form only works on these websites. One per line. List www.example.com as well if you use it.</small>
                </div>

                <div class="osf-field">
                    <label for="confetti">
                        <input type="checkbox" id="confetti" name="confetti" value="1" <?= $confetti ? 'checked' : '' ?>>
                        Celebrate with confetti when a message is sent
                    </label>
                    <small>Not shown to visitors whose device asks for less motion.</small>
                </div>
            </section>

            <section aria-labelledby="group-delivery">
                <h2 id="group-delivery">Delivery</h2>

                <div class="osf-field">
                    <label for="recipient">Recipient email</label>
                    <input type="email" id="recipient" name="recipient" value="<?= h($recipient) ?>" required>
                </div>
                <?php if (!$isNew) {
                    $askPassword ??= false;
                    $confirmFields = 'recipient';
                    $confirmHelp = 'Needed because you are changing the recipient.';
                    require __DIR__ . '/_confirm_password.php';
                } ?>

                <div class="osf-field" role="radiogroup" aria-labelledby="retention-label" aria-describedby="retention-help">
                    <span class="osf-segmented-label" id="retention-label">Keep undelivered messages for</span>
                    <div class="osf-segmented">
                        <?php for ($days = FormRepository::KEEP_DAYS_MIN; $days <= FormRepository::KEEP_DAYS_MAX; $days++): ?>
                            <input type="radio" id="retention_days_<?= $days ?>" name="retention_days" value="<?= $days ?>" required<?= $keepDays === (string) $days ? ' checked' : '' ?>>
                            <label for="retention_days_<?= $days ?>"><?= $days ?> <?= $days === 1 ? 'day' : 'days' ?></label>
                        <?php endfor; ?>
                    </div>
                    <small id="retention-help">We keep trying to deliver for this long, then delete the message.
                        <?= $guide('https://opensendform.com/guides/data-protection/', 'What is stored, and for how long') ?></small>
                </div>
            </section>
        </div>

        <div class="osf-column">
            <section aria-labelledby="group-spam">
                <h2 id="group-spam">Spam protection</h2>

                <div class="osf-field<?= $turnstileOn ? ' osf-field--off' : '' ?>" data-nojs-field>
                    <?php // A greyed out box is not sent, so this sends its value instead. ?>
                    <input type="hidden" id="allow_nojs_kept" name="allow_nojs" value="1"<?= $turnstileOn && $allowNojs ? '' : ' disabled' ?>>
                    <label for="allow_nojs">
                        <input type="checkbox" id="allow_nojs" name="allow_nojs" value="1"
                               <?= $allowNojs ? 'checked' : '' ?><?= $turnstileOn ? ' disabled' : '' ?>>
                        Allow submissions without JavaScript <?= $marks ? $mark : '' ?>

                    </label>
                    <p class="osf-embed-warning" data-embed-warning="nojs" role="status"></p>
                    <small data-nojs-help<?= $turnstileOn ? ' hidden' : '' ?>>Lets visitors without JavaScript send messages. Reduces spam protection.</small>
                    <small data-nojs-off<?= $turnstileOn ? '' : ' hidden' ?>>Not available with Turnstile, which needs JavaScript.</small>
                </div>

                <div class="osf-field">
                    <?php // Sent when the box is not ticked, which sends nothing itself. ?>
                    <input type="hidden" name="turnstile_on" value="0">
                    <label class="osf-switch-field" for="turnstile_on">
                        <input type="checkbox" class="osf-switch" role="switch" id="turnstile_on" name="turnstile_on" value="1" <?= $turnstileOn ? 'checked' : '' ?>>
                        <span>Cloudflare Turnstile <?= $marks ? $mark : '' ?></span>
                    </label>
                    <p class="osf-embed-warning" data-embed-warning="turnstile" role="status"></p>
                    <small>A spam check by Cloudflare. <?= $guide('https://opensendform.com/guides/turnstile/', 'How to set it up') ?></small>
                </div>

                <?php // admin.js shows these only while the box is ticked. ?>
                <div data-shown-with="turnstile_on">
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
                        <small>Never shown after you save it. Turning Turnstile off keeps both keys. To delete them, clear the site key first.</small>
                    </div>
                </div>
            </section>

            <section aria-labelledby="group-privacy">
                <h2 id="group-privacy">Privacy</h2>

                <div class="osf-field">
                    <label for="website_owner">Website owner (optional) <?= $marks ? $mark : '' ?></label>
                    <input type="text" id="website_owner" name="website_owner" value="<?= h($owner) ?>"
                           maxlength="<?= PrivacySettings::OWNER_MAX ?>">
                    <p class="osf-embed-warning" data-embed-warning="owner" role="status"></p>
                    <small>Named in the form as who uses the visitor's details.
                        <?= $guide('https://opensendform.com/guides/embed/#the-notice-about-personal-details', 'About the notice') ?></small>
                </div>

                <div class="osf-field">
                    <label for="privacy_url">Privacy policy (recommended) <?= $marks ? $mark : '' ?></label>
                    <div class="osf-prefixed">
                        <?php // The first website address, unless the field has a full address itself. ?>
                        <span class="osf-prefix" id="privacy-website" data-website<?= $website === '' || str_contains($privacyUrl, '://') ? ' hidden' : '' ?>><?= h($website) ?></span>
                        <input type="text" id="privacy_url" name="privacy_url" value="<?= h($privacyUrl) ?>" inputmode="url"
                               placeholder="/privacy" aria-describedby="privacy-website" autocapitalize="none" spellcheck="false">
                    </div>
                    <p class="osf-embed-warning" data-embed-warning="privacy" role="status"></p>
                </div>

                <div class="osf-field">
                    <label for="consent">
                        <input type="checkbox" id="consent" name="consent" value="1" <?= $consent ? 'checked' : '' ?>>
                        Ask for consent with a tick box <?= $marks ? $mark : '' ?>

                    </label>
                    <p class="osf-embed-warning" data-embed-warning="consent" role="status"></p>
                    <small>Most contact forms do not need this.
                        <?= $guide('https://opensendform.com/guides/data-protection/#the-consent-tick-box', 'When to use it') ?></small>
                </div>

                <?php // admin.js shows this only while the box is ticked. ?>
                <div class="osf-field" data-shown-with="consent">
                    <label for="consent_label">Text beside the tick box (optional)</label>
                    <input type="text" id="consent_label" name="consent_label" value="<?= h($consentLabel) ?>"
                           maxlength="<?= PrivacySettings::LABEL_MAX ?>"
                           placeholder="<?= h(PrivacySettings::defaultConsentText($owner)) ?>">
                </div>
            </section>
        </div>
    </div>

    <div class="osf-actions">
        <button type="submit"><?= $isNew ? 'Create form' : 'Save changes' ?></button>
        <a href="/admin/forms" role="button" class="secondary">Cancel</a>
    </div>
</form>

<?php if ($snippet !== ''): ?>
    <hr class="osf-divider">
    <?php // Without JavaScript the buttons stay hidden and all of the code is shown. ?>
    <section id="embed" aria-labelledby="embed-heading">
        <h2 id="embed-heading">Add this form to your website</h2>
        <p>Paste this code where the form should appear. You can change the fields and labels. <?= $guide('https://opensendform.com/guides/embed/', 'Full guide') ?></p>
        <div class="osf-code" data-code-box>
            <pre id="embed-code" tabindex="0" role="region" aria-label="Embed code"><code data-copied-form="embed-copied"><?= CodeColours::html($snippet) ?></code></pre>
            <button type="button" class="secondary osf-btn-sm osf-code-copy" data-copy="<?= h($snippet) ?>" data-copied-form="embed-copied" hidden><?= icon('copy') ?> Copy<span class="osf-visually-hidden"> the embed code</span></button>
        </div>
        <p><button type="button" class="secondary outline osf-btn-sm" data-code-toggle aria-expanded="true" aria-controls="embed-code" hidden>Show less</button></p>
        <p class="osf-ai-line">Using an AI tool to build your site?
            <button type="button" class="secondary outline osf-btn-sm" data-copy="<?= h($aiInstructions) ?>" data-copied-form="embed-copied" hidden><?= icon('copy') ?> Copy AI instructions</button>
            <?= $guide('https://opensendform.com/guides/build-with-ai/', 'How it works') ?></p>
        <p class="osf-key-line">Form key:
            <span class="osf-copy"><code><?= h((string) $formKey) ?></code>
            <button type="button" class="secondary outline" data-copy="<?= h((string) $formKey) ?>" hidden><?= icon('copy') ?> Copy<span class="osf-visually-hidden"> the form key</span></button></span></p>
        <?php if ($embedStatus->copiedUrl !== ''): ?>
            <div class="osf-flash osf-flash--info" role="note">
                <?= icon('info') ?>
                <span>You opened this page at <strong><?= h($installUrl) ?></strong>. The embed code that you last copied
                    uses <strong><?= h($embedStatus->copiedUrl) ?></strong>. Your website keeps using that address, so you do
                    not have to change anything. The code above uses <?= h($installUrl) ?>: copy it only if your website
                    should use this address.</span>
            </div>
        <?php endif; ?>
        <?php // Sent by admin.js after a copy. ?>
        <form id="embed-copied" method="post" action="/admin/forms/<?= (int) $formId ?>/embed/copied" hidden>
            <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="fingerprint" value="<?= h($embedFingerprint) ?>">
        </form>
    </section>
<?php endif; ?>
