<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Submission;

use OpenSendForm\Form\FormRepository;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Submission\SubmissionRepository;
use PHPUnit\Framework\TestCase;

final class SubmissionRepositoryTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $this->db = Database::connect('sqlite::memory:');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
    }

    public function testContentAlwaysStoredAtRecordTimeRegardlessOfStoreContentToggle(): void
    {
        // store_content is OFF by default; content is still persisted as the
        // in-flight delivery payload — the toggle governs post-delivery
        // retention, not initial storage.
        $forms = new FormRepository($this->db);
        $form = $forms->createForm('Contact', 'owner@example.com', ['https://example.com']);

        $subs = new SubmissionRepository($this->db);
        $id = $subs->recordSubmission(
            $form['id'],
            'https://example.com',
            '{"message":"hello"}'
        );

        $row = $subs->findById($id);
        self::assertNotNull($row);
        self::assertSame('{"message":"hello"}', $row['content']);
        // The visitor's address and browser are not.
        self::assertSame('', $row['remote_ip']);
        self::assertSame('https://example.com', $row['origin']);
        self::assertNull($row['user_agent']);
        self::assertSame('received', $row['status']);
    }

    // --- Deletion ---------------------------------------------------------

    public function testDeleteByIdRemovesOnlyThatRow(): void
    {
        $forms = new FormRepository($this->db);
        $form = $forms->createForm('Contact', 'owner@example.com', ['https://example.com']);
        $subs = new SubmissionRepository($this->db);

        $keep = $subs->recordSubmission($form['id'], null);
        $drop = $subs->recordSubmission($form['id'], null);

        self::assertSame(1, $subs->deleteById($drop));
        self::assertNull($subs->findById($drop));
        self::assertNotNull($subs->findById($keep));
        // Deleting a vanished row reports zero.
        self::assertSame(0, $subs->deleteById($drop));
    }

    public function testDeleteAllForFormRemovesOnlyThatFormsRows(): void
    {
        $forms = new FormRepository($this->db);
        $a = $forms->createForm('A', 'a@example.com', ['https://a.example.com']);
        $b = $forms->createForm('B', 'b@example.com', ['https://b.example.com']);
        $subs = new SubmissionRepository($this->db);

        $subs->recordSubmission($a['id'], null);
        $subs->recordSubmission($a['id'], null);
        $subs->recordSubmission($b['id'], null);

        self::assertSame(2, $subs->deleteAllForForm($a['id']));
        self::assertSame(0, $this->countFor($a['id']));
        self::assertSame(1, $this->countFor($b['id']));
    }

    public function testDeleteAllWithoutStatusRemovesEverything(): void
    {
        $forms = new FormRepository($this->db);
        $form = $forms->createForm('Contact', 'owner@example.com', ['https://example.com']);
        $subs = new SubmissionRepository($this->db);

        $subs->recordSubmission($form['id'], null, null, 'received');
        $subs->recordSubmission($form['id'], null, null, 'failed');
        $subs->recordSubmission($form['id'], null, null, 'dead');

        self::assertSame(3, $subs->deleteAll());
        self::assertSame(0, $this->countFor($form['id']));
    }

    public function testDeleteAllWithStatusRemovesOnlyThatStatus(): void
    {
        $forms = new FormRepository($this->db);
        $form = $forms->createForm('Contact', 'owner@example.com', ['https://example.com']);
        $subs = new SubmissionRepository($this->db);

        $subs->recordSubmission($form['id'], null, null, 'received');
        $subs->recordSubmission($form['id'], null, null, 'failed');
        $subs->recordSubmission($form['id'], null, null, 'failed');

        self::assertSame(2, $subs->deleteAll('failed'));
        self::assertSame(1, $this->countFor($form['id']));
        self::assertSame(0, $subs->countByStatus('failed'));
        self::assertSame(1, $subs->countByStatus('received'));
    }

    private function countFor(int $formId): int
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS c FROM submissions WHERE form_id = :id',
            ['id' => $formId]
        );

        return (int) $row['c'];
    }
}
