<?php

declare(strict_types=1);

namespace OpenSendForm\Admin;

use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\AuthService;
use OpenSendForm\Auth\Csrf;
use OpenSendForm\Auth\DeviceSignIn;
use OpenSendForm\Auth\LoginOutcome;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Auth\SessionInterface;
use OpenSendForm\Auth\Totp;
use OpenSendForm\Auth\TotpCheck;
use OpenSendForm\Auth\TotpOutcome;
use OpenSendForm\Auth\TotpVerifier;
use OpenSendForm\Config;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Server-rendered admin handlers.
 *
 * Handlers pull their collaborators from the container captured at route
 * registration, mirroring the public Routes class. Responses are plain HTML
 * rendered from templates/admin/; security headers are added by the group's
 * SecurityHeadersMiddleware, and protected routes by AuthMiddleware.
 */
final class AdminController
{
    /** Session key holding an in-progress TOTP enrolment secret. */
    private const SESSION_SETUP_SECRET = 'auth.totp_setup_secret';

    /** Session flag: the per-session dismissal of the 2FA enrolment nudge. */
    private const SESSION_NUDGE_DISMISSED = 'admin.nudge_dismissed';

    /** Session flag: the per-session dismissal of the email-setup nudge. */
    private const SESSION_MAIL_NUDGE_DISMISSED = 'admin.mail_nudge_dismissed';

    /** Session flag: "keep me signed in" was ticked with the password; the code step goes on with it. */
    private const SESSION_REMEMBER = 'auth.pending_remember';

    // --- Login ------------------------------------------------------------

    /**
     * GET /admin/login — render the sign-in form (or bounce to the dashboard
     * when already authenticated).
     */
    public static function loginForm(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        if (self::auth($c)->currentAdmin() !== null || self::devices($c)->resume($request)) {
            return self::redirect($response, '/admin');
        }

        return self::render($c, $response, 'login', [
            'title' => 'Sign in',
            'csrf'  => self::csrf($c)->token(),
            'email' => '',
            'error' => '',
        ]);
    }

    /**
     * POST /admin/login — verify credentials and route to TOTP or dashboard.
     */
    public static function login(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $data = self::formData($request);
        $remember = isset($data['remember']);

        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            return self::render($c, $response, 'login', [
                'remember' => $remember,
                'title' => 'Sign in',
                'csrf'  => self::csrf($c)->token(),
                'email' => (string) ($data['email'] ?? ''),
                'error' => 'Your session expired. Please try again.',
            ], 400);
        }

        $email = (string) ($data['email'] ?? '');
        $password = (string) ($data['password'] ?? '');
        $ip = self::remoteIp($c, $request);

        $outcome = self::auth($c)->attemptLogin($email, $password, $ip);

