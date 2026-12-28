<?php
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;

/**
 * Flash-message partial. Renders any one-time post-action notices drained
 * for this request. Each entry is ['type' => success|error|info, 'message'] and
 * may have a 'link' (href, text).
 *
 * @var array<int, array{type: string, message: string, link?: array{href: string, text: string}}> $flashes
 */
$messages = $flashes ?? [];
$flashIcon = ['success' => 'check', 'error' => 'alert-triangle', 'info' => 'info'];
foreach ($messages as $flash):
    if (($flash['type'] ?? '') === 'saved') {
        continue; // Shown by _form_bar.php.
    }
    $type = in_array($flash['type'] ?? 'info', ['success', 'error', 'info'], true)
        ? $flash['type']
        : 'info';
    ?>
    <p class="osf-flash osf-flash--<?= h($type) ?>" role="<?= $type === 'error' ? 'alert' : 'status' ?>">
        <?= icon($flashIcon[$type]) ?>
        <span><?= h($flash['message'] ?? '') ?><?php if (isset($flash['link'])): ?>
            <a href="<?= h($flash['link']['href']) ?>"><?= h($flash['link']['text']) ?></a><?php endif; ?></span>
    </p>
<?php endforeach; ?>
