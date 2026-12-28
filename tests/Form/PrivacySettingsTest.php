<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Form;

use InvalidArgumentException;
use OpenSendForm\Form\PrivacySettings;
use PHPUnit\Framework\TestCase;

final class PrivacySettingsTest extends TestCase
{
    public function testTextsAreOneTidyLine(): void
    {
        $privacy = PrivacySettings::fromInput(" Bäckerei\n\tMüller\0 ", '', true, "I\r\nagree ");

        self::assertSame('Bäckerei Müller', $privacy->owner);
        self::assertSame('I agree', $privacy->consentText());
    }

    public function testTheStandardConsentTextFollowsTheOwner(): void
    {
        $text = static fn (string $owner, bool $on = true): string => PrivacySettings::fromInput($owner, '', $on, '')->consentText();

        self::assertSame('I agree that Example Ltd may use my details to respond to my message.', $text('Example Ltd'));
        self::assertSame('I agree that you may use my details to respond to my message.', $text(''));
        self::assertSame('', $text('Example Ltd', false));
    }

    public function testLengthsAreCountedInCharacters(): void
    {
        self::assertSame(str_repeat('å', 100), PrivacySettings::fromInput(str_repeat('å', 100), '', false, '')->owner);
        foreach ([[str_repeat('a', 101), ''], ['', str_repeat('a', 301)], ["\xFF", '']] as [$owner, $label]) {
            try {
                PrivacySettings::fromInput($owner, '', true, $label);
                self::fail('accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('characters at most', $e->getMessage());
            }
        }
    }

    /** @dataProvider addresses */
    public function testTheAddressMustBeAFullHttpsAddress(string $input, ?string $expected): void
    {
        if ($expected === null) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('must be a full address that starts with https://');
        }
        self::assertSame($expected, PrivacySettings::fromInput('', $input, false, '')->policyUrl);
    }

    /** @return array<string, array{string, ?string}> */
    public static function addresses(): array
    {
        return [
            'none'            => [' ', ''],
            'usual'           => [' https://example.com/privacy ', 'https://example.com/privacy'],
            'query and part'  => ['https://example.com/?p=1&l=en#data', 'https://example.com/?p=1&l=en#data'],
            'letters in path' => ['https://example.se/integritet-för-alla', 'https://example.se/integritet-f%C3%B6r-alla'],
            'http'            => ['http://example.com/privacy', null],
            'no scheme'       => ['example.com/privacy', null],
            'path only'       => ['/privacy', null],
            'no host'         => ['https:///privacy', null],
            'javascript'      => ['javascript:alert(1)', null],
            'data'            => ['data:text/html,x', null],
            'sign-in'         => ['https://user:pass@example.com/', null],
            'quote'           => ['https://example.com/"onclick="x', null],
            'tag'             => ['https://example.com/<script>', null],
            'braces'          => ['https://example.com/{{x}}', null],
            'space'           => ['https://example.com/a b', null],
            'line break'      => ["https://example.com/a\nb", null],
            'too long'        => ['https://example.com/' . str_repeat('a', 500), null],
        ];
    }
}
