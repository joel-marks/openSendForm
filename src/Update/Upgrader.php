<?php

declare(strict_types=1);

namespace OpenSendForm\Update;

use Closure;
use FilesystemIterator;
use OpenSendForm\Clock\Clock;
use OpenSendForm\Config;
use OpenSendForm\Install\Paths;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Text;
use OpenSendForm\Version;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * Installs a signed release over the running one, and puts the old one back
 * when that fails. Used by the Upgrade page and by bin/osf.
 *
 *   stage()  checks a zip and unpacks it to var/upgrade/staged/; nothing live changes
 *   start()  records the plan in var/upgrade/state.json
 *   step()   carries out the next step; call it until the status is no longer running
 *
 * Each step can safely be repeated, so an upgrade interrupted at any point
 * carries on from where it was. The code is swapped with renames only: the old
 * top-level entries move to .osf-previous/ and the staged ones take their
 * place. The steps after that must be run by the NEW code, so step() asks for
 * another call (see waiting()) when the old code is still in memory.
 *
 * Only entries that belong to openSendForm are moved. Anything else next to them
 * (other sites in a shared public_html, say) is left alone, and files the host
 * or the owner put in public/ move across with the upgrade.
 */
final class Upgrader
{
    public const PREVIOUS_DIR = '.osf-previous';

    /** UpgradeException code: another request is running a step right now. */
    public const BUSY = 1;

    /** Top-level entries of releases that shipped without a manifest. */
    private const KNOWN_ENTRIES = [
        'bin', 'migrations', 'public', 'src', 'templates', 'vendor',
        'composer.json', 'composer.lock', 'INSTALL.txt', 'LICENSE', 'README.md',
        ReleaseManifest::FILE, ReleaseManifest::SIGNATURE_FILE,
    ];

    /** Database copies kept in var/backups/ after a successful upgrade. */
    public const BACKUPS_KEPT = 3;

    /** How long the server may keep running cached old code after the swap. */
    private const STALE_CODE_SECONDS = 90;

    private const DENY_HTACCESS = <<<TXT
    # Block all web access to this directory.
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order allow,deny
        Deny from all
    </IfModule>

    TXT;

    private string $workDir;
    private string $previousDir;
    private UpgradeState $store;
    private Maintenance $maintenance;
    private bool $waiting = false;

    /**
     * @param string             $codeRoot    The folder holding src/, public/ and the rest.
     * @param array<int, string> $trustedKeys Base64 public keys.
     * @param string             $running     The version of the code in memory.
     */
    public function __construct(
        private Paths $paths,
        private Config $config,
        private Database $db,
        private Clock $clock,
        private string $codeRoot,
        private array $trustedKeys = ReleaseKeys::TRUSTED,
        private string $running = Version::STRING
    ) {
        $this->workDir = $paths->varDir . '/upgrade';
        $this->previousDir = $codeRoot . '/' . self::PREVIOUS_DIR;
        $this->store = new UpgradeState($this->workDir . '/state.json');
        $this->maintenance = new Maintenance($paths->maintenancePath(), $clock);
    }

    // --- Reading ----------------------------------------------------------

    /**
     * @return array<string, mixed>|null See UpgradeState.
     */
    public function state(): ?array
    {
        return $this->store->load();
    }

    public function inProgress(): bool
    {
        return in_array($this->state()['status'] ?? null, ['running', 'rolling_back'], true);
    }

    /**
     * True when the last step() did nothing because the old code is still in
     * memory: ask again in a moment, from a new request or process.
     */
    public function waiting(): bool
    {
        return $this->waiting;
    }

    /**
     * The checked release waiting to be installed, or null.
     *
     * @return array{id:string, version:string, from:string, pending_migrations:int}|null
     */
    public function staged(): ?array
    {
        $data = json_decode((string) @file_get_contents($this->workDir . '/staged.json'), true);

        return is_array($data) && ($data['from'] ?? null) === $this->running
            && is_dir($this->stagedRoot()) ? $data : null;
    }

    /**
     * Whether the database can be backed up automatically (SQLite only).
     */
    public function backsUpDatabase(): bool
    {
        return str_starts_with($this->config->dbDsn(), 'sqlite:');
    }

