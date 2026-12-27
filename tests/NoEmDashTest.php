<?php

declare(strict_types=1);

namespace OpenSendForm\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Standing copy rule (CLAUDE.md): user-facing copy never uses the em dash
 * (—) or its HTML entity (&mdash;); a plain hyphen "-" is used instead, or
 * the sentence is restructured. Source-code comments/docblocks are exempt,
 * so PHP files are tokenized and only non-comment tokens are checked —
 * templates render their comments to developers, never to the browser.
 */
final class NoEmDashTest extends TestCase
{
    private const EM_DASH = "\xE2\x80\x94"; // U+2014 EM DASH

    private static function root(): string
    {
        return dirname(__DIR__);
    }

    public function testTemplatesCarryNoEmDash(): void
    {
        $files = array_merge(
            glob(self::root() . '/templates/admin/*.php'),
            glob(self::root() . '/templates/install/*.php'),
            glob(self::root() . '/templates/_shared/*.php'),
            glob(self::root() . '/templates/email/*.php')
        );
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $this->assertPhpFileHasNoEmDashOutsideComments($file);
        }
    }

    public function testKeyPhpStringSourcesCarryNoEmDash(): void
    {
        // Files known to build user-facing CLI output, flash/error messages,
        // or form-control labels shown in the browser.
        $files = [
            'bin/osf',
            'src/Admin/MailController.php',
            'src/Admin/SubmissionsController.php',
            'src/Install/InstallController.php',
            'src/Install/InstallerService.php',
            'src/Install/Requirements.php',
            'src/Admin/appbar.php',
            'src/Admin/SubNav.php',
            'src/Mail/DeliverabilityChecker.php',
            'src/Mail/DeliveryError.php',
            'src/Mail/MailboxCheck.php',
            'src/Mail/MailboxChecker.php',
            'src/Mail/MailSettingsForm.php',
            'src/Mail/MessageBuilder.php',
            'src/Http/SubmitHtmlPage.php',
            'src/Monitor/MonitorService.php',
            'src/Admin/StatusController.php',
            'src/Update/UpdateChecker.php',
            'src/Update/SignatureVerifier.php',
            'src/Update/Maintenance.php',
            'src/Update/ReleaseManifest.php',
            'src/Update/ReleasePackage.php',
            'src/Update/UpgradePreflight.php',
            'src/Update/UpgradeState.php',
            'src/Update/Upgrader.php',
            'src/Admin/UpgradeController.php',
            'src/Admin/FormsController.php',
            'src/Embed/AiInstructions.php',
            'src/Embed/EmbedCode.php',
            'src/Embed/EmbedStatus.php',
            'src/Install/Requirements.php',
            'src/Turnstile/TurnstileKeys.php',
            'src/Turnstile/TurnstileResult.php',
        ];

        foreach ($files as $relative) {
            $this->assertPhpFileHasNoEmDashOutsideComments(self::root() . '/' . $relative);
        }
    }

    public function testReadmeCarriesNoEmDash(): void
    {
        $readme = (string) file_get_contents(self::root() . '/README.md');
        self::assertStringNotContainsString(self::EM_DASH, $readme, 'README.md uses an em dash; use a plain hyphen "-" instead');
    }

    public function testAiInstructionsCarryNoEmDash(): void
    {
        $text = (string) file_get_contents(self::root() . '/templates/embed/osf-integration.md');
        self::assertNotSame('', $text);
        self::assertStringNotContainsString(self::EM_DASH, $text);
        self::assertStringNotContainsString('&mdash;', $text);
    }

    public function testInstallNoteCarriesNoEmDash(): void
    {
        ob_start(); // the script's shebang line
        require_once self::root() . '/bin/build-release.php';
        ob_end_clean();

        self::assertStringNotContainsString(self::EM_DASH, osf_build_install_txt('1.2.3'));
    }

    private function assertPhpFileHasNoEmDashOutsideComments(string $file): void
    {
        $source = (string) file_get_contents($file);
        $code = self::stripPhpComments($source);

        self::assertStringNotContainsString(
            self::EM_DASH,
            $code,
            basename($file) . ' uses an em dash outside a comment; use a plain hyphen "-" instead'
        );
        self::assertStringNotContainsString(
            '&mdash;',
            $code,
            basename($file) . ' uses the &mdash; entity; use a plain hyphen "-" instead'
        );
    }

    /**
     * Returns the file's source with every T_COMMENT/T_DOC_COMMENT token
     * removed (token-level, so a dash inside a string literal that merely
     * looks like a comment delimiter is never mistaken for one).
     */
    private static function stripPhpComments(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                [$id, $text] = $token;
                if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
                    continue;
                }
                $out .= $text;
            } else {
                $out .= $token;
            }
        }

        return $out;
    }
}
