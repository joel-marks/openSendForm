<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Cli;

use OpenSendForm\Form\FormRepository;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Submission\SubmissionRepository;
use PHPUnit\Framework\TestCase;

/**
 * Exercises `bin/osf form:delete` and `bin/osf submissions:purge` for real by
 * shelling out against a throwaway SQLite database (DB_DSN override), then
 * reading results back through the repositories. Never touches the dev
 * database or any network.
 */
final class CliDeleteTest extends TestCase
{
    private string $dbPath;
    private string $osf;

    protected function setUp(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'osf_delete_');
        self::assertNotFalse($tmp);
        $this->dbPath = $tmp;
        $this->osf = dirname(__DIR__, 2) . '/bin/osf';
    }

    protected function tearDown(): void
    {
        if (is_file($this->dbPath)) {
            unlink($this->dbPath);
        }
    }

    // --- form:delete ------------------------------------------------------

    public function testFormDeleteCascadesAndReportsCounts(): void
    {
        $forms = $this->forms();
        $subs = $this->subs();
        $form = $forms->createForm('Contact', 'owner@example.com', ['https://example.com']);
        $subs->recordSubmission($form['id'], null);
        $subs->recordSubmission($form['id'], null);

        $result = $this->osf(['form:delete', (string) $form['id']]);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('Deleted form #' . $form['id'], $result['stdout']);
        self::assertStringContainsString('2 submissions', $result['stdout']);
        self::assertNull($this->forms()->findById($form['id']));
        self::assertSame(0, $this->subs()->countFiltered(null, $form['id']));
    }

    // --- form:create and form:keep-days ------------------------------------

    public function testThePeriodIsSetAndCheckedOnTheCommandLine(): void
    {
        $create = ['form:create', '--name=Contact', '--recipient=owner@example.com', '--origin=https://example.com'];
        $this->forms(); // makes the tables
        foreach (['0', '6', '2.5', 'x', ''] as $bad) {
            self::assertSame(1, $this->osf([...$create, '--keep-days=' . $bad])['code'], $bad);
        }
        self::assertSame([], $this->forms()->listForms());
        self::assertSame(0, $this->osf($create)['code']);
        self::assertSame(0, $this->osf([...$create, '--keep-days=5'])['code']);
        self::assertSame([2 => 5, 1 => 3], array_column($this->forms()->listForms(), 'retention_days', 'id'));

        $id = $this->subs()->recordSubmission(1, null, '{}', 'failed');
        $before = (string) $this->subs()->findById($id)['expires_at'];
        $result = $this->osf(['form:keep-days', '1', '1']);
        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame(1, $this->forms()->findById(1)['retention_days']);
        self::assertSame(
            gmdate('Y-m-d H:i:s', (int) strtotime($before . ' UTC') - 2 * 86400),
            $this->subs()->findById($id)['expires_at']
        );
        self::assertSame(1, $this->osf(['form:keep-days', '1', '6'])['code']);
        self::assertSame(1, $this->osf(['form:keep-days', '99', '2'])['code']);
        self::assertSame(1, $this->forms()->findById(1)['retention_days']);
    }

    public function testALocalAddressWithoutASchemeGetsHttpOnTheCommandLine(): void
    {
        $this->forms(); // makes the tables
        $result = $this->osf(['form:create', '--name=Local', '--recipient=owner@example.com', '--origin=localhost:5173', '--origin=example.com']);
        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame(['http://localhost:5173', 'https://example.com'], $this->forms()->findById(1)['allowed_origins']);
    }

    public function testThePrivacyTextsAreSetAndCheckedOnTheCommandLine(): void
    {
        $create = ['form:create', '--name=Contact', '--recipient=owner@example.com', '--origin=https://example.com'];
        $this->forms(); // makes the tables
        foreach (['--privacy-url=http://example.com', '--consent=maybe', '--owner=' . str_repeat('x', 101)] as $bad) {
            self::assertSame(1, $this->osf([...$create, $bad])['code'], $bad);
        }
        self::assertSame([], $this->forms()->listForms());

        $result = $this->osf([...$create, '--owner=Example Ltd', '--consent=on']);
        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('on - I agree that Example Ltd may use', $result['stdout']);
        self::assertStringContainsString('not set (recommended)', $result['stdout']);

        // Only what is given changes.
        $result = $this->osf(['form:privacy', '1', '--privacy-url=https://example.com/privacy']);
        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('The embed code has changed.', $result['stdout']);
        $form = $this->forms()->findById(1);
        self::assertSame(
            ['Example Ltd', '/privacy', 1, null],
            [$form['website_owner'], $form['privacy_url'], $form['consent'], $form['consent_label']]
        );

        $result = $this->osf(['form:privacy', '1', '--owner=', '--consent=off', '--consent-label=Yes.']);
        self::assertSame(0, $result['code'], $result['stderr']);
        $form = $this->forms()->findById(1);
        self::assertSame([null, 0, 'Yes.'], [$form['website_owner'], $form['consent'], $form['consent_label']]);
        self::assertStringNotContainsString('has changed', $this->osf(['form:privacy', '1'])['stdout']);

        foreach ([['1', '--privacy-url=ftp://x'], ['1', '--other=1'], ['99', '--owner=x'], ['x'], []] as $bad) {
            self::assertSame(1, $this->osf(['form:privacy', ...$bad])['code'], implode(' ', $bad));
        }

        // The README says that the settings go with the form.
        self::assertSame(0, $this->osf(['form:delete', '1'])['code']);
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) AS c FROM forms')['c']);
        self::assertStringNotContainsString('example.com/privacy', (string) file_get_contents($this->dbPath));
    }

    /** @dataProvider cronCommands */
    public function testBothCronJobsDeleteWhatHasExpired(string $command): void
    {
        $form = $this->forms()->createForm('Contact', 'owner@example.com', ['https://example.com'], 3, false);
        $id = $this->subs()->recordSubmission($form['id'], null, '{"message":"Secret"}', 'failed');
        $this->db()->execute('UPDATE submissions SET expires_at = :t', ['t' => gmdate('Y-m-d H:i:s', time() - 60)]);

        $result = $this->osf([$command]);

        self::assertStringNotContainsString('Secret', implode($result), 'and neither job prints it');
        $row = $this->subs()->findById($id);
        self::assertSame([null, 'dead'], [$row['content'], $row['status']]);
    }

    /** @return list<array{string}> */
    public static function cronCommands(): array
    {
        return [['monitor:run'], ['mail:retry']];
    }

    public function testFormDeleteRefusesUnknownId(): void
    {
        $result = $this->osf(['form:delete', '999']);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('No form found', $result['stderr']);
    }

    public function testFormDeleteRefusesNonNumericId(): void
    {
        $result = $this->osf(['form:delete', 'nope']);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('requires a numeric form ID', $result['stderr']);
    }

    // --- submissions:purge ------------------------------------------------

    public function testPurgeAllRemovesEverything(): void
    {
        $form = $this->forms()->createForm('Contact', 'owner@example.com', ['https://example.com']);
        $this->subs()->recordSubmission($form['id'], null, null, 'failed');
        $this->subs()->recordSubmission($form['id'], null, null, 'sent');

        $result = $this->osf(['submissions:purge']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('Deleted 2 submissions', $result['stdout']);
        self::assertSame(0, $this->subs()->countFiltered(null, null));
    }

    public function testPurgeByStatusRemovesOnlyThatStatus(): void
    {
        $form = $this->forms()->createForm('Contact', 'owner@example.com', ['https://example.com']);
        $this->subs()->recordSubmission($form['id'], null, null, 'failed');
        $this->subs()->recordSubmission($form['id'], null, null, 'sent');

        $result = $this->osf(['submissions:purge', '--status=failed']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('Deleted 1 failed submission', $result['stdout']);
        self::assertSame(0, $this->subs()->countByStatus('failed'));
        self::assertSame(1, $this->subs()->countByStatus('sent'));
    }

    public function testPurgeByFormRemovesOnlyThatForm(): void
    {
        $a = $this->forms()->createForm('A', 'a@example.com', ['https://a.example.com']);
        $b = $this->forms()->createForm('B', 'b@example.com', ['https://b.example.com']);
        $this->subs()->recordSubmission($a['id'], null);
        $this->subs()->recordSubmission($b['id'], null);

        $result = $this->osf(['submissions:purge', '--form=' . $a['id']]);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('Deleted 1 submission for form #' . $a['id'], $result['stdout']);
        self::assertSame(0, $this->subs()->countFiltered(null, $a['id']));
        self::assertSame(1, $this->subs()->countFiltered(null, $b['id']));
    }

    public function testPurgeByUnknownFormRefused(): void
    {
        $result = $this->osf(['submissions:purge', '--form=999']);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('No form found', $result['stderr']);
    }

    public function testPurgeRefusesStatusAndFormTogether(): void
    {
        $form = $this->forms()->createForm('Contact', 'owner@example.com', ['https://example.com']);

        $result = $this->osf(['submissions:purge', '--status=failed', '--form=' . $form['id']]);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('does not support --status and --form together', $result['stderr']);
    }

    // --- Helpers ----------------------------------------------------------

    private function db(): Database
    {
        $db = Database::connect('sqlite:' . $this->dbPath);
        (new MigrationRunner($db, dirname(__DIR__, 2) . '/migrations'))->migrate();

        return $db;
    }

    private function forms(): FormRepository
    {
        return new FormRepository($this->db());
    }

    private function subs(): SubmissionRepository
    {
        return new SubmissionRepository($this->db());
    }

    /**
     * @param array<int, string> $args
     * @return array{code:int, stdout:string, stderr:string}
     */
    private function osf(array $args): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->osf);
        foreach ($args as $arg) {
            $cmd .= ' ' . escapeshellarg($arg);
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $env = getenv();
        $env['DB_DSN'] = 'sqlite:' . $this->dbPath;
        $env['XDEBUG_MODE'] = 'off';

        $process = proc_open($cmd, $descriptors, $pipes, null, $env);
        self::assertIsResource($process);

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
