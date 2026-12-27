<?php

declare(strict_types=1);

use OpenSendForm\AppFactory;
use OpenSendForm\Config;
use OpenSendForm\Http\AfterResponse;
use OpenSendForm\Http\ErrorHandler;
use OpenSendForm\Install\Paths;
use OpenSendForm\Mail\PhpMailerMailer;
use Slim\Factory\ServerRequestCreatorFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\ResponseEmitter;

// Whatever the host's setting: a PHP warning on a page would show server paths.
ini_set('display_errors', '0');

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    // Real install paths (honouring any OSF_BASE_DIR relocation), so the config
    // file we load and the installed-state gate agree on one location.
    $paths = Paths::production();

    // Merged configuration: shipped defaults < written config file (once the
    // installer has produced one) < environment. With no file present this is a
    // pure-env boot, so local development is unchanged.
    $config = Config::load($paths->configPath);
    if ($config->appEnv() !== 'production') {
        ini_restore('display_errors');
    }

    // Wire a real SMTP transport only when delivery is enabled and a host is
    // configured. MAIL_ENABLED is the primary switch; SMTP_HOST is a secondary
    // guard. With either unset/empty the app runs storage-only: submissions are
    // stored at 'received' and no send is attempted. (A fresh install writes
    // MAIL_ENABLED=0 — email setup is completed in the admin panel.)
    $mailer = ($config->mailEnabled() && $config->smtpHost() !== '') ? new PhpMailerMailer($config) : null;

    // When both the config file and the lock exist the app is installed; otherwise
    // every non-install route redirects to /install.
    $app = AppFactory::create($config, null, null, null, $mailer, null, null, $paths);
    $app->run();
    $app->getContainer()?->get(AfterResponse::class)->run();
} catch (Throwable $e) {
    // Errors while handling a request are dealt with inside the app. This is for
    // what goes wrong before that, such as settings that cannot be read.
    (new ResponseEmitter())->emit((new ErrorHandler(new ResponseFactory()))(
        ServerRequestCreatorFactory::create()->createServerRequestFromGlobals(),
        $e,
        isset($config) && $config->appEnv() !== 'production',
        true,
        true
    ));
}
