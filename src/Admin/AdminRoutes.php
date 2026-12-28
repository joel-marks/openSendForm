<?php

declare(strict_types=1);

namespace OpenSendForm\Admin;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * Server-rendered admin routes under /admin.
 *
 * The whole group carries the hardening headers. The login and TOTP-entry
 * routes are public-facing (pre-authentication); the dashboard, TOTP
 * enrolment and logout routes are wrapped with AuthMiddleware so an
 * unauthenticated request is redirected to the login page.
 */
final class AdminRoutes
{
    /** Addresses under /admin that answer GET with a permanent redirect. */
    public const MOVED = [
        '/email'            => '/admin/email/settings',
        '/mail'             => '/admin/email/settings',
        '/deliverability'   => '/admin/email/deliverability',
        '/status'           => '/admin/status/environment',
        // A page until 0.11.0. What it showed is on the two email pages.
        '/status/mail'      => '/admin/email/settings',
        '/upgrade'          => '/admin/status/upgrade',
        '/upgrade/confirm'  => '/admin/status/upgrade/confirm',
        // UpgradeController::LANDING_URL relies on this one.
        '/upgrade/progress' => '/admin/status/upgrade/progress',
        '/upgrade/rollback' => '/admin/status/upgrade/rollback',
    ];

    public static function register(App $app): void
    {
        $container = $app->getContainer();
        if ($container === null) {
            throw new RuntimeException('Admin routes require a DI container.');
        }

        $auth = new AuthMiddleware($container);

        $app->group('/admin', function (RouteCollectorProxy $group) use ($container, $auth): void {
            // Pre-authentication routes.
            $group->get('/login', self::handler($container, [AdminController::class, 'loginForm']));
            $group->post('/login', self::handler($container, [AdminController::class, 'login']));
            $group->get('/totp', self::handler($container, [AdminController::class, 'totpForm']));
            $group->post('/totp', self::handler($container, [AdminController::class, 'totp']));

            // Not behind $auth: that would first sign a remembered device in again.
            $group->post('/logout', self::handler($container, [AdminController::class, 'logout']));

            // Authenticated routes.
            $group->get('/totp/setup', self::handler($container, [AdminController::class, 'totpSetupForm']))
                ->add($auth);
            $group->post('/totp/setup', self::handler($container, [AdminController::class, 'totpSetup']))
                ->add($auth);
            $group->post(
                '/totp/recovery-codes/regenerate',
                self::handler($container, [AdminController::class, 'regenerateRecoveryCodes'])
            )->add($auth);
            $group->post('/totp/disable', self::handler($container, [AdminController::class, 'disableTotp']))
                ->add($auth);
            $group->post('/nudge/dismiss', self::handler($container, [AdminController::class, 'dismissNudge']))
                ->add($auth);
            $group->post('/nudge/mail/dismiss', self::handler($container, [AdminController::class, 'dismissMailNudge']))
                ->add($auth);

            // Account (self-service).
            $group->get('/account', self::handler($container, [AccountController::class, 'index']))
                ->add($auth);
            $group->post('/account/name', self::handler($container, [AccountController::class, 'updateName']))
                ->add($auth);
            $group->post('/account/email', self::handler($container, [AccountController::class, 'updateEmail']))
                ->add($auth);
            $group->post('/account/password', self::handler($container, [AccountController::class, 'updatePassword']))
                ->add($auth);

            $group->post('/account/devices/remove-all', self::handler($container, [AccountController::class, 'removeAllDevices']))
                ->add($auth);
            $group->post('/account/devices/{id}/remove', self::handlerWithArgs($container, [AccountController::class, 'removeDevice']))
                ->add($auth);

            // Admins management.
            $group->get('/admins', self::handler($container, [AdminsController::class, 'index']))
                ->add($auth);
            $group->post('/admins', self::handler($container, [AdminsController::class, 'create']))
                ->add($auth);
            $group->post('/admins/{id}/deactivate', self::handlerWithArgs($container, [AdminsController::class, 'deactivate']))
                ->add($auth);
            $group->post('/admins/{id}/reactivate', self::handlerWithArgs($container, [AdminsController::class, 'reactivate']))
                ->add($auth);
            $group->get('/admins/{id}/delete', self::handlerWithArgs($container, [AdminsController::class, 'deleteConfirm']))
                ->add($auth);
            $group->post('/admins/{id}/delete', self::handlerWithArgs($container, [AdminsController::class, 'delete']))
                ->add($auth);

            // Email: settings (the mail-setup wizard) and the DNS record checker.
            $group->get('/email/settings', self::handler($container, [MailController::class, 'index']))
                ->add($auth);
            $group->post('/email/settings', self::handler($container, [MailController::class, 'save']))
                ->add($auth);
            $group->post('/email/settings/test', self::handler($container, [MailController::class, 'test']))
                ->add($auth);
            $group->post('/email/settings/check', self::handler($container, [MailController::class, 'checkMailbox']))
                ->add($auth);
            $group->post('/email/settings/enable', self::handler($container, [MailController::class, 'enable']))
                ->add($auth);
            $group->post('/email/settings/cron-done', self::handler($container, [MailController::class, 'markCronDone']))
                ->add($auth);
            $group->get('/email/deliverability', self::handler($container, [DeliverabilityController::class, 'index']))
                ->add($auth);

            // System: one page per subject. Email and Upgrade have their own controllers.
            foreach (array_keys(SubNav::pages()) as $page) {
                [$section, $slug] = explode('/', $page);
                if ($section === 'status' && $slug !== 'upgrade') {
                    $group->get('/' . $page, self::handler(
                        $container,
                        static fn (ContainerInterface $c, ServerRequestInterface $request, ResponseInterface $response)
                            => StatusController::show($c, $request, $response, $slug)
                    ))->add($auth);
                }
            }
            $group->post('/status/updates/check', self::handler($container, [StatusController::class, 'checkForUpdate']))
                ->add($auth);
            $group->post('/update/dismiss', self::handler($container, [AdminController::class, 'dismissUpdate']))
                ->add($auth);

            // Upgrade (upload a signed release, install it, roll back).
            $group->get('/status/upgrade', self::handler($container, [UpgradeController::class, 'index']))
                ->add($auth);
            $group->post('/status/upgrade', self::handler($container, [UpgradeController::class, 'upload']))
                ->add($auth);
            $group->get('/status/upgrade/confirm', self::handler($container, [UpgradeController::class, 'confirm']))
                ->add($auth);
            $group->post('/status/upgrade/start', self::handler($container, [UpgradeController::class, 'start']))
                ->add($auth);
            $group->get('/status/upgrade/progress', self::handler($container, [UpgradeController::class, 'progress']))
                ->add($auth);
            $group->post('/status/upgrade/step', self::handler($container, [UpgradeController::class, 'step']))
                ->add($auth);
            $group->get('/status/upgrade/rollback', self::handler($container, [UpgradeController::class, 'rollbackConfirm']))
                ->add($auth);
            $group->post('/status/upgrade/rollback', self::handler($container, [UpgradeController::class, 'rollback']))
                ->add($auth);

            // Section roots, and where pages lived before 0.5.0.
            foreach (self::MOVED as $from => $to) {
                $group->get($from, self::movedTo($to))->add($auth);
            }

            // Forms CRUD.
            $group->get('/forms', self::handler($container, [FormsController::class, 'index']))
                ->add($auth);
            $group->get('/forms/new', self::handler($container, [FormsController::class, 'createForm']))
                ->add($auth);
            $group->post('/forms', self::handler($container, [FormsController::class, 'create']))
                ->add($auth);
            $group->get('/forms/{id}/edit', self::handlerWithArgs($container, [FormsController::class, 'editForm']))
                ->add($auth);
            $group->post('/forms/{id}', self::handlerWithArgs($container, [FormsController::class, 'update']))
                ->add($auth);
            $group->post('/forms/{id}/enable', self::handlerWithArgs($container, [FormsController::class, 'enable']))
                ->add($auth);
            $group->get('/forms/{id}/disable', self::handlerWithArgs($container, [FormsController::class, 'disableConfirm']))
                ->add($auth);
            $group->post('/forms/{id}/disable', self::handlerWithArgs($container, [FormsController::class, 'disable']))
                ->add($auth);
            $group->post('/forms/{id}/embed/copied', self::handlerWithArgs($container, [FormsController::class, 'embedCopied']))
                ->add($auth);
            $group->post('/forms/{id}/embed/dismiss', self::handlerWithArgs($container, [FormsController::class, 'embedDismiss']))
                ->add($auth);
            $group->get('/forms/{id}/delete', self::handlerWithArgs($container, [FormsController::class, 'deleteConfirm']))
                ->add($auth);
            $group->post('/forms/{id}/delete', self::handlerWithArgs($container, [FormsController::class, 'delete']))
                ->add($auth);

            // Submissions.
            $group->get('/submissions', self::handler($container, [SubmissionsController::class, 'index']))
                ->add($auth);
            $group->post('/submissions/retry-due', self::handler($container, [SubmissionsController::class, 'retryDue']))
                ->add($auth);
            // Bulk-delete (literal path) is registered before the {id} routes so
            // "delete-all" is never mistaken for a submission id.
            $group->get('/submissions/delete-all', self::handler($container, [SubmissionsController::class, 'deleteAllConfirm']))
                ->add($auth);
            $group->post('/submissions/delete-all', self::handler($container, [SubmissionsController::class, 'deleteAll']))
                ->add($auth);
            $group->post(
                '/submissions/{id}/retry',
                self::handlerWithArgs($container, [SubmissionsController::class, 'retry'])
            )->add($auth);
            $group->get(
                '/submissions/{id}/delete',
                self::handlerWithArgs($container, [SubmissionsController::class, 'deleteConfirm'])
            )->add($auth);
            $group->post(
                '/submissions/{id}/delete',
                self::handlerWithArgs($container, [SubmissionsController::class, 'delete'])
            )->add($auth);

            // Dashboard is the group root: /admin.
            $group->get('', self::handler($container, [AdminController::class, 'dashboard']))
                ->add($auth);
        })->add(new DeviceCookieMiddleware($container))->add(new SecurityHeadersMiddleware());
    }

