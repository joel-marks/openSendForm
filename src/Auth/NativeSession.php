<?php

declare(strict_types=1);

namespace OpenSendForm\Auth;

/**
 * PHP-native session implementation — the ONLY place $_SESSION is touched.
 *
 * The session is started lazily on first access so the public API endpoints,
 * which never read or write session state, do not emit a session cookie. When
 * it does start, the cookie is hardened: HttpOnly, SameSite=Strict, Secure
 * whenever the request arrived over HTTPS, and path-scoped to the site root.
 *
 * The data is in var/sessions/ (see SessionFiles). Before that folder can be made,
 * during the hosting check of the installer, PHP's own way is used.
 */
final class NativeSession implements SessionInterface
{
    private bool $started = false;

    /** @param string|null $dir Where to keep the sessions; null for PHP's own way. */
    public function __construct(private ?string $dir = null)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->ensureStarted();

        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->ensureStarted();
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        $this->ensureStarted();
        unset($_SESSION[$key]);
    }

    public function regenerate(): void
    {
        $this->ensureStarted();
        session_regenerate_id(true);
    }

    public function destroy(): void
    {
        $this->ensureStarted();

        $_SESSION = [];

        // Expire the session cookie in the browser as well as dropping the
        // server-side data, so a stale id cannot be replayed.
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires'  => time() - 42000,
                    'path'     => $params['path'],
                    'domain'   => $params['domain'],
                    'secure'   => $params['secure'],
                    'httponly' => $params['httponly'],
                    'samesite' => $params['samesite'],
                ]
            );
        }

        session_destroy();
        $this->started = false;
    }

    /**
     * Start the session once, with hardened cookie parameters. One that PHP
     * started by itself (session.auto_start) is closed first: it is not in our folder.
     */
    private function ensureStarted(): void
    {
        if ($this->started) {
            return;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }

        // Refuse attacker-supplied session ids: without strict mode PHP will
        // happily adopt whatever id arrives in the cookie, enabling session
        // fixation.
        ini_set('session.use_strict_mode', '1');

        $files = $this->dir === null ? null : new SessionFiles($this->dir);
        if ($files !== null && $files->prepare()) {
            $this->adoptOlder($files);
            session_set_save_handler($files, true);
        }

        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Strict',
            'secure'   => self::isHttps($_SERVER),
        ]);
        session_start();
        $this->started = true;
    }

    /**
     * Until 0.8.0 the sessions were in PHP's own folder. Copy the one that this
     * browser has there, so that upgrading does not sign anybody out. The original
     * stays, for when the upgrade is undone, but is copied only once: it must not
     * come back after a log out. Only for as long as such a session can last.
     */
    private function adoptOlder(SessionFiles $files): void
    {
        $id = $_COOKIE[session_name()] ?? null;
        if (!is_string($id) || preg_match('/\A[A-Za-z0-9,-]{22,256}\z/', $id) !== 1
            || $files->validateId($id) || $files->validateId('adopted-' . $id)
            || time() - $files->since() > AuthService::ABSOLUTE_SECONDS) {
            return;
        }

        // Without cookies: this must not change what the browser has.
        ini_set('session.use_cookies', '0');
        session_id($id);
        if (@session_start()) {
            $data = session_id() === $id ? (string) session_encode() : '';
            // Strict mode gives an unknown id a new, empty session: leave no file of it.
            session_id() === $id ? session_abort() : session_destroy();
            if ($data !== '') {
                $files->write($id, $data);
                $files->write('adopted-' . $id, '');
                $files->close();
            }
        }
        $_SESSION = [];
        session_id($id); // our folder decides whether it is known
        ini_set('session.use_cookies', '1');
    }

    /**
     * Detect a direct HTTPS request. Trusting a proxy's forwarded proto is a
     * deliberate future configuration concern, consistent with how the rest
     * of the app treats REMOTE_ADDR.
     *
     * @param array<string, mixed> $server
     */
    public static function isHttps(array $server): bool
    {
        $https = $server['HTTPS'] ?? '';

        return $https !== '' && strtolower((string) $https) !== 'off';
    }
}
