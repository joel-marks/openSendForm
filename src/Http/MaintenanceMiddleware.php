<?php

declare(strict_types=1);

namespace OpenSendForm\Http;

use OpenSendForm\Admin\SecurityHeadersMiddleware;
use OpenSendForm\Admin\TemplateRenderer;
use OpenSendForm\Submit\SubmitContext;
use OpenSendForm\Submit\SubmitOutcome;
use OpenSendForm\Update\Maintenance;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Holds visitors off while an upgrade is replacing files and the database.
 *
 * The public form endpoints answer 503 with the error code "maintenance". Admin
 * pages show a notice, except the upgrade itself and signing in, which an
 * administrator needs to get back to it. Never touches the database, which may
 * be mid-change.
 */
final class MaintenanceMiddleware implements MiddlewareInterface
{
    private const RETRY_AFTER_SECONDS = '60';

    private const ADMIN_ALLOWED = ['/admin/login', '/admin/totp', '/admin/logout'];

    public function __construct(private Maintenance $maintenance, private TemplateRenderer $renderer)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $isForm = str_starts_with($path, '/v1/');
        $isAdmin = $path === '/admin' || str_starts_with($path, '/admin/');
        $isUpgrade = $path === '/admin/upgrade' || str_starts_with($path, '/admin/upgrade/');

        if ((!$isForm && !$isAdmin) || $isUpgrade || in_array($path, self::ADMIN_ALLOWED, true)
            || !$this->maintenance->active()) {
            return $handler->handle($request);
        }

        return $isForm ? $this->formAnswer($request) : $this->adminNotice();
    }

    /**
     * Readable from any site: the body is the same for everyone, and without the
     * CORS header the embed script could only report a network error.
     */
    private function formAnswer(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() === 'OPTIONS') {
            return (new Response(204))
                ->withHeader('Access-Control-Allow-Origin', '*')
                ->withHeader('Access-Control-Allow-Methods', 'GET, POST')
                ->withHeader('Access-Control-Allow-Headers', 'Content-Type');
        }

        $wantsHtml = SubmitContext::computePrefersHtml($request)
            && str_ends_with($request->getUri()->getPath(), '/submit');
        $response = $wantsHtml
            ? SubmitHtmlPage::render(
                new Response(),
                SubmitOutcome::error(503, Maintenance::ERROR_CODE, 'Your message was not sent. ' . Maintenance::MESSAGE),
                null
            )
            : ApiResponse::error(new Response(), 503, Maintenance::ERROR_CODE, Maintenance::MESSAGE);

        return $response
            ->withHeader('Access-Control-Allow-Origin', '*')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Retry-After', self::RETRY_AFTER_SECONDS);
    }

    private function adminNotice(): ResponseInterface
    {
        $response = new Response(503);
        $response->getBody()->write($this->renderer->render('maintenance', ['title' => 'Upgrade in progress']));

        return SecurityHeadersMiddleware::apply($response)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Retry-After', self::RETRY_AFTER_SECONDS);
    }
}
