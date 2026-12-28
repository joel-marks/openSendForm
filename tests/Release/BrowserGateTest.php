<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Release;

use PHPUnit\Framework\TestCase;

/**
 * release.yml finds the full browser run by its name, so the two workflows must
 * agree on it.
 */
final class BrowserGateTest extends TestCase
{
    private static function workflow(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . "/.github/workflows/{$name}.yml");
    }

    public function testReleaseRequiresTheRunThatTheBrowserWorkflowCallsFull(): void
    {
        $browser = self::workflow('browser');
        $release = self::workflow('release');

        self::assertStringContainsString("\nname: Browser tests\n", "\n" . $browser);
        self::assertStringContainsString("run-name: Browser tests (\${{ github.event_name == 'workflow_dispatch' && inputs.full && 'full' || 'quick' }})", $browser);
        self::assertStringContainsString('workflows/browser.yml/runs?head_sha=$sha&status=success', $release);
        self::assertStringContainsString('select(.display_title == "Browser tests (full)")', $release);
    }

    public function testTheGateComesBeforeTheBuild(): void
    {
        $release = self::workflow('release');

        self::assertLessThan(
            strpos($release, 'php bin/build-release.php'),
            strpos($release, 'Check that the full browser run passed')
        );
    }
}
