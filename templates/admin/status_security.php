<?php
use function OpenSendForm\Admin\h;

/**
 * Status, Security: the viewing admin's 2FA state and the file permissions.
 *
 * @var array{twofa_enabled: bool, twofa_setup_url: string, world_writable: list<string>} $sec
 */
?>
<h1>Security</h1>

<section>
    <?php if ($sec['twofa_enabled']): ?>
        <p>
            <span class="osf-badge osf-badge--ok">On</span>
            Two-factor authentication is on for your account.
        </p>
    <?php else: ?>
        <div class="osf-flash osf-flash--error" role="alert">
            <strong>Two-factor authentication is OFF for your account.</strong>
            A stolen password is then all it takes to sign in. Turn it on from
            <a href="<?= h((string) $sec['twofa_setup_url']) ?>">your account's two-factor setup</a>.
        </div>
    <?php endif; ?>

    <?php if ($sec['world_writable'] === []): ?>
        <p>
            <span class="osf-badge osf-badge--ok">OK</span>
            No world-writable application directories found.
        </p>
    <?php else: ?>
        <div class="osf-flash osf-flash--error" role="alert">
            <strong>World-writable application directories found.</strong>
            On shared hosting anyone on the server could drop files into these,
            which is a tampering risk. Tighten their permissions to 0755 (or 0775):
            <ul>
                <?php foreach ($sec['world_writable'] as $dir): ?>
                    <li><code><?= h((string) $dir) ?></code></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
</section>
