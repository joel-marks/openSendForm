<?php

declare(strict_types=1);

namespace OpenSendForm\Http;

use OpenSendForm\Submit\SubmitOutcome;
use OpenSendForm\Version;
use Psr\Http\Message\ResponseInterface;

/**
 * The no-JavaScript fallback pages for the submission endpoint.
 *
 * Progressive enhancement is absolute: a plain <form> whose action is the
 * submit URL still works with JS absent or failed. Such a request is a
 * top-level browser navigation that prefers text/html, so instead of the JSON
 * contract the endpoint returns one of these pages — styled within the design
 * system and wearing the one shared header (chrome-only appbar, Task 1) —
 * echoing success or the failure message. It links back to the page the
 * submission came from only when the caller has checked that URL against the
 * form's allowed origins (OriginMatcher::urlWithin); an error page without a
 * link points at the browser's back button instead.
 *
 * The JSON contract is unchanged; content negotiation in Routes::submit picks
 * this renderer only when the client explicitly prefers HTML.
 */
final class SubmitHtmlPage
{
    /**
     * Render the outcome as an HTML page. Success mirrors the 200 of the JSON
     * contract; a failure keeps the outcome's own HTTP status.
     *
     * @param string|null $backUrl A URL within the form's allowed origins, or null.
     */
    public static function render(
        ResponseInterface $response,
        SubmitOutcome $outcome,
        ?string $backUrl
    ): ResponseInterface {
        if ($outcome->isSuccess()) {
            $body = self::page(
                'Message sent',
                'Message sent',
                '<p>Thanks - your message has been sent.</p>',
                self::backLink($backUrl)
            );
            $status = 200;
        } else {
            $body = self::page(
                'Something went wrong',
                'Something went wrong',
                $outcome->code() === 'method_not_allowed'
                    ? self::notAPostMessage()
                    : '<p>' . self::esc($outcome->message()) . '</p>',
                self::backLink($backUrl)
                    ?: "<p>Use your browser's back button to return to the form.</p>"
            );
            $status = $outcome->status();
        }

        $response->getBody()->write($body);

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withStatus($status);
    }

    /**
     * What the installation's own address shows. Visitors get here by accident,
     * so it names the service and does not point to the admin panel.
     */
    public static function home(ResponseInterface $response): ResponseInterface
    {
        $response->getBody()->write(self::page(
            'Form service',
            'openSendForm',
            '<p>This address handles forms for other websites. There is nothing to see here.</p>'
                . '<p>If you were sending a message, go back to the website you came from.</p>',
            ''
        ));

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    private static function backLink(?string $backUrl): string
    {
        return $backUrl === null
            ? ''
            : '<p class="osf-actions"><a href="' . self::esc($backUrl) . '">&larr; Back to form</a></p>';
    }

    /**
     * Shown when the submit URL was opened as a page instead of posted to.
     * That is nearly always a mistake in the form's markup, so name the likely
     * ones for the site owner.
     */
    private static function notAPostMessage(): string
    {
        return <<<HTML
<p>Your message was not sent. This address only accepts submitted forms, and it was opened as an ordinary page.</p>
<p>If you run this website, check the form's HTML for one of these likely causes:</p>
<ul>
<li>The form tag is missing <code>method="post"</code>.</li>
<li>The form's action URL starts with <code>http://</code> instead of <code>https://</code>, so a redirect dropped the submission.</li>
<li>A security check on the hosting server interrupted the submission. Ask your host to exempt this address from it.</li>
<li>The form snippet is nested inside another form, so the browser ignored its form tag.</li>
</ul>
HTML;
    }

    /**
     * @param string $message HTML, already escaped.
     * @param string $back    HTML, already escaped.
     */
    private static function page(string $title, string $heading, string $message, string $back): string
    {
        $t = self::esc($title);
        $h = self::esc($heading);

        $tokens = self::esc('/assets/tokens.css?v=' . Version::STRING);
        $css = self::esc('/assets/admin.css?v=' . Version::STRING);
        $themeInit = self::esc('/assets/theme-init.js?v=' . Version::STRING);
        $adminJs = self::esc('/assets/admin.js?v=' . Version::STRING);

        // The one shared header (chrome-only variant) — same appbar as every
        // other page in the app.
        require_once dirname(__DIR__) . '/Admin/helpers.php';
        require_once dirname(__DIR__) . '/Admin/icons.php';
        require_once dirname(__DIR__) . '/Admin/appbar.php';
        $appbar = \OpenSendForm\Admin\appbar(['variant' => 'chrome-only']);

        return <<<HTML
<!DOCTYPE html>
<html lang="en" data-palette="github">
<head>
<script src="{$themeInit}"></script>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>osf - {$t}</title>
<link rel="stylesheet" href="{$tokens}">
<link rel="stylesheet" href="{$css}">
</head>
<body>
{$appbar}
<main class="container">
<section class="osf-error">
<h1>{$h}</h1>
{$message}
{$back}
</section>
</main>
<script src="{$adminJs}" defer></script>
</body>
</html>
HTML;
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