    /**
     * The version a manual rollback would restore, or null when there is none.
     */
    public function rollbackVersion(): ?string
    {
        $state = $this->state();
        if ($state === null || $state['status'] !== 'done' || $state['to_version'] !== $this->running) {
            return null;
        }
        $previous = ReleasePackage::codeVersion($this->previousDir);

        return $previous !== null && $previous === $state['from_version'] ? $previous : null;
    }

    /**
     * Whether rolling back would also put the database backup back, losing what
     * was stored since the upgrade. Only needed when the upgrade changed it.
     */
    public function rollbackRestoresDatabase(): bool
    {
        $state = $this->state();

        return $state !== null && $state['backup'] !== null && $state['migrations_applied'] !== [];
    }

    // --- Preparing --------------------------------------------------------

    /**
     * Where to put an uploaded zip while it is checked. Never web-reachable.
     */
    public function uploadPath(): string
    {
        return $this->privateDir($this->workDir) . '/upload.zip';
    }

    /**
     * Check a release zip and unpack it, ready for start().
     *
     * @throws UpgradeException with a plain-language reason.
     *
     * @return array{id:string, version:string, from:string, pending_migrations:int}
     */
    public function stage(string $zipPath): array
    {
        return $this->locked(function () use ($zipPath): array {
            $this->refuseWhenInProgress();
            $this->discardStaged();

            try {
                $manifest = (new ReleasePackage($this->trustedKeys, $this->running))
                    ->unpack($zipPath, $this->workDir . '/staged');
                $staged = [
                    'id'                 => bin2hex(random_bytes(8)),
                    'version'            => $manifest->version,
                    'from'               => $this->running,
                    'pending_migrations' => (new MigrationRunner($this->db, $this->stagedRoot() . '/migrations'))
                        ->pendingCount(),
                ];
                if (@file_put_contents($this->workDir . '/staged.json', json_encode($staged)) === false) {
                    throw new UpgradeException('Could not write to the var folder.');
                }
            } catch (Throwable $e) {
                $this->discardStaged();
                throw $e;
            }

            return $staged;
        });
    }

    /**
     * Begin installing the staged release.
     *
     * @param bool $noBackupAcknowledged Required when the database cannot be
     *                                   backed up automatically (MySQL).
     *
     * @throws UpgradeException when it cannot begin; nothing has changed then.
     *
     * @return array<string, mixed> The new state.
     */
    public function start(bool $noBackupAcknowledged = false): array
    {
        return $this->locked(function () use ($noBackupAcknowledged): array {
            $this->refuseWhenInProgress();
            $staged = $this->staged();
            if ($staged === null) {
                throw new UpgradeException('There is no checked release waiting. Please upload the zip again.');
            }
            if (!$this->backsUpDatabase() && !$noBackupAcknowledged) {
                throw new UpgradeException(
                    'Your MySQL database is not backed up automatically. Make a backup in cPanel first, then confirm that you have.'
                );
            }

            $manifest = $this->stagedManifest();
            $installed = $this->installedManifest();

            $new = $manifest->codeEntries();
            $candidates = array_unique(array_merge(
                self::KNOWN_ENTRIES,
                $installed === null ? [] : $installed->codeEntries(),
                $new
            ));

            $state = [
                'schema_version'     => UpgradeState::SCHEMA_VERSION,
                'status'             => 'running',
                'from_version'       => $this->running,
                'to_version'         => $manifest->version,
                'database'           => $this->backsUpDatabase() ? 'sqlite' : 'mysql',
                'steps'              => array_fill_keys(UpgradeState::STEPS, 'pending'),
                'old_entries'        => array_values(array_filter(
                    $candidates,
                    fn (string $entry): bool => file_exists($this->codeRoot . '/' . $entry)
                )),
                'new_entries'        => $new,
                'old_public'         => $installed === null ? [] : self::publicEntries($installed),
                'new_public'         => self::publicEntries($manifest),
                'backup'             => null,
                'schema_before'      => [],
                'migrations_applied' => [],
                'swap_started'       => false,
                'swapped_at'         => null,
                'manual_rollback'    => false,
                'rolled_back'        => false,
                'error'              => null,
                'created_at'         => $this->clock->now(),
                'updated_at'         => $this->clock->now(),
            ];
            $this->store->save($state);

            return $state;
        });
    }

    // --- Applying ---------------------------------------------------------

