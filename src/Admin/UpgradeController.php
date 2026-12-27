<?php

declare(strict_types=1);

namespace OpenSendForm\Admin;

use OpenSendForm\Auth\AuthService;
use OpenSendForm\Auth\Csrf;
use OpenSendForm\Auth\SessionInterface;
use OpenSendForm\Clock\Clock;
use OpenSendForm\Config;
use OpenSendForm\Privacy\Redact;
use OpenSendForm\Update\UpdateChecker;
use OpenSendForm\Update\UpgradeException;
use OpenSendForm\Update\UpgradePreflight;
use OpenSendForm\Update\Upgrader;
use OpenSendForm\Update\UpgradeState;
use OpenSendForm\Version;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;

/**
 * The Upgrade page (/admin/status/upgrade): upload a release, confirm, watch it being
 * installed, and roll back. The work itself is done by Update\Upgrader.
 *
 * Uploading and rolling back ask for the current password, and a code when 2FA
 * is on. Starting needs no second prompt, but only the session that uploaded the
 * release can start it, and only for a while.
 */
final class UpgradeController
{
    private const SESSION_STAGED_ID = 'upgrade.staged_id';
    private const SESSION_STAGED_AT = 'upgrade.staged_at';
    private const START_WITHIN_SECONDS = 1800;

    /**
     * Where to go when the version may just have changed. The old address, on
     * purpose: before 0.5.0 it is the page itself, since then it redirects there,
     * so it works whichever version answers.
     */
    private const LANDING_URL = '/admin/upgrade/progress';

    private const SESSION_EXPIRED = 'Your session expired. Please try again.';

    /** GET /admin/status/upgrade */
    public static function index(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        try {
            if (self::upgrader($c)->inProgress()) {
                return self::redirect($response, '/admin/status/upgrade/progress');
            }
        } catch (UpgradeException $e) {
            return self::uploadPage($c, $response, $e->getMessage(), 500);
        }
        self::updates($c)->checkIfDue(UpdateChecker::PAGE_MAX_AGE_SECONDS);

        return self::uploadPage($c, $response);
    }

    /** POST /admin/status/upgrade - check and unpack an uploaded release. */
    public static function upload(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $data = self::formData($request);

        // PHP drops the whole form, CSRF token included, when it is over the limit.
        $limit = UpgradePreflight::bytes((string) ini_get('post_max_size'));
        if ($data === [] && $limit > 0 && (int) $request->getHeaderLine('Content-Length') > $limit) {
            return self::uploadPage($c, $response, 'That file is larger than this site accepts. '
                . 'Raise "post_max_size" and "upload_max_filesize" in cPanel under "MultiPHP INI Editor".', 413);
        }
        if (!self::csrfOk($c, $data)) {
            return self::uploadPage($c, $response, self::SESSION_EXPIRED, 400);
        }
        $denied = self::reauthenticate($c, $request, $data);
        if ($denied !== null) {
            return self::uploadPage($c, $response, $denied, self::reauthStatus($denied));
        }
        if (self::preflight($c)->blocked()) {
            return self::uploadPage($c, $response, 'Fix the problems listed below first.', 409);
        }

        $upgrader = self::upgrader($c);
        $path = null;
        try {
            $file = $request->getUploadedFiles()['release'] ?? null;
            if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
                throw new UpgradeException(self::uploadProblem(
                    $file instanceof UploadedFileInterface ? $file->getError() : UPLOAD_ERR_NO_FILE
                ));
            }
            $path = $upgrader->uploadPath();
            $file->moveTo($path);
            $staged = $upgrader->stage($path);
        } catch (UpgradeException $e) {
            return self::uploadPage($c, $response, $e->getMessage(), 422);
        } catch (Throwable $e) {
            error_log('openSendForm upgrade upload: ' . Redact::forLog($e->getMessage()));

            return self::uploadPage($c, $response, 'The file could not be saved. Check the free disk space and try again.', 500);
        } finally {
            if ($path !== null) {
                @unlink($path);
            }
        }

        $session = self::session($c);
        $session->set(self::SESSION_STAGED_ID, $staged['id']);
        $session->set(self::SESSION_STAGED_AT, self::now($c));

