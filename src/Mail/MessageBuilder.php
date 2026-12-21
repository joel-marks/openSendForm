<?php

declare(strict_types=1);

namespace OpenSendForm\Mail;

use OpenSendForm\Submit\SubmitContext;

/**
 * Turns a form plus a stored submission's fields into a safe outbound
 * message (subject, plain-text body, HTML body and optional Reply-To).
 *
 * This class is the last line of defence for the mail security policy, in
 * addition to (never instead of) PHPMailer's own protections:
 *
 *  - From is decided by the delivery layer, never here.
 *  - Reply-To is ONLY the submitter's `email` field, and only when it is a
 *    syntactically valid address; a header-injection attempt fails the
 *    filter and yields no Reply-To at all.
 *  - The Subject is derived from the form name with all control characters
 *    (newlines included) collapsed away, so nothing the submitter typed can
 *    reach or forge a header.
 *  - Field names are flattened to a single line and both names and values
 *    have control characters stripped and are truncated at a sane cap.
 *  - Every submitted string is HTML-escaped in the HTML part (by the
 *    template, templates/email/notification.php).
 *  - Internal (_osf_*) and Turnstile widget fields are never listed, even
 *    if an older stored submission still carries them.
 */
final class MessageBuilder
{
    /** Maximum characters kept for a single field value in the body. */
    public const VALUE_CAP = 5000;

    /** Maximum characters kept for a field name (or the subject's form name). */
    public const NAME_CAP = 200;

    private const PROJECT_URL = 'https://opensendform.com';

    private string $template;

    /**
     * @param string|null $host This installation's host name, for the footer.
     */
    public function __construct(private ?string $host = null, ?string $template = null)
    {
        $this->template = $template ?? dirname(__DIR__, 2) . '/templates/email/notification.php';
    }

    /**
     * Build the message for a submission.
     *
     * @param array<string,mixed> $form      The owning form row (uses 'name').
     * @param array<string,mixed> $fields    The decoded stored content.
     * @param string|null         $origin    The submitting site's origin.
     * @param string|null         $createdAt Receipt time, 'Y-m-d H:i:s' UTC.
     */
    public function build(array $form, array $fields, ?string $origin = null, ?string $createdAt = null): BuiltMessage
    {
        $formName = isset($form['name']) ? (string) $form['name'] : '';
        $view = $this->viewData($formName, $fields, $origin, $createdAt);

        return new BuiltMessage(
            $this->buildSubject($formName),
            $this->renderText($view),
            $this->renderHtml($view),
            $this->extractReplyTo($fields)
        );
    }

    /**
     * Subject line: a fixed prefix plus the sanitised form name.
     */
    public function buildSubject(string $formName): string
    {
        $name = $this->sanitiseHeaderText($formName);
        $subject = $name === '' ? 'New form submission' : 'New form submission: ' . $name;

        return $this->truncate($subject, self::NAME_CAP + 32);
    }

    /**
     * The sanitised (but not yet escaped) content shared by both parts, so
     * the HTML and plain-text versions cannot drift apart.
     *
     * @param array<string,mixed> $fields
     * @return array{heading:string, rows:list<array{label:string, value:string}>, reply:?string, footer:list<string>, projectUrl:string}
     */
    private function viewData(string $formName, array $fields, ?string $origin, ?string $createdAt): array
    {
        $name = $this->truncate($this->sanitiseHeaderText($formName), self::NAME_CAP);

        $rows = [];
        foreach ($fields as $field => $value) {
            $field = (string) $field;
            if (str_starts_with($field, '_osf_') || in_array($field, SubmitContext::WIDGET_FIELDS, true)) {
                continue;
            }
            $rows[] = ['label' => $this->humanise($field), 'value' => $this->sanitiseFieldValue($value)];
        }

        $footer = [];
        $site = $this->sanitiseHeaderText((string) $origin);
        if ($site !== '') {
            $footer[] = 'Site: ' . $this->truncate($site, self::NAME_CAP);
        }
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $createdAt, new \DateTimeZone('UTC'));
        if ($time !== false) {
            $footer[] = 'Received: ' . $time->format('j F Y, H:i') . ' UTC';
        }
        if (($fields[SubmitContext::META_TURNSTILE_VERIFIED] ?? false) === true) {
            $footer[] = 'Spam check: passed (Cloudflare Turnstile)';
        }

