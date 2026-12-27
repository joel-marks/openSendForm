<?php

declare(strict_types=1);

namespace OpenSendForm\Auth;

use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;

/**
 * Keeps PHP's sessions in var/sessions/.
 *
 * PHP's own folder is often shared by all websites of a hosting account, and the one
 * with the shortest session time deletes everybody's files. Setting another folder is
 * not enough, because a host can forbid that, and can clean up by its own times.
 *
 * A file is named after a hash of the session id, so the name cannot be used to sign
 * in. Files that are done with are deleted by Privacy\Sweep, not by PHP.
 */
final class SessionFiles implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private const DENY = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";

    /** @var resource|null The open file, locked until the request is done with the session. */
    private $handle = null;
    private string $openId = '';

    public function __construct(private string $dir)
    {
    }

    /** Make the folder ready. False when it cannot be used. */
    public function prepare(): bool
    {
        if (!is_dir($this->dir) && (!is_dir(dirname($this->dir)) || !@mkdir($this->dir, 0700)) && !is_dir($this->dir)) {
            return false;
        }
        if ((fileperms($this->dir) & 0777) !== 0700) {
            @chmod($this->dir, 0700);
        }

        return is_writable($this->dir)
            && (is_file($this->dir . '/.htaccess') || @file_put_contents($this->dir . '/.htaccess', self::DENY) !== false);
    }

    /** Unix time at which this folder was first used, or 0. */
    public function since(): int
    {
        return (int) @filemtime($this->dir . '/.htaccess');
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        if ($this->handle !== null) {
            fclose($this->handle); // also releases the lock
            $this->handle = null;
        }

        return true;
    }

    public function read(string $id): string|false
    {
        $this->close();

        return $this->openFile($id, 'r+') ? (string) stream_get_contents($this->handle) : '';
    }

    public function write(string $id, string $data): bool
    {
        if (($this->handle === null || $this->openId !== $id) && !$this->openFile($id, 'c+')) {
            return false;
        }

        return rewind($this->handle) && ftruncate($this->handle, 0)
            && fwrite($this->handle, $data) === strlen($data) && fflush($this->handle);
    }

    public function destroy(string $id): bool
    {
        $this->close();
        $file = $this->file($id);

        return !is_file($file) || @unlink($file) || !is_file($file);
    }

    public function gc(int $max_lifetime): int|false
    {
        return 0; // Privacy\Sweep does it
    }

    public function validateId(string $id): bool
    {
        return preg_match('/\A[A-Za-z0-9,-]{22,256}\z/', $id) === 1 && is_file($this->file($id));
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        return $this->write($id, $data);
    }

    /**
     * Delete the sessions that were last used at or before the given unix time.
     *
     * @return int How many could not be deleted.
     */
    public static function deleteOlderThan(string $dir, int $cutoff): int
    {
        $failed = 0;
        foreach (is_dir($dir) ? (array) scandir($dir) : [] as $name) {
            $file = $dir . '/' . $name;
            if (preg_match('/\Asess_[0-9a-f]{64}\z/', (string) $name) !== 1 || is_link($file)) {
                continue;
            }
            clearstatcache(true, $file);
            $usedAt = @filemtime($file);
            if ($usedAt !== false && $usedAt <= $cutoff && !@unlink($file) && is_file($file)) {
                $failed++;
            }
        }

        return $failed;
    }

    private function openFile(string $id, string $mode): bool
    {
        $this->close();
        $file = $this->file($id);
        if ($mode === 'r+' && !is_file($file)) {
            return false;
        }
        $handle = @fopen($file, $mode);
        if ($handle === false) {
            return false;
        }
        flock($handle, LOCK_EX);
        @chmod($file, 0600);
        $this->handle = $handle;
        $this->openId = $id;

        return true;
    }

    private function file(string $id): string
    {
        return $this->dir . '/sess_' . hash('sha256', $id);
    }
}
