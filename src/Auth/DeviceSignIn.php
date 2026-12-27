<?php

declare(strict_types=1);

namespace OpenSendForm\Auth;

use OpenSendForm\Clock\Clock;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * "Keep me signed in on this device": the cookie, and what it does to the session.
 *
 * A change to the cookie is held here until applyTo() puts it on the response, which
 * Admin\DeviceCookieMiddleware does for every admin page.
 *
 * The cookie has no Domain, so only this host gets it. Over HTTPS the __Host- prefix
 * makes the browser hold us to that.
 */
final class DeviceSignIn
{
    private const COOKIE = 'osf_device';

    private ?string $setCookie = null;

    public function __construct(
        private AuthService $auth,
        private RememberedDevices $devices,
        private Clock $clock
    ) {
    }

    /**
     * Sign in with the device's cookie, when there is no session.
     *
     * @return bool Whether an admin is signed in now.
     */
    public function resume(ServerRequestInterface $request): bool
    {
        $token = self::read($request);
        if ($token === null) {
            return false;
        }
        $device = $this->devices->resume($token[0], $token[1]);
        if ($device === null) {
            $this->clearCookie($request);

            return false;
        }

        $this->auth->startFromDevice($device['admin_id'], $device['selector'], $device['expires']);
        if ($device['validator'] !== null) {
            $this->giveCookie($request, $device['selector'], $device['validator'], $device['expires']);
        }

        return true;
    }

    /**
     * Call right after a complete login. It decides anew about this device: whatever
     * the browser had before is removed.
     */
    public function afterLogin(ServerRequestInterface $request, bool $remember): void
    {
        $this->forgetPresented($request);
        $admin = $remember ? $this->auth->currentAdmin() : null;
        if ($admin === null) {
            return;
        }
        $token = $this->devices->create($admin['id'], DeviceLabel::from($request->getHeaderLine('User-Agent')));
        if ($token !== null) {
            $this->auth->attachDevice($token['selector'], $token['expires']);
            $this->giveCookie($request, $token['selector'], $token['validator'], $token['expires']);
        }
    }

    /** Log out: end the session and remove this device. */
    public function logout(ServerRequestInterface $request): void
    {
        $selector = $this->auth->deviceSelector();
        if ($selector !== null) {
            $this->devices->forget($selector);
        }
        $this->forgetPresented($request);
        $this->auth->logout();
    }

    /**
     * This device was removed by its own admin, who stays signed in for now. Without
     * this, the session would end with the device (see AuthService::currentAdmin()).
     */
    public function release(ServerRequestInterface $request): void
    {
        $this->auth->detachDevice();
        $this->clearCookie($request);
    }

    public function applyTo(ResponseInterface $response): ResponseInterface
    {
        $cookie = $this->setCookie;
        $this->setCookie = null;

        return $cookie === null ? $response : $response->withAddedHeader('Set-Cookie', $cookie);
    }

    private function forgetPresented(ServerRequestInterface $request): void
    {
        $token = self::read($request);
        if ($token !== null) {
            $this->devices->forget($token[0]);
        }
        $this->clearCookie($request);
    }

    // --- The cookie -------------------------------------------------------

    /** @return array{0: string, 1: string}|null Selector and validator. */
    private static function read(ServerRequestInterface $request): ?array
    {
        $value = $request->getCookieParams()[self::name($request)] ?? null;

        return is_string($value) && preg_match('/\A([0-9a-f]{32})\.([0-9a-f]{64})\z/', $value, $m) === 1
            ? [$m[1], $m[2]]
            : null;
    }

    private function giveCookie(ServerRequestInterface $request, string $selector, string $validator, int $expires): void
    {
        $this->setCookie = $this->cookie($request, $selector . '.' . $validator, $expires);
    }

    private function clearCookie(ServerRequestInterface $request): void
    {
        $this->setCookie = isset($request->getCookieParams()[self::name($request)])
            ? $this->cookie($request, '', 0)
            : null;
    }

    private function cookie(ServerRequestInterface $request, string $value, int $expires): string
    {
        return self::name($request) . '=' . $value
            . '; Expires=' . gmdate('D, d M Y H:i:s', $expires) . ' GMT'
            . '; Max-Age=' . max(0, $expires - $this->clock->now())
            . '; Path=/; HttpOnly; SameSite=Strict'
            . (self::isHttps($request) ? '; Secure' : '');
    }

    private static function name(ServerRequestInterface $request): string
    {
        return (self::isHttps($request) ? '__Host-' : '') . self::COOKIE;
    }

    private static function isHttps(ServerRequestInterface $request): bool
    {
        return NativeSession::isHttps($request->getServerParams());
    }
}
