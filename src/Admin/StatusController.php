<?php

declare(strict_types=1);

namespace OpenSendForm\Admin;

use OpenSendForm\Auth\AuthService;
use OpenSendForm\Auth\Csrf;
use OpenSendForm\Clock\Clock;
use OpenSendForm\Config;
use OpenSendForm\Install\Paths;
use OpenSendForm\Install\Requirements;
use OpenSendForm\Install\SystemProbe;
use OpenSendForm\Mail\DeliverabilityChecker;
use OpenSendForm\Monitor\MonitorRepository;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Update\UpdateChecker;
use OpenSendForm\Version;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The Status section: a live, uncached operational readout for the viewing
 * operator, one page per subject (/admin/status/{slug}, listed in SubNav). Each
 * view probes only what its own page shows. The Upgrade page in the same
 * section belongs to UpgradeController.
 *
 * Viewing is read-only: it probes and shapes, and writes nothing, except that the
 * Updates page first asks GitHub for the latest release when the last answer is
 * more than a few minutes old. "Check now" asks at once.
 */
final class StatusController
{
    /** GET /admin/status/{slug} */
    public static function show(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $slug
    ): ResponseInterface {
        $admin = self::auth($c)->currentAdmin();
        if ($admin === null) {
            return self::redirect($response, '/admin/login');
        }

        /** @var Database $db */
        $db = $c->get(Database::class);
        /** @var Config $config */
        $config = $c->get(Config::class);
        /** @var Clock $clock */
        $clock = $c->get(Clock::class);
        /** @var Paths $paths */
        $paths = $c->get(Paths::class);
        /** @var DeliverabilityChecker $checker */
        $checker = $c->get(DeliverabilityChecker::class);

        $report = new StatusReport(
            new Requirements(new SystemProbe($request), $paths),
            $db,
            new MigrationRunner($db, $paths->migrationsPath),
            new MonitorRepository($db),
            $config,
            $clock,
            $checker,
            $admin,
            self::appDirs($paths),
            new \OpenSendForm\Form\FormRepository($db),
            new \OpenSendForm\Submission\SubmissionRepository($db),
            self::selectorFrom($request->getQueryParams())
        );

        if ($slug === 'updates') {
            self::updates($c)->checkIfDue(UpdateChecker::PAGE_MAX_AGE_SECONDS);
        }

        $vars = match ($slug) {
            'environment'     => ['env' => $report->environment()],
            'security'        => ['sec' => $report->security()],
            'mail'            => self::mailVars($report->mail()),
            'database'        => ['ops' => $report->database()],
            'updates'         => ['updates' => self::updates($c)->state() + [
                'enabled'   => self::updates($c)->enabled(),
                'available' => self::updates($c)->updateAvailable(),
                'current'   => self::updates($c)->isCurrent(),
                'installed' => Version::STRING,
            ]],
            'monitoring'      => ['mon' => $report->monitoring()],
            'scheduled-tasks' => ['cron' => $report->cronSetup()],
        };

        return AdminView::renderPage(
            $c,
            $response,
            'status_' . $slug,
            ['title' => SubNav::SECTIONS['status']['pages'][$slug]['label']] + $vars,
            'status/' . $slug
        );
    }

    /**
     * @param array{configured: bool, sending: bool, selector: string, report: array<string, mixed>} $mail
     *
     * @return array<string, mixed>
     */
    private static function mailVars(array $mail): array
    {
        return ['mail' => $mail, 'report' => $mail['report'], 'selector' => $mail['selector']];
    }

    /**
     * POST /admin/status/updates/check — the "Check now" button.
     */
    public static function checkForUpdate(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        /** @var Csrf $csrf */
        $csrf = $c->get(Csrf::class);
        /** @var Flash $flash */
        $flash = $c->get(Flash::class);
        $data = $request->getParsedBody();
        $token = is_array($data) ? ($data['_csrf'] ?? null) : null;

        if (!$csrf->validate(is_string($token) ? $token : null)) {
            $flash->error('Your session expired. Please try again.');

            return self::redirect($response, SubNav::url('status', 'updates'));
        }

        $updates = self::updates($c);
        if (!$updates->enabled()) {
            $flash->error('Update checks are turned off (UPDATE_CHECK_ENABLED).');
        } elseif (!$updates->check()) {
            $flash->error('Could not check for updates: the var folder is not writable.');
        } elseif ($updates->state()['last_error'] !== null) {
            $flash->error('Could not check for updates. See "Last error" below.');
        } elseif ($updates->updateAvailable()) {
            $flash->success('openSendForm ' . $updates->state()['latest_version'] . ' is available.');
        } else {
            $flash->success('No newer release found.');
        }

        return self::redirect($response, SubNav::url('status', 'updates'));
    }

    private static function updates(ContainerInterface $c): UpdateChecker
    {
        /** @var UpdateChecker $s */
        $s = $c->get(UpdateChecker::class);

        return $s;
    }

    /**
     * The directories to tamper-check for world-writability: the shipped code
     * trees plus the writable runtime dirs. The code root is derived from this
     * file's location so it is correct both in-repo and inside the release zip.
     *
     * @return list<string>
     */
    private static function appDirs(Paths $paths): array
    {
        $root = dirname(__DIR__, 2);

        return [
            $root,
            $root . '/src',
            $root . '/public',
            $root . '/templates',
            $root . '/bin',
            $paths->varDir,
            $paths->dataDir,
        ];
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function selectorFrom(array $query): string
    {
        $selector = trim((string) ($query['dkim_selector'] ?? ''));

        return $selector === '' ? 'default' : $selector;
    }

    private static function auth(ContainerInterface $c): AuthService
    {
        /** @var AuthService $s */
        $s = $c->get(AuthService::class);

        return $s;
    }

    private static function redirect(ResponseInterface $response, string $location): ResponseInterface
    {
        return $response->withHeader('Location', $location)->withStatus(302);
    }
}
