<?php

declare(strict_types=1);

namespace OpenSendForm\Form;

use InvalidArgumentException;
use OpenSendForm\Clock\Clock;
use OpenSendForm\Http\OriginMatcher;
use OpenSendForm\Storage\Database;
use OpenSendForm\Submission\SubmissionRepository;

/**
 * Data-access layer for forms.
 *
 * A form is the unit of configuration: one record per embedded form,
 * carrying its own public key, recipient, allowed origins and toggles.
 * All access goes through prepared statements on the Database wrapper.
 */
final class FormRepository
{
    private Database $db;

    public function __construct(Database $db, private ?Clock $clock = null)
    {
        $this->db = $db;
    }

    /**
     * How many days an undelivered message is kept (the retention_days column): the
     * bounds, inclusive, and what a new form gets.
     */
    public const KEEP_DAYS_MIN = 1;
    public const KEEP_DAYS_MAX = 5;
    public const KEEP_DAYS_DEFAULT = 3;

    /**
     * Create a form, generating its public key.
     *
     * @param array<int, string> $allowedOrigins Origins as supplied by the
     *        caller; each is normalised and validated.
     * @return array<string, mixed> The created form (hydrated).
     *
     * @throws InvalidArgumentException on a bad recipient, origin or period,
     *         or when no origins are supplied.
     */
    public function createForm(
        string $name,
        string $recipientEmail,
        array $allowedOrigins,
        int $keepDays = self::KEEP_DAYS_DEFAULT,
        bool $isActive = true,
        bool $allowNojs = false,
        bool $confetti = false
    ): array {
        $name = $this->normaliseName($name);
        $recipientEmail = $this->normaliseRecipient($recipientEmail);
        $origins = $this->normaliseOrigins($allowedOrigins);
        self::checkKeepDays($keepDays);

        $key = FormKey::generate();
        $now = self::now();

        $this->db->execute(
            'INSERT INTO forms
                (form_key, name, recipient_email, allowed_origins,
                 retention_days, is_active, allow_nojs, confetti, created_at, updated_at)
             VALUES
                (:form_key, :name, :recipient_email, :allowed_origins,
                 :retention_days, :is_active, :allow_nojs, :confetti, :created_at, :updated_at)',
            [
                'form_key'        => $key,
                'name'            => $name,
                'recipient_email' => $recipientEmail,
                'allowed_origins' => json_encode($origins, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'retention_days'  => $keepDays,
                'is_active'       => $isActive ? 1 : 0,
                'allow_nojs'      => $allowNojs ? 1 : 0,
                'confetti'        => $confetti ? 1 : 0,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]
        );

        $id = (int) $this->db->pdo()->lastInsertId();

        $form = $this->findById($id);
        if ($form === null) {
            // Should be unreachable: we just inserted the row.
            throw new \RuntimeException('Failed to load form after creation.');
        }

        return $form;
    }

    /**
     * Update a form's editable fields. Its key never changes; whether it is active,
     * Turnstile and the privacy texts have their own setters. Reuses the same
     * normalisation/validation as createForm so controllers never duplicate it.
     * A changed period also moves the expiry of messages that still wait.
     *
     * @param array<int, string> $allowedOrigins
     * @return bool True if a row was updated.
     *
     * @throws InvalidArgumentException on a bad recipient, origin or period,
     *         or when no origins are supplied.
     */
    public function updateForm(
        int $id,
        string $name,
        string $recipientEmail,
        array $allowedOrigins,
        int $keepDays,
        bool $allowNojs,
        bool $confetti
    ): bool {
        $name = $this->normaliseName($name);
        $recipientEmail = $this->normaliseRecipient($recipientEmail);
        $origins = $this->normaliseOrigins($allowedOrigins);
        self::checkKeepDays($keepDays);

        $before = $this->findById($id);
        $statement = $this->db->execute(
            'UPDATE forms
                SET name = :name,
                    recipient_email = :recipient_email,
                    allowed_origins = :allowed_origins,
                    retention_days = :retention_days,
                    allow_nojs = :allow_nojs,
                    confetti = :confetti,
                    updated_at = :now
              WHERE id = :id',
            [
                'name'            => $name,
                'recipient_email' => $recipientEmail,
                'allowed_origins' => json_encode($origins, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'retention_days'  => $keepDays,
                'allow_nojs'      => $allowNojs ? 1 : 0,
                'confetti'        => $confetti ? 1 : 0,
                'now'             => self::now(),
                'id'              => $id,
            ]
        );

        if ($before !== null) {
            $this->submissions()->movePeriod($id, $keepDays - $before['retention_days']);
        }

        return $statement->rowCount() > 0;
    }

    /**
     * Change only how many days undelivered messages are kept.
     *
     * @return bool False when there is no such form.
     *
     * @throws InvalidArgumentException if the period is outside the allowed range.
     */
    public function setKeepDays(int $id, int $keepDays): bool
    {
        self::checkKeepDays($keepDays);
        $form = $this->findById($id);
        if ($form === null) {
            return false;
        }
        $this->db->execute(
            'UPDATE forms SET retention_days = :days, updated_at = :now WHERE id = :id',
            ['days' => $keepDays, 'now' => self::now(), 'id' => $id]
        );
        $this->submissions()->movePeriod($id, $keepDays - $form['retention_days']);

        return true;
    }

    /**
     * Remember the newest delivery of a form (see Submission\DeliveryStates).
     *
     * @param array{status: string, created_at: string, at: string} $delivery
     */
    public function setLastDelivery(int $id, array $delivery): void
    {
        $this->setJson('last_delivery', $id, $delivery);
    }

    /**
     * Remember which alerts were sent about a form (see Monitor\MonitorService).
     *
     * @param array<string, bool|string> $alerts
     */
    public function setDeliveryAlerts(int $id, array $alerts): void
    {
        $this->setJson('delivery_alerts', $id, $alerts);
    }

    /**
     * @param 'last_delivery'|'delivery_alerts' $column
     * @param array<string, mixed>              $value
     */
    private function setJson(string $column, int $id, array $value): void
    {
        $this->db->execute(
            "UPDATE forms SET {$column} = :value WHERE id = :id",
            ['value' => json_encode($value, JSON_THROW_ON_ERROR), 'id' => $id]
        );
    }

    private function submissions(): SubmissionRepository
    {
        return new SubmissionRepository($this->db, $this->clock);
    }

    /**
     * Count active forms (for the dashboard).
     */
    public function countActive(): int
    {
        $row = $this->db->fetchOne('SELECT COUNT(*) AS c FROM forms WHERE is_active = 1');

        return (int) ($row['c'] ?? 0);
    }

    /**
     * Find an ACTIVE form by its public key, or null.
     *
     * @return array<string, mixed>|null
     */
    public function findByKey(string $formKey): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM forms WHERE form_key = :form_key AND is_active = 1',
            ['form_key' => $formKey]
        );

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * Find a form by id regardless of active state, or null.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM forms WHERE id = :id',
            ['id' => $id]
        );

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * List all forms, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForms(): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM forms ORDER BY id DESC');