    /**
     * Carry out the next step. A step that fails is reported in the returned
     * state, after putting the previous version back where that is needed.
     *
     * @param string|null $expected Do nothing unless this is the next step, so a
     *                              repeated request cannot run one step too many.
     *
     * @throws UpgradeException with code BUSY when a step is being run already.
     *
     * @return array<string, mixed> The state afterwards.
     */
    public function step(?string $expected = null): array
    {
        return $this->locked(function () use ($expected): array {
            $this->waiting = false;
            $state = $this->state();
            if ($state === null) {
                throw new UpgradeException('No upgrade has been started.');
            }
            if ($state['status'] === 'rolling_back') {
                return $this->finishRollback($state); // was interrupted
            }

            $step = self::nextStep($state);
            if ($state['status'] !== 'running' || $step === null || ($expected !== null && $expected !== $step)) {
                return $state;
            }

            // Being cut off half-way through a swap is what must not happen.
            @ignore_user_abort(true);
            @set_time_limit(0);

            if (in_array($step, ['migrate', 'health_check'], true) && $this->running !== $state['to_version']
                && $this->clock->now() - (int) $state['swapped_at'] < self::STALE_CODE_SECONDS) {
                self::forgetCachedCode();
                $this->waiting = true;

                return $state;
            }

            try {
                $state = $this->save($state, ['steps' => [$step => 'running'] + $state['steps']]);
                $lapsed = !$this->maintenance->active();
                if (!in_array($step, ['maintenance_off', 'cleanup'], true) && !$this->maintenance->on()) {
                    throw new UpgradeException('Could not switch on maintenance mode: the var folder is not writable.');
                }

                $state = match ($step) {
                    'backup_db'       => $this->backUpDatabase($state),
                    'swap_code'       => $this->swapCode($state),
                    'migrate'         => $this->migrate($state, $lapsed),
                    'health_check'    => $this->checkHealth($state),
                    'maintenance_off' => $this->switchMaintenanceOff($state),
                    'cleanup'         => $this->cleanUp($state),
                    default           => $state,
                };

                $changes = ['steps' => [$step => 'done'] + $state['steps']];
                if ($step === 'cleanup') {
                    $changes['status'] = 'done';
                }

                return $this->save($state, $changes);
            } catch (Throwable $e) {
                return $this->fail($this->state() ?? $state, $step, $e);
            }
        });
    }

    /**
     * Put the previous version back at an administrator's request.
     *
     * @throws UpgradeException when there is nothing to go back to.
     *
     * @return array<string, mixed> The state afterwards.
     */
    public function rollBack(): array
    {
        return $this->locked(function (): array {
            $state = $this->state();
            if ($state !== null && $state['status'] === 'rolling_back') {
                return $this->finishRollback($state);
            }
            if ($state === null || $this->rollbackVersion() === null) {
                throw new UpgradeException('There is no previous version to go back to.');
            }

            @ignore_user_abort(true);
            @set_time_limit(0);
            if (!$this->maintenance->on()) {
                throw new UpgradeException('Could not switch on maintenance mode: the var folder is not writable.');
            }

            return $this->finishRollback($this->save($state, ['status' => 'rolling_back', 'manual_rollback' => true]));
        });
    }

    /**
     * @param array<string, mixed> $state
     */
    public static function nextStep(array $state): ?string
    {
        foreach (UpgradeState::STEPS as $step) {
            if (($state['steps'][$step] ?? 'pending') !== 'done') {
                return $step;
            }
        }

        return null;
    }

