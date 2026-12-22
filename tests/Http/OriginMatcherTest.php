<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Http;

use OpenSendForm\Http\OriginMatcher;
use PHPUnit\Framework\TestCase;

final class OriginMatcherTest extends TestCase
{
    public function testNormaliseReducesToSchemeHostPort(): void
    {
        self::assertSame('https://example.com', OriginMatcher::normalise('HTTPS://Example.COM'));
        self::assertSame('http://localhost:8080', OriginMatcher::normalise('http://localhost:8080'));
        // A Referer-style full URL is reduced to its origin.
        self::assertSame('https://example.com', OriginMatcher::normalise('https://example.com/contact?x=1#f'));
    }

    public function testADefaultPortIsTheSameOriginAsNoPort(): void
    {
        self::assertSame('https://example.com', OriginMatcher::normalise('https://example.com:443'));
        self::assertSame('http://example.com', OriginMatcher::normalise('http://example.com:80/page'));
        // Only the scheme's own default port: everything else stays exact.
        self::assertSame('http://example.com:443', OriginMatcher::normalise('http://example.com:443'));
        self::assertSame('https://example.com:80', OriginMatcher::normalise('https://example.com:80'));
        self::assertSame('https://example.com:4433', OriginMatcher::normalise('https://example.com:4433'));
    }

    public function testALinkMayNameTheDefaultPort(): void
    {
        $allowed = ['https://example.com', 'http://plain.example', 'http://localhost:8080'];

        foreach (['https://example.com:443/contact', 'https://example.com:443', 'http://plain.example:80/?a=1'] as $url) {
            self::assertSame($url, OriginMatcher::urlWithin($url, $allowed));
        }
        foreach ([
            'https://example.com:4433/', 'https://example.com:80/', 'https://example.com:443.evil.example/',
            'https://example.com:443@evil.example/', 'http://localhost:8080:80/',
        ] as $url) {
            self::assertNull(OriginMatcher::urlWithin($url, $allowed), $url);
        }
    }

    public function testNormaliseRejectsUnusableValues(): void
    {
        self::assertNull(OriginMatcher::normalise(null));
        self::assertNull(OriginMatcher::normalise(''));
        self::assertNull(OriginMatcher::normalise('null'));
        self::assertNull(OriginMatcher::normalise('example.com')); // no scheme
        self::assertNull(OriginMatcher::normalise('ftp://example.com')); // wrong scheme
    }

    public function testResolvePrefersOriginThenFallsBackToReferer(): void
    {
        self::assertSame(
            'https://example.com',
            OriginMatcher::resolve('https://example.com', 'https://other.com/page')
        );

        // No Origin header -> derive from the Referer URL.
        self::assertSame(
            'https://other.com',
            OriginMatcher::resolve(null, 'https://other.com/page')
        );

        self::assertNull(OriginMatcher::resolve(null, null));
    }

    public function testMatchReturnsOriginOnlyWhenAllowlisted(): void
    {
        $allowed = ['https://example.com', 'http://localhost:8080'];

        self::assertSame(
            'https://example.com',
            OriginMatcher::match('https://example.com', null, $allowed)
        );
        self::assertNull(OriginMatcher::match('https://evil.com', null, $allowed));
        self::assertNull(OriginMatcher::match(null, null, $allowed));
    }
}
