<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Admin;

use OpenSendForm\AppFactory;
use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Config;
use OpenSendForm\Embed\AiInstructions;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Tests\Support\FakeSession;
use OpenSendForm\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * The per-form "Embed code" panel on the admin form-edit screen (Increment 7).
 *
 * The panel shows the exact copy-paste snippet — a plain HTML form whose action
 * is the submit URL, plus the one <script> line — with the form's real key and
 * the current installation URL filled in. It appears only for a saved form.
 */
final class EmbedPanelTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery-staple';
    private const HOST = 'http://forms.example.test';

    private Database $db;
    private FakeSession $session;
    private App $app;
    private AdminRepository $admins;
    private FormRepository $forms;

    protected function setUp(): void
    {
        $this->db = Database::connect('sqlite::memory:');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();

        $this->session = new FakeSession();
        $hasher = new PasswordHasher(PASSWORD_BCRYPT);
        $this->admins = new AdminRepository($this->db, $hasher, new RecoveryCodes($hasher));
        $this->forms = new FormRepository($this->db);

        $config = Config::fromValues(['APP_ENV' => 'dev', 'APP_SECRET' => 'embed-panel-secret']);
        $this->app = AppFactory::create($config, $this->db, null, new FixedClock(1_700_000_000), null, null, $this->session);
    }

    public function testEditScreenShowsEmbedSnippetWithKeyAndUrl(): void
    {
        $form = $this->forms->createForm('Contact', 'owner@example.com', ['https://example.com']);
        $key = (string) $form['form_key'];
        $this->login();

        $body = (string) $this->get(self::HOST . '/admin/forms/' . $form['id'] . '/edit')->getBody();

        self::assertStringContainsString('Embed code', $body);
        // By default nothing in the snippet can take a visitor to this address.
        self::assertStringNotContainsString('/v1/form/' . $key . '/submit', $body);
        self::assertStringContainsString('&lt;button type=&quot;submit&quot; disabled&gt;', $body);
        self::assertStringContainsString('This form needs JavaScript.', $body);
        self::assertStringContainsString('data-osf-key=&quot;' . $key . '&quot;', $body);
        self::assertStringContainsString('data-osf-url=&quot;' . self::HOST . '&quot;', $body);
        self::assertStringContainsString('data-osf-embed=&quot;1&quot;', $body);
        self::assertStringNotContainsString('embed/osf.js?v=', $body);
        // A copy button reuses the existing [data-copy] enhancement.
        self::assertStringContainsString('data-copy=', $body);
        // The honeypot ships as a hidden field in the static snippet itself, so
        // it protects no-JS posts too; osf.js only injects one when absent.
        self::assertStringContainsString('name=&quot;_osf_hp&quot;', $body);
        self::assertStringContainsString('display:none', $body);
        self::assertStringContainsString('aria-hidden=&quot;true&quot;', $body);
        self::assertStringContainsString('tabindex=&quot;-1&quot;', $body);
    }

    /**
     * @dataProvider withoutJavaScript
     */
    public function testThePanelSaysWhatHappensWithoutJavaScript(bool $allowed, bool $turnstile, string $expected): void
    {
        $form = $this->forms->createForm('Contact', 'a@example.com', ['https://example.com'], false, 30, true, $allowed);
        if ($turnstile) {
            $this->forms->setTurnstile((int) $form['id'], 'site', 'secret');
        }
        $this->login();

        $body = (string) $this->get(self::HOST . '/admin/forms/' . $form['id'] . '/edit')->getBody();
        $panel = (string) preg_replace('/\s+/', ' ', strip_tags((string) strstr($body, 'id="embed"')));

        self::assertStringNotContainsString('still works if JavaScript is off', $panel);
        self::assertStringContainsString($expected, $panel);
        self::assertStringContainsString('Allow submissions without JavaScript', $panel);
    }

    /**
     * @return array<string, array{bool, bool, string}>
     */
    public static function withoutJavaScript(): array
    {
        return [
            'default'               => [false, false, 'cannot send this form: it says that it needs JavaScript, and its button is off'],
            'allowed'               => [true, false, 'can send this form too, with less spam protection, and are taken to the openSendForm address'],
            'allowed but Turnstile' => [true, true, 'cannot send this form, because Turnstile needs JavaScript'],
        ];
    }

    public function testAFormAllowedWithoutJavaScriptKeepsItsActionAndSaysWhereVisitorsGo(): void
    {
        $form = $this->forms->createForm('Contact', 'a@example.com', ['https://example.com'], false, 30, true, true);
        $this->login();

        $body = (string) $this->get(self::HOST . '/admin/forms/' . $form['id'] . '/edit')->getBody();

        self::assertStringContainsString(
            'action=&quot;' . self::HOST . '/v1/form/' . $form['form_key'] . '/submit&quot; method=&quot;post&quot; data-osf-nojs',
            $body
        );
        self::assertStringNotContainsString('disabled&gt;', $body);
        // Beside the tick box, on the new-form page too.
        foreach ([$body, (string) $this->get(self::HOST . '/admin/forms/new')->getBody()] as $page) {
            $help = (string) preg_replace('/\s+/', ' ', (string) strstr($page, 'id="allow_nojs"'));
            self::assertStringContainsString(
                'visitors without JavaScript will be taken to the openSendForm address (' . self::HOST . ')',
                $help
            );
        }
    }

    public function testTurnstileOnGivesTheDefaultCodeEvenWhenAllowedWithoutJavaScript(): void
    {
        $form = $this->forms->createForm('Contact', 'a@example.com', ['https://example.com'], false, 30, true, true);
        $this->forms->setTurnstile((int) $form['id'], 'site', 'secret');
        $this->login();

        $body = (string) $this->get(self::HOST . '/admin/forms/' . $form['id'] . '/edit')->getBody();
        $code = (string) strstr($body, 'id="embed"');

        self::assertStringNotContainsString('action=&quot;', $code);
        self::assertStringNotContainsString('data-osf-nojs', (string) strstr($code, '&lt;/form&gt;', true));
        self::assertStringContainsString('&lt;button type=&quot;submit&quot; disabled&gt;', $code);
        self::assertStringContainsString('This form needs JavaScript.', $code);
        self::assertStringContainsString(
            'turning Turnstile on or off then changes the embed code',
            (string) preg_replace('/\s+/', ' ', $body)
        );

        $this->forms->setTurnstile((int) $form['id'], null, null);
        $body = (string) $this->get(self::HOST . '/admin/forms/' . $form['id'] . '/edit')->getBody();
        self::assertStringContainsString('method=&quot;post&quot; data-osf-nojs', $body);
    }

    public function testTheContactEmailIsSavedCheckedAndPutInTheEmbedCode(): void
    {
        $this->login();
        $page = $this->get(self::HOST . '/admin/forms/new');
        self::assertStringContainsString('it may attract spam', (string) $page->getBody());
        $fields = [
            '_csrf' => $this->csrfFrom($page), 'name' => 'Contact', 'recipient' => 'private@example.com',
            'origins' => 'https://example.com', 'retention_days' => '30', 'is_active' => '1',
        ];

        $bad = $this->post('/admin/forms', ['contact_email' => 'not an address'] + $fields);
        self::assertSame(422, $bad->getStatusCode());
        self::assertStringContainsString('Invalid contact email', (string) $bad->getBody());
        self::assertStringContainsString('value="not an address"', (string) $bad->getBody());
        self::assertSame([], $this->forms->listForms());

        $created = $this->post('/admin/forms', ['contact_email' => ' hello@example.com '] + $fields);
        self::assertSame(302, $created->getStatusCode());
        $form = $this->forms->listForms()[0];
        self::assertSame('hello@example.com', $form['contact_email']);

        $edit = self::HOST . '/admin/forms/' . $form['id'] . '/edit';
        $body = (string) $this->get($edit)->getBody();
        self::assertStringContainsString('data-osf-contact=&quot;hello@example.com&quot;', $body);
        self::assertStringNotContainsString('private@example.com', (string) strstr($body, 'id="embed"'));

        $this->post('/admin/forms/' . $form['id'], ['contact_email' => ''] + $fields);
        self::assertNull($this->forms->findById((int) $form['id'])['contact_email']);
        self::assertStringNotContainsString('data-osf-contact=', (string) $this->get($edit)->getBody());
    }

    public function testTheAiInstructionsCanBeCopiedWithAndWithoutJavaScript(): void
    {
        $form = $this->forms->createForm('Contact', 'private@example.com', ['https://example.com']);
        $this->forms->setTurnstile((int) $form['id'], 'site', 'turnstile-secret-value');
        $form = $this->forms->findById((int) $form['id']);
        $this->login();

        $body = (string) $this->get(self::HOST . '/admin/forms/' . $form['id'] . '/edit')->getBody();
        $panel = (string) strstr($body, 'id="embed"');
        $text = htmlspecialchars(AiInstructions::forForm($form, self::HOST), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // Copying counts as copying the embed code, through the same form.
        self::assertStringContainsString('data-copy="' . $text . '" data-copied-form="embed-copied"', $panel);
        self::assertStringContainsString('<code>' . $text . '</code>', $panel);
        self::assertStringContainsString('Copy AI instructions', $panel);
        self::assertStringContainsString('for an AI coding tool', $panel);
        self::assertStringNotContainsString('private@example.com', $panel);
        self::assertStringNotContainsString('turnstile-secret-value', $body);
    }

    public function testNewFormScreenHasNoEmbedPanel(): void
    {
        $this->login();

        $body = (string) $this->get(self::HOST . '/admin/forms/new')->getBody();

        self::assertStringNotContainsString('Embed code', $body);
        self::assertStringNotContainsString('AI instructions', $body);
        self::assertStringNotContainsString('embed/osf.js', $body);
    }

    // --- Helpers ----------------------------------------------------------

    private function login(): void
    {
        $this->admins->createAdmin('boss@example.com', 'The Boss', self::PASSWORD);
        $csrf = $this->csrfFrom($this->get(self::HOST . '/admin/login'));
        $this->app->handle(
            $this->request('POST', self::HOST . '/admin/login')->withParsedBody([
                '_csrf'    => $csrf,
                'email'    => 'boss@example.com',
                'password' => self::PASSWORD,
            ])
        );
    }

    /** @param array<string, string> $fields */
    private function post(string $path, array $fields): ResponseInterface
    {
        return $this->app->handle($this->request('POST', self::HOST . $path)->withParsedBody($fields));
    }

    private function get(string $path): ResponseInterface
    {
        return $this->app->handle($this->request('GET', $path));
    }

    private function request(string $method, string $path): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest(
            $method,
            $path,
            ['REMOTE_ADDR' => '203.0.113.5']
        );
    }

    private function csrfFrom(ResponseInterface $response): string
    {
        $matched = preg_match('/name="_csrf" value="([a-f0-9]+)"/', (string) $response->getBody(), $m);
        self::assertSame(1, $matched, 'Expected a CSRF token in the response body.');

        return $m[1];
    }
}