    // --- The steps --------------------------------------------------------

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function backUpDatabase(array $state): array
    {
        $changes = ['schema_before' => (new MigrationRunner($this->db, $this->stagedRoot() . '/migrations'))->appliedVersions()];

        if ($state['database'] === 'sqlite') {
            $source = $this->sqlitePath();
            if ($source === null || !is_file($source)) {
                throw new UpgradeException('Could not find the database file to back up.');
            }
            $name = gmdate('Ymd-His', (int) $state['created_at']) . '.sqlite';
            $target = $this->privateDir($this->paths->backupsDir()) . '/' . $name;

            // Hold a write lock so the copy is of one consistent moment.
            $pdo = $this->db->pdo();
            $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)');
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                clearstatcache();
                $copied = @copy($source, $target . '.tmp') && filesize($target . '.tmp') === filesize($source);
            } finally {
                $pdo->exec('ROLLBACK');
            }
            @chmod($target . '.tmp', 0600);
            if (!$copied || !@rename($target . '.tmp', $target)) {
                @unlink($target . '.tmp');
                throw new UpgradeException('Could not copy the database into var/backups. The disk may be full.');
            }
            $changes['backup'] = $name;
        }

        return $this->save($state, $changes);
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function swapCode(array $state): array
    {
        // From here on a class loaded from disk could be missing or be the new
        // version's, so load everything this request may still need first.
        self::loadOwnCode();

        if ($state['swap_started'] !== true) {
            foreach ($state['new_entries'] as $entry) {
                if (!file_exists($this->stagedRoot() . '/' . $entry)) {
                    throw new UpgradeException('The unpacked release is incomplete. Please upload the zip again.');
                }
            }
            $this->mergeHostRules($this->codeRoot . '/public/.htaccess', $this->stagedRoot() . '/public/.htaccess');

            // Only now is the version before this one given up.
            self::remove($this->previousDir);
            if (file_exists($this->previousDir)) {
                throw new UpgradeException('Could not remove the old ' . self::PREVIOUS_DIR . ' folder.');
            }
            $this->privateDir($this->previousDir);
            $state = $this->save($state, ['swap_started' => true]);
        }

        foreach ($state['old_entries'] as $entry) {
            if (!file_exists($this->previousDir . '/' . $entry)) {
                $this->move($this->codeRoot . '/' . $entry, $this->previousDir . '/' . $entry);
            }
        }
        foreach ($state['new_entries'] as $entry) {
            $source = $this->stagedRoot() . '/' . $entry;
            if (file_exists($source) || !file_exists($this->codeRoot . '/' . $entry)) {
                $this->move($source, $this->codeRoot . '/' . $entry);
            }
        }
        $this->moveForeignPublicFiles(
            $this->previousDir . '/public',
            $this->codeRoot . '/public',
            $state['old_public']
        );

        self::forgetCachedCode();

        return $this->save($state, ['swapped_at' => $this->clock->now()]);
    }

    /**
     * @param array<string, mixed> $state
     * @param bool                 $lapsed Maintenance mode had expired, so forms
     *                                     may have been submitted since the backup.
     *
     * @return array<string, mixed>
     */
    private function migrate(array $state, bool $lapsed): array
    {
        $this->requireNewCode($state);
        $runner = new MigrationRunner($this->db, $this->codeRoot . '/migrations');
        if ($lapsed && $runner->appliedVersions() === $state['schema_before']) {
            $state = $this->backUpDatabase($state);
        }

        $applied = $runner->migrate();

        return $this->save($state, [
            'migrations_applied' => array_values(array_merge($state['migrations_applied'], $applied)),
        ]);
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function checkHealth(array $state): array
    {
        $this->requireNewCode($state);

        try {
            $config = Config::load($this->paths->configPath);
        } catch (Throwable $e) {
            throw new UpgradeException('The new version could not read var/config.php.', 0, $e);
        }

        try {
            $db = Database::connect($config->dbDsn(), $config->dbUser(), $config->dbPass());
            $db->fetchOne('SELECT COUNT(*) AS n FROM admins');
            $pending = (new MigrationRunner($db, $this->codeRoot . '/migrations'))->pendingCount();
        } catch (Throwable $e) {
            throw new UpgradeException('The new version could not use the database.', 0, $e);
        }
        if ($pending > 0) {
            throw new UpgradeException('The database was not fully updated.');
        }

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function requireNewCode(array $state): void
    {
        if (ReleasePackage::codeVersion($this->codeRoot) !== $state['to_version']
            || $this->running !== $state['to_version']) {
            throw new UpgradeException('The server is not running the new version.');
        }
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function switchMaintenanceOff(array $state): array
    {
        $this->maintenance->off();

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function cleanUp(array $state): array
    {
        $this->discardStaged();
        $this->pruneBackups($state['backup'] === null ? null : (string) $state['backup']);

        return $state;
    }

    /**
     * Backups hold submissions, so only the newest few are kept. The copies a
     * rollback leaves count too. Files with any other name are not ours and stay.
     * A file that cannot be deleted is left for the next upgrade: the upgrade
     * itself has already succeeded.
     */
    private function pruneBackups(?string $current): void
    {
        $dir = $this->paths->backupsDir();
        $copies = [];
        foreach (is_dir($dir) ? (@scandir($dir) ?: []) : [] as $name) {
            if (preg_match('/\A(\d{8}-\d{6})(-before-rollback)?\.sqlite\z/', $name, $m) === 1) {
                // Newest first by name. This upgrade's own backup always leads: a
                // rollback needs it, even if the server clock has moved.
                $copies[$name] = ($name === $current ? '1' : '0') . $m[1] . (isset($m[2]) ? '1' : '0');
            }
        }
        arsort($copies, SORT_STRING);

        foreach (array_slice(array_keys($copies), self::BACKUPS_KEPT) as $name) {
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                if (is_file($dir . '/' . $name . $suffix)) {
                    @unlink($dir . '/' . $name . $suffix);
                }
            }
        }
    }

    // --- Going back -------------------------------------------------------

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function fail(array $state, string $step, Throwable $e): array
    {
        $cause = $e->getPrevious() ?? $e;
        $changes = [
            'steps' => [$step => 'failed'] + $state['steps'],
            'error' => [
                'step'             => $step,
                'message'          => $e instanceof UpgradeException
                    ? $e->getMessage()
                    : 'Something unexpected went wrong during this step.',
                'detail'           => $e instanceof UpgradeException && $e->getPrevious() === null
                    ? null
                    : self::oneLine($cause->getMessage()),
                'rollback_problem' => null,
            ],
        ];

        if (in_array($step, ['swap_code', 'migrate', 'health_check'], true)) {
            return $this->finishRollback($this->saveOrKeep($state, $changes + ['status' => 'rolling_back']));
        }

        // The code and the data were not touched, or are already fine.
        $this->maintenance->off();
        $this->discardStaged();

        return $this->saveOrKeep($state, $changes + ['status' => 'failed']);
    }

    /**
     * Restore the code and, when the upgrade changed it, the database. Repeating
     * this after an interruption picks up where it stopped.
     *
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function finishRollback(array $state): array
    {
        self::loadOwnCode();
        $this->maintenance->on();
        $problems = [];

        if ($state['swap_started'] === true) {
            $problems = $this->restoreCode($state);
        }
        if ($problems === []) {
            try {
                $this->restoreDatabase($state);
            } catch (Throwable $e) {
                $problems[] = 'The database backup var/backups/' . $state['backup']
                    . ' could not be put back: ' . self::oneLine($e->getMessage());
            }
        }

        self::forgetCachedCode();
        $this->maintenance->off();

        if ($problems === []) {
            self::remove($this->previousDir);
            $this->discardStaged();

            return $this->saveOrKeep($state, [
                'status'      => $state['manual_rollback'] === true ? 'rolled_back' : 'failed',
                'rolled_back' => true,
            ]);
        }

        $error = $state['error'] ?? ['step' => 'rollback', 'message' => 'The rollback did not finish.', 'detail' => null];
        $error['rollback_problem'] = implode(' ', $problems);

        return $this->saveOrKeep($state, ['status' => 'failed', 'rolled_back' => false, 'error' => $error]);
    }

    /**
     * Works from whatever is on disk, so it is right for a swap that stopped
     * anywhere: an entry is restored only when its old copy is in .osf-previous/.
     *
     * @param array<string, mixed> $state
     *
     * @return list<string> Problems, empty when the old code is back.
     */
    private function restoreCode(array $state): array
    {
        $problems = [];
        $discarded = $this->privateDir($this->workDir . '/discarded');

        foreach (array_unique(array_merge($state['old_entries'], $state['new_entries'])) as $entry) {
            $live = $this->codeRoot . '/' . $entry;
            $previous = $this->previousDir . '/' . $entry;
            $hasPrevious = file_exists($previous);

            try {
                if (!$hasPrevious && in_array($entry, $state['old_entries'], true)) {
                    if (!file_exists($live)) {
                        throw new RuntimeException("{$entry} is missing");
                    }
                    continue; // never moved, or restored already
                }
                if ($hasPrevious && $entry === 'public' && is_dir($live)) {
                    $this->mergeHostRules($live . '/.htaccess', $previous . '/.htaccess');
                    $this->moveForeignPublicFiles($live, $previous, $state['new_public']);
                }
                if (file_exists($live)) {
                    self::remove($discarded . '/' . $entry);
                    $this->move($live, $discarded . '/' . $entry);
                }
                if ($hasPrevious) {
                    $this->move($previous, $live);
                }
            } catch (Throwable $e) {
                $problems[] = self::oneLine($e->getMessage()) . '.';
            }
        }

        return $problems;
    }

    /**
     * Put the backup back if the upgrade changed the schema. Otherwise the data
     * is left alone, so nothing stored since then is lost. The replaced database
     * is kept beside the backups.
     *
     * @param array<string, mixed> $state
     */
    private function restoreDatabase(array $state): void
    {
        $live = $this->sqlitePath();
        if ($state['database'] !== 'sqlite' || $state['backup'] === null || $live === null) {
            return;
        }

        try {
            $applied = (new MigrationRunner($this->db, $this->codeRoot . '/migrations'))->appliedVersions();
            if ($applied === $state['schema_before']) {
                return;
            }
            $this->db->pdo()->query('PRAGMA wal_checkpoint(TRUNCATE)');
        } catch (Throwable) {
            // Unreadable: all the more reason to restore it.
        }

        $backup = $this->paths->backupsDir() . '/' . basename((string) $state['backup']);
        $mode = is_file($live) ? fileperms($live) & 0777 : 0600;
        if (!is_file($backup) || !@copy($backup, $live . '.restore') || filesize($live . '.restore') !== filesize($backup)) {
            @unlink($live . '.restore');
            throw new RuntimeException('the file could not be copied');
        }
        @chmod($live . '.restore', $mode);

        $replaced = substr($backup, 0, -strlen('.sqlite')) . '-before-rollback.sqlite';
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (is_file($live . $suffix)) {
                $this->move($live . $suffix, $replaced . $suffix);
                @chmod($replaced . $suffix, 0600);
            }
        }
        $this->move($live . '.restore', $live);
    }

    // --- Files ------------------------------------------------------------

    private function stagedRoot(): string
    {
        return $this->workDir . '/staged/' . ReleasePackage::FOLDER;
    }

    /**
     * The staged release, checked again: time may have passed since the upload.
     */
    private function stagedManifest(): ReleaseManifest
    {
        $root = $this->stagedRoot();
        $json = (string) @file_get_contents($root . '/' . ReleaseManifest::FILE);
        $signature = (string) @file_get_contents($root . '/' . ReleaseManifest::SIGNATURE_FILE);

        try {
            if ((new SignatureVerifier($this->trustedKeys))->verify($json, $signature)) {
                $manifest = ReleaseManifest::parse($json);
                if ($manifest->differences($root) === []) {
                    return $manifest;
                }
            }
        } catch (RuntimeException) {
            // Reported below.
        }

        throw new UpgradeException('The unpacked release is damaged. Please upload the zip again.');
    }

    private function installedManifest(): ?ReleaseManifest
    {
        try {
            return ReleaseManifest::parse(
                (string) @file_get_contents($this->codeRoot . '/' . ReleaseManifest::FILE)
            );
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * @return list<string> The names directly inside public/.
     */
    private static function publicEntries(ReleaseManifest $manifest): array
    {
        $names = [];
        foreach (array_keys($manifest->files) as $path) {
            $parts = explode('/', $path, 3);
            if ($parts[0] === 'public' && isset($parts[1])) {
                $names[$parts[1]] = true;
            }
        }

        return array_map('strval', array_keys($names));
    }

    /**
     * Move what the host or the owner added to public/ (.user.ini, .well-known,
     * a site verification file) to the copy that is going live.
     *
     * @param array<int, string> $releaseEntries What the release itself put in $from.
     */
    private function moveForeignPublicFiles(string $from, string $to, array $releaseEntries): void
    {
        foreach (is_dir($from) ? array_diff((array) scandir($from), ['.', '..'], $releaseEntries) : [] as $name) {
            if (!file_exists($to . '/' . $name)) {
                $this->move($from . '/' . $name, $to . '/' . $name);
            }
        }
    }

    /**
     * Carry the PHP version and settings that cPanel writes into public/.htaccess
     * over to another copy of that file. Without them the site could fall back
     * to an older PHP that cannot run this app.
     */
    private function mergeHostRules(string $from, string $to): void
    {
        $pattern = '/^# php -- BEGIN cPanel-generated handler.*?^# php -- END cPanel-generated handler[^\n]*\n?'
            . '|^# BEGIN cPanel-generated php ini directives.*?^# END cPanel-generated php ini directives[^\n]*\n?'
            . '|^[ \t]*AddHandler[ \t][^\n]*php[^\n]*\n?/msi';

        $source = is_file($from) ? (string) @file_get_contents($from) : '';
        if (preg_match_all($pattern, $source, $m) === false || $m[0] === [] || !is_file($to)) {
            return;
        }

        $target = (string) preg_replace($pattern, '', (string) @file_get_contents($to));
        $rules = implode("\n", array_map('trim', $m[0]));
        if (@file_put_contents($to, rtrim($target) . "\n\n" . $rules . "\n") === false) {
            throw new UpgradeException('Could not carry over the PHP settings in public/.htaccess.');
        }
    }

    private function move(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            throw new UpgradeException('Could not move ' . $this->relative($from) . ' to ' . $this->relative($to));
        }
    }

    private function relative(string $path): string
    {
        return str_starts_with($path, $this->codeRoot . '/') ? substr($path, strlen($this->codeRoot) + 1) : $path;
    }

    /**
     * Create a folder that Apache must never serve, whatever the document root.
     */
    private function privateDir(string $dir): string
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new UpgradeException('Could not create the folder ' . $this->relative($dir) . '.');
        }
        if (!is_file($dir . '/.htaccess') && @file_put_contents($dir . '/.htaccess', self::DENY_HTACCESS) === false) {
            throw new UpgradeException('Could not write to the folder ' . $this->relative($dir) . '.');
        }

        return $dir;
    }

    private function discardStaged(): void
    {
        @unlink($this->workDir . '/staged.json');
        self::remove($this->workDir . '/staged');
        self::remove($this->workDir . '/discarded');
    }

    /**
     * Delete a file or folder without following links.
     */
    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir((string) $item) : @unlink((string) $item);
        }
        @rmdir($path);
    }

    private function sqlitePath(): ?string
    {
        $dsn = $this->config->dbDsn();
        $path = str_starts_with($dsn, 'sqlite:') ? substr($dsn, strlen('sqlite:')) : '';

        return $path === '' || $path === ':memory:' ? null : $path;
    }

    // --- Plumbing ---------------------------------------------------------

    private function refuseWhenInProgress(): void
    {
        if ($this->inProgress()) {
            throw new UpgradeException('An upgrade is already in progress.');
        }
    }

    /**
     * Run something while no other request or process can.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function locked(Closure $work): mixed
    {
        $handle = @fopen($this->privateDir($this->workDir) . '/lock', 'c');
        if ($handle === false) {
            throw new UpgradeException('Could not write to the var/upgrade folder.');
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                throw new UpgradeException('Another upgrade step is still running. Please wait a moment.', self::BUSY);
            }

            return $work();
        } finally {
            fclose($handle); // also releases the lock
        }
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function save(array $state, array $changes): array
    {
        $state = $changes + $state;
        $steps = $state['steps'];
        $state['steps'] = [];
        foreach (UpgradeState::STEPS as $step) {
            $state['steps'][$step] = $steps[$step] ?? 'pending';
        }
        $state['updated_at'] = $this->clock->now();
        $this->store->save($state);

        return $state;
    }

    /**
     * As save(), but a full disk must not stop a rollback half-way.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function saveOrKeep(array $state, array $changes): array
    {
        try {
            return $this->save($state, $changes);
        } catch (UpgradeException) {
            return $changes + $state;
        }
    }

    /**
     * Load every class of this version, plus the one Slim still needs to send
     * the response, while their files are where the autoloader expects them.
     */
    private static function loadOwnCode(): void
    {
        $src = dirname(__DIR__);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = substr((string) $file, strlen($src) + 1);
            if (preg_match('~^([A-Z]\w*/)*[A-Z]\w*\.php$~D', $path) === 1) {
                class_exists('OpenSendForm\\' . strtr(substr($path, 0, -4), '/', '\\'));
            }
        }
        class_exists(\Slim\ResponseEmitter::class);
    }

    /**
     * Make PHP notice that the files behind its cached code have changed.
     */
    private static function forgetCachedCode(): void
    {
        clearstatcache(true);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    private static function oneLine(string $message): string
    {
        return Text::limit(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message)), 500);
    }
}
