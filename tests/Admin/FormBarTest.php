<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Admin;

use OpenSendForm\AppFactory;
use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Config;
use OpenSendForm\Embed\EmbedCode;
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
 * The bar on a form's page and what it is based on: which settings change the embed
 * code, what a save did, and whether the website still has the current code.
 * Everything here works without JavaScript; admin.js is tested in
 * tests/browser/form-page.mjs.
 */
final class FormBarTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery-staple';
    private const HOST = 'https://forms.example.test';
    private const OTHER = 'https://admin.example.test';
    private const UNSAVED = 'Unsaved changes.';
    private const NEEDS = 'Your website needs the new code.';
    private const NEWER = 'Newer code is available. Your current code keeps working.';
    private const SAVED = 'Saved.';
    private const ALL = 'Replace all of the code. Fields that you changed can stay.';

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

    public function testTheSettingsAreNotMarkedAndANewFormHasNoBar(): void
    {
        $this->save(['allow_nojs' => '1']);
        $page = $this->edit();
        self::assertStringNotContainsString('changes embed code', $page);
        AdminUiFieldWrapperAssertions::assertNoOrphanControls($page, 'form edit');

        $new = $this->page('/admin/forms/new');
        self::assertStringNotContainsString('data-form-bar', $new);
        self::assertStringNotContainsString('data-form-actions', $new);
        self::assertStringContainsString('<button type="submit">Create form</button>', $new);
        // Without JavaScript an existing form is saved with the button at the bottom.
        self::assertMatchesRegularExpression('#<div class="osf-actions" data-form-actions>\s*<button type="submit">Save</button>#', $page);
    }

    // --- c. After saving -------------------------------------------------------

    /**
     * @dataProvider saves
     * @param array<string, string> $before
     * @param array<string, string> $after
     */
    public function testSavingSaysSavedOnceOrAsksForTheNewCode(array $before, array $after, bool $changed): void
    {
        if (isset($before['turnstile'])) {
            $this->forms->setTurnstile($this->id, 'site', 'secret');
        }
        unset($before['turnstile']);
        $this->save($before);
        $this->copy();
        $this->edit();

        $response = $this->save($after);
        self::assertSame('/admin/forms/' . $this->id . '/edit', $response->getHeaderLine('Location'));
        $page = $this->edit();

        // With new code for the website, Saved is only for screen readers.
        $this->assertBar($page, ...($changed ? [self::NEEDS, self::SAVED] : [self::SAVED]));
        self::assertSame($changed, str_contains($page, '<span class="osf-visually-hidden" role="status">Saved. </span>'));
        $this->assertBar($this->edit(), ...($changed ? [self::NEEDS] : []));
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

    public function testARefusedSaveKeepsTheInputAndStaysUnsaved(): void
    {
        $this->copy();
        $this->save(['website_owner' => 'Example Ltd']);
        $this->edit();
        $response = $this->post('/admin/forms/' . $this->id, ['name' => 'Typed', 'privacy_url' => 'ftp://x'] + self::fields());
        self::assertSame(422, $response->getStatusCode());
        $page = (string) $response->getBody();

        // More important than the new code, which waits behind it.
        $this->assertBar($page, self::UNSAVED);
        $bar = $this->bar($page);
        self::assertStringContainsString('<button type="submit" form="form-settings" class="osf-btn-sm">Save</button>', $bar);
        self::assertStringContainsString('<a href="/admin/forms/' . $this->id . '/edit" role="button" class="secondary osf-btn-sm" data-discard>Discard</a>', $bar);
        self::assertStringContainsString('role="alert"', $page);
        self::assertStringContainsString('value="Typed"', $page);
        self::assertStringContainsString('<h1>Contact</h1>', $page);
        self::assertMatchesRegularExpression('#<title>[^<]*Contact[^<]*</title>#', $page);
        // What admin.js compares with is what is saved.
        self::assertSame('Contact', $this->savedSettings($page)['fields']['name']);
        self::assertSame('', $this->savedSettings($page)['fields']['privacy_url']);
    }

    /** admin.js needs the saved values, and never gets the Turnstile secret. */
    public function testTheSavedValuesAreOnThePageWithoutTheSecret(): void
    {
        $this->forms->setTurnstile($this->id, 'site', 'very-secret');
        $this->copy();
        $this->save(['turnstile_sitekey' => 'site', 'consent' => '1', 'website_owner' => '"><b>', 'allow_nojs' => '1']);
        $page = $this->edit();
        $saved = $this->savedSettings($page);

        self::assertStringNotContainsString('very-secret', $page);
        self::assertStringNotContainsString('"><b>', $page);
        self::assertTrue($saved['fields']['turnstile_on']);
        self::assertSame('', $saved['fields']['turnstile_secret']);
        self::assertSame([false, true, '"><b>', '', 'I agree that "><b> may use my details to respond to my message.'], $saved['code']);
        self::assertSame([false, true, '', '', ''], $saved['website']);
        foreach (array_keys($saved['fields']) as $name) {
            self::assertMatchesRegularExpression('/ name="' . $name . '"/', $page, $name);
        }
    }

    // --- The code that the website has --------------------------------------------

    public function testAFormThatWasNeverCopiedHasNothingToSay(): void
    {
        $this->assertBar($this->edit());
        $this->save(['website_owner' => 'Example Ltd']);
        $this->assertBar($this->edit(), self::SAVED);
        $this->assertBar($this->edit());
        self::assertSame([], $this->savedSettings($this->edit())['website']);
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms'));
    }

    public function testNewCodeIsAskedForUntilMarkAsDone(): void
    {
        $this->copy();
        $this->edit();
        $this->assertBar($this->edit());

        $this->save(['website_owner' => 'Example Ltd']);
        $this->edit();
        $this->assertBar($this->edit(), self::NEEDS);
        self::assertStringContainsString('embed code changed', $this->page('/admin/forms'));

        // Copying does not end it, with or without JavaScript.
        $before = $this->form()['embed_copied'];
        $this->copy();
        $this->copy('embed-done', self::HOST, 'copied');
        $this->edit();
        $this->assertBar($this->edit(), self::NEEDS);
        self::assertSame($before, $this->form()['embed_copied']);

        // Back to what the website has: nothing to do.
        $this->save([]);
        $this->assertBar($this->edit(), self::SAVED);
        $this->assertBar($this->edit());

        $this->save(['website_owner' => 'Example Ltd']);
        $this->done();
        $this->assertBar($this->edit(), 'Done. This page tells you when your website needs new code.');
        $this->assertBar($this->edit());
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms'));
        self::assertSame('Example Ltd', $this->form()['embed_copied']['owner']);
    }

    /** The code to copy is the new one, whole, and What changed opens without JavaScript. */
    public function testTheBarHasTheNewCodeAndWhatChanged(): void
    {
        $this->copy();
        $this->save(['website_owner' => 'Example Ltd']);
        $this->edit();
        $page = $this->edit();
        $bar = $this->bar($page);
        self::assertSame(1, preg_match('/data-copy="([^"]*)" data-copied-form="embed-done"[^>]* hidden>.*?Copy code/s', $bar, $m));
        self::assertSame(1, preg_match('/ data-copy="([^"]*)" data-copied-form="embed-copied"/', $page, $full));
        self::assertSame($full[1], $m[1]);
        self::assertStringContainsString('<noscript><a href="#embed">', $bar);

        $link = 'name="changes" value="1" data-bar-toggle aria-expanded="false" aria-controls="bar-changes">What changed';
        self::assertStringContainsString($link, $bar);
        self::assertMatchesRegularExpression('/id="bar-changes"[^>]* hidden>/', $bar);
        $open = $this->bar($this->page('/admin/forms/' . $this->id . '/edit?changes=1'));
        self::assertStringContainsString('name="changes" value="0" data-bar-toggle aria-expanded="true"', $open);
        self::assertDoesNotMatchRegularExpression('/id="bar-changes"[^>]* hidden>/', $open);
        self::assertStringContainsString('Fields that you changed can stay.', $open);

        // Nothing to show, nothing to open.
        $this->done();
        $this->edit();
        $this->assertBar($this->page('/admin/forms/' . $this->id . '/edit?changes=1'));
    }

    public function testEveryChangedLineIsShownWithTheOldOne(): void
    {
        $this->copy();
        $this->save(['allow_nojs' => '1']);
        $changes = $this->changes($this->edit());
        self::assertSame(
            ['The opening form tag', 'The line for visitors without JavaScript, above the button', 'The button'],
            array_keys($changes)
        );
        [$old, $new, $copy] = $changes['The opening form tag'];
        self::assertStringNotContainsString('data-osf-nojs', $old);
        self::assertStringContainsString('method="post" data-osf-nojs', $new);
        self::assertSame($new, $copy);
        self::assertStringContainsString('data-osf-key="' . $this->form()['form_key'] . '"', $old);
        [$old, $new, $copy] = $changes['The line for visitors without JavaScript, above the button'];
        self::assertStringContainsString('This form needs JavaScript.', $old);
        self::assertSame(['', null], [$new, $copy]);
        self::assertSame(
            ['<button type="submit" disabled>Send</button>', '<button type="submit">Send</button>', '<button type="submit">Send</button>'],
            array_map('trim', $changes['The button'])
        );

        // Signs, not only colours.
        $bar = $this->bar($this->edit());
        self::assertStringContainsString('<del>- ', $bar);
        self::assertStringContainsString('<ins>+ ', $bar);

        $this->done();
        $this->save(['website_owner' => 'Example Ltd']);
        [$old, $new] = $this->changes($this->edit())['The line for visitors without JavaScript, above the button'];
        self::assertSame('', $old);
        self::assertStringContainsString('This form needs JavaScript.', $new);
    }

    /** Old and new lines together are the code before and after, so none is missing or wrong. */
    public function testTheChangesTurnTheOldCodeIntoTheNewCode(): void
    {
        $settings = [
            [],
            ['allow_nojs' => '1', 'consent' => '1'],
            ['website_owner' => 'A & "B"', 'privacy_url' => '/privacy', 'consent' => '1', 'consent_label' => '<Yes>'],
            ['privacy_url' => 'https://example.org/p', 'allow_nojs' => '1'],
        ];
        foreach ($settings as $before) {
            foreach ($settings as $after) {
                $this->save($before);
                $this->done();
                $code = EmbedCode::forForm($this->form(), self::HOST);
                $this->save($after);
                foreach ($before === $after ? [] : $this->changes($this->edit()) as [$old, $new]) {
                    if ($old !== '') {
                        self::assertSame(1, substr_count($code, $old), $old);
                        $code = str_replace($old, $new === '' ? '@gone@' : $new, $code);
                    } else {
                        // A new line, above the notice or the button.
                        $below = str_contains($new, 'type="checkbox"') ? '<p data-osf-notice' : '<button type="submit"';
                        $code = (string) preg_replace('/^( *)(?=' . preg_quote($below, '/') . ')/m', '$1@new@$1', $code, 1);
                        $code = str_replace('@new@', $new . "\n", $code);
                    }
                }
                $flat = static fn (string $c): string => (string) preg_replace('/\s*@gone@|\s+/', ' ', $c);
                self::assertSame(
                    $flat(preg_replace('/\s*@gone@/', '', $code)),
                    $flat(EmbedCode::forForm($this->form(), self::HOST))
                );
            }
        }
    }

    public function testTurnstileOnOrOffNeedsNewCode(): void
    {
        $this->copy();
        $this->forms->setTurnstile($this->id, 'site', 'secret');
        $changes = $this->changes($this->edit());
        self::assertSame(['The opening form tag'], array_keys($changes));
        self::assertStringNotContainsString('data-osf-turnstile', $changes['The opening form tag'][0]);
        self::assertStringContainsString('data-osf-load="focus" data-osf-turnstile>', $changes['The opening form tag'][1]);
        self::assertStringContainsString('embed code changed', $this->page('/admin/forms'));

        $this->done();
        self::assertTrue($this->form()['embed_copied']['turnstile']);
        $this->edit();
        $this->assertBar($this->edit());

        $this->forms->setTurnstile($this->id, null, null);
        [$old, $new] = $this->changes($this->edit())['The opening form tag'];
        self::assertStringContainsString('data-osf-turnstile', $old);
        self::assertStringNotContainsString('data-osf-turnstile', $new);
    }

    // --- The notice and the consent tick box ------------------------------------

    /**
     * Each setting changes its own lines and nothing else.
     *
     * @dataProvider privacyChanges
     * @param array<string, string>             $before
     * @param array<string, string>             $after
     * @param array<string, array{string, string}> $expected Name of the part to a piece of the old and new line.
     */
    public function testEachPrivacySettingChangesItsOwnLines(array $before, array $after, array $expected): void
    {
        $this->save($before);
        $this->copy();
        $this->edit();
        $this->assertBar($this->edit());

        $this->save($after);
        $this->edit();
        $page = $this->edit();
        $this->assertBar($page, self::NEEDS);
        $changes = $this->changes($page);
        self::assertSame(array_keys($expected), array_keys($changes));
        foreach ($expected as $name => $pieces) {
            foreach ($pieces as $i => $piece) {
                $piece === ''
                    ? self::assertSame('', $changes[$name][$i])
                    : self::assertStringContainsString($piece, $changes[$name][$i]);
            }
        }

        // Going back needs nothing.
        $this->save($before);
        $this->edit();
        $this->assertBar($this->edit());
    }

    /** @return array<string, array{array<string, string>, array<string, string>, array<string, array{string, string}>}> */
    public static function privacyChanges(): array
    {
        $owner = ['website_owner' => 'Example Ltd'];
        $box = '<label><input type="checkbox" name="consent" value="yes" required> ';
        $boxName = 'The consent tick box, above the notice';
        $notice = 'The notice about personal details, above the button';
        $ltd = '<p data-osf-notice><small>Example Ltd will use';
        $we = '<p data-osf-notice><small>We will use';

        return [
            'owner'          => [[], $owner, [$notice => [$we, $ltd]]],
            'owner removed'  => [$owner, [], [$notice => [$ltd, $we]]],
            'policy'         => [$owner, $owner + ['privacy_url' => '/privacy'], [$notice => [$ltd, '<a href="/privacy"']]],
            'box on'         => [[], ['consent' => '1'], [$boxName => ['', $box . 'I agree that you may']]],
            'box off'        => [$owner + ['consent' => '1'], $owner, [$boxName => [$box . 'I agree that Example Ltd may', '']]],
            'box text'       => [['consent' => '1'], ['consent' => '1', 'consent_label' => 'Yes.'],
                [$boxName => [$box . 'I agree that you', $box . 'Yes.</label>']]],
            'owner, in both' => [['consent' => '1'], $owner + ['consent' => '1'],
                [$boxName => ['that you may', 'that Example Ltd may'], $notice => [$we, $ltd]]],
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
        $this->assertBar($this->edit(), self::NEWER);
        // The website has no notice, so there is no old line.
        self::assertSame('', $this->changes($this->edit())['The notice about personal details, above the button'][0]);

        $this->save(['website_owner' => 'Example Ltd']);
        $this->assertBar($this->edit(), self::NEEDS, self::SAVED);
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

        $this->save(['origins' => "localhost:5173\r\nexample.com", 'privacy_url' => 'localhost:5173/privacy']);
        self::assertSame(['http://localhost:5173', 'https://example.com'], $this->form()['allowed_origins']);
        self::assertSame('/privacy', $this->form()['privacy_url']);
        self::assertMatchesRegularExpression('#<span class="osf-prefix"[^>]*>http://localhost:5173</span>#', $this->edit());

        // After a refused save the typed address is in front of the field, with its scheme.
        $page = (string) $this->post('/admin/forms/' . $this->id, ['origins' => 'shop.localhost:4321', 'privacy_url' => 'ftp:x'] + self::fields())->getBody();
        self::assertMatchesRegularExpression('#<span class="osf-prefix"[^>]*>http://shop\.localhost:4321</span>#', $page);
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
        unset($record['turnstile'], $record['format']);
        $this->forms->setEmbedCopied($this->id, $record);

        $this->assertBar($this->edit(), self::NEWER);
        self::assertStringEndsWith(
            ' data-osf-embed="1">',
            $this->changes($this->edit())['The opening form tag'][0]
        );
        $this->forms->setTurnstile($this->id, 'site', 'secret');
        $this->assertBar($this->edit(), self::NEWER);
    }

    /** Copied in 0.10.0 or 0.11.0: newer code, not needed, and the old lines are as they were. */
    public function testCodeOfFormatTwoIsNewerAndItsOldLinesAreRight(): void
    {
        $this->copy();
        $this->edit();
        $this->copiedBeforeAnUpgrade();
        $record = $this->form()['embed_copied'];
        self::assertSame(3, $record['format']);
        unset($record['format']);
        $this->forms->setEmbedCopied($this->id, $record);

        $this->assertBar($this->edit(), self::NEWER);
        $changes = $this->changes($this->edit());
        self::assertSame(['The opening form tag', 'The notice about personal details, above the button', 'The script'], array_keys($changes));
        [$old, $new] = $changes['The opening form tag'];
        self::assertStringEndsWith(' data-osf-embed="2" data-osf-load="focus">', $old);
        self::assertSame(str_replace('embed="2"', 'embed="3"', $old), $new);
        [$old, $new] = $changes['The notice about personal details, above the button'];
        self::assertStringStartsWith('<p data-osf-notice>We will use', trim($old));
        self::assertStringEndsWith('delivered.</p>', trim($old));
        self::assertSame(str_replace(['notice>', '</p>'], ['notice><small>', '</small></p>'], $old), $new);
    }

    /**
     * @testWith ["copied"]
     *           ["done"]
     */
    public function testCopiedAndDoneNeedATokenAndTheCurrentCode(string $action): void
    {
        $url = '/admin/forms/' . $this->id . '/embed/' . $action;
        $json = ['Accept' => 'application/json'];
        $old = $this->fingerprint($this->edit());

        self::assertSame(400, $this->send($url, ['_csrf' => 'wrong', 'fingerprint' => $old], $json)->getStatusCode());
        self::assertSame(404, $this->post('/admin/forms/999/embed/' . $action, ['fingerprint' => $old], $json)->getStatusCode());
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
        $page = $this->edit();
        $this->assertBar($page, self::NEWER);
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms'));
        // The script has no lines to compare, only a copy button.
        $changes = $this->changes($page);
        self::assertSame(['The script'], array_keys($changes));
        self::assertSame(['', ''], array_slice($changes['The script'], 0, 2));
        self::assertSame(EmbedCode::script(), $changes['The script'][2]);
        self::assertStringContainsString('<p>Replace the script.</p>', $page);

        // Together with a changed setting, the script is one of the parts.
        $this->save(['website_owner' => 'Example Ltd']);
        $page = $this->edit();
        $this->assertBar($page, self::NEEDS, self::SAVED);
        self::assertCount(2, $this->changes($page));

        $this->save([]);
        $this->done();
        $this->edit();
        $this->assertBar($this->edit());
    }

    /** The address is in the website's code and works on, so new code is only an improvement. */
    public function testAFormThatHadAContactEmailHasNewerCodeAndNoWarning(): void
    {
        $this->copy();
        $record = $this->form()['embed_copied'];
        self::assertArrayNotHasKey('contact', $record);
        $this->forms->setEmbedCopied($this->id, ['contact' => 'hi@example.com', 'fingerprint' => str_repeat('0', 64)] + $record);
        $this->edit();

        $page = $this->edit();
        $this->assertBar($page, self::NEWER);
        self::assertStringEndsWith("\n      data-osf-contact=\"hi@example.com\">", $this->changes($page)['The opening form tag'][0]);
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms'));
        $this->save(['name' => 'Other']);
        $this->assertBar($this->edit(), self::NEWER, self::SAVED);
    }

    // --- g. Forms from before 0.6.0 --------------------------------------------

    /** Nobody knows its code, so all of it is replaced. */
    public function testAFormFromBeforeVersion06HasNewerCodeUntilMarkAsDone(): void
    {
        $this->db->execute('UPDATE forms SET embed_notice = 1');
        $page = $this->edit();
        $this->assertBar($page, self::NEWER);
        self::assertStringContainsString(self::ALL, $page);
        self::assertSame([], $this->changes($page));
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms'));

        $this->copy();
        $this->edit();
        $this->assertBar($this->edit(), self::NEWER);
        self::assertNull($this->form()['embed_copied']);

        $this->done();
        $this->edit();
        $this->assertBar($this->edit());
        self::assertSame(self::HOST, $this->form()['embed_copied']['url']);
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
        $this->assertBar($page);
        $text = $this->text((string) strstr($page, '<section id="embed"'));
        self::assertStringContainsString('You opened this page at ' . self::OTHER, $text);
        self::assertStringContainsString('code on your website uses ' . self::HOST, $text);
        self::assertStringNotContainsString('embed code changed', $this->page('/admin/forms', self::OTHER));
        self::assertStringNotContainsString('You opened this page at', $this->text($this->edit()));

        // A real change is still noticed there, for the address that the website uses.
        $this->save(['website_owner' => 'Example Ltd'], self::OTHER);
        $page = $this->edit(self::OTHER);
        $this->assertBar($page, self::NEEDS, self::SAVED);
        self::assertStringNotContainsString(self::OTHER, $this->bar($page));
        self::assertStringContainsString('data-osf-url=&quot;' . self::HOST, $this->bar($page));

        // The bar keeps that address. Copying the full code below it takes the new one.
        $this->done(self::OTHER);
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

    /** The rows that can be seen, or are read out, hold exactly these texts. */
    private function assertBar(string $page, string ...$expected): void
    {
        $bar = $this->bar($page);
        self::assertSame($expected === [], preg_match('/^<div class="osf-bar"[^>]* hidden>/', $bar) === 1, $bar);
        preg_match_all('/<div class="osf-bar-row"([^>]*)>\s*<p[^>]*>(.*?)<\/p>/s', $bar, $rows, PREG_SET_ORDER);
        $text = '';
        foreach ($rows as [, $attributes, $line]) {
            if (!str_contains($attributes, ' hidden')) {
                $text .= preg_replace('#<span[^>]* hidden>.*?</span>#s', '', $line);
            }
        }
        $text = trim($this->text($text));
        foreach ($expected as $line) {
            self::assertStringContainsString($line, $text);
            $text = trim(str_replace($line, '', $text));
        }
        self::assertSame('', $text);
    }

    private function bar(string $page): string
    {
        self::assertSame(1, preg_match('/<div class="osf-bar".*?(?=<div class="osf-title-row">)/s', $page, $m));

        return $m[0];
    }

    /** @return array<string, array{string, string, ?string}> Old lines, new lines and the copy button, by name. */
    private function changes(string $page): array
    {
        $found = [];
        foreach (array_slice(explode('<div class="osf-change">', $this->bar($page)), 1) as $part) {
            preg_match('#<strong>(.*?)</strong>#', $part, $name);
            $lines = static function (string $tag) use ($part): string {
                preg_match_all("#<{$tag}>[-+] (.*?)</{$tag}>#", $part, $m);

                return html_entity_decode(implode("\n", $m[1]), ENT_QUOTES);
            };
            $copy = preg_match('/data-copy="([^"]*)"/', $part, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES) : null;
            $found[$name[1]] = [$lines('del'), $lines('ins'), $copy];
        }

        return $found;
    }

    /** @return array<string, mixed> */
    private function savedSettings(string $page): array
    {
        self::assertSame(1, preg_match('/data-form-settings="([^"]*)"/', $page, $m));

        return json_decode(html_entity_decode($m[1], ENT_QUOTES), true, 8, JSON_THROW_ON_ERROR);
    }

    private function copiedBeforeAnUpgrade(): void
    {
        $record = $this->form()['embed_copied'];
        $record['fingerprint'] = hash('sha256', 'older code');
        $record['script'] = hash('sha256', 'older script');
        $this->forms->setEmbedCopied($this->id, $record);
    }

    private function done(string $host = self::HOST): void
    {
        // Before the first copy there is no such button.
        $form = str_contains($this->edit($host), 'id="embed-done"') ? 'embed-done' : 'embed-copied';
        $this->copy($form, $host, 'done');
    }

    private function copy(string $form = 'embed-copied', string $host = self::HOST, string $action = 'copied'): void
    {
        $response = $this->post(
            '/admin/forms/' . $this->id . '/embed/' . $action,
            ['fingerprint' => $this->fingerprint($this->edit($host), $form)],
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
