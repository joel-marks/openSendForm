<?php
use OpenSendForm\Turnstile\TurnstileKeys;
use function OpenSendForm\Admin\h;
use function OpenSendForm\Admin\icon;

/**
 * @var array<int, array<string, mixed>> $forms
 * @var array<int, string> $turnstileFaults Forms whose Turnstile cannot work, by id.
 * @var array<int, bool> $embedChanged Whether the website needs new embed code, by id.
 * @var string $csrf
 */
?>
<h1>Forms</h1>
<p><a href="/admin/forms/new" role="button">New form</a></p>

<?php if ($forms === []): ?>
    <p>No forms yet. <a href="/admin/forms/new">Create your first form</a>.</p>
<?php else: ?>
    <div class="osf-table-wrap">
        <table class="osf-table osf-table--forms">
            <thead>
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Key</th>
                    <th scope="col">Recipient</th>
                    <th scope="col">Status</th>
                    <th scope="col">Turnstile</th>
                    <th scope="col">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($forms as $form): ?>
                <?php
                $id = (int) $form['id'];
                $active = (int) $form['is_active'] === 1;
                ?>
                <tr>
                    <td data-label="Name">
                        <div>
                            <a href="/admin/forms/<?= h((string) $id) ?>/edit"><?= h((string) $form['name']) ?></a>
                            <?php if ($embedChanged[$id] ?? false): ?>
                                <span class="osf-badge osf-badge--warn osf-badge--wrap">embed code changed</span>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td data-label="Key">
                        <span class="osf-copy">
                            <code><?= h((string) $form['form_key']) ?></code>
                            <button type="button" class="secondary outline"
                                    data-copy="<?= h((string) $form['form_key']) ?>"><?= icon('copy') ?> Copy</button>
                        </span>
                    </td>
                    <td data-label="Recipient"><?= h((string) $form['recipient_email']) ?></td>
                    <td data-label="Status">
                        <?php if ($active): ?>
                            <span class="osf-badge osf-badge--ok">active</span>
                        <?php else: ?>
                            <span class="osf-badge osf-badge--muted">paused</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Turnstile">
                        <?php if (isset($turnstileFaults[$id])): ?>
                            <span class="osf-badge osf-badge--danger">not working</span>
                        <?php elseif (TurnstileKeys::on($form)): ?>
                            <span class="osf-badge osf-badge--info">on</span>
                        <?php else: ?>
                            <span class="osf-badge osf-badge--muted">off</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Actions">
                        <div class="osf-actions">
                            <a href="/admin/forms/<?= h((string) $id) ?>/edit" role="button" class="secondary osf-btn-sm osf-btn-equal"><?= icon('pencil') ?> Edit</a>
                            <?php if ($active): ?>
                                <a href="/admin/forms/<?= h((string) $id) ?>/disable" role="button" class="osf-danger osf-btn-sm osf-btn-equal">Pause</a>
                            <?php else: ?>
                                <form class="osf-inline-form" method="post" action="/admin/forms/<?= h((string) $id) ?>/enable">
                                    <input type="hidden" name="_csrf" value="<?= h($csrf) ?>">
                                    <button type="submit" class="secondary osf-btn-sm osf-btn-equal">Activate</button>
                                </form>
                            <?php endif; ?>
                            <a href="/admin/forms/<?= h((string) $id) ?>/delete" role="button" class="osf-danger osf-btn-sm"><?= icon('trash-2') ?> Delete</a>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
