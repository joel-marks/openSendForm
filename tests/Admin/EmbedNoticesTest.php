<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Admin;

use OpenSendForm\AppFactory;
use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Config;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Tests\Support\AdminUiFieldWrapperAssertions;
use OpenSendForm\Tests\Support\FakeSession;
use OpenSendForm\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * What the admin panel says about the embed code on the website: which settings
 * change it, what a save did, and whether the last copied code is still current.
 * Everything here works without JavaScript; admin.js is tested in
 * tests/browser/embed-admin.mjs.
 */
final class EmbedNoticesTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery-staple';
    private const HOST = 'https://forms.example.test';
    private const OTHER = 'https://admin.example.test';
    private const UNCHANGED = 'Saved. Your website code has not changed.';
    private const CHANGED = 'Saved. Your website code has changed. Copy it again and update your website.';
    private const AMBER = 'The embed code on your website is out of date.';
    private const NEWER = 'Newer embed code is available. Your current code keeps working.';
    private const LEGACY = 'Embed code was improved in version 0.6.0. Copy it again to protect visitors when the connection fails.';

    private Database $db;
    private App $app;
    private FormRepository $forms;
    private string $csrf;
    private int $id;

    protected function setUp(): void
    {
        $this->db = Database::connect('sqlite::memory:');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();

        $hasher = new PasswordHasher(PASSWORD_BCRYPT);
        $this->forms = new FormRepository($this->db);
        $this->app = AppFactory::create(
            Config::fromValues(['APP_ENV' => 'dev', 'APP_SECRET' => 'embed-notices']),
            $this->db,
            null,
            new FixedClock(1_700_000_000),
            null,
            null,
            new FakeSession()
        );
        $this->id = (int) $this->forms->createForm('Contact', 'owner@example.com', ['https://example.com'])['id'];

        (new AdminRepository($this->db, $hasher, new RecoveryCodes($hasher)))
            ->createAdmin('boss@example.com', 'The Boss', self::PASSWORD);
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $this->page('/admin/login'), $m);
        $this->csrf = $m[1];
        $this->post('/admin/login', ['email' => 'boss@example.com', 'password' => self::PASSWORD]);
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $this->edit(), $m);
        $this->csrf = $m[1];
    }

    // --- a. Marked settings ----------------------------------------------------

    public function testTheSettingsThatChangeTheCodeAreMarked(): void
    {
        $page = $this->edit();

        self::assertSame(1, substr_count($this->text($page), 'Only settings marked changes embed code need new code on your website.'));
        self::assertMatchesRegularExpression('#Allow submissions without JavaScript <span[^>]*>changes embed code</span>#', $page);
        self::assertMatchesRegularExpression('#Website owner \(optional\) <span[^>]*>changes embed code</span>#', $page);
        self::assertMatchesRegularExpression('#Privacy policy \(recommended\) <span[^>]*>changes embed code</span>#', $page);
        self::assertMatchesRegularExpression('#Ask for consent with a tick box <span[^>]*>changes embed code</span>#', $page);
        self::assertMatchesRegularExpression('#Cloudflare Turnstile <span[^>]*>changes embed code</span>#', $page);

        $this->save(['allow_nojs' => '1']);
        AdminUiFieldWrapperAssertions::assertNoOrphanControls($this->edit(), 'form edit');

        // A form that does not exist yet has no embed code to change.
        self::assertStringNotContainsString('changes embed code', $this->page('/admin/forms/new'));
    }

    // --- c. After saving -------------------------------------------------------

    /**
     * @dataProvider saves
     * @param array<string, string> $before
     * @param array<string, string> $after
     */
    public function testSavingSaysWhetherTheWebsiteCodeChanged(array $before, array $after, bool $changed): void
    {
        if (isset($before['turnstile'])) {
            $this->forms->setTurnstile($this->id, 'site', 'secret');
        }
        unset($before['turnstile']);
        $this->save($before);
        $this->edit();

        $response = $this->save($after);
        self::assertSame('/admin/forms/' . $this->id . '/edit', $response->getHeaderLine('Location'));
        $page = $this->edit();

        self::assertStringContainsString($changed ? self::CHANGED : self::UNCHANGED, $page);
        self::assertStringNotContainsString($changed ? self::UNCHANGED : self::CHANGED, $page);
        self::assertSame($changed, str_contains($page, '/edit#embed">Go to the embed code</a>'));
        self::assertStringNotContainsString('Saved.', $this->edit());
    }

    /** @return array<string, array{array<string, string>, array<string, string>, bool}> */
    public static function saves(): array
    {
        $keep = ['turnstile_sitekey' => 'site'];

        return [
            'name and confetti'              => [[], ['name' => 'Other', 'confetti' => '1'], false],
            'without JavaScript'             => [[], ['allow_nojs' => '1'], true],
            'without JavaScript, Turnstile'  => [['turnstile' => '1'] + $keep, $keep + ['allow_nojs' => '1'], false],
            'Turnstile off'                  => [['turnstile' => '1'] + $keep, [], true],
            'Turnstile stays on'             => [['turnstile' => '1'] + $keep, $keep + ['name' => 'Other'], false],
            'website owner'                  => [[], ['website_owner' => 'Example Ltd'], true],
            'website owner, only spaces'     => [['website_owner' => 'Example Ltd'], ['website_owner' => ' Example  Ltd '], false],
            'privacy policy'                 => [[], ['privacy_url' => 'https://example.com/privacy'], true],
            'privacy policy removed'         => [['privacy_url' => 'https://example.com/privacy'], [], true],
            'tick box on'                    => [[], ['consent' => '1'], true],
            'tick box off'                   => [['consent' => '1'], [], true],
            'text of the tick box'           => [['consent' => '1'], ['consent' => '1', 'consent_label' => 'Yes.'], true],
            'text without the tick box'      => [[], ['consent_label' => 'Yes.'], false],
            'Turnstile off, option on'       => [['turnstile' => '1', 'allow_nojs' => '1'] + $keep, ['allow_nojs' => '1'], true],
        ];
    }

    // --- d. and e. The last copied code ----------------------------------------

    public function testANewFormThatWasNeverCopiedGetsNoWarning(): void
    {
        $this->assertNotices($this->edit(), []);
        $this->save(['website_owner' => 'Example Ltd']);
        $this->edit();
        $this->assertNotices($this->edit(), []);
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms'));
    }

    public function testAChangeAfterCopyingIsShownUntilTheCodeIsCopiedAgain(): void
    {
        $this->copy();
        self::assertStringContainsString('Noted.', $this->edit());
        $this->assertNotices($this->edit(), []);

        $this->save(['website_owner' => 'Example Ltd']);
        $this->edit();
        $page = $this->edit();
        $this->assertNotices($page, [self::AMBER]);
        $notice = $this->notice($page);
        self::assertStringContainsString('(website owner)', $notice);
        self::assertStringContainsString('Example Ltd will use', $notice);
        self::assertStringContainsString('would overwrite your own fields', $notice);
        // Nothing else changed, so nothing else is offered.
        self::assertSame(1, substr_count($notice, 'data-copied-part'));
        self::assertStringNotContainsString('openSendForm starter', $notice);
        self::assertStringContainsString('embed code changed', $this->page('/admin/forms'));

        // Back to what the website has: nothing to do.
        $this->save([]);
        $page = $this->edit();
        self::assertStringContainsString(self::UNCHANGED, $page);
        $this->assertNotices($page, []);

        $this->save(['website_owner' => 'Example Ltd']);
        $this->copy('embed-up-to-date');
        $this->edit();
        $this->assertNotices($this->edit(), []);
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms'));
    }

    public function testEveryChangedLineIsOfferedSeparately(): void
    {
        $this->copy();
        $this->save(['allow_nojs' => '1']);
        $notice = $this->notice($this->edit());
        self::assertStringContainsString('(sending without JavaScript)', $notice);
        self::assertStringContainsString('method=&quot;post&quot; data-osf-nojs', $notice);
        self::assertStringContainsString('&lt;button type=&quot;submit&quot;&gt;Send&lt;/button&gt;', $notice);
        self::assertStringContainsString('Remove this line', $notice);
        self::assertStringContainsString('This form needs JavaScript.', $notice);

        $this->copy('embed-up-to-date');
        $this->save(['website_owner' => 'Example Ltd']);
        $notice = $this->notice($this->edit());
        self::assertStringContainsString('(website owner)', $notice);
        self::assertStringContainsString('A new line above the button', $notice);
        self::assertStringContainsString('&lt;button type=&quot;submit&quot; disabled&gt;', $notice);
        self::assertStringNotContainsString('Remove this line', $notice);
    }

    public function testTurningTurnstileOnOrOffIsShownUntilTheCodeIsCopiedAgain(): void
    {
        $this->copy();
        $this->forms->setTurnstile($this->id, 'site', 'secret');
        $notice = $this->notice($this->edit());
        self::assertStringContainsString('(Turnstile)', $notice);
        self::assertStringContainsString('data-osf-load=&quot;focus&quot; data-osf-turnstile&gt;', $notice);
        self::assertSame(1, substr_count($notice, 'data-copied-part'));
        self::assertStringContainsString('embed code changed', $this->page('/admin/forms'));

        $this->copy('embed-up-to-date');
        self::assertTrue($this->form()['embed_copied']['turnstile']);
        $this->edit();
        $this->assertNotices($this->edit(), []);

        $this->forms->setTurnstile($this->id, null, null);
        $notice = $this->notice($this->edit());
        self::assertStringContainsString('(Turnstile)', $notice);
        self::assertStringNotContainsString('data-osf-turnstile', $notice);
    }

    // --- The notice and the consent tick box ------------------------------------

    /**
     * After copying, each change offers its own lines and nothing else, until it is copied.
     *
     * @dataProvider privacyChanges
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @param array<int, string>    $offered
     */
    public function testEachPrivacySettingOffersItsOwnLines(array $before, array $after, array $offered, ?string $removed): void
    {
        $this->save($before);
        $this->copy();
        $this->edit();
        $this->assertNotices($this->edit(), []);

        $this->save($after);
        $this->edit();
        $page = $this->edit();
        $this->assertNotices($page, [self::AMBER]);
        $notice = $this->notice($page);
        self::assertSame(count($offered), substr_count($notice, 'data-copied-part'), $notice);
        foreach ($offered as $part) {
            self::assertStringContainsString($part, html_entity_decode($notice, ENT_QUOTES));
        }
        self::assertSame($removed !== null, str_contains($notice, 'Remove this line'));
        self::assertStringContainsString((string) $removed, html_entity_decode($notice, ENT_QUOTES));
        self::assertStringContainsString('embed code changed', $this->page('/admin/forms'));

        // Going back needs nothing; copying ends it.
        $this->save($before);
        $this->edit();
        $this->assertNotices($this->edit(), []);
        $this->save($after);
        $this->copy();
        $this->edit();
        $this->assertNotices($this->edit(), []);
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms'));
    }

    /** @return array<string, array{array<string, string>, array<string, string>, array<int, string>, ?string}> */
    public static function privacyChanges(): array
    {
        $owner = ['website_owner' => 'Example Ltd'];
        $policy = ['privacy_url' => '/privacy'];
        $box = '<label><input type="checkbox" name="consent" value="yes" required> ';

        return [
            'owner' => [[], $owner, ['<p data-osf-notice>Example Ltd will use'], null],
            'owner removed' => [$owner, [], ['<p data-osf-notice>We will use'], null],
            'policy' => [$owner, $owner + $policy, ['<a href="/privacy"'], null],
            'box on' => [[], ['consent' => '1'], [$box . 'I agree that you may'], null],
            'box off' => [$owner + ['consent' => '1'], $owner, [], $box . 'I agree that Example Ltd may'],
            'box text' => [['consent' => '1'], ['consent' => '1', 'consent_label' => 'Yes.'], [$box . 'Yes.</label>'], null],
            'owner, in both' => [['consent' => '1'], $owner + ['consent' => '1'],
                [$box . 'I agree that Example Ltd', '<p data-osf-notice>Example Ltd will use'], null],
        ];
    }

    /** Code that was copied before the notice existed has none, and keeps working. */
    public function testCodeFromBeforeTheNoticeIsNotOutOfDateUntilASettingIsUsed(): void
    {
        $this->copy();
        $this->edit();
        $record = array_diff_key($this->form()['embed_copied'], ['owner' => 1, 'privacy' => 1, 'consent' => 1]);
        $record['fingerprint'] = hash('sha256', 'code without a notice');
        $this->forms->setEmbedCopied($this->id, $record);
        $this->assertNotices($this->edit(), [self::NEWER]);

        $this->save(['website_owner' => 'Example Ltd']);
        $this->assertNotices($this->edit(), [self::AMBER]);
    }

    public function testThePolicyIsAPathInTheCodeAfterTheWebsiteAddress(): void
    {
        $prefix = fn (): string => preg_match('#<span class="osf-prefix"([^>]*)>([^<]*)</span>#', $this->edit(), $m) === 1
            ? (str_contains($m[1], ' hidden') ? '' : $m[2]) : 'none';
        self::assertStringContainsString('Privacy policy (recommended)', $this->edit());
        self::assertSame('https://example.com', $prefix());

        $this->save(['privacy_url' => 'https://example.com/legal/privacy']);
        self::assertSame('/legal/privacy', $this->form()['privacy_url']);
        self::assertStringContainsString('&lt;a href=&quot;/legal/privacy&quot;', $this->edit());
        self::assertSame('https://example.com', $prefix());

        $this->save(['privacy_url' => 'https://policies.example.org/shop']);
        self::assertSame('', $prefix());

        // Saved by an older version: the settings can be saved without changing it.
        $this->db->execute("UPDATE forms SET privacy_url = 'https://example.com/privacy'");
        $this->save(['privacy_url' => 'https://example.com/privacy', 'name' => 'Other']);
        self::assertSame('https://example.com/privacy', $this->form()['privacy_url']);
        self::assertStringContainsString('Most contact forms do not need this.', $this->text($this->edit()));
        self::assertDoesNotMatchRegularExpression('/id="consent"[^>]*checked/', $this->edit());
    }

    public function testAWebsiteAddressWithoutHttpsIsAccepted(): void
    {
        $this->save(['origins' => "Example.com\r\nhttp://localhost:5173"]);
        self::assertSame(['https://example.com', 'http://localhost:5173'], $this->form()['allowed_origins']);
    }

    public function testAWrongAddressSavesNothingAndKeepsTheInput(): void
    {
        $evil = '"><script>alert(1)</script>';
        $response = $this->post('/admin/forms/' . $this->id, ['name' => 'Other', 'website_owner' => $evil,
            'consent' => '1', 'consent_label' => $evil, 'privacy_url' => 'javascript:alert(1)'] + self::fields());
        self::assertSame(422, $response->getStatusCode());
        $page = (string) $response->getBody();
        self::assertStringContainsString('must be a page on your website, such as /privacy', $page);
        self::assertStringContainsString('value="javascript:alert(1)"', $page);
        self::assertStringNotContainsString('<script>alert', $page);
        self::assertSame(['Contact', null, 0], [$this->form()['name'], $this->form()['website_owner'], $this->form()['consent']]);

        // On a new form too: none is made.
        $count = count($this->forms->listForms());
        self::assertSame(422, $this->post('/admin/forms', ['privacy_url' => 'http://example.com'] + self::fields())->getStatusCode());
        self::assertCount($count, $this->forms->listForms());
        $this->post('/admin/forms', $keep = ['website_owner' => $evil, 'privacy_url' => 'https://example.com/p', 'consent' => '1'] + self::fields());
        self::assertSame($keep['website_owner'], $this->forms->listForms()[0]['website_owner']);
        self::assertStringNotContainsString('<script>alert', $this->page('/admin/forms/' . $this->forms->listForms()[0]['id'] . '/edit'));
    }

    /** Code copied before format 2 does not say whether Turnstile was on, and works either way. */
    public function testCodeCopiedBeforeFormatTwoIsNeverCalledOutOfDateForTurnstile(): void
    {
        $this->copy();
        $this->edit();
        $this->copiedBeforeAnUpgrade();
        $record = $this->form()['embed_copied'];
        unset($record['turnstile']);
        $this->forms->setEmbedCopied($this->id, $record);

        $this->assertNotices($this->edit(), [self::NEWER]);
        $this->forms->setTurnstile($this->id, 'site', 'secret');
        $this->assertNotices($this->edit(), [self::NEWER]);
    }

    public function testCopyingIsRecordedOnlyWithATokenAndForTheCurrentCode(): void
    {
        $url = '/admin/forms/' . $this->id . '/embed/copied';
        $json = ['Accept' => 'application/json'];
        $old = $this->fingerprint($this->edit());

        self::assertSame(400, $this->send($url, ['_csrf' => 'wrong', 'fingerprint' => $old], $json)->getStatusCode());
        self::assertSame(404, $this->post('/admin/forms/999/embed/copied', ['fingerprint' => $old], $json)->getStatusCode());
        self::assertSame(409, $this->post($url, [], $json)->getStatusCode());
        self::assertNull($this->form()['embed_copied']);

        // Changed in another tab after this page was opened.
        $this->save(['website_owner' => 'Example Ltd']);
        self::assertSame(409, $this->post($url, ['fingerprint' => $old], $json)->getStatusCode());
        $this->post($url, ['fingerprint' => $old]);
        self::assertStringContainsString('has changed since you opened this page', $this->edit());
        self::assertNull($this->form()['embed_copied']);

        self::assertSame(204, $this->post($url, ['fingerprint' => $this->fingerprint($this->edit())], $json)->getStatusCode());
        self::assertSame('Example Ltd', $this->form()['embed_copied']['owner']);
        self::assertSame(self::HOST, $this->form()['embed_copied']['url']);
    }

    // --- f. An upgrade ---------------------------------------------------------

    public function testAnUpgradeThatOnlyChangesTheStarterIsNoWarning(): void
    {
        $this->copy();
        $this->edit();
        $this->copiedBeforeAnUpgrade();
        $this->assertNotices($this->edit(), [self::NEWER]);
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms'));

        // Together with a changed setting, the script is one of the parts.
        $this->save(['website_owner' => 'Example Ltd']);
        $page = $this->edit();
        $this->assertNotices($page, [self::AMBER]);
        self::assertStringContainsString('The script', $this->notice($page));
        self::assertStringContainsString('improved in an upgrade', $this->notice($page));

        $this->save([]);
        $this->copy();
        $this->assertNotices($this->edit(), []);
    }

    /** The address is in the website's code and works on, so new code is only an improvement. */
    public function testAFormThatHadAContactEmailHasNewerCodeAndNoWarning(): void
    {
        $this->copy();
        $record = $this->form()['embed_copied'];
        self::assertArrayNotHasKey('contact', $record);
        $this->forms->setEmbedCopied($this->id, ['contact' => 'hi@example.com', 'fingerprint' => str_repeat('0', 64)] + $record);
        $this->edit();

        $this->assertNotices($this->edit(), [self::NEWER]);
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms'));
        $this->save(['name' => 'Other']);
        $this->assertNotices($this->edit(), [self::NEWER]);
    }

    // --- g. Forms from before 0.6.0 --------------------------------------------

    public function testAFormFromBeforeThisReleaseIsAdvisedOnceUntilDismissedOrCopied(): void
    {
        $this->db->execute('UPDATE forms SET embed_notice = 1');
        $this->assertNotices($this->edit(), [self::LEGACY]);
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms'));

        $dismiss = '/admin/forms/' . $this->id . '/embed/dismiss';
        $this->send($dismiss, ['_csrf' => 'wrong']);
        $this->edit();
        $this->assertNotices($this->edit(), [self::LEGACY]);
        $this->post($dismiss, []);
        $this->assertNotices($this->edit(), []);

        $this->db->execute('UPDATE forms SET embed_notice = 1');
        $this->copy();
        $this->edit();
        $this->assertNotices($this->edit(), []);
    }

    /** One button for a website that has the new code already, without JavaScript too. */
    public function testEveryNoticeAboutNewCodeCanBeAnsweredWithMyWebsiteIsUpToDate(): void
    {
        $button = 'My website is up to date</button>';
        self::assertStringNotContainsString($button, $this->edit());

        $states = [
            self::LEGACY => fn () => $this->db->execute('UPDATE forms SET embed_notice = 1'),
            self::NEWER => fn () => $this->copiedBeforeAnUpgrade(),
            self::AMBER => fn () => $this->save(['website_owner' => 'Example Ltd']),
        ];
        foreach ($states as $notice => $make) {
            $make();
            $this->edit();
            $page = $this->edit();
            $this->assertNotices($page, [$notice]);
            self::assertSame(1, substr_count($page, $button), $notice);
            self::assertStringNotContainsString('I have copied it', $page);

            $this->copy('embed-up-to-date');
            self::assertStringContainsString('Noted.', $this->edit());
            $this->assertNotices($this->edit(), []);
            self::assertStringNotContainsString($button, $this->edit());
        }
    }

    public function testTheMigrationMarksOnlyFormsThatExistAlready(): void
    {
        $folder = sys_get_temp_dir() . '/osf-migrate-' . bin2hex(random_bytes(4));
        mkdir($folder);
        $files = glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: [];
        foreach ($files as $file) {
            if (!str_starts_with(basename($file), '014')) {
                copy($file, $folder . '/' . basename($file));
            }
        }
        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, $folder))->migrate();
        array_map('unlink', glob($folder . '/*') ?: []);
        rmdir($folder);
        $db->execute("INSERT INTO forms (form_key, name, recipient_email, allowed_origins, created_at, updated_at)
            VALUES ('osf_old', 'Old', 'a@example.com', '[]', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $repo = new FormRepository($db);

        // For a moment during the upgrade, new code reads the old table.
        $before = $repo->listForms()[0];
        self::assertSame([0, null, 0], [$before['confetti'], $before['embed_copied'], $before['embed_notice']]);

        (new MigrationRunner($db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $new = $repo->createForm('New', 'a@example.com', ['https://example.com']);
        self::assertSame(1, $repo->findById(1)['embed_notice']);
        self::assertSame(0, $repo->findById(1)['confetti']);
        self::assertSame(0, $new['embed_notice']);
    }

    // --- h. Another address ----------------------------------------------------

    public function testAnotherAdminAddressIsANoteAndNotAChange(): void
    {
        $this->copy();
        $this->edit();
        $page = $this->edit(self::OTHER);
        $this->assertNotices($page, []);
        $text = $this->text($page);
        self::assertStringContainsString('You opened this page at ' . self::OTHER, $text);
        self::assertStringContainsString('last copied uses ' . self::HOST, $text);
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms', self::OTHER));
        self::assertStringNotContainsString('You opened this page at', $this->text($this->edit()));

        // A real change is still noticed there, for the address that the website uses.
        $this->save(['website_owner' => 'Example Ltd'], self::OTHER);
        $page = $this->edit(self::OTHER);
        $this->assertNotices($page, [self::AMBER]);
        self::assertStringNotContainsString(self::OTHER, $this->notice($page));

        // Copying the parts keeps the address; copying the full code takes the new one.
        $this->copy('embed-up-to-date', self::OTHER);
        self::assertSame(self::HOST, $this->form()['embed_copied']['url']);
        $this->copy('embed-copied', self::OTHER);
        self::assertSame(self::OTHER, $this->form()['embed_copied']['url']);
        self::assertStringNotContainsString('You opened this page at', $this->text($this->edit(self::OTHER)));
    }

    // --- Confetti ----------------------------------------------------------------

    public function testConfettiIsOffByDefaultAndSaved(): void
    {
        foreach ([$this->page('/admin/forms/new'), $this->edit()] as $page) {
            self::assertStringContainsString('Celebrate with confetti when a message is sent', $page);
            self::assertDoesNotMatchRegularExpression('/id="confetti"[^>]*checked/', $page);
        }
        $this->save(['confetti' => '1']);
        self::assertSame(1, $this->form()['confetti']);
        self::assertMatchesRegularExpression('/id="confetti"[^>]*checked/', $this->edit());
        $this->save([]);
        self::assertSame(0, $this->form()['confetti']);

        $this->post('/admin/forms', ['name' => 'Party', 'confetti' => '1'] + self::fields());
        self::assertSame(1, $this->forms->listForms()[0]['confetti']);
    }

    // --- Helpers -----------------------------------------------------------------

    /** @param array<int, string> $expected */
    private function assertNotices(string $page, array $expected): void
    {
        $text = $this->text($page);
        foreach ([self::AMBER, self::NEWER, self::LEGACY] as $notice) {
            self::assertSame(in_array($notice, $expected, true) ? 1 : 0, substr_count($text, $notice), $notice);
        }
    }

    private function copiedBeforeAnUpgrade(): void
    {
        $record = $this->form()['embed_copied'];
        $record['fingerprint'] = hash('sha256', 'older code');
        $record['script'] = hash('sha256', 'older script');
        $this->forms->setEmbedCopied($this->id, $record);
    }

    private function copy(string $form = 'embed-copied', string $host = self::HOST): void
    {
        $page = $this->edit($host);
        $response = $this->post(
            '/admin/forms/' . $this->id . '/embed/copied',
            ['fingerprint' => $this->fingerprint($page, $form)],
            [],
            $host
        );
        self::assertSame(302, $response->getStatusCode());
    }

    private function fingerprint(string $page, string $form = 'embed-copied'): string
    {
        self::assertSame(1, preg_match('/<form id="' . $form . '".*?name="fingerprint" value="([a-f0-9]{64})"/s', $page, $m));

        return $m[1];
    }

    private function notice(string $page): string
    {
        self::assertSame(1, preg_match('/<section id="embed-notice".*?<\/section>/s', $page, $m));

        return $m[0];
    }

    private function text(string $page): string
    {
        return (string) preg_replace('/\s+/', ' ', strip_tags($page));
    }

    /** @return array<string, mixed> */
    private function form(): array
    {
        return $this->forms->findById($this->id) ?? [];
    }

    /** @return array<string, string> */
    private static function fields(): array
    {
        return ['name' => 'Contact', 'recipient' => 'owner@example.com', 'origins' => 'https://example.com',
            'retention_days' => '4', 'is_active' => '1'];
    }

    /** @param array<string, string> $fields */
    private function save(array $fields, string $host = self::HOST): ResponseInterface
    {
        $response = $this->post('/admin/forms/' . $this->id, $fields + self::fields(), [], $host);
        self::assertSame(302, $response->getStatusCode(), (string) $response->getBody());

        return $response;
    }

    private function edit(string $host = self::HOST): string
    {
        return $this->page('/admin/forms/' . $this->id . '/edit', $host);
    }

    private function page(string $path, string $host = self::HOST): string
    {
        return (string) $this->app->handle((new ServerRequestFactory())
            ->createServerRequest('GET', $host . $path, ['REMOTE_ADDR' => '203.0.113.5']))->getBody();
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     */
    private function post(string $path, array $fields, array $headers = [], string $host = self::HOST): ResponseInterface
    {
        return $this->send($path, ['_csrf' => $this->csrf] + $fields, $headers, $host);
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     */
    private function send(string $path, array $fields, array $headers = [], string $host = self::HOST): ResponseInterface
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $host . $path, ['REMOTE_ADDR' => '203.0.113.5'])
            ->withParsedBody($fields);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->app->handle($request);
    }
}
