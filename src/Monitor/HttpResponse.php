<?php

declare(strict_types=1);

namespace OpenSendForm\Monitor;

/**
 * An HTTP response: status code, raw body and headers.
 *
 * Deliberately tiny — the monitor only needs the status (to tell an ok
 * submission from an honest error) and the body (to parse the token JSON). The
 * update check also reads a header.
 */
final class HttpResponse
{
    /**
     * @param array<string, string> $headers Lower-case name => value.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = []
    ) {
    }

    /**
     * A 2xx response.
     */
    public function isOk(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * Decode the JSON body to an array, or null when it is not a JSON object.
     *
     * @return array<string, mixed>|null
     */
    public function json(): ?array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : null;
    }
}
