<?php

declare(strict_types=1);

namespace OpenSendForm\Admin;

use InvalidArgumentException;
use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\AuthService;
use OpenSendForm\Auth\Csrf;
use OpenSendForm\Auth\DeviceSignIn;
use OpenSendForm\Auth\RememberedDevices;
use OpenSendForm\Auth\SessionInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The signed-in admin's own account screen: display name, email, password and
 * remembered devices.
 *
 * Every sensitive change is re-authenticated: changing the email or the
 * password requires the CURRENT password (proven against the stored hash),
 * so a walk-up to an unlocked session cannot silently take the account over.
 * The display name is not sensitive and changes with only CSRF. On a
 * successful password change the session id is regenerated, matching the
 * privilege-change rotation the login flow performs.
 */
final class AccountController
{
    private const MIN_PASSWORD_LENGTH = 12;

    // --- Screen -----------------------------------------------------------

    public static function index(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $admin = self::auth($c)->currentAdmin();
        if ($admin === null) {
            return self::redirect($response, '/admin/login');
        }

        return self::renderAccount($c, $response, $admin);
    }

    // --- Change display name ---------------------------------------------

    public static function updateName(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $admin = self::auth($c)->currentAdmin();
        if ($admin === null) {
            return self::redirect($response, '/admin/login');
        }

        $data = self::formData($request);
        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            self::flash($c)->error('Your session expired. Please try again.');

            return self::redirect($response, '/admin/account');
        }

        try {
            self::admins($c)->updateDisplayName($admin['id'], (string) ($data['display_name'] ?? ''));
        } catch (InvalidArgumentException $e) {
            self::flash($c)->error($e->getMessage());

            return self::redirect($response, '/admin/account');
        }

        self::flash($c)->success('Display name updated.');