        return array_map([$this, 'hydrate'], $rows);
    }

    /**
     * Enable or disable a form.
     *
     * @return bool True if a row was updated.
     */
    public function setActive(int $id, bool $active): bool
    {
        $statement = $this->db->execute(
            'UPDATE forms SET is_active = :active, updated_at = :now WHERE id = :id',
            [
                'active' => $active ? 1 : 0,
                'now'    => self::now(),
                'id'     => $id,
            ]
        );

        return $statement->rowCount() > 0;
    }

    /**
     * Save the Turnstile keys and the switch. Whether Turnstile is on is then
     * decided by Turnstile\TurnstileKeys::on().
     *
     * It cannot be on without both keys: such a form would either never verify or
     * show a widget with no secret behind it. Switched off, the keys may stay, one
     * of them or both. Empty strings are treated as null.
     *
     * @param bool|null $on Null means on when there is a key.
     *
     * @return bool True if a row was updated.
     *
     * @throws InvalidArgumentException if it is on without both keys.
     */
    public function setTurnstile(int $id, ?string $sitekey, ?string $secret, ?bool $on = null): bool
    {
        $sitekey = trim((string) $sitekey);
        $secret = trim((string) $secret);
        $on ??= $sitekey !== '' || $secret !== '';

        if ($on && ($sitekey === '' || $secret === '')) {
            throw new InvalidArgumentException(
                'Turnstile needs both a site key and a secret key. Enter both, or turn it off.'
            );
        }

        $statement = $this->db->execute(
            'UPDATE forms
                SET turnstile_enabled = :on,
                    turnstile_sitekey = :sitekey,
                    turnstile_secret = :secret,
                    updated_at = :now
              WHERE id = :id',
            [
                'on'      => $on ? 1 : 0,
                'sitekey' => $sitekey === '' ? null : $sitekey,
                'secret'  => $secret === '' ? null : $secret,
                'now'     => self::now(),
                'id'      => $id,
            ]
        );

        return $statement->rowCount() > 0;
    }

    /**
     * Save the website owner, the privacy policy address and the consent tick box.
     *
     * @return bool True if a row was updated.
     */
    public function setPrivacy(int $id, PrivacySettings $privacy): bool
    {
        $statement = $this->db->execute(
            'UPDATE forms
                SET website_owner = :owner,
                    privacy_url = :url,
                    consent = :consent,
                    consent_label = :label,
                    updated_at = :now
              WHERE id = :id',
            [
                'owner'   => $privacy->owner === '' ? null : $privacy->owner,
                'url'     => $privacy->policyUrl === '' ? null : $privacy->policyUrl,
                'consent' => $privacy->consent ? 1 : 0,
                'label'   => $privacy->consentLabel === '' ? null : $privacy->consentLabel,
                'now'     => self::now(),
                'id'      => $id,
            ]
        );

        return $statement->rowCount() > 0;
    }

    /**
     * Remember the embed code that is on the website (see Embed\EmbedStatus).
     *
     * @param array<string, mixed> $record
     */
    public function setEmbedCopied(int $id, array $record): void
    {
        $this->db->execute(
            'UPDATE forms SET embed_copied = :record, embed_notice = 0 WHERE id = :id',
            ['record' => json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'id' => $id]
        );
    }

    /**
     * Delete a form row by id. Does NOT touch its submissions — the caller
     * (controller/CLI) orchestrates the cascade, deleting submissions first so
     * it can report how many were destroyed. Kept deliberately narrow.
     *
     * @return int Number of form rows deleted (0 or 1).
     */
    public function deleteForm(int $id): int
    {
        $statement = $this->db->execute(
            'DELETE FROM forms WHERE id = :id',
            ['id' => $id]
        );

        return $statement->rowCount();
    }

    /**
     * @throws InvalidArgumentException if the name is empty after trimming.
     */
    private function normaliseName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('Form name must not be empty.');
        }

        return $name;
    }

    /**
     * @throws InvalidArgumentException if the recipient is not a valid email.
     */
    private function normaliseRecipient(string $recipientEmail): string
    {
        $recipientEmail = trim($recipientEmail);
        if (filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException("Invalid recipient email: {$recipientEmail}");
        }

        return $recipientEmail;
    }

    /**
     * @throws InvalidArgumentException if the period is outside the allowed range.
     */
    private static function checkKeepDays(int $keepDays): void
    {
        if ($keepDays < self::KEEP_DAYS_MIN || $keepDays > self::KEEP_DAYS_MAX) {
            throw new InvalidArgumentException(sprintf(
                'Undelivered messages can be kept for %d to %d days. Enter a whole number.',
                self::KEEP_DAYS_MIN,
                self::KEEP_DAYS_MAX
            ));
        }
    }

    /**
     * Normalise and validate a list of origins.
     *
     * Each origin is reduced to scheme + host + optional port, with no
     * path, query, fragment or trailing slash. Without a scheme it gets one (withScheme()).
     * Scheme and host are lower-cased, and the scheme's default port is dropped.
     * Duplicates are removed while preserving order.
     *
     * @param array<int, string> $origins
     * @return array<int, string>
     *
     * @throws InvalidArgumentException on an empty list or invalid origin.
     */
    public function normaliseOrigins(array $origins): array
    {
        $normalised = [];
        foreach ($origins as $origin) {
            $clean = $this->normaliseOrigin($origin);
            if (!in_array($clean, $normalised, true)) {
                $normalised[] = $clean;
            }
        }

        if ($normalised === []) {
            throw new InvalidArgumentException('Enter at least one website address.');
        }

        return $normalised;
    }

    /**
     * A website address with its scheme. A typed scheme stays. Without one, this
     * computer gets http://, as development servers use that, and everything else
     * https://. admin.js has the same rule (withScheme): keep them equal.
     */
    public static function withScheme(string $address): string
    {
        if (str_contains($address, '://') || str_starts_with($address, '//')) {
            return $address;
        }
        $local = '~^(?:localhost|127\.0\.0\.1|\[::1\]|[^/?#@:\s]+\.localhost)(?=[:/?#]|$)~i';

        return (preg_match($local, $address) === 1 ? 'http://' : 'https://') . $address;
    }

    /**
     * Normalise a single origin string.
     *
     * @throws InvalidArgumentException if it is not a valid origin.
     */
    private function normaliseOrigin(string $origin): string
    {
        $origin = trim($origin);
        if ($origin === '') {
            throw new InvalidArgumentException('A website address must not be empty.');
        }

        $full = self::withScheme($origin);
        $parts = parse_url($full);
        if (
            $parts === false
            || !isset($parts['scheme'], $parts['host'])
            || preg_match('/[\s\x00-\x1F\x7F"\'<>\\\\]/', $full) === 1
        ) {
            throw new InvalidArgumentException("This is not a website address, such as example.com: {$origin}");
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new InvalidArgumentException("A website address must start with https:// or http://: {$origin}");
        }

        // An origin carries no path, query or fragment. A bare trailing
        // slash is tolerated (and stripped); anything more is rejected.
        $path = $parts['path'] ?? '';
        if ($path !== '' && $path !== '/') {
            throw new InvalidArgumentException("A website address must not contain a page name: {$origin}");
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException("A website address must not contain ? or #: {$origin}");
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException("A website address must not contain sign-in details: {$origin}");
        }

        $host = strtolower($parts['host']);
        $result = $scheme . '://' . $host;

        if (isset($parts['port'])) {
            $result .= ':' . $parts['port'];
        }

        return OriginMatcher::withoutDefaultPort($result);
    }

    /**
     * Cast a raw row into typed PHP values.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $origins = json_decode((string) $row['allowed_origins'], true);
        // Versions before 0.5.4 saved a default port as typed, which never matched.
        $origins = is_array($origins)
            ? array_values(array_unique(array_map([OriginMatcher::class, 'withoutDefaultPort'], $origins)))
            : [];

        $copied = json_decode((string) ($row['embed_copied'] ?? ''), true);
        $lastDelivery = json_decode((string) ($row['last_delivery'] ?? ''), true);
        $alerts = json_decode((string) ($row['delivery_alerts'] ?? ''), true);

        return [
            'id'              => (int) $row['id'],
            'form_key'        => (string) $row['form_key'],
            'name'            => (string) $row['name'],
            'recipient_email' => (string) $row['recipient_email'],
            'allowed_origins' => $origins,
            'retention_days'  => (int) $row['retention_days'],
            'is_active'       => (int) $row['is_active'],
            'allow_nojs'      => (int) $row['allow_nojs'],
            // Absent for a moment during an upgrade, before migration 014.
            'confetti'        => (int) ($row['confetti'] ?? 0),
            'embed_copied'    => is_array($copied) ? $copied : null,
            'embed_notice'    => (int) ($row['embed_notice'] ?? 0),
            // And for these two and migration 015.
            'last_delivery'   => is_array($lastDelivery) ? $lastDelivery : null,
            'delivery_alerts' => is_array($alerts) ? $alerts : null,
            // And for these four and migration 017.
            'website_owner'   => isset($row['website_owner']) ? (string) $row['website_owner'] : null,
            'privacy_url'     => isset($row['privacy_url']) ? (string) $row['privacy_url'] : null,
            'consent'         => (int) ($row['consent'] ?? 0),
            'consent_label'   => isset($row['consent_label']) ? (string) $row['consent_label'] : null,
            'turnstile_sitekey' => isset($row['turnstile_sitekey']) && $row['turnstile_sitekey'] !== null
                ? (string) $row['turnstile_sitekey'] : null,
            'turnstile_secret'  => isset($row['turnstile_secret']) && $row['turnstile_secret'] !== null
                ? (string) $row['turnstile_secret'] : null,
            // Null, or absent before migration 018: having both keys decides.
            'turnstile_enabled' => (int) ($row['turnstile_enabled'] ?? 1),
            'created_at'      => (string) $row['created_at'],
            'updated_at'      => (string) $row['updated_at'],
        ];
    }

    /**
     * Current UTC timestamp in a portable, lexicographically-sortable form.
     */
    private static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
