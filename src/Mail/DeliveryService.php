<?php

declare(strict_types=1);

namespace OpenSendForm\Mail;

use OpenSendForm\Clock\Clock;
use OpenSendForm\Config;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Privacy\Redact;
use OpenSendForm\Submission\SubmissionRepository;
use OpenSendForm\Text;

/**
 * Drives one delivery attempt per call and, separately, the operator's
 * retry sweep.
 *
 * Synchronous-first: the submit pipeline makes exactly one in-request
 * attempt. Whatever happens, the submission is already stored — a failure
 * only schedules a retry and never affects the submitter's response. The
 * retry machinery is nothing more than re-running attemptDelivery() for
 * rows whose next_attempt_at has come due (see retryDue()); there is no
 * queue beyond the submissions table.
 */
final class DeliveryService
{
    public const RESULT_SENT = 'sent';
    public const RESULT_FAILED = 'failed';
    public const RESULT_DEAD = 'dead';
    public const RESULT_SKIPPED = 'skipped';

    /** Cap for the stored last_error string. */
    private const ERROR_CAP = 1000;

    private SubmissionRepository $submissions;
    private FormRepository $forms;
    private MessageBuilder $builder;
    private MailerInterface $mailer;
    private Config $config;
    private Clock $clock;

    public function __construct(
        SubmissionRepository $submissions,
        FormRepository $forms,
        MessageBuilder $builder,
        MailerInterface $mailer,
        Config $config,
        Clock $clock
    ) {
        $this->submissions = $submissions;
        $this->forms = $forms;
        $this->builder = $builder;
        $this->mailer = $mailer;
        $this->config = $config;
        $this->clock = $clock;
    }

    /**
     * Whether PHP can build the email. Without mbstring it cannot.
     */
    public static function canBuildMessages(): bool
    {
        return function_exists('mb_substr');
    }

    /**
     * Attempt to deliver a single stored submission.
     *
     * While mbstring is missing nothing is attempted: the submission stays as it
     * is and stays due, so the sweep sends it once the extension is back.
     *
     * On success the submission is marked 'sent' and the message deleted. On failure
     * it is marked 'failed' and the next attempt planned (RetrySchedule). Once it has
     * expired it is not tried any more: the message is deleted, the status 'dead'.
     * The monitor's own message gets one attempt only.
     *
     * @return string One of the RESULT_* constants.
     */
    public function attemptDelivery(int $submissionId): string
    {
        $submission = $this->submissions->findById($submissionId);
        if ($submission === null || $submission['content'] === null) {
            return self::RESULT_SKIPPED; // Without a message there is nothing to send.
        }

        $nowUnix = $this->clock->now();
        if ($submission['expires_at'] !== null && $submission['expires_at'] <= gmdate('Y-m-d H:i:s', $nowUnix)) {
            $this->submissions->expireDue();

            return self::RESULT_DEAD;
        }

        if (!self::canBuildMessages()) {
            return self::RESULT_SKIPPED;
        }

        // While sending is off a submission is skipped untouched: no attempt is
        // counted, and it goes out once sending is on, if it has not expired.
        if (!$this->canDeliver()) {
            return self::RESULT_SKIPPED;
        }

        $form = $this->forms->findById((int) $submission['form_id']);
        if ($form === null) {
            // No recipient to deliver to; nothing sensible to retry.
            return self::RESULT_SKIPPED;
        }

        $fields = $this->decodeFields($submission['content']);
        $message = $this->builder->build(
            $form,
            $fields,
            $submission['origin'] ?? null,
            $submission['created_at'] ?? null
        );

        $attemptedAt = gmdate('Y-m-d H:i:s', $nowUnix);
        $attempts = (int) $submission['attempts'] + 1;

        // The dark canary: a synthetic monitor probe genuinely runs the SMTP
        // transaction (that is the proof the pipeline works), but it is
        // addressed to the service's own From/send address, never the form's
        // real recipient - so the accepted message lands in the service mailbox
        // and reaches no human. Real submissions always go to the form owner.
        $isSynthetic = (int) $submission['is_synthetic'] === 1;
        $recipient = $isSynthetic
            ? $this->config->mailFromAddress()
            : (string) $form['recipient_email'];

        try {
            $this->mailer->send(
                $recipient,
                $message->replyTo(),
                $message->subject(),
                $message->textBody(),
                $message->htmlBody()
            );
        } catch (\Throwable $e) {
            // The mail server's answer may name the visitor, who is the Reply-To.
            $reason = $this->truncateError(Redact::emails(
                $e->getMessage(),
                [(string) $form['recipient_email'], $this->config->mailFromAddress()]
            ));
            if ($isSynthetic) {
                $this->submissions->markDead($submissionId, $attempts, $reason, $attemptedAt);

                return self::RESULT_DEAD;
            }

            // A message from an older version may not have its period yet.
            $expiresAt = $submission['expires_at'] === null
                ? $nowUnix + $form['retention_days'] * 86400
                : (int) strtotime($submission['expires_at'] . ' UTC');
            $next = RetrySchedule::next($attempts, $nowUnix, $expiresAt, $this->config->mailRetryBackoffMinutes());
            $this->submissions->markFailed(
                $submissionId,
                $attempts,
                $reason,
                $attemptedAt,
                $next === null ? null : gmdate('Y-m-d H:i:s', $next)
            );

            return self::RESULT_FAILED;
        }

        $this->submissions->markSent($submissionId, $attempts, $attemptedAt);

        return self::RESULT_SENT;
    }

    /**
     * Re-attempt every submission the sweep finds due: 'failed' rows whose
     * backoff has elapsed AND never-attempted 'received' rows (see
     * SubmissionRepository::findDueForRetry). With mail disabled the received
     * rows are skipped untouched; enabling mail later delivers them.
     *
     * @param string|null $now A 'Y-m-d H:i:s' UTC cutoff; defaults to the
     *                         clock's current time.
     * @return array<string,int> Summary counts keyed by outcome plus 'attempted'.
     */
    public function retryDue(?string $now = null): array
    {
        $now ??= gmdate('Y-m-d H:i:s', $this->clock->now());

        $summary = [
            'attempted'         => 0,
            self::RESULT_SENT   => 0,
            self::RESULT_FAILED => 0,
            self::RESULT_DEAD   => 0,
            self::RESULT_SKIPPED => 0,
        ];

        foreach ($this->submissions->findDueForRetry($now) as $row) {
            $result = $this->attemptDelivery((int) $row['id']);
            $summary['attempted']++;
            $summary[$result] = ($summary[$result] ?? 0) + 1;
        }

        return $summary;
    }

    /**
     * Whether mail can actually be sent right now. Mirrors DeliveryStage's
     * gate: MAIL_ENABLED is the primary switch, a non-empty SMTP_HOST the
     * secondary guard.
     */
    private function canDeliver(): bool
    {
        return $this->config->mailEnabled() && trim($this->config->smtpHost()) !== '';
    }

    /**
     * Decode the stored content JSON to a fields map. Invalid content yields an
     * empty map.
     *
     * @return array<string,mixed>
     */
    private function decodeFields(mixed $content): array
    {
        if (!is_string($content) || $content === '') {
            return [];
        }

        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function truncateError(string $message): string
    {
        return Text::limit(trim($message), self::ERROR_CAP, '…');
    }
}
