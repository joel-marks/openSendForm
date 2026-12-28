<?php

declare(strict_types=1);

namespace OpenSendForm\Monitor;

use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Clock\Clock;
use OpenSendForm\Config;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Install\ConfigWriter;
use OpenSendForm\Mail\DeliveryError;
use OpenSendForm\Mail\MailerInterface;
use OpenSendForm\Security\MonitorStamp;
use OpenSendForm\Submission\DeliveryStates;
use OpenSendForm\Submission\SubmissionRepository;
use OpenSendForm\Turnstile\TurnstileFaults;
use OpenSendForm\Turnstile\TurnstileKeys;
use Throwable;

/**
 * Zero-noise synthetic monitoring. Core doctrine: a HEALTHY system sends ZERO
 * email to anyone, ever. The only monitor-origin mail a human receives is an
 * alert (or its recovery notice) to MONITOR_ALERT_EMAIL - and that always means
 * "act now".
 *
 * A run has two parts:
 *
 *  1. THE DARK CANARY. One active form is exercised end to end against the
 *     REAL public HTTP endpoints (fetch token -> respect min-submit-time ->
 *     POST a marked submission -> store -> SMTP delivery). The SMTP transaction
 *     genuinely happens - that is the proof the pipeline works - but the probe
 *     is DARK: DeliveryService addresses a synthetic submission to the
 *     service's own From/send address, so the accepted message lands in the
 *     service mailbox and reaches no human. The stored row is flagged synthetic
 *     and deleted after a short time. The canary records ok/fail in
 *     monitor_checks and alerts on each ok<->fail transition.
 *
 *  2. PASSIVE PER-FORM OBSERVATION. Real traffic already drives the delivery
 *     state machine (received -> failed -> dead, or -> sent). For each form the run
 *     reads its last REAL delivery outcome (see DeliveryStates) and sends at most one
 *     of each of these, until deliveries work again:
 *       - the first message could not be delivered;
 *       - within 24 hours the first undelivered message will be deleted. Part of the
 *         first mail when that is already so, as with a period of 1 day;
 *       - undelivered messages have been deleted;
 *     and a recovery notice when a later delivery succeeds. They hold counts, times
 *     and the form's name, never anything a visitor typed. forms.delivery_alerts
 *     remembers what was sent. A disabled form counts while messages of it wait.
 *
 * A run also mails once when a form's Turnstile set-up turns out to be faulty and
 * once when that is over (see TurnstileFaults; submissions discover it).
 *
 * All state lives in the database; nothing is kept in memory between runs.
 */
final class MonitorService
{
    /** The body/subject marker so the service mailbox can recognise probes. */
    public const MARKER = '[openSendForm monitor]';

    /**
     * Seconds added to the configured min-submit-time before a probe POSTs, so
     * the token ages just past the pipeline's bot check and no further. Small
     * and derived from config - the probe never sleeps a fixed worst case.
     */
    private const MIN_SUBMIT_MARGIN_SECONDS = 1;

    /**
     * How many times a probe re-reads a not-yet-'sent' row after the immediate
     * check. Delivery is synchronous in-request, so the immediate read almost
     * always sees 'sent'; these are a short grace window. The poll interval is
     * derived from the send timeout divided by this, so it tightens as the
     * timeout shrinks.
     */
    private const DELIVERY_POLL_ATTEMPTS = 5;

    /** How long before the deletion of undelivered messages the owner is warned. */
    public const EXPIRY_WARNING_SECONDS = 86400;

    private DeliveryStates $states;

    public function __construct(
        private HttpClient $http,
        private FormRepository $forms,
        private SubmissionRepository $submissions,
        private MonitorRepository $checks,
        private MailerInterface $mailer,
        private AdminRepository $admins,
        private Config $config,
        private ConfigWriter $configWriter,
        private Clock $clock,
        private Sleeper $sleeper,
        private ?TurnstileFaults $turnstileFaults = null
    ) {
        $this->states = new DeliveryStates($submissions, $forms);
    }