        switch ($outcome) {
            case LoginOutcome::Success:
                self::devices($c)->afterLogin($request, $remember);

                return self::redirect($response, '/admin');
            case LoginOutcome::NeedsTotp:
                self::session($c)->set(self::SESSION_REMEMBER, $remember);

                return self::redirect($response, '/admin/totp');
            case LoginOutcome::RateLimited:
                return self::render($c, $response, 'login', [
                    'remember' => $remember,
                    'title' => 'Sign in',
                    'csrf'  => self::csrf($c)->token(),
                    'email' => $email,
                    'error' => 'Too many attempts. Please try again later.',
                ], 429);
            case LoginOutcome::Invalid:
            default:
                // Same message whether the email is unknown or the password
                // is wrong — no user enumeration.
                return self::render($c, $response, 'login', [
                    'remember' => $remember,
                    'title' => 'Sign in',
                    'csrf'  => self::csrf($c)->token(),
                    'email' => $email,
                    'error' => 'Invalid email or password.',
                ], 401);
        }
    }

    // --- TOTP second factor ----------------------------------------------

    /**
     * GET /admin/totp — code entry (only when a password step is pending).
     */
    public static function totpForm(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $auth = self::auth($c);
        if ($auth->currentAdmin() !== null) {
            return self::redirect($response, '/admin');
        }
        if ($auth->pendingTotpAdminId() === null) {
            return self::redirect($response, '/admin/login');
        }

        return self::render($c, $response, 'totp', [
            'title' => 'Two-factor authentication',
            'csrf'  => self::csrf($c)->token(),
            'error' => '',
            'remember' => self::session($c)->get(self::SESSION_REMEMBER) === true,
        ]);
    }

    /**
     * POST /admin/totp — verify a TOTP or recovery code.
     */
    public static function totp(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $auth = self::auth($c);
        $data = self::formData($request);

        $remember = isset($data['remember']);
        if ($auth->pendingTotpAdminId() === null) {
            return self::redirect($response, '/admin/login');
        }

        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            return self::render($c, $response, 'totp', [
                'remember' => $remember,
                'title' => 'Two-factor authentication',
                'csrf'  => self::csrf($c)->token(),
                'error' => 'Your session expired. Please try again.',
            ], 400);
        }

        $outcome = $auth->verifyTotp((string) ($data['code'] ?? ''), self::remoteIp($c, $request));

        switch ($outcome) {
            case TotpOutcome::Success:
                self::session($c)->remove(self::SESSION_REMEMBER);
                self::devices($c)->afterLogin($request, $remember);

                return self::redirect($response, '/admin');
            case TotpOutcome::RateLimited:
                return self::render($c, $response, 'totp', [
                    'remember' => $remember,
                    'title' => 'Two-factor authentication',
                    'csrf'  => self::csrf($c)->token(),
                    'error' => 'Too many attempts. Please try again later.',
                ], 429);
            case TotpOutcome::AlreadyUsed:
                return self::render($c, $response, 'totp', [
                    'remember' => $remember,
                    'title' => 'Two-factor authentication',
                    'csrf'  => self::csrf($c)->token(),
                    'error' => TotpCheck::AlreadyUsed->message(),
                ], 401);
            case TotpOutcome::Invalid:
            default:
                return self::render($c, $response, 'totp', [
                    'remember' => $remember,
                    'title' => 'Two-factor authentication',
                    'csrf'  => self::csrf($c)->token(),
                    'error' => TotpCheck::Incorrect->message(),
                ], 401);
        }
    }

    // --- Logout -----------------------------------------------------------

    /**
     * POST /admin/logout — destroy the session and remove this remembered device.
     */
    public static function logout(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $data = self::formData($request);

        // A forged logout is low-impact, but still require the token; on a
        // bad token do nothing and return to the dashboard. Without a session there
        // is no token, and a remembered device must be able to log out all the same;
        // its cookie is only sent with requests from this site.
        if (self::auth($c)->currentAdmin() !== null && !self::csrf($c)->validate($data['_csrf'] ?? null)) {
            return self::redirect($response, '/admin');
        }

        self::devices($c)->logout($request);

        return self::redirect($response, '/admin/login');
    }

    // --- Dashboard --------------------------------------------------------

    /**
     * GET /admin — dashboard: at-a-glance counts plus the most recent
     * failed/dead submissions (metadata only), each linking through to the
     * filtered submissions view.
     */
    public static function dashboard(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $admin = self::auth($c)->currentAdmin();
        // AuthMiddleware guarantees a logged-in admin; guard defensively.
        if ($admin === null) {
            return self::redirect($response, '/admin/login');
        }

        /** @var \OpenSendForm\Form\FormRepository $forms */
        $forms = $c->get(\OpenSendForm\Form\FormRepository::class);
        /** @var \OpenSendForm\Submission\SubmissionRepository $submissions */
        $submissions = $c->get(\OpenSendForm\Submission\SubmissionRepository::class);

        $todayStart = gmdate('Y-m-d', self::clockNow($c)) . ' 00:00:00';

        $totpEnabled = (int) $admin['totp_enabled'] === 1;
        $nudgeDismissed = self::session($c)->get(self::SESSION_NUDGE_DISMISSED) === true;

        $mailEnabled = self::config($c)->mailEnabled();
        $mailNudgeDismissed = self::session($c)->get(self::SESSION_MAIL_NUDGE_DISMISSED) === true;

        // Cheap schema-staleness check: a directory listing plus one SELECT, no
        // schema changes. Never auto-migrates — just tells the admin to run
        // `bin/osf migrate` when code shipped a migration this database hasn't
        // seen yet (the only way to apply one on an already-installed instance).
        $db = $c->get(\OpenSendForm\Storage\Database::class);
        $paths = $c->get(\OpenSendForm\Install\Paths::class);
        $pendingMigrations = (new \OpenSendForm\Storage\MigrationRunner($db, $paths->migrationsPath))->pendingCount();

        // The dashboard must render even mid-upgrade so the "run bin/osf migrate"
        // banner is visible. A stale schema may lack columns/tables this code
        // reads (e.g. submissions.is_synthetic and monitor_checks from migration
        // 010), so the schema-dependent queries run ONLY when the schema is
        // current; while a migration is pending the counts default to zero and
        // the banner does the talking. Once migrated, the real figures return.
        $schemaCurrent = $pendingMigrations === 0;

        // A dashboard visit also starts the hourly sweep, because not every site has
        // cron. A problem with it must not hide the dashboard.
        $deliveryWarnings = [];
        if ($schemaCurrent) {
            try {
                $c->get(\OpenSendForm\Privacy\Sweep::class)->runIfDue(compact: true);
            } catch (\Throwable) {
                // The next visit or cron job tries again.
            }
            $deliveryWarnings = self::deliveryWarnings($forms->listForms(), $submissions, self::clockNow($c));
        }

        // Synthetic-monitoring banner: forms whose LATEST check failed. Shown
        // until a later passing check clears them (state lives in monitor_checks).
        $monitorRepo = new \OpenSendForm\Monitor\MonitorRepository($db);
        $monitorFailures = $schemaCurrent ? $monitorRepo->failingForms() : [];

        // Active forms whose Turnstile set-up cannot work, with the reason.
        $turnstileFaults = [];
        if ($schemaCurrent) {
            $faults = $c->get(\OpenSendForm\Turnstile\TurnstileFaults::class);
            foreach ($forms->listForms() as $form) {
                $fault = (int) $form['is_active'] === 1 && \OpenSendForm\Turnstile\TurnstileKeys::on($form)
                    ? $faults->current((int) $form['id'])?->fault() : null;
                if ($fault !== null) {
                    $turnstileFaults[] = ['id' => (int) $form['id'], 'name' => (string) $form['name'], 'fault' => $fault];
                }
            }
        }

        // Scheduled-tasks reminder: shown while the installer choice is still
        // "later" AND no monitor run has been observed yet. A recorded monitor
        // check is evidence the cron is actually running, so it self-clears; the
        // admin can also clear it by marking the tasks done on the Email settings page.
        $monitorHasRun = $schemaCurrent && $monitorRepo->hasAnyCheck();
        $showCronBanner = self::config($c)->cronSetup() === 'later' && !$monitorHasRun;

        return AdminView::renderPage($c, $response, 'dashboard', [
            'title'        => 'Dashboard',
            'totpEnabled'  => $totpEnabled,
            'monitorFailures' => $monitorFailures,
            'deliveryWarnings' => $deliveryWarnings,
            'sendingOff'   => !$mailEnabled || trim(self::config($c)->smtpHost()) === '',
            'mbstringMissing' => !(new \OpenSendForm\Install\SystemProbe())->hasExtension('mbstring'),
            'turnstileFaults' => $turnstileFaults,
            // Nudge shows only when 2FA is off and the admin has not dismissed
            'showNudge'    => !$totpEnabled && !$nudgeDismissed,
            // Mirror the 2FA nudge for email: shown while sending is off and the
            // admin has not dismissed it this session.
            'showMailNudge' => !$mailEnabled && !$mailNudgeDismissed,
            'showCronBanner' => $showCronBanner,
            'pendingMigrations' => $pendingMigrations,
            // Reads the cached answer only; a page view never contacts GitHub.
            'updateNotice' => $c->get(\OpenSendForm\Update\UpdateChecker::class)->notice(),
            'activeForms'  => $forms->countActive(),
            'todayCount'   => $schemaCurrent ? $submissions->countSince($todayStart) : 0,
            'failedCount'  => $schemaCurrent ? $submissions->countByStatus('failed') : 0,
            'deadCount'    => $schemaCurrent ? $submissions->countByStatus('dead') : 0,
            'recent'       => $schemaCurrent ? $submissions->recentByStatuses(['failed', 'dead'], 10) : [],
        ], 'dashboard');
    }

    /**
     * What the monitor also mails about undelivered messages: a broken mail server
     * cannot send that mail. Deleted ones are named for a week.
     *
     * @param array<int, array<string, mixed>> $forms
     *
     * @return list<array{name: string, waiting: int, first: ?string, soon: bool, deleted: int}>
     */
    private static function deliveryWarnings(
        array $forms,
        \OpenSendForm\Submission\SubmissionRepository $submissions,
        int $now
    ): array {
        $soon = gmdate('Y-m-d H:i:s', $now + \OpenSendForm\Monitor\MonitorService::EXPIRY_WARNING_SECONDS);
        $warnings = [];
        foreach ($forms as $form) {
            $waiting = $submissions->waiting((int) $form['id']);
            $deleted = $submissions->deletedUndelivered((int) $form['id'], gmdate('Y-m-d H:i:s', $now - 7 * 86400));
            if ($waiting['count'] > 0 || $deleted['count'] > 0) {
                $warnings[] = [
                    'name'    => (string) $form['name'],
                    'waiting' => $waiting['count'],
                    'first'   => $waiting['first'],
                    'soon'    => $waiting['first'] !== null && $waiting['first'] <= $soon,
                    'deleted' => $deleted['count'],
                ];
            }
        }

        return $warnings;
    }

    /**
     * POST /admin/nudge/dismiss — dismiss the 2FA enrolment nudge for the rest
     * of this session. A no-op with a bad CSRF token; either way returns to the
     * dashboard.
     */
    public static function dismissNudge(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $data = self::formData($request);
        if (self::csrf($c)->validate($data['_csrf'] ?? null)) {
            self::session($c)->set(self::SESSION_NUDGE_DISMISSED, true);
        }

        return self::redirect($response, '/admin');
    }

    /**
     * POST /admin/nudge/mail/dismiss — dismiss the email-setup nudge for the
     * rest of this session (mirrors dismissNudge). A no-op on a bad CSRF token;
     * either way returns to the dashboard.
     */
    public static function dismissMailNudge(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $data = self::formData($request);
        if (self::csrf($c)->validate($data['_csrf'] ?? null)) {
            self::session($c)->set(self::SESSION_MAIL_NUDGE_DISMISSED, true);
        }

        return self::redirect($response, '/admin');
    }

    /**
     * POST /admin/update/dismiss — hide the "new version" banner for the version
     * it named. Unlike the nudges this is remembered across sessions; the next
     * release brings the banner back.
     */
    public static function dismissUpdate(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $data = self::formData($request);
        if (self::csrf($c)->validate($data['_csrf'] ?? null)) {
            /** @var \OpenSendForm\Update\UpdateChecker $updates */
            $updates = $c->get(\OpenSendForm\Update\UpdateChecker::class);
            $updates->dismiss((string) ($data['version'] ?? ''));
        }

        return self::redirect($response, '/admin');
    }

    // --- TOTP enrolment ---------------------------------------------------

    /**
     * GET /admin/totp/setup — enrolment (when TOTP is off) or recovery-code
     * regeneration (when it is already on).
     */
    public static function totpSetupForm(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $admin = self::auth($c)->currentAdmin();
        if ($admin === null) {
            return self::redirect($response, '/admin/login');
        }

        if ((int) $admin['totp_enabled'] === 1) {
            return self::renderTotpManage($c, $response, $admin);
        }

        $secret = self::currentOrNewSetupSecret($c);

        return self::renderTotpSetup($c, $response, self::enrolmentVars($c, $admin, $secret));
    }

    /**
     * POST /admin/totp/setup — confirm and enable TOTP, then show the newly
     * generated recovery codes once.
     */
    public static function totpSetup(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $admin = self::auth($c)->currentAdmin();
        if ($admin === null) {
            return self::redirect($response, '/admin/login');
        }
        if ((int) $admin['totp_enabled'] === 1) {
            // Most likely the form was sent twice, and the page with the codes lost.
            self::flash($c)->info('Two-factor authentication is already on.');

            return self::redirect($response, '/admin/totp/setup');
        }

        $data = self::formData($request);
        $session = self::session($c);
        $secret = $session->get(self::SESSION_SETUP_SECRET);
        if (!is_string($secret) || $secret === '') {
            return self::redirect($response, '/admin/totp/setup');
        }

        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            return self::renderTotpSetup($c, $response, self::enrolmentVars(
                $c,
                $admin,
                $secret,
                'Your session expired. Please try again.'
            ), 400);
        }

        /** @var TotpVerifier $verifier */
        $verifier = $c->get(TotpVerifier::class);
        $check = $verifier->verify($admin, (string) ($data['code'] ?? ''), $secret);
        if ($check !== TotpCheck::Accepted) {
            return self::renderTotpSetup($c, $response, self::enrolmentVars(
                $c,
                $admin,
                $secret,
                $check->message()
            ), 401);
        }

        $admins = self::admins($c);
        $admins->setTotp($admin['id'], $secret);
        $admins->enableTotp($admin['id']);
        self::devices($c)->release($request);
        $session->remove(self::SESSION_SETUP_SECRET);

        return self::issueRecoveryCodes($c, $response, $admin['id']);
    }

    /**
     * POST /admin/totp/recovery-codes/regenerate — replace recovery codes,
     * gated on the current password and a TOTP code.
     */
    public static function regenerateRecoveryCodes(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $admin = self::auth($c)->currentAdmin();
        if ($admin === null) {
            return self::redirect($response, '/admin/login');
        }
        if ((int) $admin['totp_enabled'] !== 1 || $admin['totp_secret'] === null) {
            return self::redirect($response, '/admin/totp/setup');
        }

        $data = self::formData($request);

        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            return self::renderTotpManage($c, $response, $admin, [
                'error' => 'Your session expired. Please try again.',
            ], 400);
        }

        $denied = self::auth($c)->reauthenticate(
            $admin,
            $data['current_password'] ?? null,
            $data['code'] ?? null,
            self::remoteIp($c, $request)
        );
        if ($denied !== null) {
            return self::renderTotpManage($c, $response, $admin, ['error' => $denied], self::reauthStatus($denied));
        }

        return self::issueRecoveryCodes($c, $response, $admin['id']);
    }

    /**
     * POST /admin/totp/disable — turn two-factor authentication off.
     *
     * A sensitive change, so it is doubly re-authenticated: the CURRENT
     * password AND a CURRENT TOTP code are both required. On success the TOTP
     * secret, the enabled flag and the recovery codes are all cleared, and the
     * dashboard nudge is un-dismissed so the enrolment prompt returns.
     */
    public static function disableTotp(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $admin = self::auth($c)->currentAdmin();
        if ($admin === null) {
            return self::redirect($response, '/admin/login');
        }
        if ((int) $admin['totp_enabled'] !== 1 || $admin['totp_secret'] === null) {
            return self::redirect($response, '/admin/totp/setup');
        }

        $data = self::formData($request);

        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            return self::renderTotpManage($c, $response, $admin, [
                'disableError' => 'Your session expired. Please try again.',
            ], 400);
        }

        $denied = self::auth($c)->reauthenticate(
            $admin,
            $data['current_password'] ?? null,
            $data['code'] ?? null,
            self::remoteIp($c, $request)
        );
        if ($denied !== null) {
            return self::renderTotpManage($c, $response, $admin, ['disableError' => $denied], self::reauthStatus($denied));
        }

        self::admins($c)->disableTotp($admin['id']);
        self::devices($c)->release($request);
        // Re-arm the dashboard nudge: 2FA is off again, so prompt for it.
        self::session($c)->remove(self::SESSION_NUDGE_DISMISSED);
        self::flash($c)->success('Two-factor authentication has been disabled.');

        return self::redirect($response, '/admin/totp/setup');
    }

    // --- Shared helpers ---------------------------------------------------

    /**
     * HTTP status for a reauthenticate() refusal: 429 for a shared-lockout
     * message (matching login/TOTP's own rate-limited response), 401 otherwise.
     */
    private static function reauthStatus(string $denied): int
    {
        return $denied === AuthService::RATE_LIMITED_MESSAGE ? 429 : 401;
    }

    /**
     * Generate, persist and display a fresh set of recovery codes.
     */
    private static function issueRecoveryCodes(
        ContainerInterface $c,
        ResponseInterface $response,
        int $adminId
    ): ResponseInterface {
        /** @var RecoveryCodes $recovery */
        $recovery = $c->get(RecoveryCodes::class);
        $batch = $recovery->generate();
        self::admins($c)->setRecoveryCodes($adminId, $batch['hashes']);

        return AdminView::renderPage($c, $response, 'recovery_codes', [
            'title' => 'Your recovery codes',
            'codes' => $batch['plain'],
        ], '');
    }

    /**
     * Template vars for the enrolment view.
     *
     * @param array<string, mixed> $admin
     * @return array<string, mixed>
     */
    private static function enrolmentVars(
        ContainerInterface $c,
        array $admin,
        string $secret,
        string $error = ''
    ): array {
        $totp = self::totpService($c);
        $issuer = self::config($c)->mailFromName();

        return [
            'title'      => 'Two-factor authentication',
            'csrf'       => self::csrf($c)->token(),
            'enabled'    => false,
            'error'      => $error,
            'otpauthUri' => $totp->otpauthUri($issuer, (string) $admin['email'], $secret),
            'manualKey'  => $secret,
        ];
    }

    /**
     * Reuse the in-progress enrolment secret if present, else mint one and
     * stash it in the session so GET and POST agree on the same key.
     */
    private static function currentOrNewSetupSecret(ContainerInterface $c): string
    {
        $session = self::session($c);
        $secret = $session->get(self::SESSION_SETUP_SECRET);
        if (is_string($secret) && $secret !== '') {
            return $secret;
        }

        $secret = self::totpService($c)->generateSecret();
        $session->set(self::SESSION_SETUP_SECRET, $secret);

        return $secret;
    }

    /**
     * The same screen while two-factor authentication is on: recovery codes and
     * turning it off.
     *
     * @param array<string, mixed>  $admin
     * @param array<string, string> $errors 'error' (recovery codes) or 'disableError'.
     */
    private static function renderTotpManage(
        ContainerInterface $c,
        ResponseInterface $response,
        array $admin,
        array $errors = [],
        int $status = 200
    ): ResponseInterface {
        return self::renderTotpSetup($c, $response, $errors + [
            'title'          => 'Two-factor authentication',
            'enabled'        => true,
            'error'          => '',
            'disableError'   => '',
            'remainingCodes' => self::admins($c)->remainingRecoveryCodes($admin),
        ], $status);
    }

    /**
     * Render the TOTP setup view with the authenticated chrome, loading the
     * vendored QR generator so the enrolment QR can be drawn client-side.
     *
     * @param array<string, mixed> $vars
     */
    private static function renderTotpSetup(
        ContainerInterface $c,
        ResponseInterface $response,
        array $vars,
        int $status = 200
    ): ResponseInterface {
        return AdminView::renderPage(
            $c,
            $response,
            'totp_setup',
            $vars,
            '',
            $status,
            ['/assets/vendor/qrcode.js']
        );
    }

    private static function render(
        ContainerInterface $c,
        ResponseInterface $response,
        string $view,
        array $vars,
        int $status = 200
    ): ResponseInterface {
        /** @var TemplateRenderer $renderer */
        $renderer = $c->get(TemplateRenderer::class);
        $response->getBody()->write($renderer->render($view, $vars));

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withStatus($status);
    }

    private static function redirect(ResponseInterface $response, string $location): ResponseInterface
    {
        return $response->withHeader('Location', $location)->withStatus(302);
    }

    /**
     * Parsed form fields: prefer the PSR-7 parsed body (tests set it directly)
     * and fall back to parsing a urlencoded raw body (production, where no
     * body-parsing middleware runs so the public pipeline can read raw).
     *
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

    private static function csrf(ContainerInterface $c): Csrf
    {
        /** @var Csrf $s */
        $s = $c->get(Csrf::class);

        return $s;
    }

    private static function session(ContainerInterface $c): SessionInterface
    {
        /** @var SessionInterface $s */
        $s = $c->get(SessionInterface::class);

        return $s;
    }

    private static function admins(ContainerInterface $c): AdminRepository
    {
        /** @var AdminRepository $s */
        $s = $c->get(AdminRepository::class);

        return $s;
    }

    private static function totpService(ContainerInterface $c): Totp
    {
        /** @var Totp $s */
        $s = $c->get(Totp::class);

        return $s;
    }

    private static function flash(ContainerInterface $c): Flash
    {
        /** @var Flash $f */
        $f = $c->get(Flash::class);

        return $f;
    }

    private static function config(ContainerInterface $c): Config
    {
        /** @var Config $s */
        $s = $c->get(Config::class);

        return $s;
    }

    private static function clockNow(ContainerInterface $c): int
    {
        /** @var \OpenSendForm\Clock\Clock $clock */
        $clock = $c->get(\OpenSendForm\Clock\Clock::class);

        return $clock->now();
    }
}
