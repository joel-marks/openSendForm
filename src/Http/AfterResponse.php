<?php

declare(strict_types=1);

namespace OpenSendForm\Http;

use Closure;
use Throwable;

/**
 * Work to do after the visitor has the reply. Handlers add it; public/index.php runs
 * it once the reply has been sent. Whatever goes wrong here is nobody's business but
 * the next run's, so every error is swallowed.
 */
final class AfterResponse
{
    /** @var list<Closure(): void> */
    private array $work = [];

    /**
     * @param Closure(): void $work
     */
    public function add(Closure $work): void
    {
        $this->work[] = $work;
    }

    /**
     * Finish the reply, then do the work.
     */
    public function run(): void
    {
        if ($this->work === []) {
            return;
        }

        @ignore_user_abort(true);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            // The reply has a Content-Length, so once it is flushed the browser has
            // all of it, even while the connection stays open a moment longer.
            while (ob_get_level() > 0 && @ob_end_flush()) {
                continue;
            }
            flush();
        }

        $this->process();
    }

    /**
     * Do the work, without touching the reply.
     */
    public function process(): void
    {
        foreach (array_splice($this->work, 0) as $work) {
            try {
                $work();
            } catch (Throwable) {
                // See the class comment.
            }
        }
    }
}