    /**
     * Run one monitoring pass: ensure the secret, run the dark canary (and
     * alert on its ok<->fail transition), then observe every form's real delivery
     * outcome passively (and alert where needed). Returns a summary; sends email
     * ONLY when something changed, which state_changed reports (it drives --quiet).
     * Run Privacy\Sweep first, so that it counts what has been deleted.
     *
     * @return array{
     *   secret_generated: bool,
     *   canary_ran: bool,
     *   canary_ok: ?bool,
     *   canary_changed: bool,
     *   canary_detail: ?string,
     *   canary_form: ?string,
     *   passive_transitions: int,
     *   turnstile_changes: int,
     *   state_changed: bool,
     *   alerts_sent: int,
     *   alert_error: ?string,
     *   elapsed_seconds: int,
     *   results: array<int, array{scope:string, form_id:int, form_name:string, ok:bool, detail:string}>
     * }
     */
    public function run(): array
    {
        $startedAt = $this->clock->now();
        $secretGenerated = $this->effectiveSecret($secret);

        $active = $this->activeForms();
        $canaryId = $this->resolveCanaryId($active);

        $results = [];
        $alertsSent = 0;
        $alertError = null;

        // --- 1. The dark canary ------------------------------------------
        $canaryRan = false;
        $canaryChanged = false;
        $canaryOk = null;
        $canaryDetail = null;
        $canaryForm = null;

        $canaryFormRow = $canaryId === null ? null : $this->forms->findById($canaryId);
        if ($canaryFormRow !== null && (int) $canaryFormRow['is_active'] === 1) {
            $canaryRan = true;
            $canaryForm = (string) $canaryFormRow['name'];

            $previous = $this->checks->lastResultForForm($canaryId, MonitorRepository::KIND_CANARY);
            $check = $this->performCheck($canaryFormRow, $secret);
            $canaryOk = $check['ok'];
            $canaryDetail = $check['detail'];

            $checkedAt = gmdate('Y-m-d H:i:s', $this->clock->now());
            $this->checks->record($canaryId, $checkedAt, $check['ok'], $check['detail'], MonitorRepository::KIND_CANARY);

            $event = $this->canaryTransition($previous, $check['ok']);
            if ($event !== null) {
                $canaryChanged = true;
                $this->tallyAlert($this->trySend($canaryFormRow, $checkedAt, $check['detail'], $event), $alertsSent, $alertError);
            }

            $results[] = $this->resultRow('canary', $canaryId, $canaryForm, $check['ok'], $check['detail']);
        }

        // --- 2. Passive per-form observation -----------------------------
        $passiveTransitions = 0;
        foreach ($this->forms->listForms() as $form) {
            $observed = $this->observe($form);
            $passiveTransitions += $observed === [] ? 0 : 1;
            $checkedAt = gmdate('Y-m-d H:i:s', $this->clock->now());
            foreach ($observed as $event => $detail) {
                $this->tallyAlert($this->trySend($form, $checkedAt, $detail, $event), $alertsSent, $alertError);
                $results[] = $this->resultRow('form', (int) $form['id'], (string) $form['name'], $event === 'recovered', $event . ': ' . $detail);
            }
        }

        // --- 3. Turnstile set-up -----------------------------------------
        $turnstileChanges = 0;
        foreach ($active as $form) {
            $formId = (int) $form['id'];
            if (!TurnstileKeys::on($form)) {
                $this->turnstileFaults?->clear($formId); // Switched off, so nothing is wrong.
            }
            if ($this->turnstileFaults?->changedSinceAlert($formId) !== true) {
                continue;
            }

            $turnstileChanges++;
            $fault = $this->turnstileFaults->current($formId)?->fault();
            $detail = $fault ?? 'The problem with the Turnstile set-up is over.';
            $this->tallyAlert(
                $this->trySend(
                    $form,
                    gmdate('Y-m-d H:i:s', $this->clock->now()),
                    $detail,
                    $fault === null ? 'turnstile_recovered' : 'turnstile_off'
                ),
                $alertsSent,
                $alertError
            );
            $results[] = $this->resultRow('form', $formId, (string) $form['name'], $fault === null, 'Turnstile: ' . $detail);
        }

        return [
            'secret_generated'    => $secretGenerated,
            'canary_ran'          => $canaryRan,
            'canary_ok'           => $canaryOk,
            'canary_changed'      => $canaryChanged,
            'canary_detail'       => $canaryDetail,
            'canary_form'         => $canaryForm,
            'passive_transitions' => $passiveTransitions,
            'turnstile_changes'   => $turnstileChanges,
            'state_changed'       => $canaryChanged || $passiveTransitions > 0 || $turnstileChanges > 0,
            'alerts_sent'         => $alertsSent,
            'alert_error'         => $alertError,
            'elapsed_seconds'     => $this->clock->now() - $startedAt,
            'results'             => $results,
        ];
    }

