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
    public function testThePolicyIsAPathOrAFullHttpsAddressElsewhere(string $input, ?string $expected): void
    {
        if ($expected === null) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('must be a page on your website, such as /privacy, or a full address that starts with https://');
        }
        $origins = ['https://example.com', 'https://www.example.com', 'http://localhost:5173'];
        self::assertSame($expected, PrivacySettings::fromInput('', $input, false, '', $origins)->policyUrl);
    }

    /** @return array<string, array{string, ?string}> */
    public static function addresses(): array
    {
        return [
            'none'               => [' ', ''],
            'a word'             => ['privacy', '/privacy'],
            'a path'             => [' /privacy ', '/privacy'],
            'a longer path'      => ['/legal/privacy', '/legal/privacy'],
            'without the slash'  => ['legal/privacy.html', '/legal/privacy.html'],
            'a file'             => ['privacy.html', '/privacy.html'],
            'query and part'     => ['/?p=1&l=en#data', '/?p=1&l=en#data'],
            'only a query'       => ['?page=privacy', '/?page=privacy'],
            'letters in path'    => ['/integritet-för-alla', '/integritet-f%C3%B6r-alla'],
            'on the website'     => ['https://example.com/privacy', '/privacy'],
            'second website'     => ['HTTPS://WWW.Example.com/Legal?a=1#b', '/Legal?a=1#b'],
            'no scheme'          => ['example.com/privacy', '/privacy'],
            'its front page'     => ['https://example.com', '/'],
            'local testing'      => ['http://localhost:5173/privacy', '/privacy'],
            'elsewhere'          => ['https://policies.example.org/shop?x=1', 'https://policies.example.org/shop?x=1'],
            'similar name'       => ['https://example.com.evil.example/a', 'https://example.com.evil.example/a'],
            'elsewhere, letters' => ['https://example.se/integritet-för-alla', 'https://example.se/integritet-f%C3%B6r-alla'],
            'elsewhere, http'    => ['http://example.org/privacy', null],
            'http, own name'     => ['http://example.com/privacy', null],
            'other, no scheme'   => ['example.org/privacy', null],
            'www, no scheme'     => ['www.example.org', null],
            'two slashes'        => ['//evil.example/privacy', null],
            'three slashes'      => ['///evil.example', null],
            'slashes after host' => ['https://example.com//evil.example', null],
            'no host'            => ['https:///privacy', null],
            'javascript'         => ['javascript:alert(1)', null],
            'data'               => ['data:text/html,x', null],
            'mailto'             => ['mailto:a@example.com', null],
            'sign-in'            => ['https://user:pass@example.org/', null],
            'sign-in trick'      => ['https://example.com@evil.example/', null],
            'backslash'          => ['/\\evil.example', null],
            'backslash first'    => ['\\\\evil.example', null],
            'quote'              => ['/"onclick="x', null],
            'tag'                => ['/<script>', null],
            'braces'             => ['/{{x}}', null],
            'space'              => ['/a b', null],
            'line break'         => ["/a\nb", null],
            'tab after a slash'  => ["/\t/evil.example", null],
            'null byte'          => ["/a\0b", null],
            'too long'           => ['/' . str_repeat('a', 500), null],
        ];
    }

    /** Values from before paths were possible are left alone until they are changed. */
    public function testASavedAddressStaysAsItIsUntilItIsChanged(): void
    {
        $origins = ['https://example.com'];
        $saved = 'https://example.com/privacy';
        $policy = static fn (string $typed): string => PrivacySettings::fromInput('', $typed, false, '', $origins, $saved)->policyUrl;

        self::assertSame($saved, $policy(' ' . $saved));
        self::assertSame('/privacy-2', $policy($saved . '-2'));
        self::assertSame('', $policy(''));
    }
}
