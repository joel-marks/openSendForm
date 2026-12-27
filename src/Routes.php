<?php

declare(strict_types=1);

namespace OpenSendForm;

use OpenSendForm\Form\FormRepository;
use OpenSendForm\Http\AfterResponse;
use OpenSendForm\Http\ApiResponse;
use OpenSendForm\Http\OriginMatcher;
use OpenSendForm\Http\SubmitHtmlPage;
use OpenSendForm\Privacy\Sweep;
use OpenSendForm\Security\SubmitToken;
use OpenSendForm\Storage\Database;
use OpenSendForm\Submit\SubmitContext;
use OpenSendForm\Submit\SubmitPipeline;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Slim\App;

/**
 * Route definitions.
 *
 * Health check, plus the versioned public API (v1): a token endpoint the
 * embed JS calls before rendering a form, CORS preflight handlers, and the
 * submission endpoint driven by the ordered SubmitPipeline. Handlers pull
 * their collaborators from the app container captured at registration.
 */
final class Routes
{
    public static function register(App $app): void
    {
        $container = $app->getContainer();
        if ($container === null) {
            throw new RuntimeException('Routes require a DI container.');
        }

        $app->get('/health', [self::class, 'health']);

        // Browsers auto-request /favicon.ico; answer with a 204 No Content so it
        // never reaches the router as an unmatched path and generates 404 noise
        // in the error log. (We ship no icon; 204 is lighter than serving one.)
        $app->get('/favicon.ico', function (ServerRequestInterface $req, ResponseInterface $res): ResponseInterface {
            return $res->withStatus(204);
        });

        // GET / names the service and nothing more; it never points to the
        // sign-in screen. (When the instance isn't installed yet, InstallStateMiddleware
        // redirects to /install before routing ever reaches this handler.)
        $app->get('/', function (ServerRequestInterface $req, ResponseInterface $res): ResponseInterface {
            return SubmitHtmlPage::home($res);
        });

        // The embed scripts. In production Apache serves the static files, with
        // the same caching from public/.htaccess; this route is the
        // front-controller fallback and the seam the header test drives.
        foreach (['osf.js', 'confetti.js'] as $script) {
            $app->get(
                '/embed/' . $script,
                function (ServerRequestInterface $req, ResponseInterface $res) use ($script): ResponseInterface {
                    return Routes::embedScript($req, $res, $script);
                }
            );
        }

        // A manual, human-driven test checklist for the embed states, served
        // only in the dev environment (404 otherwise) so it never ships live.
        $app->get(
            '/embed/manual.html',
            function (ServerRequestInterface $req, ResponseInterface $res) use ($container): ResponseInterface {
                return Routes::embedManual($container, $req, $res);
            }
        );

        // Non-static closures: Slim's CallableResolver binds route Closures to
        // the container ($this), which fails for static closures.
        $app->get(
            '/v1/form/{form_key}/token',
            function (ServerRequestInterface $req, ResponseInterface $res, array $args) use ($container): ResponseInterface {
                return Routes::token($container, $req, $res, $args);
            }
        );
        $app->options(
            '/v1/form/{form_key}/token',
            function (ServerRequestInterface $req, ResponseInterface $res, array $args) use ($container): ResponseInterface {
                return Routes::preflightToken($container, $req, $res, $args);
            }
        );

        // /v1/form/{form_key}/submit is mapped for the common methods so a
        // non-POST reaches our handler and returns the contract's
        // method_not_allowed body (rather than Slim's default 405). OPTIONS
        // is handled separately as a CORS preflight.
        $app->map(
            ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
            '/v1/form/{form_key}/submit',
            function (ServerRequestInterface $req, ResponseInterface $res, array $args) use ($container): ResponseInterface {
                return Routes::submit($container, $req, $res, $args);
            }
        );
        $app->options(
            '/v1/form/{form_key}/submit',
            function (ServerRequestInterface $req, ResponseInterface $res, array $args) use ($container): ResponseInterface {
                return Routes::preflightSubmit($container, $req, $res, $args);
            }
        );
    }

    public static function health(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $payload = json_encode([
            'status'  => 'ok',
            'version' => Version::STRING,
        ], JSON_THROW_ON_ERROR);

        $response->getBody()->write($payload);

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus(200);
    }

