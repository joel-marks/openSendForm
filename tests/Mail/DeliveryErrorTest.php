<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Mail;

use OpenSendForm\Mail\DeliveryError;
use PHPUnit\Framework\TestCase;

final class DeliveryErrorTest extends TestCase
{
    /**
     * @dataProvider errors
     */
    public function testCanaryErrorsInPlainLanguage(string $error, string $expected): void
    {
        self::assertSame($expected, DeliveryError::forCanary($error, 'forms@example.com'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function errors(): array
    {
        $recipient = 'Mail delivery failed: SMTP Error: The following recipients failed: forms@example.com: ';

        return [
            'recipient rejected' => [
                $recipient . "No Such User Here\r\n",
                'The service address forms@example.com rejected the check message. '
                    . 'It must be a real mailbox that accepts mail; see Email settings.',
            ],
            'greylisted' => [
                $recipient . 'Greylisted, please try again later',
                'The check message could not be sent: The following recipients failed: forms@example.com: Greylisted, please try again later',
            ],
            'sign-in' => [
                'Mail delivery failed: SMTP Error: Could not authenticate.',
                'The check message could not be sent: Could not authenticate.',
            ],
            'unknown, several lines' => ["one\r\n two", 'The check message could not be sent: one two'],
        ];
    }

    public function testALongErrorIsCutShort(): void
    {
        self::assertSame(str_repeat('x', 200) . '...', DeliveryError::summary(str_repeat('x', 1000)));
    }
}
