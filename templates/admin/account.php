<?php
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;

/**
 * @var string $email
 * @var string $displayName
 * @var bool   $totpEnabled
 * @var int    $minPasswordLength
 * @var string $csrf
 * @var list<array{id: int, selector: string, label: string, created_at: string, last_used_at: string, expires_at: string}> $devices
 * @var string|null $thisDevice The selector of the device this session belongs to.
 */
?>
<h1>Your account</h1>

<p>
    You are signed in as <strong><?= h($email) ?></strong>. Two-factor
    authentication is <strong><?= $totpEnabled ? 'enabled' : 'disabled' ?></strong>
    (<a href="/admin/totp/setup">manage</a>).
</p>

<section>
    <h2>Display name</h2>
    <form method="post" action="/admin/account/name">
        <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
        <div class="osf-field">
            <label for="display_name">Display name</label>
            <input type="text" id="display_name" name="display_name"
                   value="<?= h($displayName) ?>" required>
        </div>
        <button type="submit">Save display name</button>
    </form>
</section>

<section>
    <h2>Email address</h2>
    <p><small>Changing your email requires your current password.</small></p>
    <form method="post" action="/admin/account/email">
        <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
        <div class="osf-field">
            <label for="email">Email address</label>
            <input type="email" id="email" name="email" value="<?= h($email) ?>" required>
        </div>
        <div class="osf-field">
            <label for="email_current_password">Current password</label>
            <input type="password" id="email_current_password" name="current_password"
                   autocomplete="current-password" required>
        </div>
        <button type="submit">Update email</button>
    </form>
</section>

<section>
    <h2>Password</h2>
    <p><small>Enter your current password, then a new one of at least
        <?= h((string) $minPasswordLength) ?> characters, twice.</small></p>
    <form method="post" action="/admin/account/password">
        <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
        <div class="osf-field">
            <label for="current_password">Current password</label>
            <input type="password" id="current_password" name="current_password"
                   autocomplete="current-password" required>
        </div>
        <div class="osf-field">
            <label for="new_password">New password</label>
            <input type="password" id="new_password" name="new_password"
                   autocomplete="new-password" minlength="<?= h((string) $minPasswordLength) ?>" required>
        </div>
        <div class="osf-field">
            <label for="confirm_password">Confirm new password</label>
            <input type="password" id="confirm_password" name="confirm_password"
                   autocomplete="new-password" minlength="<?= h((string) $minPasswordLength) ?>" required>
        </div>
        <button type="submit">Change password</button>
    </form>
</section>

<section id="devices">
    <h2>Remembered devices</h2>
    <?php if ($devices === []): ?>
        <p>No device is remembered. To add one, tick <strong>Keep me signed in on this device</strong>
            when you sign in.</p>
    <?php else: ?>
        <p>These devices sign in without a password or code. Remove any that you do not know or no
            longer use: it is then signed out. They are all removed when you change your password or
            email, or turn two-factor authentication on or off.</p>
        <div class="osf-table-wrap">
            <table class="osf-table">
                <thead>
                    <tr>
                        <th scope="col">Device</th>
                        <th scope="col">Added (UTC)</th>
                        <th scope="col">Last used (UTC)</th>
                        <th scope="col">Ends (UTC)</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($devices as $device): ?>
                    <tr>
                        <td data-label="Device">
                            <?= h($device['label']) ?>
                            <?php if ($device['selector'] === $thisDevice): ?><span class="osf-badge osf-badge--info">this device</span><?php endif; ?>
                        </td>
                        <td data-label="Added (UTC)"><?= h(substr($device['created_at'], 0, 16)) ?></td>
                        <td data-label="Last used (UTC)"><?= h(substr($device['last_used_at'], 0, 16)) ?></td>
                        <td data-label="Ends (UTC)"><?= h(substr($device['expires_at'], 0, 16)) ?></td>
                        <td data-label="Actions">
                            <form class="osf-inline-form" method="post" action="/admin/account/devices/<?= $device['id'] ?>/remove">
                                <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
                                <button type="submit" class="osf-danger osf-btn-sm"
                                        aria-label="Remove <?= h($device['label']) ?>, added <?= h(substr($device['created_at'], 0, 16)) ?>"><?= icon('trash-2') ?> Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <form method="post" action="/admin/account/devices/remove-all">
            <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
            <div class="osf-actions">
                <button type="submit" class="osf-danger"><?= icon('trash-2') ?> Remove all</button>
            </div>
        </form>
    <?php endif; ?>
</section>
