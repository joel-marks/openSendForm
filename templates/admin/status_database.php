<?php
use function OpenSendForm\Admin\h;

/**
 * Status, Database: the schema version and pending migrations.
 *
 * @var array{app_version: string, schema_version: int, pending_migrations: int} $ops
 */
?>
<h1>Database</h1>

<section>
    <p><strong>App version:</strong> <?= h((string) $ops['app_version']) ?></p>
    <p><strong>Schema version:</strong> <?= h((string) $ops['schema_version']) ?></p>

    <?php if ((int) $ops['pending_migrations'] > 0): ?>
        <div class="osf-flash osf-flash--error" role="alert">
            <strong><?= h((string) $ops['pending_migrations']) ?> pending database
            migration(s).</strong> Run <code>bin/osf migrate</code> to apply them.
        </div>
    <?php else: ?>
        <p>
            <span class="osf-badge osf-badge--ok">OK</span>
            Database schema is up to date (no pending migrations).
        </p>
    <?php endif; ?>
</section>
