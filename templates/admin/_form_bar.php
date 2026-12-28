<?php
use OpenSendForm\Embed\EmbedStatus;
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;

/**
 * The bar on a form's page: what to do next, one thing at a time. In order of
 * importance: unsaved changes, new code for the website, Saved. Nothing to say: hidden.
 *
 * It works without JavaScript, except that unsaved changes are only known after a
 * refused save and that nothing can be copied. admin.js (data-form-bar) shows the unsaved
 * changes while they are made, opens What changed in place, and hides Saved again.
 *
 * @var EmbedStatus $embedStatus
 * @var int         $formId
 * @var string      $websiteSnippet The embed code, for the address that the website uses.
 * @var string      $embedFingerprint
 * @var string      $csrf
 * @var array<int, array{type: string, message: string}> $flashes
 */
$unsaved ??= false;
$open = ($showChanges ?? false) && !$unsaved;
$saved = implode(' ', array_column(array_filter($flashes ?? [], static fn (array $f): bool => $f['type'] === 'saved'), 'message'));
$needsCode = $embedStatus->notice === EmbedStatus::CHANGED;
$hasCode = $websiteSnippet !== '' && $embedStatus->notice !== EmbedStatus::NONE;
$tone = match (true) {
    $hasCode && $needsCode => 'warning',
    $hasCode               => 'info',
    default                => 'success',
};
$page = '/admin/forms/' . (int) $formId;

/** Lines with a sign in front, like a Git diff. Each is a block, so it needs no line break. */
$lines = static fn (string $code, string $sign): string => implode('', array_map(
    static fn (string $line): string => ($sign === '-' ? '<del>- ' : '<ins>+ ') . h($line) . ($sign === '-' ? '</del>' : '</ins>'),
    explode("\n", $code)
));
?>
<div class="osf-bar" data-form-bar data-tone="<?= $unsaved ? 'info' : $tone ?>" data-saved-tone="<?= $tone ?>" role="region" aria-label="What to do next"<?= $unsaved || $hasCode || $saved !== '' ? '' : ' hidden' ?>>
    <div class="osf-bar-row" data-bar-unsaved<?= $unsaved ? '' : ' hidden' ?>>
        <p><strong>Unsaved changes.</strong> <span data-bar-code hidden>Your website will need new code after saving.</span></p>
        <div class="osf-bar-buttons">
            <button type="submit" form="form-settings" class="osf-btn-sm">Save</button>
            <a href="<?= h($page) ?>/edit" role="button" class="secondary osf-btn-sm" data-discard>Discard</a>
        </div>
    </div>
<?php if ($hasCode): ?>
    <div class="osf-bar-row" data-bar-saved<?= $unsaved ? ' hidden' : '' ?>>
        <p data-bar-text><?php if ($saved !== ''): ?><span class="osf-visually-hidden" role="status"><?= h($saved) ?> </span><?php endif; ?><strong><?= $needsCode ? 'Your website needs the new code.' : 'Newer code is available.' ?></strong><?= $needsCode ? '' : ' Your current code keeps working.' ?></p>
        <div class="osf-bar-buttons">
            <button type="button" class="osf-btn-sm" data-copy="<?= h($websiteSnippet) ?>" data-copied-form="embed-done" data-fingerprint="<?= h($embedStatus->fingerprint) ?>" hidden><?= icon('copy') ?> Copy code</button>
            <noscript><a href="#embed">Go to the code</a></noscript>
            <form method="get" action="<?= h($page) ?>/edit">
                <button type="submit" class="secondary osf-btn-sm" name="changes" value="<?= $open ? '0' : '1' ?>" data-bar-toggle aria-expanded="<?= $open ? 'true' : 'false' ?>" aria-controls="bar-changes">What changed</button>
            </form>
            <form id="embed-done" method="post" action="<?= h($page) ?>/embed/done">
                <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="fingerprint" value="<?= h($embedStatus->fingerprint) ?>">
                <button type="submit" class="secondary osf-btn-sm">Mark as done</button>
            </form>
        </div>
    </div>
    <div class="osf-bar-changes" id="bar-changes" role="region" aria-label="What changed" tabindex="0"<?= $open ? '' : ' hidden' ?>>
        <?php if ($embedStatus->changes === []): ?>
            <p>Replace all of the code. Fields that you changed can stay.</p>
        <?php else: ?>
            <p>Replace only these parts. Fields that you changed can stay. If you translated a text, translate the new one too.</p>
        <?php endif; ?>
        <?php foreach ($embedStatus->changes as $change): ?>
            <div class="osf-change">
                <p><strong><?= h($change['name']) ?></strong>
                    <?php if ($change['new'] !== null): ?>
                        <span class="osf-copy"><button type="button" class="secondary outline" aria-label="Copy: <?= h($change['name']) ?>"
                            data-copy="<?= h($change['new']) ?>" data-copied-form="embed-done" data-fingerprint="<?= h($embedStatus->fingerprint) ?>" hidden><?= icon('copy') ?> Copy</button></span>
                    <?php endif; ?></p>
                <?php if ($change['script']): ?>
                    <p>Replace the script.</p>
                <?php else: ?>
                    <pre class="osf-diff"><code><?= $change['old'] === null ? '' : $lines($change['old'], '-') ?><?= $change['new'] === null ? '' : $lines($change['new'], '+') ?></code></pre>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div class="osf-bar-row" data-bar-saved data-bar-goes<?= $unsaved || $saved === '' ? ' hidden' : '' ?>>
        <p role="status"><?= h($saved) ?></p>
    </div>
<?php endif; ?>
</div>