    /**
     * One sentence saying what a run found, for the top of its output.
     *
     * @param array{canary_ran:bool, canary_ok:?bool, canary_changed:bool, passive_transitions:int, turnstile_changes:int} $summary From run().
     */
    public static function headline(array $summary): string
    {
        if (!$summary['canary_ran']) {
            return 'No forms yet - create your first form in the admin panel and monitoring will begin.';
        }

        $changed = $summary['passive_transitions'];
        $forms = match (true) {
            $changed <= 0  => '',
            $changed === 1 => 'the delivery state of 1 form changed',
            default        => "the delivery state of {$changed} forms changed",
        };
        $canary = match (true) {
            $summary['canary_ok'] === false => 'PROBLEM: the hourly canary check '
                . ($summary['canary_changed'] ? 'failed' : 'is still failing'),
            $summary['canary_changed'] => 'RECOVERED: the hourly canary check works again',
            default => '',
        };

        $changed = $summary['turnstile_changes'];
        $turnstile = match (true) {
            $changed <= 0  => '',
            $changed === 1 => 'the Turnstile state of 1 form changed',
            default        => "the Turnstile state of {$changed} forms changed",
        };

        if ($canary === '' && $forms === '' && $turnstile === '') {
            return 'Healthy - the canary delivered and no form delivery state changed.';
        }

        return ucfirst(implode(', and ', array_filter([$canary, $forms, $turnstile]))) . ' - see the details below.';
    }

    /**
     * Read-only status for `monitor:status` and the Monitoring page: the canary's
     * last run/result and each active form's last REAL delivery outcome. There
     * is no "next due" - checks are not scheduled per form any more.
     *
     * @return array{
     *   canary: ?array{form_id:int, form_name:string, last_run_at:?string, last_ok:?bool, detail:?string},
     *   forms: array<int, array{form_id:int, form_name:string, is_canary:bool, outcome:?string, at:?string}>
     * }
     */
    public function status(): array
    {
        $active = $this->activeForms();
        $canaryId = $this->resolveCanaryId($active);

        $canary = null;
        if ($canaryId !== null) {
            $row = $this->checks->latestForForm($canaryId, MonitorRepository::KIND_CANARY);
            $canary = [
                'form_id'     => $canaryId,
                'form_name'   => $this->formName($active, $canaryId),
                'last_run_at' => $row === null ? null : (string) $row['checked_at'],
                'last_ok'     => $row === null ? null : ((int) $row['ok'] === 1),
                'detail'      => $row === null ? null : ($row['detail'] === null ? null : (string) $row['detail']),
            ];
        }

        $forms = [];
        foreach ($active as $form) {
            $id = (int) $form['id'];
            $outcome = $this->states->of($form);
            $forms[] = [
                'form_id'   => $id,
                'form_name' => (string) $form['name'],
                'is_canary' => $id === $canaryId,
                'outcome'   => $outcome['status'] ?? null,
                'at'        => $outcome['at'] ?? null,
            ];
        }

        return ['canary' => $canary, 'forms' => $forms];
    }

    // --- Secret ------------------------------------------------------------

    /**
     * Resolve the effective MONITOR_SECRET, generating and writing one back on
     * first run when it is still empty. The value is returned via $secret.
     *
     * @return bool True when a fresh secret was generated (and written).
     */
    private function effectiveSecret(?string &$secret): bool
    {
        $secret = $this->config->monitorSecret();
        if ($secret !== '') {
            return false;
        }

        $secret = Config::generateSecret();
        $this->configWriter->save(['MONITOR_SECRET' => $secret]);

        return true;
    }

    // --- The canary check --------------------------------------------------