    /**
     * A permanent redirect that keeps the query string. The group's no-store
     * header applies to it too, so browsers do not go on redirecting after a
     * rollback to a version that still uses the old address.
     */
    private static function movedTo(string $url): \Closure
    {
        return function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($url): ResponseInterface {
            $query = $request->getUri()->getQuery();

            return $response->withHeader('Location', $url . ($query === '' ? '' : '?' . $query))->withStatus(301);
        };
    }

    /**
     * Wrap a controller method in a Closure bound over the container.
     *
     * Slim binds route Closures to the container ($this), so these must be
     * non-static closures — matching the public Routes class.
     *
     * @param callable(ContainerInterface, ServerRequestInterface, ResponseInterface): ResponseInterface $target
     */
    private static function handler(ContainerInterface $container, callable $target): \Closure
    {
        return function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($container, $target): ResponseInterface {
            return $target($container, $request, $response);
        };
    }

    /**
     * As handler(), but for routes with URL arguments ({id}), forwarding the
     * matched args as a fourth parameter.
     *
     * @param callable(ContainerInterface, ServerRequestInterface, ResponseInterface, array<string,string>): ResponseInterface $target
     */
    private static function handlerWithArgs(ContainerInterface $container, callable $target): \Closure
    {
        return function (
            ServerRequestInterface $request,
            ResponseInterface $response,
            array $args
        ) use ($container, $target): ResponseInterface {
            return $target($container, $request, $response, $args);
        };
    }
}
