<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Docs;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Keeps the app and the website in docs/ in step, without needing Node: pages the
 * app links to must exist, and the site takes its colours from tokens.css.
 */
final class DocsSiteTest extends TestCase
{
    private const EM_DASH = "\xE2\x80\x94";

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    // --- Links from the app -----------------------------------------------

    public function testEveryDocsPageTheAppLinksToExists(): void
    {
        $links = [];
        foreach (self::shippedTexts() as $name => $text) {
            foreach (self::docsPaths($text) as $path) {
                $links[$path][] = $name;
            }
        }

        // The links known to exist, so that a broken search cannot pass unseen.
        foreach ([
            'guides/install', 'guides/reinstall', 'guides/turnstile', 'guides/local-testing', 'guides/embed',
            'guides/build-with-ai', 'guides/data-protection', 'osf-integration.md',
        ] as $path) {
            self::assertArrayHasKey($path, $links);
        }
        foreach ($links as $path => $names) {
            self::assertTrue(
                self::pageExists($path),
                "https://opensendform.com/{$path} has no page in docs/src/content/docs/ (linked from "
                    . implode(', ', array_unique($names)) . ')'
            );
        }
    }

    public function testTheLinkSearchReadsPathsOnly(): void
    {
        self::assertSame(
            ['guides/a', 'guides/b', 'c'],
            self::docsPaths(
                'https://opensendform.com https://opensendform.com/ <a href="https://opensendform.com/guides/a#x">'
                . ' See https://opensendform.com/guides/b/. (https://opensendform.com/c?d=1)'
            )
        );
        self::assertFalse(self::pageExists('guides/no-such-page'));
        self::assertTrue(self::pageExists('guides'));
    }

    /**
     * @return array<string, string> Contents by name.
     */
    private static function shippedTexts(): array
    {
        $texts = [];
        foreach (['src', 'templates', 'public', 'bin', 'migrations'] as $dir) {
            $texts += self::read($dir);
        }
        foreach (['README.md', 'LICENSE'] as $file) {
            $texts[$file] = (string) file_get_contents(self::root() . '/' . $file);
        }
        ob_start(); // the script's shebang line
        require_once self::root() . '/bin/build-release.php';
        ob_end_clean();
        $texts['INSTALL.txt'] = osf_build_install_txt('1.2.3');

        return $texts;
    }

    /**
     * @return list<string>
     */
    private static function docsPaths(string $text): array
    {
        preg_match_all('~https://opensendform\.com/([\w./%-]*)~', $text, $matches);
        $paths = array_map(static fn (string $path): string => rtrim($path, './'), $matches[1]);

        return array_values(array_filter($paths, static fn (string $path): bool => $path !== ''));
    }

    private static function pageExists(string $path): bool
    {
        $base = self::root() . '/docs/src/content/docs/' . $path;
        foreach (['.md', '.mdx', '/index.md', '/index.mdx'] as $ending) {
            if (is_file($base . $ending)) {
                return true;
            }
        }

        // Plain files, such as osf-integration.md, come from an endpoint.
        return is_file(self::root() . '/docs/src/pages/' . $path . '.ts');
    }

    // --- Files for AI tools -----------------------------------------------

    public function testTheInstructionsForAiToolsArePublishedFromTheOneMaster(): void
    {
        $endpoint = (string) file_get_contents(self::root() . '/docs/src/pages/osf-integration.md.ts');
        self::assertStringContainsString("'../../../templates/embed/osf-integration.md?raw'", $endpoint);

        $title = strtok((string) file_get_contents(self::root() . '/templates/embed/osf-integration.md'), "\n");
        foreach (self::read('docs/src') + self::read('docs/public') as $name => $text) {
            self::assertStringNotContainsString((string) $title, $text, "{$name} is a second copy");
        }
        self::assertStringContainsString('/osf-integration.md', self::read('docs/src')['docs/src/pages/llms.txt.ts']);

        // A change to the master alone must publish the site again.
        $workflow = (string) file_get_contents(self::root() . '/.github/workflows/docs.yml');
        self::assertSame(2, substr_count($workflow, "- 'templates/embed/osf-integration.md'"));
    }