    /**
     * Perform one synthetic check for a form: token -> min-time -> POST ->
     * poll for 'sent'. Never throws - every failure mode is caught and
     * converted to a failed result with a human-readable detail. The delivery
     * it triggers is dark (DeliveryService routes synthetic submissions to the
     * service's own address), so this never emails the form's real recipient.
     *
     * @param array<string, mixed> $form
     * @return array{ok:bool, detail:string}
     */
    private function performCheck(array $form, string $secret): array
    {
        $formKey = (string) $form['form_key'];
        $origins = is_array($form['allowed_origins'] ?? null) ? $form['allowed_origins'] : [];
        $origin = $origins[0] ?? null;
        if (!is_string($origin) || $origin === '') {
            return $this->fail('form has no website address to submit from');
        }

        $base = $this->config->monitorBaseUrl();

        // 1. Fetch a token.
        try {
            $tokenResponse = $this->http->get($base . '/v1/form/' . rawurlencode($formKey) . '/token', [
                'Origin' => $origin,
                'Accept' => 'application/json',
            ]);
        } catch (HttpTransportException $e) {
            return $this->fail('token fetch failed: ' . $e->getMessage());
        }

        if (!$tokenResponse->isOk()) {
            return $this->fail('token endpoint returned HTTP ' . $tokenResponse->status);
        }

        $tokenJson = $tokenResponse->json();
        $token = is_array($tokenJson) && isset($tokenJson['token']) ? (string) $tokenJson['token'] : '';
        if ($token === '') {
            return $this->fail('token missing from token-endpoint response');
        }

        // 2. Respect the min-submit-time bot check (token must age past it).
        // The wait is derived from the configured min-submit-time plus a small
        // margin, so the probe sleeps no longer than the pipeline requires.
        $this->sleeper->sleep($this->config->minSubmitSeconds() + self::MIN_SUBMIT_MARGIN_SECONDS);

        // 3. POST the marked submission.
        $baselineId = $this->submissions->maxSyntheticId((int) $form['id']);
        $fields = [
            \OpenSendForm\Submit\SubmitContext::FIELD_TOKEN   => $token,
            \OpenSendForm\Submit\SubmitContext::FIELD_MONITOR => $secret,
            // Lets the probe through Turnstile, which it cannot solve.
            \OpenSendForm\Submit\SubmitContext::FIELD_MONITOR_STAMP => MonitorStamp::issue($secret, $formKey, $this->clock->now()),
            'email'   => (string) $form['recipient_email'],
            'message' => self::MARKER . ' Synthetic end-to-end delivery check at '
                . gmdate('Y-m-d H:i:s', $this->clock->now()) . ' UTC. Delivered to the service '
                . 'mailbox only; no recipient is contacted. Automated; safe to ignore.',
        ];

        try {
            $submitResponse = $this->http->post(
                $base . '/v1/form/' . rawurlencode($formKey) . '/submit',
                http_build_query($fields),
                [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    'Origin'       => $origin,
                    'Accept'       => 'application/json',
                ]
            );
        } catch (HttpTransportException $e) {
            return $this->fail('submit POST failed: ' . $e->getMessage());
        }

        $submitJson = $submitResponse->json();
        $accepted = $submitResponse->isOk()
            && is_array($submitJson)
            && ($submitJson['ok'] ?? null) === true;
        if (!$accepted) {
            return $this->fail('submit returned ' . $this->describeResponse($submitResponse, $submitJson));
        }

        // 4. Find the exact row this POST created and poll it to 'sent'.
        $row = $this->submissions->newestSyntheticForForm((int) $form['id'], $baselineId);
        if ($row === null) {
            return $this->fail('submission was accepted but not stored as synthetic '
                . '(marker/secret not recognised, or silently discarded)');
        }

        return $this->awaitDelivery((int) $row['id'], $row);
    }

