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
 * The per-form "Add this form to your website" panel and the settings on the admin form-edit screen (Increment 7).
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

        self::assertStringContainsString('Add this form to your website', $body);
        // By default nothing in the snippet can take a visitor to this address.
        self::assertStringNotContainsString('/v1/form/' . $key . '/submit', $body);
        self::assertStringContainsString('&lt;button type=&quot;submit&quot; disabled&gt;', $body);
        self::assertStringContainsString('This form needs JavaScript.', $body);
        self::assertStringContainsString('data-osf-key=&quot;' . $key . '&quot;', $body);
        self::assertStringContainsString('data-osf-url=&quot;' . self::HOST . '&quot;', $body);
        self::assertStringContainsString('data-osf-embed=&quot;2&quot;', $body);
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

    public function testThePanelHasExactlyTheseTexts(): void
    {
        $form = $this->forms->createForm('Contact', 'a@example.com', ['https://example.com']);
        $this->login();

        $panel = $this->panel((string) $this->get(self::HOST . '/admin/forms/' . $form['id'] . '/edit')->getBody());
        self::assertMatchesRegularExpression('#<pre id="embed-code" tabindex="0"[^>]*><code data-copied-form="embed-copied">&lt;form#', $panel);
        self::assertStringContainsString('href="https://opensendform.com/guides/embed/"', $panel);
        self::assertStringContainsString('href="https://opensendform.com/guides/build-with-ai/"', $panel);
        // Buttons that need JavaScript are hidden until admin.js shows them.
        self::assertSame(3, preg_match_all('/<button [^>]* hidden>/', $panel));
        self::assertSame(3, substr_count($panel, '<button '));

        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('#<pre.*?</pre>#s', '[code]', $panel))));
        self::assertSame(
            'Add this form to your website Copy the code. Paste it into your page where the form should appear.'
            . ' Publish the page. You can change the fields and labels. Leave the rest as it is. Full guide [code]'
            . ' Copy the embed code Show less Using an AI tool to build your site? Copy AI instructions How it works',
            $text
        );
    }

    private function panel(string $body): string
    {
        self::assertSame(1, preg_match('#<section id="embed" .*?</section>#s', $body, $m));

        return $m[0];
    }

    public function testTheSettingsAreInFiveGroups(): void
    {
        $form = $this->forms->createForm('Contact', 'a@example.com', ['https://example.com']);
        $this->login();
        foreach (['new', $form['id'] . '/edit'] as $page) {
            $body = (string) $this->get(self::HOST . '/admin/forms/' . $page)->getBody();
            preg_match('#<form method="post" action="/admin/forms.*?</form>#s', $body, $m);
            preg_match_all('#<h2[^>]*>([^<]+)</h2>|<(?:input|textarea)[^>]* id="(\w+)"#', $m[0] ?? '', $found, PREG_SET_ORDER);
            $names = array_map(static fn (array $hit): string => $hit[2] ?? $hit[1], $found);
            self::assertSame([
                'The form', 'name', 'origins', 'is_active',
                'Delivery', 'recipient', ...($page === 'new' ? [] : ['current_password']),
                'retention_days_1', 'retention_days_2', 'retention_days_3', 'retention_days_4', 'retention_days_5',
                'Spam protection', 'allow_nojs_kept', 'allow_nojs', 'turnstile_sitekey', 'turnstile_secret',
                'Privacy', 'website_owner', 'privacy_url', 'consent', 'consent_label',
                'Extras', 'contact_email', 'confetti',
            ], $names);
            $text = (string) preg_replace('/\s+/', ' ', strip_tags($body));
            foreach ([
                'Messages are sent here. Visitors never see this address.',
                'The form only works on these websites. One per line, starting with https://',
                'Lets visitors without JavaScript send messages. Reduces spam protection.',
            ] as $help) {
                self::assertStringContainsString($help, $text);
            }
            self::assertStringNotContainsStringIgnoringCase('allowed origin', $body);
        }
    }

    /** Greyed out while Turnstile is on, and the saved value survives. */
    public function testTurnstileGreysOutSendingWithoutJavaScriptAndKeepsItsValue(): void
    {
        $this->login();
        foreach ([true, false] as $allowed) {
            $id = (int) $this->forms->createForm('Contact', 'a@example.com', ['https://example.com'], 3, true, $allowed)['id'];
            self::assertFalse($this->nojsField($id)['off']);

            $this->forms->setTurnstile($id, 'site', 'secret');
            $field = $this->nojsField($id);
            self::assertSame(['off' => true, 'checked' => $allowed], array_slice($field, 0, 2));

            // As the browser sends it: nothing for the greyed out box, only what is kept for it.
            $fields = ['name' => 'Contact', 'recipient' => 'a@example.com', 'origins' => 'https://example.com',
                'retention_days' => '3', 'is_active' => '1'] + $field['sent'];
            $edit = '/admin/forms/' . $id;
            $csrf = $this->csrfFrom($this->get(self::HOST . $edit . '/edit'));
            $this->post($edit, ['_csrf' => $csrf, 'turnstile_sitekey' => 'site'] + $fields);
            self::assertSame((int) $allowed, $this->forms->findById($id)['allow_nojs']);
            self::assertSame('secret', $this->forms->findById($id)['turnstile_secret']);

            // Turnstile off without JavaScript in the browser.
            $this->post($edit, ['_csrf' => $csrf, 'turnstile_sitekey' => ''] + $fields);
            self::assertSame((int) $allowed, $this->forms->findById($id)['allow_nojs']);
            self::assertSame(['off' => false, 'checked' => $allowed], array_slice($this->nojsField($id), 0, 2));
        }
    }

    /** @return array{off: bool, checked: bool, sent: array<string, string>} */
    private function nojsField(int $id): array
    {
        $body = (string) $this->get(self::HOST . '/admin/forms/' . $id . '/edit')->getBody();
        self::assertSame(1, preg_match('#<div class="osf-field([^"]*)" data-nojs-field>.*?</div>#s', $body, $m));
        preg_match('#<input type="checkbox"[^>]*>#', $m[0], $box);
        preg_match('#<input type="hidden"[^>]*>#', $m[0], $kept);
        $off = str_contains($box[0], ' disabled');
        self::assertSame($off, $m[1] !== '');
        self::assertSame($off, str_contains($m[0], 'data-nojs-help hidden'));
        self::assertSame(!$off, str_contains($m[0], 'data-nojs-off hidden'));
        self::assertStringContainsString('>Not available with Turnstile, which needs JavaScript.<', $m[0]);

        return ['off' => $off, 'checked' => str_contains($box[0], ' checked'),
            'sent' => str_contains($kept[0], ' disabled') ? [] : ['allow_nojs' => '1']];
    }

    public function testAFormAllowedWithoutJavaScriptKeepsItsAction(): void
    {
        $form = $this->forms->createForm('Contact', 'a@example.com', ['https://example.com'], 3, true, true);
        $this->login();

        $body = (string) $this->get(self::HOST . '/admin/forms/' . $form['id'] . '/edit')->getBody();

        self::assertStringContainsString(
            'action=&quot;' . self::HOST . '/v1/form/' . $form['form_key'] . '/submit&quot; method=&quot;post&quot; data-osf-nojs',
            $body
        );
        self::assertStringNotContainsString('disabled&gt;', $body);
    }

    public function testTurnstileOnGivesTheDefaultCodeEvenWhenAllowedWithoutJavaScript(): void
    {
        $form = $this->forms->createForm('Contact', 'a@example.com', ['https://example.com'], 3, true, true);
        $this->forms->setTurnstile((int) $form['id'], 'site', 'secret');
        $this->login();

        $body = (string) $this->get(self::HOST . '/admin/forms/' . $form['id'] . '/edit')->getBody();
        $code = (string) strstr($body, 'id="embed"');

        self::assertStringNotContainsString('action=&quot;', $code);
        self::assertStringNotContainsString('data-osf-nojs', (string) strstr($code, '&lt;/form&gt;', true));
        self::assertStringContainsString('&lt;button type=&quot;submit&quot; disabled&gt;', $code);
        self::assertStringContainsString('This form needs JavaScript.', $code);
        $this->forms->setTurnstile((int) $form['id'], null, null);
        $body = (string) $this->get(self::HOST . '/admin/forms/' . $form['id'] . '/edit')->getBody();
        self::assertStringContainsString('method=&quot;post&quot; data-osf-nojs', $body);
    }

    public function testTheContactEmailIsSavedCheckedAndPutInTheEmbedCode(): void
    {
        $this->login();
        $page = $this->get(self::HOST . '/admin/forms/new');
        self::assertStringContainsString('A public address that visitors can write to if the form cannot connect.', (string) $page->getBody());
        $fields = [
            '_csrf' => $this->csrfFrom($page), 'name' => 'Contact', 'recipient' => 'private@example.com',
            'origins' => 'https://example.com', 'retention_days' => '4', 'is_active' => '1',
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

    public function testTheAiInstructionsCanBeCopiedButAreNotShown(): void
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
        self::assertSame(1, substr_count($panel, 'Add an openSendForm form to a website'));
        self::assertStringContainsString('Copy AI instructions', $panel);
        self::assertStringNotContainsString('private@example.com', $panel);
        self::assertStringNotContainsString('turnstile-secret-value', $body);
    }

    public function testNewFormScreenHasNoEmbedPanel(): void
    {
        $this->login();

        $body = (string) $this->get(self::HOST . '/admin/forms/new')->getBody();

        self::assertStringNotContainsString('Add this form to your website', $body);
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