        return self::redirect($response, '/admin/account');
    }

    // --- Change email -----------------------------------------------------

    public static function updateEmail(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $admin = self::auth($c)->currentAdmin();
        if ($admin === null) {
            return self::redirect($response, '/admin/login');
        }

        $data = self::formData($request);
        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            self::flash($c)->error('Your session expired. Please try again.');

            return self::redirect($response, '/admin/account');
        }

        $denied = self::auth($c)->reauthenticatePassword($admin, $data['current_password'] ?? null, self::remoteIp($c, $request));
        if ($denied !== null) {
            self::flash($c)->error($denied);

            return self::redirect($response, '/admin/account');
        }

        $newEmail = strtolower(trim((string) ($data['email'] ?? '')));

        // Uniqueness: reject when another admin already owns the email. The
        // no-op case (same email) is allowed and simply re-saves.
        $existing = self::admins($c)->findByEmail($newEmail);
        if ($existing !== null && (int) $existing['id'] !== (int) $admin['id']) {
            self::flash($c)->error('That email is already in use by another admin.');

            return self::redirect($response, '/admin/account');
        }

        try {
            self::admins($c)->updateEmail($admin['id'], $newEmail);
        } catch (InvalidArgumentException $e) {
            self::flash($c)->error('Please enter a valid email address.');

            return self::redirect($response, '/admin/account');
        }

        if ($newEmail !== $admin['email']) {
            self::devices($c)->release($request);
        }

        self::flash($c)->success('Email updated.');

        return self::redirect($response, '/admin/account');
    }

    // --- Change password --------------------------------------------------

    public static function updatePassword(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $admin = self::auth($c)->currentAdmin();
        if ($admin === null) {
            return self::redirect($response, '/admin/login');
        }

        $data = self::formData($request);
        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            self::flash($c)->error('Your session expired. Please try again.');

            return self::redirect($response, '/admin/account');
        }

        $denied = self::auth($c)->reauthenticatePassword($admin, $data['current_password'] ?? null, self::remoteIp($c, $request));
        if ($denied !== null) {
            self::flash($c)->error($denied);

            return self::redirect($response, '/admin/account');
        }

        $new = (string) ($data['new_password'] ?? '');
        $confirm = (string) ($data['confirm_password'] ?? '');

        if ($new !== $confirm) {
            self::flash($c)->error('The new passwords do not match.');

            return self::redirect($response, '/admin/account');
        }
        if (strlen($new) < self::MIN_PASSWORD_LENGTH) {
            self::flash($c)->error('New password must be at least ' . self::MIN_PASSWORD_LENGTH . ' characters.');

            return self::redirect($response, '/admin/account');
        }

        self::admins($c)->updatePassword($admin['id'], $new);

        self::devices($c)->release($request);

        // Rotate the session id on this privilege change, mirroring login.
        self::session($c)->regenerate();

        self::flash($c)->success('Password updated.');

        return self::redirect($response, '/admin/account');
    }

    // --- Remembered devices -----------------------------------------------

    /** @param array<string, string> $args */
    public static function removeDevice(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        return self::changeDevices($c, $request, $response, static function (int $adminId) use ($c, $request, $args): string {
            $removed = self::remembered($c)->remove((int) $args['id'], $adminId);
            if ($removed !== null && $removed === self::auth($c)->deviceSelector()) {
                self::devices($c)->release($request);
            }

            return 'Device removed.';
        });
    }

    public static function removeAllDevices(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        return self::changeDevices($c, $request, $response, static function (int $adminId) use ($c, $request): string {
            self::remembered($c)->removeAll($adminId);
            self::devices($c)->release($request);

            return 'All devices removed.';
        });
    }

    /** @param callable(int): string $change Gets the admin's id, returns what to say. */
    private static function changeDevices(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        callable $change
    ): ResponseInterface {
        $admin = self::auth($c)->currentAdmin();
        if ($admin === null) {
            return self::redirect($response, '/admin/login');
        }
        if (self::csrf($c)->validate(self::formData($request)['_csrf'] ?? null)) {
            self::flash($c)->success($change($admin['id']));
        } else {
            self::flash($c)->error('Your session expired. Please try again.');
        }

        return self::redirect($response, '/admin/account#devices');
    }

    // --- Rendering --------------------------------------------------------

    /**
     * @param array<string, mixed> $admin
     */
    private static function renderAccount(
        ContainerInterface $c,
        ResponseInterface $response,
        array $admin,
        int $status = 200
    ): ResponseInterface {
        return AdminView::renderPage($c, $response, 'account', [
            'title'            => 'Your account',
            'email'            => (string) $admin['email'],
            'displayName'      => (string) $admin['display_name'],
            'totpEnabled'      => (int) $admin['totp_enabled'] === 1,
            'minPasswordLength' => self::MIN_PASSWORD_LENGTH,
            'devices'          => self::remembered($c)->listFor($admin['id']),
            'thisDevice'       => self::auth($c)->deviceSelector(),
        ], 'account', $status);
    }

    // --- Container accessors & helpers ------------------------------------

    private static function auth(ContainerInterface $c): AuthService
    {
        /** @var AuthService $s */
        $s = $c->get(AuthService::class);

        return $s;
    }

    private static function devices(ContainerInterface $c): DeviceSignIn
    {
        /** @var DeviceSignIn $s */
        $s = $c->get(DeviceSignIn::class);

        return $s;
    }

    private static function remembered(ContainerInterface $c): RememberedDevices
    {
        /** @var RememberedDevices $s */
        $s = $c->get(RememberedDevices::class);

        return $s;
    }

    private static function csrf(ContainerInterface $c): Csrf
    {
        /** @var Csrf $s */
        $s = $c->get(Csrf::class);

        return $s;
    }

    private static function admins(ContainerInterface $c): AdminRepository
    {
        /** @var AdminRepository $s */
        $s = $c->get(AdminRepository::class);

        return $s;
    }

    private static function remoteIp(ContainerInterface $c, ServerRequestInterface $request): string
    {
        /** @var \OpenSendForm\Http\ClientIpResolver $resolver */
        $resolver = $c->get(\OpenSendForm\Http\ClientIpResolver::class);
        $forwardedFor = $request->getHeaderLine('X-Forwarded-For');

        return $resolver->resolve(
            (string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''),
            $forwardedFor === '' ? null : $forwardedFor
        );
    }

    private static function session(ContainerInterface $c): SessionInterface
    {
        /** @var SessionInterface $s */
        $s = $c->get(SessionInterface::class);

        return $s;
    }

    private static function flash(ContainerInterface $c): Flash
    {
        /** @var Flash $f */
        $f = $c->get(Flash::class);

        return $f;
    }

    /**
     * @return array<string, mixed>
     */
    private static function formData(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }

        parse_str((string) $request->getBody(), $data);

        return $data;
    }

    private static function redirect(ResponseInterface $response, string $location): ResponseInterface
    {
        return $response->withHeader('Location', $location)->withStatus(302);
    }
}