    /**
     * Poll a stored submission until it reaches 'sent' or the send timeout
     * elapses. Delivery is synchronous-first, so the row is usually already
     * 'sent' on the first (immediate) read; the short re-checks that follow
     * only cover the degenerate case where the row is still 'received' - which
     * at timeout is an honest failure (delivery did not happen in-request).
     * A recorded SMTP error ends the wait at once and becomes the detail.
     *
     * @param array<string, mixed>|null $row
     * @return array{ok:bool, detail:string}
     */
    private function awaitDelivery(int $submissionId, ?array $row): array
    {
        $result = $this->deliveryResult($submissionId, $row);
        if ($result !== null) {
            return $result;
        }

        $timeout = $this->config->monitorSendTimeoutSeconds();
        // Derive the poll interval from the timeout so the number of re-checks
        // stays small and the interval tightens as the timeout shrinks.
        $interval = max(1, intdiv($timeout, self::DELIVERY_POLL_ATTEMPTS));
        $deadline = $this->clock->now() + $timeout;
        while ($this->clock->now() < $deadline) {
            $this->sleeper->sleep($interval);
            $row = $this->submissions->findById($submissionId);
            $result = $this->deliveryResult($submissionId, $row);
            if ($result !== null) {
                return $result;
            }
        }

        return $this->fail(sprintf(
            "submission #%d did not reach 'sent' within %ds (last status: %s)",
            $submissionId,
            $this->config->monitorSendTimeoutSeconds(),
            $row === null ? 'missing' : (string) $row['status']
        ));
    }

    /**
     * The verdict a submission row already gives, or null to keep waiting.
     *
     * @param array<string, mixed>|null $row
     * @return array{ok:bool, detail:string}|null
     */
    private function deliveryResult(int $submissionId, ?array $row): ?array
    {
        $status = (string) ($row['status'] ?? '');
        $error = trim((string) ($row['last_error'] ?? ''));

        return match (true) {
            $status === 'sent' => $this->ok('delivered (submission #' . $submissionId . ')'),
            in_array($status, ['failed', 'dead'], true) && $error !== ''
                => $this->fail(DeliveryError::forCanary($error, $this->config->mailFromAddress())),
            default => null,
        };
    }

    // --- Transitions -------------------------------------------------------

    /**
     * The canary's ok<->fail transition, or null when nothing changed. A form
     * with no prior canary state is treated as previously ok: a first-ever
     * failing check alerts, a first-ever passing check is silent.
     *
     * @return 'failing'|'recovered'|null
     */
    private function canaryTransition(?bool $previous, bool $ok): ?string
    {
        $wasOk = $previous ?? true;
        if ($wasOk && !$ok) {
            return 'failing';
        }
        if ($previous === false && $ok) {
            return 'recovered';
        }

        return null;
    }

    /**
     * Look at one form's real deliveries, remember their state, and say which mails
     * the owner should get about it.
     *
     * @param array<string, mixed> $form
     *
     * @return array<string, string> Event => what happened, in one or two sentences.
     */
    private function observe(array $form): array
    {
        $formId = (int) $form['id'];
        $now = $this->clock->now();
        $previous = $this->checks->lastPassiveState($formId);
        // Before migration 015 only the last state was kept; it says enough.
        $before = $form['delivery_alerts']
            ?? ['failing' => $previous !== 'ok', 'expiring' => false, 'deleted' => false, 'deleted_until' => ''];
        $alerts = $before;

        $state = $this->states->of($form);
        $current = match ($state['status'] ?? null) {
            null     => $previous, // no delivery yet
            'failed' => 'failed',
            'dead'   => 'dead',
            default  => 'ok',
        };
        if ($current !== $previous) {
            // The detail column holds the state word, so that the next run reads it back.
            $this->checks->record($formId, gmdate('Y-m-d H:i:s', $now), $current === 'ok', $current, MonitorRepository::KIND_FORM);
        }

        $waiting = $this->submissions->waiting($formId);
        $deleted = $this->submissions->deletedUndelivered($formId, (string) $alerts['deleted_until']);
        $expiring = $waiting['first'] !== null
            && $waiting['first'] <= gmdate('Y-m-d H:i:s', $now + self::EXPIRY_WARNING_SECONDS);

        $events = [];
        if ($current === 'failed' && $alerts['failing'] !== true) {
            $events['failing'] = self::waitingDetail($waiting, $expiring);
            $alerts['failing'] = true;
            $alerts['expiring'] = $expiring;
        }
        if ($expiring && $alerts['expiring'] !== true) {
            $events['expiring'] = self::waitingDetail($waiting, true);
            $alerts['expiring'] = true;
        }
        if ($deleted['count'] > 0) {
            if ($alerts['deleted'] !== true) {
                $events['deleted'] = sprintf(
                    '%s could not be delivered in time and %s been deleted (the last at %s UTC).',
                    self::messages($deleted['count']),
                    $deleted['count'] === 1 ? 'has' : 'have',
                    $deleted['last']
                );
            }
            $alerts['deleted'] = true;
            $alerts['deleted_until'] = $deleted['last'];
        }
        if ($current === 'ok' && $previous !== 'ok') {
            $events['recovered'] = 'Messages are being delivered again (' . $state['at'] . ' UTC).';
        }

        // Deliveries work: the next problem is a new one.
        if ($current === 'ok') {
            $alerts['failing'] = false;
            $alerts['deleted'] = false;
        }
        if ($waiting['count'] === 0) {
            $alerts['expiring'] = false;
        }
        if ($alerts !== $before) {
            $this->forms->setDeliveryAlerts($formId, $alerts);
        }

        return $events;
    }

