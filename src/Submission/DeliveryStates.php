<?php

declare(strict_types=1);

namespace OpenSendForm\Submission;

use OpenSendForm\Form\FormRepository;

/**
 * The newest known delivery of each form. It is read from the submissions as long as
 * the record exists, and from forms.last_delivery after that, so that deleting
 * records never makes a form look healthy, failing or unused when it is not.
 */
final class DeliveryStates
{
    public function __construct(private SubmissionRepository $submissions, private FormRepository $forms)
    {
    }

    /**
     * @param array<string, mixed> $form As FormRepository returns it.
     *
     * @return array{status: string, created_at: string, at: string}|null Null when
     *         nothing was ever delivered or given up on. 'at' is when that happened.
     */
    public function of(array $form): ?array
    {
        $known = $form['last_delivery'];
        $row = $this->submissions->latestRealDeliveryOutcomeForForm((int) $form['id']);
        // An older one only shows up when the records after it are gone.
        if ($row === null || ($known !== null && (string) $row['created_at'] < (string) $known['created_at'])) {
            return $known;
        }

        return [
            'status'     => (string) $row['status'],
            'created_at' => (string) $row['created_at'],
            'at'         => (string) (($row['status'] === 'dead' ? $row['expires_at'] : null)
                ?? $row['last_attempt_at'] ?? $row['created_at']),
        ];
    }

    /**
     * Store the state of every form. Call this before deleting records.
     */
    public function remember(): void
    {
        foreach ($this->forms->listForms() as $form) {
            $state = $this->of($form);
            if ($state !== null && $state !== $form['last_delivery']) {
                $this->forms->setLastDelivery((int) $form['id'], $state);
            }
        }
    }
}