    /**
     * GET /v1/form/{form_key}/token — issue a submit token for an allowed
     * origin. Unknown/inactive key: 403 unknown_form. Disallowed origin:
     * 403 origin_not_allowed.
     *
     * @param array<string, string> $args
     */
    private static function token(
        ContainerInterface $container,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        /** @var FormRepository $forms */
        $forms = $container->get(FormRepository::class);
        /** @var SubmitToken $tokens */
        $tokens = $container->get(SubmitToken::class);

        $form = $forms->findByKey($args['form_key'] ?? '');
        if ($form === null) {
            return ApiResponse::error($response, 403, 'unknown_form', 'Unknown or inactive form.');
        }

        $matched = OriginMatcher::match(
            self::header($request, 'Origin'),
            self::header($request, 'Referer'),
            $form['allowed_origins']
        );
        if ($matched === null) {
            return ApiResponse::error($response, 403, 'origin_not_allowed', 'Origin is not allowed for this form.');
        }

        $token = $tokens->issue($form['form_key']);

        // min_seconds tells the embed how long to wait before it sends.
        $extra = ['token' => $token, 'min_seconds' => $tokens->minAgeSeconds()];

        // Advertise the public sitekey when (and only when) this form has
        // Turnstile enabled, so the embed JS can render the widget. The
        // secret is never included in any response.
        $sitekey = (string) ($form['turnstile_sitekey'] ?? '');
        $secret = (string) ($form['turnstile_secret'] ?? '');
        if ($sitekey !== '' && $secret !== '') {
            $extra['turnstile'] = ['sitekey' => $sitekey];
        }

        // Sent here so that switching it never changes the embed code.
        if ((int) $form['confetti'] === 1) {
            $extra['confetti'] = true;
        }

        return ApiResponse::withCors(
            ApiResponse::success($response, $extra),
            $matched
        );
    }

    /**
     * OPTIONS /v1/form/{form_key}/token — CORS preflight for the token
     * endpoint (GET).
     *
     * @param array<string, string> $args
     */
    private static function preflightToken(
        ContainerInterface $container,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        /** @var FormRepository $forms */
        $forms = $container->get(FormRepository::class);

        $allowed = null;
        $form = $forms->findByKey($args['form_key'] ?? '');
        if ($form !== null) {
            $allowed = OriginMatcher::match(
                self::header($request, 'Origin'),
                self::header($request, 'Referer'),
                $form['allowed_origins']
            );
        }

        return self::preflight($response, 'GET', $allowed);
    }

    /**
     * OPTIONS /v1/form/{form_key}/submit — CORS preflight for the
     * submission endpoint (POST). The form key is in the URL, so the
     * preflight resolves the specific form and echoes the origin only if
     * that form's allowlist matches. Unknown/inactive key or a non-allowed
     * origin: no ACAO header.
     *
     * @param array<string, string> $args
     */
    private static function preflightSubmit(
        ContainerInterface $container,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        /** @var FormRepository $forms */
        $forms = $container->get(FormRepository::class);

        $allowed = null;
        $form = $forms->findByKey($args['form_key'] ?? '');
        if ($form !== null) {
            $allowed = OriginMatcher::match(
                self::header($request, 'Origin'),
                self::header($request, 'Referer'),
                $form['allowed_origins']
            );
        }

        return self::preflight($response, 'POST', $allowed);
    }