    /**
     * @param array{count: int, first: ?string} $waiting
     */
    private static function waitingDetail(array $waiting, bool $expiring): string
    {
        if ($waiting['first'] === null) {
            return 'A message could not be delivered.'; // deleted by hand meanwhile
        }

        return self::messages($waiting['count']) . ' could not be delivered yet. '
            . ($expiring
                ? 'If that does not work before ' . $waiting['first'] . ' UTC, less than 24 hours from now, '
                    . ($waiting['count'] === 1 ? 'it' : 'the first of them') . ' will be deleted.'
                : 'We keep trying until ' . $waiting['first'] . ' UTC, and then delete '
                    . ($waiting['count'] === 1 ? 'it.' : 'the first of them.'));
    }

    private static function messages(int $count): string
    {
        return $count . ($count === 1 ? ' message' : ' messages');
    }

    // --- Alerting ----------------------------------------------------------

    /**
     * Fold one trySend() result into the running alert tallies.
     */
    private function tallyAlert(bool|string $result, int &$alertsSent, ?string &$alertError): void
    {
        if ($result === true) {
            $alertsSent++;
        } elseif (is_string($result) && $alertError === null) {
            $alertError = $result; // first alert-send failure wins; cron is the backstop
        }
    }

    /**
     * @param array<string, mixed> $form
     * @param 'failing'|'expiring'|'deleted'|'recovered'|'turnstile_off'|'turnstile_recovered' $event
     * @return bool|string True when the email was sent, else the error string.
     */
    private function trySend(array $form, string $checkedAt, string $detail, string $event): bool|string
    {
        try {
            $this->sendAlert($form, $checkedAt, $detail, $event);

            return true;
        } catch (Throwable $e) {
            $label = in_array($event, ['recovered', 'turnstile_recovered'], true) ? 'recovery' : 'alert';

            return 'could not send ' . $label . ' email for form "'
                . (string) $form['name'] . '": ' . $e->getMessage();
        }
    }

    /**
     * @param array<string, mixed> $form
     * @param 'failing'|'expiring'|'deleted'|'recovered'|'turnstile_off'|'turnstile_recovered' $event
     *
     * @throws \RuntimeException when there is no recipient, or the mailer throws.
     */
    private function sendAlert(array $form, string $checkedAt, string $detail, string $event): void
    {
        $to = $this->alertRecipient();
        if ($to === '') {
            throw new \RuntimeException('no MONITOR_ALERT_EMAIL configured and no admin to fall back to');
        }

        $name = $this->collapse((string) $form['name']);

        [$state, $lead, $tail] = match ($event) {
            'failing' => [
                'FAILURE',
                'openSendForm detected a problem with a form.',
                "Visitors may be unable to submit this form, or their submissions may not be\n"
                    . 'reaching you. This is an automated alert from openSendForm monitoring.',
            ],
            'expiring' => [
                'MESSAGES WILL BE DELETED',
                'openSendForm will soon delete messages from a form that it could not deliver.',
                "Check your email settings now, and use Retry on the Submissions page. This is an\n"
                    . 'automated alert from openSendForm monitoring.',
            ],
            'deleted' => [
                'MESSAGES DELETED',
                'openSendForm has deleted messages from a form that it could not deliver.',
                "They cannot be recovered. Check your email settings, so that the next messages\n"
                    . 'reach you. This is an automated alert from openSendForm monitoring.',
            ],
            'recovered' => [
                'RECOVERED',
                'A form that was previously failing is working again.',
                'No action needed; this is the all-clear from openSendForm monitoring.',
            ],
            'turnstile_off' => [
                'TURNSTILE OFF',
                'Cloudflare Turnstile is not protecting a form, because of its set-up.',
                "Submissions still reach you, but without the Turnstile spam check. This is an\n"
                    . 'automated alert from openSendForm monitoring.',
            ],
            'turnstile_recovered' => [
                'RECOVERED',
                'The Turnstile problem of a form is over.',
                'No action needed; this is the all-clear from openSendForm monitoring.',
            ],
        };

        $subject = self::MARKER . ' ' . $state . ': ' . $name;
        $body = $lead . "\n\n"
            . 'Form:   ' . $name . ' (#' . (int) $form['id'] . ")\n"
            . 'Time:   ' . $checkedAt . " UTC\n"
            . 'Detail: ' . $detail . "\n\n"
            . $tail;

        $this->mailer->send($to, null, $subject, $body);
    }