        return self::redirect($response, '/admin/status/upgrade/confirm');
    }

    /** GET /admin/status/upgrade/confirm */
    public static function confirm(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $staged = self::ownStaged($c);
        if ($staged === null) {
            return self::redirect($response, '/admin/status/upgrade');
        }

        return AdminView::renderPage($c, $response, 'upgrade_confirm', [
            'title'            => 'Confirm upgrade',
            'staged'           => $staged,
            'notesUrl'         => self::notesUrl($c, $staged['version']),
            'automaticBackup'  => self::upgrader($c)->backsUpDatabase(),
        ], 'status/upgrade');
    }

    /** POST /admin/status/upgrade/start */
    public static function start(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $data = self::formData($request);
        if (!self::csrfOk($c, $data)) {
            self::flash($c)->error(self::SESSION_EXPIRED);

            return self::redirect($response, '/admin/status/upgrade/confirm');
        }
        if (self::ownStaged($c) === null) {
            self::flash($c)->error('Please upload the release again.');

            return self::redirect($response, '/admin/status/upgrade');
        }

        try {
            self::upgrader($c)->start(($data['backup_acknowledged'] ?? null) === '1');
        } catch (UpgradeException $e) {
            self::flash($c)->error($e->getMessage());

            return self::redirect($response, '/admin/status/upgrade/confirm');
        }
        self::session($c)->remove(self::SESSION_STAGED_ID);

        return self::redirect($response, '/admin/status/upgrade/progress');
    }

    /** GET /admin/status/upgrade/progress - the checklist, then the result. */
    public static function progress(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        try {
            $state = self::upgrader($c)->state();
            $rollbackVersion = self::upgrader($c)->rollbackVersion();
            $rollbackExpired = self::upgrader($c)->rollbackExpired();
        } catch (UpgradeException) {
            $state = null;
        }
        if ($state === null) {
            return self::redirect($response, '/admin/status/upgrade');
        }

        return AdminView::renderPage($c, $response, 'upgrade_progress', [
            'title'           => 'Upgrade',
            'state'           => $state,
            'labels'          => UpgradeState::LABELS,
            'nextStep'        => Upgrader::nextStep($state),
            'rollbackVersion' => $rollbackVersion,
            'rollbackExpired' => $rollbackExpired,
        ], 'status/upgrade', 200, ['/assets/upgrade.js']);
    }

    /**
     * POST /admin/status/upgrade/step - run one step. Answers JSON for upgrade.js, or
     * returns to the checklist for the button shown when JavaScript is off.
     */
    public static function step(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $data = self::formData($request);
        $asPage = isset($data['page']);
        if (!self::csrfOk($c, $data)) {
            return $asPage
                ? self::redirect($response, '/admin/status/upgrade/progress')
                : self::json($response, ['ok' => false, 'message' => self::SESSION_EXPIRED], 403);
        }

        $upgrader = self::upgrader($c);
        try {
            $state = $upgrader->step(is_string($data['step'] ?? null) ? $data['step'] : null);
            $answer = ['ok' => true, 'wait' => $upgrader->waiting()];
        } catch (UpgradeException $e) {
            if ($e->getCode() !== Upgrader::BUSY) {
                return $asPage
                    ? self::redirect($response, '/admin/status/upgrade')
                    : self::json($response, ['ok' => false, 'message' => $e->getMessage()], 409);
            }
            $state = $upgrader->state();
            $answer = ['ok' => true, 'wait' => true];
        }

        return $asPage
            ? self::redirect($response, self::LANDING_URL)
            : self::json($response, $answer + [
                'status' => $state['status'] ?? null,
                'steps'  => $state['steps'] ?? [],
                'next'   => $state === null ? null : Upgrader::nextStep($state),
            ]);
    }

    /** GET /admin/status/upgrade/rollback */
    public static function rollbackConfirm(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        return self::rollbackPage($c, $response);
    }

    /** POST /admin/status/upgrade/rollback */
    public static function rollback(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $data = self::formData($request);
        if (!self::csrfOk($c, $data)) {
            return self::rollbackPage($c, $response, self::SESSION_EXPIRED, 400);
        }
        $denied = self::reauthenticate($c, $request, $data);
        if ($denied !== null) {
            return self::rollbackPage($c, $response, $denied, self::reauthStatus($denied));
        }

        try {
            self::upgrader($c)->rollBack();
        } catch (UpgradeException $e) {
            self::flash($c)->error($e->getMessage());

            return self::redirect($response, '/admin/status/upgrade');
        }

        return self::redirect($response, self::LANDING_URL);
    }

    // --- Pages ------------------------------------------------------------

    private static function uploadPage(
        ContainerInterface $c,
        ResponseInterface $response,
        string $error = '',
        int $status = 200
    ): ResponseInterface {
        $preflight = self::preflight($c);
        try {
            $rollbackVersion = self::upgrader($c)->rollbackVersion();
            $rollbackExpired = self::upgrader($c)->rollbackExpired();
        } catch (UpgradeException) {
            $rollbackVersion = null;
            $rollbackExpired = false;
        }

        return AdminView::renderPage($c, $response, 'upgrade', [
            'title'           => 'Upgrade',
            'error'           => $error,
            'installed'       => Version::STRING,
            'checks'          => $preflight->checks(),
            'blocked'         => $preflight->blocked(),
            'totpEnabled'     => self::totpEnabled($c),
            'updates'         => self::updates($c)->state() + ['current' => self::updates($c)->isCurrent()],
            'releasesUrl'     => 'https://github.com/' . self::config($c)->updateRepo() . '/releases',
            'rollbackVersion' => $rollbackVersion,
            'rollbackExpired' => $rollbackExpired,
            'rollbackNeedsCopy' => $rollbackVersion !== null && self::upgrader($c)->rollbackRestoresDatabase(),
        ], 'status/upgrade', $status);
    }

    private static function rollbackPage(
        ContainerInterface $c,
        ResponseInterface $response,
        string $error = '',
        int $status = 200
    ): ResponseInterface {
        try {
            $version = self::upgrader($c)->rollbackVersion();
        } catch (UpgradeException) {
            $version = null;
        }
        if ($version === null || self::upgrader($c)->rollbackExpired()) {
            return self::redirect($response, '/admin/status/upgrade'); // which says why
        }

        return AdminView::renderPage($c, $response, 'upgrade_rollback', [
            'title'            => 'Roll back',
            'error'            => $error,
            'installed'        => Version::STRING,
            'version'          => $version,
            'restoresDatabase' => self::upgrader($c)->rollbackRestoresDatabase(),
            'upgradedAt'       => gmdate('Y-m-d H:i', (int) (self::upgrader($c)->state()['created_at'] ?? 0)),
            'automaticBackup'  => self::upgrader($c)->backsUpDatabase(),
            'totpEnabled'      => self::totpEnabled($c),
        ], 'status/upgrade', $status);
    }

    // --- Helpers ----------------------------------------------------------

    /**
     * Ask again who this is. Returns the reason to refuse, or null when proven.
     *
     * @param array<string, mixed> $data
     */
    private static function reauthenticate(ContainerInterface $c, ServerRequestInterface $request, array $data): ?string
    {
        /** @var AuthService $auth */
        $auth = $c->get(AuthService::class);
        $admin = $auth->currentAdmin();

        return $admin === null
            ? self::SESSION_EXPIRED
            : $auth->reauthenticate(
                $admin,
                $data['current_password'] ?? null,
                $data['code'] ?? null,
                self::remoteIp($c, $request)
            );
    }

    /**
     * HTTP status for a reauthenticate() refusal: 429 for a shared-lockout
     * message (matching login/TOTP's own rate-limited response), 401 otherwise.
     */
    private static function reauthStatus(string $denied): int
    {
        return $denied === AuthService::RATE_LIMITED_MESSAGE ? 429 : 401;
    }

    /**
     * Same resolution as the login/TOTP pages, so a bucket key for a given
     * client matches whichever page it came from.
     */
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

    /**
     * The staged release, when this session uploaded it recently.
     *
     * @return array{id:string, version:string, from:string, pending_migrations:int}|null
     */
    private static function ownStaged(ContainerInterface $c): ?array
    {
        $session = self::session($c);
        $staged = self::upgrader($c)->staged();
        $age = self::now($c) - (int) $session->get(self::SESSION_STAGED_AT, 0);

        return $staged !== null && $staged['id'] === $session->get(self::SESSION_STAGED_ID)
            && $age >= 0 && $age <= self::START_WITHIN_SECONDS ? $staged : null;
    }

    private static function uploadProblem(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_NO_FILE => 'Choose the release zip first.',
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'That file is larger than this site accepts. '
                . 'Raise "upload_max_filesize" in cPanel under "MultiPHP INI Editor", or check that you chose the release zip.',
            UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Please try again.',
            default => 'The server could not save the upload. Check the free disk space, or ask your host.',
        };
    }

    private static function notesUrl(ContainerInterface $c, string $version): string
    {
        return 'https://github.com/' . self::config($c)->updateRepo() . '/releases/tag/v' . $version;
    }

    private static function totpEnabled(ContainerInterface $c): bool
    {
        /** @var AuthService $auth */
        $auth = $c->get(AuthService::class);

        return (int) ($auth->currentAdmin()['totp_enabled'] ?? 0) === 1;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function csrfOk(ContainerInterface $c, array $data): bool
    {
        /** @var Csrf $csrf */
        $csrf = $c->get(Csrf::class);
        $token = $data[Csrf::FIELD] ?? null;

        return $csrf->validate(is_string($token) ? $token : null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function formData(ServerRequestInterface $request): array
    {
        $data = $request->getParsedBody();

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(ResponseInterface $response, array $data, int $status = 200): ResponseInterface
    {
        $response->getBody()->write((string) json_encode($data));

        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }

    private static function redirect(ResponseInterface $response, string $location): ResponseInterface
    {
        return $response->withHeader('Location', $location)->withStatus(302);
    }

    private static function now(ContainerInterface $c): int
    {
        /** @var Clock $clock */
        $clock = $c->get(Clock::class);

        return $clock->now();
    }

    private static function upgrader(ContainerInterface $c): Upgrader
    {
        /** @var Upgrader $s */
        $s = $c->get(Upgrader::class);

        return $s;
    }

    private static function updates(ContainerInterface $c): UpdateChecker
    {
        /** @var UpdateChecker $s */
        $s = $c->get(UpdateChecker::class);

        return $s;
    }

    private static function preflight(ContainerInterface $c): UpgradePreflight
    {
        /** @var UpgradePreflight $s */
        $s = $c->get(UpgradePreflight::class);

        return $s;
    }

    private static function config(ContainerInterface $c): Config
    {
        /** @var Config $s */
        $s = $c->get(Config::class);

        return $s;
    }

    private static function session(ContainerInterface $c): SessionInterface
    {
        /** @var SessionInterface $s */
        $s = $c->get(SessionInterface::class);

        return $s;
    }

    private static function flash(ContainerInterface $c): Flash
    {
        /** @var Flash $s */
        $s = $c->get(Flash::class);

        return $s;
    }
}
