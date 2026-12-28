<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Form;

use InvalidArgumentException;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Turnstile\TurnstileKeys;
use PHPUnit\Framework\TestCase;

final class FormRepositoryTest extends TestCase
{
    private function repo(): FormRepository
    {
        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, dirname(__DIR__, 2) . '/migrations'))->migrate();

        return new FormRepository($db);
    }

    /** A default would let a caller that forgets it switch a setting off. */
    public function testUpdateFormCannotBeCalledWithoutConfetti(): void
    {
        $parameters = (new \ReflectionMethod(FormRepository::class, 'updateForm'))->getParameters();

        self::assertSame('confetti', end($parameters)->getName());
        self::assertFalse(end($parameters)->isOptional());
    }

    public function testCreateFormReturnsHydratedFormWithGeneratedKey(): void
    {
        $repo = $this->repo();

        $form = $repo->createForm('Contact', 'owner@example.com', ['https://example.com']);

        self::assertIsInt($form['id']);
        self::assertMatchesRegularExpression('/^osf_[0-9a-f]{32}$/', $form['form_key']);
        self::assertSame('Contact', $form['name']);
        self::assertSame('owner@example.com', $form['recipient_email']);
        self::assertSame(['https://example.com'], $form['allowed_origins']);
        self::assertSame(3, $form['retention_days']);
        self::assertSame(1, $form['is_active']);
        self::assertNotSame('', $form['created_at']);
        self::assertNotSame('', $form['updated_at']);
    }

    public function testFindByIdAndFindByKeyRoundTrip(): void
    {
        $repo = $this->repo();
        $form = $repo->createForm('Contact', 'owner@example.com', ['https://example.com']);

        $byId = $repo->findById($form['id']);
        $byKey = $repo->findByKey($form['form_key']);

        self::assertSame($form['form_key'], $byId['form_key']);
        self::assertSame($form['id'], $byKey['id']);
    }

    public function testFindByIdReturnsNullForMissing(): void
    {
        self::assertNull($this->repo()->findById(999));
    }

    public function testFindByKeyExcludesInactiveForms(): void
    {
        $repo = $this->repo();
        $form = $repo->createForm('Contact', 'owner@example.com', ['https://example.com']);

        // Active: findable by key.
        self::assertNotNull($repo->findByKey($form['form_key']));

        // Disabled: excluded from findByKey but still present via findById.
        self::assertTrue($repo->setActive($form['id'], false));
        self::assertNull($repo->findByKey($form['form_key']));
        self::assertSame(0, $repo->findById($form['id'])['is_active']);

        // Re-enabled: findable again.
        self::assertTrue($repo->setActive($form['id'], true));
        self::assertNotNull($repo->findByKey($form['form_key']));
    }

    public function testSetActiveReturnsFalseForMissingForm(): void
    {
        self::assertFalse($this->repo()->setActive(999, false));
    }

    public function testListFormsReturnsAllNewestFirst(): void
    {
        $repo = $this->repo();
        $a = $repo->createForm('A', 'a@example.com', ['https://a.example.com']);
        $b = $repo->createForm('B', 'b@example.com', ['https://b.example.com']);

        $forms = $repo->listForms();

        self::assertCount(2, $forms);
        self::assertSame($b['id'], $forms[0]['id']);
        self::assertSame($a['id'], $forms[1]['id']);
    }

    public function testNewFormHasTurnstileDisabled(): void
    {
        $form = $this->repo()->createForm('Contact', 'owner@example.com', ['https://example.com']);

        self::assertNull($form['turnstile_sitekey']);
        self::assertNull($form['turnstile_secret']);
    }

    public function testSetTurnstileEnableThenDisableRoundTrip(): void
    {
        $repo = $this->repo();
        $form = $repo->createForm('Contact', 'owner@example.com', ['https://example.com']);

        self::assertTrue($repo->setTurnstile($form['id'], '0xSITE', '0xSECRET'));

        $enabled = $repo->findById($form['id']);
        self::assertSame('0xSITE', $enabled['turnstile_sitekey']);
        self::assertSame('0xSECRET', $enabled['turnstile_secret']);

        self::assertTrue($repo->setTurnstile($form['id'], null, null));

        $disabled = $repo->findById($form['id']);
        self::assertNull($disabled['turnstile_sitekey']);
        self::assertNull($disabled['turnstile_secret']);
    }

    public function testSetTurnstileTrimsAndTreatsBlanksAsDisable(): void
    {
        $repo = $this->repo();
        $form = $repo->createForm('Contact', 'owner@example.com', ['https://example.com']);

        // Whitespace-only values collapse to null -> both-or-neither holds.
        self::assertTrue($repo->setTurnstile($form['id'], '  ', '   '));

        $row = $repo->findById($form['id']);
        self::assertNull($row['turnstile_sitekey']);
        self::assertNull($row['turnstile_secret']);
    }

    public function testSetTurnstileRejectsSitekeyWithoutSecret(): void
    {
        $repo = $this->repo();
        $form = $repo->createForm('Contact', 'owner@example.com', ['https://example.com']);

        $this->expectException(InvalidArgumentException::class);
        $repo->setTurnstile($form['id'], '0xSITE', null);
    }

    public function testSetTurnstileRejectsSecretWithoutSitekey(): void
    {
        $repo = $this->repo();
        $form = $repo->createForm('Contact', 'owner@example.com', ['https://example.com']);

        $this->expectException(InvalidArgumentException::class);
        $repo->setTurnstile($form['id'], null, '0xSECRET');
    }

    /** @dataProvider halfPairs */
    public function testTurnstileCannotBeOnWithoutBothKeysButMayBeOffWithThem(?string $sitekey, ?string $secret): void
    {
        $repo = $this->repo();
        $id = $repo->createForm('Contact', 'owner@example.com', ['https://example.com'])['id'];
        $repo->setTurnstile($id, $sitekey, $secret, false);
        $form = $repo->findById($id);
        self::assertSame([0, $sitekey, $secret], [$form['turnstile_enabled'], $form['turnstile_sitekey'], $form['turnstile_secret']]);
        self::assertFalse(TurnstileKeys::on($form));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Turnstile needs both a site key and a secret key.');
        $repo->setTurnstile($id, $sitekey, $secret, true);
    }

    /** @return array<string, array{?string, ?string}> */
    public static function halfPairs(): array
    {
        return ['no keys' => [null, null], 'site key' => ['site', null], 'secret' => [null, 'secret']];
    }

    public function testSetTurnstileReturnsFalseForMissingForm(): void
    {
        self::assertFalse($this->repo()->setTurnstile(999, '0xSITE', '0xSECRET'));
    }

    public function testRejectsInvalidRecipientEmail(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repo()->createForm('Contact', 'not-an-email', ['https://example.com']);
    }

    public function testNormalisesOriginsSchemeHostPort(): void
    {
        $repo = $this->repo();

        $form = $repo->createForm('Contact', 'owner@example.com', [
            'HTTPS://Example.COM/',            // upper-case + trailing slash
            'http://localhost:8080',           // explicit port kept
            'https://example.com',             // duplicate of the first once normalised
        ]);

        self::assertSame(
            ['https://example.com', 'http://localhost:8080'],
            $form['allowed_origins']
        );
    }

    public function testADefaultPortIsDroppedWhenSaving(): void
    {
        $form = $this->repo()->createForm('A', 'a@example.com', [
            'https://example.com:443',
            'https://example.com',
            'http://example.com:80/',
            'http://example.com:443',
        ]);

        self::assertSame(
            ['https://example.com', 'http://example.com', 'http://example.com:443'],
            $form['allowed_origins']
        );
    }

    public function testAnOriginSavedWithADefaultPortByAnOlderVersionStillWorks(): void
    {
        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $repo = new FormRepository($db);
        $id = (int) $repo->createForm('A', 'a@example.com', ['https://example.com'])['id'];
        $db->execute(
            'UPDATE forms SET allowed_origins = :o WHERE id = :id',
            ['o' => '["https://example.com:443","https://example.com","http://localhost:8080"]', 'id' => $id]
        );

        self::assertSame(
            ['https://example.com', 'http://localhost:8080'],
            $repo->findById($id)['allowed_origins']
        );
    }

    public function testRejectsOriginWithPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repo()->createForm('Contact', 'owner@example.com', ['https://example.com/contact']);
    }

    /** @dataProvider originsWithoutAScheme */
    public function testAnOriginWithoutASchemeGetsHttpOnThisComputerAndHttpsElsewhere(string $typed, string $saved): void
    {
        self::assertSame([$saved], $this->repo()->normaliseOrigins([$typed]));
    }

    /** @return array<int, array{string, string}> */
    public static function originsWithoutAScheme(): array
    {
        return [
            [' Example.com/ ', 'https://example.com'],
            ['www.example.com:8443', 'https://www.example.com:8443'],
            ['example.com:443', 'https://example.com'],
            ['localhost', 'http://localhost'],
            ['LocalHost:5173/', 'http://localhost:5173'],
            ['localhost:80', 'http://localhost'],
            ['127.0.0.1:8000', 'http://127.0.0.1:8000'],
            ['[::1]:3000', 'http://[::1]:3000'],
            ['shop.localhost:4321', 'http://shop.localhost:4321'],
            ['a.b.localhost', 'http://a.b.localhost'],
            // Only names that really are this computer.
            ['localhost.example.com', 'https://localhost.example.com'],
            ['mylocalhost', 'https://mylocalhost'],
            ['127.0.0.10', 'https://127.0.0.10'],
            ['192.168.1.5:3000', 'https://192.168.1.5:3000'],
            // A typed scheme always stays.
            ['https://localhost:5173', 'https://localhost:5173'],
            ['http://example.com', 'http://example.com'],
        ];
    }

    /** @dataProvider unusableOrigins */
    public function testRejectsWhatIsNoWebsiteAddress(string $origin): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repo()->normaliseOrigins([$origin]);
    }

    /** @return array<string, array{string}> */
    public static function unusableOrigins(): array
    {
        return array_map(static fn (string $origin): array => [$origin], [
            'two slashes' => '//example.com', 'page' => 'example.com/contact', 'query' => 'example.com?a=1',
            'email' => 'me@example.com', 'javascript' => 'javascript:alert(1)', 'mailto' => 'mailto:me@example.com',
            'other scheme' => 'ftp://example.com', 'one slash' => 'http:/example.com', 'words' => 'my website',
            'quote' => 'example.com"x', 'backslash' => 'example.com\\x', 'two on a line' => 'example.com, example.org',
        ]);
    }

    public function testRejectsOriginWithNonHttpScheme(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repo()->createForm('Contact', 'owner@example.com', ['ftp://example.com']);
    }

    public function testRejectsOriginWithQuery(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repo()->createForm('Contact', 'owner@example.com', ['https://example.com?a=1']);
    }

    public function testRejectsEmptyOriginList(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repo()->createForm('Contact', 'owner@example.com', []);
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repo()->createForm('   ', 'owner@example.com', ['https://example.com']);
    }

    // --- Deletion + cascade counts ----------------------------------------

    public function testDeleteFormRemovesTheRowAndReportsCount(): void
    {
        $repo = $this->repo();
        $form = $repo->createForm('Contact', 'owner@example.com', ['https://example.com']);

        self::assertSame(1, $repo->deleteForm($form['id']));
        self::assertNull($repo->findById($form['id']));
        // A second delete reports zero — nothing left to remove.
        self::assertSame(0, $repo->deleteForm($form['id']));
    }

    public function testDeleteFormCascadeCountsMatchStoredSubmissions(): void
    {
        // The controller/CLI orchestrate the cascade: delete submissions first
        // (reporting the count), then the form row. Prove the two repositories
        // compose to exactly that against a shared database.
        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, dirname(__DIR__, 2) . '/migrations'))->migrate();

        $forms = new FormRepository($db);
        $subs = new \OpenSendForm\Submission\SubmissionRepository($db);

        $target = $forms->createForm('Target', 'target@example.com', ['https://target.example.com']);
        $other = $forms->createForm('Other', 'other@example.com', ['https://other.example.com']);

        $subs->recordSubmission($target['id'], null);
        $subs->recordSubmission($target['id'], null);
        $subs->recordSubmission($other['id'], null);

        $deletedSubs = $subs->deleteAllForForm($target['id']);
        $deletedForm = $forms->deleteForm($target['id']);

        self::assertSame(2, $deletedSubs);
        self::assertSame(1, $deletedForm);
        // The other form and its submission are untouched.
        self::assertNotNull($forms->findById($other['id']));
        self::assertSame(1, $subs->countFiltered(null, $other['id']));
    }
}