    /**
     * POST /v1/form/{form_key}/submit — run the submission pipeline and
     * render its outcome.
     *
     * @param array<string, string> $args
     */
    private static function submit(
        ContainerInterface $container,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        /** @var SubmitPipeline $pipeline */
        $pipeline = $container->get(SubmitPipeline::class);

        /** @var \OpenSendForm\Http\ClientIpResolver $ipResolver */
        $ipResolver = $container->get(\OpenSendForm\Http\ClientIpResolver::class);
        $context = new SubmitContext($request, $args['form_key'] ?? null, $ipResolver);
        $outcome = $pipeline->run($context);

        // Content negotiation: a native (no-JS) browser form POST is a top-level
        // navigation that prefers text/html, so it gets a readable HTML page.
        // Every API/fetch client (the embed JS sends Accept: application/json,
        // programmatic callers send */* or nothing) keeps the frozen JSON
        // contract. $context->prefersHtml was computed from this same request
        // and already drove TokenStage's no-JS policy.
        if ($context->prefersHtml) {
            // Looked up here, not read from the context: a request refused
            // before the lookup stage (a GET, say) still deserves its link.
            /** @var FormRepository $forms */
            $forms = $container->get(FormRepository::class);
            $form = $context->form ?? $forms->findByKey($args['form_key'] ?? '');
            $back = OriginMatcher::urlWithin(
                self::header($request, 'Referer'),
                $form['allowed_origins'] ?? []
            );
            $result = SubmitHtmlPage::render($response, $outcome, $back);
        } else {
            $result = $outcome->isSuccess()
                ? ApiResponse::success($response)
                : ApiResponse::error($response, $outcome->status(), $outcome->code(), $outcome->message());
        }

        if ($context->submissionId !== null) {
            // Not every site has cron, so a submission also starts the sweep, but
            // only once the visitor has the reply. With the length known, the browser
            // does not wait for the connection to close.
            $result = $result->withHeader('Content-Length', (string) $result->getBody()->getSize());
            $container->get(AfterResponse::class)->add(static function () use ($container): void {
                $container->get(Database::class)->pdo()->setAttribute(\PDO::ATTR_TIMEOUT, 2);
                $container->get(Sweep::class)->runIfDue(compact: false);
            });
        }

        // CORS headers ride on responses only once the origin has been
        // validated (matchedOrigin set by the origin stage).
        return ApiResponse::withCors($result, $context->matchedOrigin);
    }

    /**
     * GET /embed/osf.js and /embed/confetti.js. Current embed code uses the
     * plain address, so browsers ask again after an hour and get a short 304 if
     * nothing changed. Embed code from before 0.6.0 has ?v=<version> in the
     * address, which is a new address for each version: cached for a year.
     */
    private static function embedScript(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $script
    ): ResponseInterface {
        $file = dirname(__DIR__) . '/public/embed/' . $script;
        if (!is_file($file)) {
            return $response->withStatus(404);
        }

        $source = (string) file_get_contents($file);
        $hash = substr(hash('sha256', $source), 0, 32);
        $response = $response
            ->withHeader('Cache-Control', isset($request->getQueryParams()['v'])
                ? 'public, max-age=31536000, immutable'
                : 'public, max-age=3600')
            ->withHeader('ETag', '"' . $hash . '"');

        // Without the quotes: a compressing server may have added a suffix.
        if (str_contains($request->getHeaderLine('If-None-Match'), $hash)) {
            return $response->withStatus(304);
        }

        $response->getBody()->write($source);

        return $response->withHeader('Content-Type', 'application/javascript; charset=utf-8');
    }

    /**
     * GET /embed/manual.html — the manual embed-testing checklist, served only
     * when APP_ENV is 'dev'. In every other environment it 404s so it can never
     * be reached on a real installation.
     */
    private static function embedManual(
        ContainerInterface $container,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        /** @var Config $config */
        $config = $container->get(Config::class);
        $file = dirname(__DIR__) . '/tests/embed-manual.html';

        if ($config->appEnv() !== 'dev' || !is_file($file)) {
            return $response->withStatus(404);
        }

        $response->getBody()->write((string) file_get_contents($file));

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withStatus(200);
    }

    /**
     * Build a 204 CORS preflight response.
     */
    private static function preflight(
        ResponseInterface $response,
        string $methods,
        ?string $allowedOrigin
    ): ResponseInterface {
        $response = $response
            ->withStatus(204)
            ->withHeader('Access-Control-Allow-Methods', $methods)
            ->withHeader('Access-Control-Allow-Headers', 'Content-Type')
            ->withHeader('Vary', 'Origin');

        if ($allowedOrigin !== null) {
            $response = $response->withHeader('Access-Control-Allow-Origin', $allowedOrigin);
        }

        return $response;
    }

    private static function header(ServerRequestInterface $request, string $name): ?string
    {
        $value = $request->getHeaderLine($name);

        return $value === '' ? null : $value;
    }
}