    // --- Styling and copy -------------------------------------------------

    public function testNoHardcodedColoursOrPixelFontSizes(): void
    {
        $files = self::read('docs/src');
        self::assertArrayHasKey('docs/src/styles/bridge.css', $files);
        $files['docs/astro.config.mjs'] = (string) file_get_contents(self::root() . '/docs/astro.config.mjs');

        foreach ($files as $name => $text) {
            self::assertSame([], self::styleProblems($name, $text), "{$name}: use an --osf-* token, and rem or em");
        }
    }

    public function testTheStyleSearchFindsProblems(): void
    {
        foreach (['a{color:#fff}', 'a{color: rgba(0, 0, 0, 1)}', 'a{color: oklch(50% 0 0)}', 'a{border: 1px solid red}', 'a{font-size: 14px}'] as $css) {
            self::assertCount(1, self::styleProblems('a.css', $css), $css);
        }
        self::assertCount(1, self::styleProblems('a.mdx', '<p style="color:#123456">x</p>'));
        self::assertSame([], self::styleProblems('a.mdx', 'See [this](/guides/x/#add) and [that](#before). Tick green.'));
        self::assertSame([], self::styleProblems('a.css', '/* red */ a{color:var(--osf-text);white-space:nowrap}'));
    }

    /**
     * @return list<string>
     */
    private static function styleProblems(string $name, string $text): array
    {
        $isPage = preg_match('/\.mdx?$/', $name) === 1;
        $text = $isPage
            // Link targets such as "#add" look like colours.
            ? (string) preg_replace('~\]\([^)]*\)|\bhref="[^"]*"~', '', $text)
            : (string) preg_replace('~/\*.*?\*/~s', '', $text);

        $patterns = [
            '/#(?:[0-9a-f]{8}|[0-9a-f]{6}|[0-9a-f]{3,4})\b/i',
            '/\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\s*\(/i',
            '/font(?:-size)?\s*:[^;}]*\d+px/i',
        ];
        if (!$isPage) {
            $patterns[] = '/[:\s(](?:white|black|red|green|blue|yellow|orange|purple|pink|gray|grey|silver|gold|brown|'
                . 'cyan|magenta|maroon|navy|olive|teal|lime|aqua|fuchsia|coral|crimson|indigo|violet|khaki|salmon)(?![\w-])/i';
        }

        $problems = [];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $match) === 1) {
                $problems[] = trim($match[0]);
            }
        }

        return $problems;
    }

    public function testTokensAreImportedFromTheApp(): void
    {
        $config = (string) file_get_contents(self::root() . '/docs/astro.config.mjs');
        self::assertStringContainsString("'../public/assets/tokens.css'", $config);

        foreach (self::read('docs/src') + self::read('docs/public') as $name => $text) {
            if (preg_match('/\.mdx?$/', $name) === 1) {
                $text = (string) preg_replace('/^```.*?^```$/ms', '', $text); // examples for the reader's own website
            }
            self::assertDoesNotMatchRegularExpression('/--osf-[\w-]+\s*:\s/', $text, "{$name} defines an --osf-* token");
        }
    }

    public function testPagesCarryNoEmDash(): void
    {
        foreach (self::read('docs/src/content') + self::read('docs/src/pages') as $name => $text) {
            self::assertStringNotContainsString(self::EM_DASH, $text, "{$name} uses an em dash");
        }
    }

    /**
     * @return array<string, string> Contents by path from the repository root.
     */
    private static function read(string $dir): array
    {
        $texts = [];
        $path = self::root() . '/' . $dir;
        if (!is_dir($path)) {
            return $texts;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
            $texts[substr((string) $file, strlen(self::root()) + 1)] = (string) file_get_contents((string) $file);
        }

        return $texts;
    }
}