        if ($this->host !== null) {
            $footer[] = 'Relayed by ' . $this->truncate($this->sanitiseHeaderText($this->host), self::NAME_CAP);
        }

        return [
            'heading'    => $name === '' ? 'New message' : 'New message from ' . $name,
            'rows'       => $rows,
            'reply'      => $this->extractReplyTo($fields),
            'footer'     => $footer,
            'projectUrl' => self::PROJECT_URL,
        ];
    }

    /**
     * "Label: value" blocks separated by blank lines. A multi-line value goes
     * on indented lines, so it can never pose as a label or the footer.
     *
     * @param array{heading:string, rows:list<array{label:string, value:string}>, reply:?string, footer:list<string>, projectUrl:string} $view
     */
    private function renderText(array $view): string
    {
        $blocks = [$view['heading']];
        foreach ($view['rows'] as $row) {
            $blocks[] = str_contains($row['value'], "\n")
                ? $row['label'] . ":\n    " . str_replace("\n", "\n    ", $row['value'])
                : $row['label'] . ': ' . $row['value'];
        }
        if ($view['rows'] === []) {
            $blocks[] = '(no fields were submitted)';
        }
        if ($view['reply'] !== null) {
            $blocks[] = 'Reply to this email to respond to ' . $view['reply'];
        }
        $footer = [...$view['footer'], 'Powered by openSendForm (' . $view['projectUrl'] . ')'];
        $blocks[] = "----\n" . implode("\n", $footer);

        return implode("\n\n", $blocks) . "\n";
    }

    /**
     * @param array{heading:string, rows:list<array{label:string, value:string}>, reply:?string, footer:list<string>, projectUrl:string} $view
     */
    private function renderHtml(array $view): string
    {
        ob_start();
        try {
            require $this->template;
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /**
     * Extract a Reply-To from the submitter's `email` field, or null.
     */
    public function extractReplyTo(array $fields): ?string
    {
        $email = $fields['email'] ?? null;
        if (!is_string($email)) {
            return null;
        }

        $valid = filter_var(trim($email), FILTER_VALIDATE_EMAIL);

        return $valid === false ? null : $valid;
    }

    /**
     * Collapse a header-context string to a single trimmed line with every
     * control character (newlines, tabs, C0, DEL) removed.
     */
    private function sanitiseHeaderText(string $text): string
    {
        // Control-char ranges are single ASCII bytes; no /u so valid UTF-8
        // multibyte sequences (bytes >= 0x80) are left intact.
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
        $text = (string) preg_replace('/\s+/', ' ', $text);

        return trim($text);
    }

    /**
     * Field name as a label: "first_name" becomes "First name". Single line,
     * control-free, capped, never blank.
     */
    private function humanise(string $name): string
    {
        $label = $this->sanitiseHeaderText((string) preg_replace('/[_-]+/', ' ', $name));
        if ($label === '') {
            return '(unnamed)';
        }
        $label = mb_strtoupper(mb_substr($label, 0, 1)) . mb_substr($label, 1);

        return $this->truncate($label, self::NAME_CAP);
    }

    /**
     * Field value for the body: line endings normalised, control characters
     * (bar tab and newline) stripped, value truncated at the cap.
     */
    private function sanitiseFieldValue(mixed $value): string
    {
        $value = $this->stringify($value);
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        // Strip C0 controls and DEL but keep tab (\x09) and newline (\x0A).
        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);

        return $this->truncate($value, self::VALUE_CAP);
    }

    /**
     * Coerce an arbitrary stored value to a string without emitting PHP
     * notices or leaking type internals.
     */
    private function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return '';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        // Arrays/objects should not appear in normalised submissions; render
        // them defensively rather than throwing inside the mail path.
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Character-accurate truncation with an explicit marker when it bites.
     */
    private function truncate(string $text, int $cap): string
    {
        if (mb_strlen($text) <= $cap) {
            return $text;
        }

        return mb_substr($text, 0, $cap) . '… [truncated]';
    }
}