    /**
     * The alert recipient: the configured MONITOR_ALERT_EMAIL, else the first
     * admin's email, else '' (no recipient - sendAlert then throws).
     */
    private function alertRecipient(): string
    {
        $configured = $this->config->monitorAlertEmail();
        if ($configured !== '') {
            return $configured;
        }

        $admins = $this->admins->listAll();

        return $admins === [] ? '' : (string) $admins[0]['email'];
    }

    // --- Helpers -----------------------------------------------------------

    /**
     * Active forms, ascending by id (so "lowest-id active" is the first).
     *
     * @return array<int, array<string, mixed>>
     */
    private function activeForms(): array
    {
        $active = array_values(array_filter(
            $this->forms->listForms(),
            static fn (array $f): bool => (int) $f['is_active'] === 1
        ));

        usort($active, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);

        return $active;
    }

    /**
     * The canary form id: the configured one when it is active, else the
     * lowest-id active form, else null (no active forms).
     *
     * @param array<int, array<string, mixed>> $active Ascending by id.
     */
    private function resolveCanaryId(array $active): ?int
    {
        $configured = $this->config->monitorCanaryFormId();
        if ($configured !== null) {
            foreach ($active as $form) {
                if ((int) $form['id'] === $configured) {
                    return $configured;
                }
            }
        }

        return $active === [] ? null : (int) $active[0]['id'];
    }

    /**
     * The name of an active form by id, or '' when not present.
     *
     * @param array<int, array<string, mixed>> $active
     */
    private function formName(array $active, int $id): string
    {
        foreach ($active as $form) {
            if ((int) $form['id'] === $id) {
                return (string) $form['name'];
            }
        }

        return '';
    }

    /**
     * @return array{scope:string, form_id:int, form_name:string, ok:bool, detail:string}
     */
    private function resultRow(string $scope, int $formId, string $formName, bool $ok, string $detail): array
    {
        return [
            'scope'     => $scope,
            'form_id'   => $formId,
            'form_name' => $formName,
            'ok'        => $ok,
            'detail'    => $detail,
        ];
    }

    /**
     * Describe a non-accepted submit response for the failure detail.
     *
     * @param array<string, mixed>|null $json
     */
    private function describeResponse(HttpResponse $response, ?array $json): string
    {
        $summary = 'HTTP ' . $response->status;
        if (is_array($json) && isset($json['error']) && is_array($json['error'])) {
            $code = (string) ($json['error']['code'] ?? '');
            if ($code !== '') {
                $summary .= ' (' . $code . ')';
            }
        }

        return $summary;
    }

    /**
     * Collapse control characters (newlines included) out of an operator-set
     * string before it reaches an email header. Defence in depth beside the
     * mailer's own protections.
     */
    private function collapse(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * @return array{ok:bool, detail:string}
     */
    private function ok(string $detail): array
    {
        return ['ok' => true, 'detail' => $detail];
    }

    /**
     * @return array{ok:bool, detail:string}
     */
    private function fail(string $detail): array
    {
        return ['ok' => false, 'detail' => $detail];
    }
}
