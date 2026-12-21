<?php
use OpenSendForm\Install\Requirements;
use function OpenSendForm\Admin\h;

/**
 * Status, Environment: the hosting checks, probed again on every view.
 *
 * @var array<int, array{key:string, label:string, status:string, remedy:string}> $env
 */
$badge = [
    Requirements::PASS => ['osf-badge--ok', 'OK'],
    Requirements::WARN => ['osf-badge--warn', 'Heads up'],
    Requirements::FAIL => ['osf-badge--danger', 'Action needed'],
];
?>
<h1>Environment</h1>

<p>A live health check of this installation - re-probed every time you open
    this page. Anything marked in red needs your attention.</p>

<section>
    <div class="osf-table-wrap">
        <table class="osf-table">
            <thead>
                <tr>
                    <th scope="col">Check</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($env as $check): ?>
                <?php [$class, $label] = $badge[$check['status']] ?? ['osf-badge--muted', $check['status']]; ?>
                <tr>
                    <td data-label="Check">
                        <?= h((string) $check['label']) ?>
                        <?php if ((string) $check['remedy'] !== ''): ?>
                            <br><small><?= h((string) $check['remedy']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td data-label="Status"><span class="osf-badge <?= h($class) ?>"><?= h($label) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
