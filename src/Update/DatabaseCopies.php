<?php

declare(strict_types=1);

namespace OpenSendForm\Update;

/**
 * The database copies that upgrades and rollbacks leave in var/backups/. They hold
 * whatever the database held, so they are deleted. Only files with exactly the names
 * that openSendForm gives them count; anything else in the folder is never touched.
 */
final class DatabaseCopies
{
    /** The copy, and what a copy in progress or SQLite itself puts beside it. */
    private const NAME = '/\A(\d{8}-\d{6})(-before-rollback)?\.sqlite(\.tmp|-wal|-shm|-journal)?\z/';

    public function __construct(private string $dir)
    {
    }

    /**
     * Keep the newest copies and delete the others.
     *
     * @param string|null $current A copy that must be kept, whatever its date.
     */
    public function keepNewest(int $count, ?string $current): void
    {
        $copies = [];
        foreach ($this->files() as $name => $m) {
            if (!isset($m[3])) {
                // Newest first by name. This upgrade's own copy always leads: a
                // rollback needs it, even if the server clock has moved.
                $copies[$name] = ($name === $current ? '1' : '0') . $m[1] . (($m[2] ?? '') === '' ? '0' : '1');
            }
        }
        arsort($copies, SORT_STRING);

        foreach (array_slice(array_keys($copies), $count) as $name) {
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                $this->delete($name . $suffix);
            }
        }
    }

    /**
     * Delete the copies made at or before the given unix time.
     *
     * @return array{deleted: int, failed: int}
     */
    public function deleteOlderThan(int $cutoff): array
    {
        $result = ['deleted' => 0, 'failed' => 0];
        foreach ($this->files() as $name => $m) {
            // A copy is named after its own time, but the one that a rollback sets
            // aside after the upgrade's: only the file itself knows how old that is.
            $madeAt = ($m[2] ?? '') === ''
                ? strtotime(preg_replace('/\A(\d{4})(\d\d)(\d\d)-(\d\d)(\d\d)(\d\d)\z/', '$1-$2-$3 $4:$5:$6 UTC', $m[1]) ?? '')
                : @filemtime($this->dir . '/' . $name);
            if ($madeAt === false) {
                $madeAt = @filemtime($this->dir . '/' . $name);
            }
            if ($madeAt !== false && $madeAt <= $cutoff) {
                $result[$this->delete($name) ? 'deleted' : 'failed']++;
            }
        }

        return $result;
    }

    /**
     * @return array<string, array<int, string>> File name => the parts of it.
     */
    private function files(): array
    {
        $files = [];
        foreach (is_dir($this->dir) ? (@scandir($this->dir) ?: []) : [] as $name) {
            if (preg_match(self::NAME, $name, $m) === 1 && is_file($this->dir . '/' . $name) && !is_link($this->dir . '/' . $name)) {
                $files[$name] = $m;
            }
        }

        return $files;
    }

    /** True when the file is gone. */
    private function delete(string $name): bool
    {
        $path = $this->dir . '/' . $name;

        return !is_file($path) || @unlink($path);
    }
}
