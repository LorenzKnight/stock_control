<?php

namespace App\AiSales;

/**
 * Operator review of classified/quarantined inbound
 * events (Phase 5A-2).
 *
 * Actions (all authorized by the endpoint and
 * audited on the event row):
 * - confirm_opt_out: convert the pending hold for
 *   the event recipient into permanent suppression.
 * - release_hold: release the hold; communication
 *   may resume (still subject to every other check).
 * - dismiss: mark reviewed without side effects.
 * - override_classification: set a new classification
 *   with a mandatory reason and requeue the event for
 *   routing (PENDING). Routing side effects stay
 *   idempotent, and an already-registered commercial
 *   message is never duplicated (Message-ID dedupe).
 *
 * The service never sends or approves communication.
 */
class SalesInboundReviewService
{
    /** @var string[] */
    public const ACTIONS = [
        'confirm_opt_out',
        'release_hold',
        'dismiss',
        'override_classification'
    ];

    public function __construct(
        private SalesInboundEventRepository $events =
            new SalesInboundEventRepository(),
        private SalesCommunicationHoldRepository $holds =
            new SalesCommunicationHoldRepository(),
        private SalesOutreachJobRepository $suppressions =
            new SalesOutreachJobRepository(),
        private SalesContactRepository $contacts =
            new SalesContactRepository()
    ) {
    }

    /**
     * @return array<int,array> sanitized event views
     */
    public function listEvents(
        int $limit = 50,
        ?string $reviewStatus = null,
        ?string $classification = null
    ): array {
        if (
            $reviewStatus !== null
            && !in_array($reviewStatus, [
                'NOT_REQUIRED',
                'PENDING_REVIEW',
                'RESOLVED'
            ], true)
        ) {
            throw new \InvalidArgumentException(
                'Invalid review status filter.'
            );
        }
        if (
            $classification !== null
            && !in_array(
                $classification,
                SalesInboundClassifier::CLASSIFICATIONS,
                true
            )
        ) {
            throw new \InvalidArgumentException(
                'Invalid classification filter.'
            );
        }

        return array_map(
            static fn (array $row): array =>
                self::publicView($row),
            $this->events->listForReview(
                $limit,
                $reviewStatus,
                $classification
            )
        );
    }

    /**
     * Resolve one event. Returns the updated view.
     *
     * @param array{
     *   classification?:?string, reason?:?string
     * } $input
     */
    public function resolve(
        int $eventId,
        string $action,
        int $userId,
        array $input = []
    ): array {
        if ($eventId <= 0 || $userId <= 0) {
            throw new \InvalidArgumentException(
                'Invalid review request.'
            );
        }
        if (!in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException(
                'Invalid review action.'
            );
        }

        $event = $this->events->findEvent($eventId);
        if ($event === null) {
            throw new \RuntimeException(
                'Inbound event not found.'
            );
        }

        $reason = trim((string)($input['reason'] ?? ''));

        switch ($action) {
            case 'confirm_opt_out':
                $this->confirmOptOut($event, $userId);
                break;
            case 'release_hold':
                $this->releaseHold(
                    $event,
                    $userId,
                    $reason
                );
                break;
            case 'override_classification':
                $this->overrideClassification(
                    $event,
                    $userId,
                    (string)($input['classification'] ?? ''),
                    $reason
                );
                break;
            case 'dismiss':
                $this->markReviewed(
                    $eventId,
                    $userId,
                    'dismiss'
                );
                break;
        }

        $updated = $this->events->findEvent($eventId);

        return self::publicView($updated ?? $event);
    }

    private function confirmOptOut(
        array $event,
        int $userId
    ): void {
        $email = $this->recipientEmail($event);

        if ($email === null) {
            throw new \RuntimeException(
                'Event has no recipient to suppress.'
            );
        }

        $contactId = isset($event['sales_contact_id'])
            ? (int)$event['sales_contact_id'] : null;
        $companyId = null;

        if ($contactId !== null && $contactId > 0) {
            $contact = $this->contacts
                ->findById($contactId);
            if (
                $contact !== null
                && strtolower(trim(
                    (string)($contact['email'] ?? '')
                )) === $email
            ) {
                $companyId = (int)(
                    $contact['sales_company_id'] ?? 0
                ) ?: null;
            } else {
                $contactId = null;
            }
        } else {
            $contactId = null;
            $known = $this->contacts->findByEmail($email);
            if (count($known) === 1) {
                $contactId =
                    (int)$known[0]['sales_contact_id'];
                $companyId =
                    (int)$known[0]['sales_company_id'];
            }
        }

        if (!$this->suppressions->suppressEmail(
            $email,
            'OPT_OUT',
            $companyId,
            $contactId,
            $userId
        )) {
            throw new \RuntimeException(
                'Could not register suppression.'
            );
        }

        $this->holds->releaseHold(
            $email,
            $userId,
            'Converted to suppression by operator.',
            'CONVERTED_SUPPRESSION'
        );

        $this->markReviewed(
            (int)$event['sales_inbound_event_id'],
            $userId,
            'confirm_opt_out'
        );
    }

    private function releaseHold(
        array $event,
        int $userId,
        string $reason
    ): void {
        $email = $this->recipientEmail($event);

        if ($email === null) {
            throw new \RuntimeException(
                'Event has no recipient hold to release.'
            );
        }

        $this->holds->releaseHold(
            $email,
            $userId,
            $reason !== ''
                ? $reason
                : 'Released by operator review.'
        );

        $this->markReviewed(
            (int)$event['sales_inbound_event_id'],
            $userId,
            'release_hold'
        );
    }

    private function overrideClassification(
        array $event,
        int $userId,
        string $classification,
        string $reason
    ): void {
        if (!in_array(
            $classification,
            SalesInboundClassifier::CLASSIFICATIONS,
            true
        )) {
            throw new \InvalidArgumentException(
                'Invalid classification override.'
            );
        }
        if ($reason === '') {
            throw new \InvalidArgumentException(
                'Override reason is required.'
            );
        }
        if (
            ($event['processing_status'] ?? '')
                === 'HISTORICAL'
        ) {
            // Historical mail is never replayed, not
            // even by override.
            throw new \RuntimeException(
                'Historical events cannot be reprocessed.'
            );
        }

        $this->events->updateEvent(
            (int)$event['sales_inbound_event_id'],
            [
                'classification' => $classification,
                'classification_reason' =>
                    'operator_override',
                'classification_policy_version' =>
                    SalesInboundClassifier::POLICY_VERSION,
                'classification_override_by' => $userId,
                'classification_override_at' =>
                    gmdate('Y-m-d H:i:sP'),
                'classification_override_reason' =>
                    mb_substr($reason, 0, 255),
                'processing_status' => 'PENDING',
                'review_status' => 'PENDING_REVIEW',
                'reviewed_by' => $userId,
                'reviewed_at' => gmdate('Y-m-d H:i:sP'),
                'review_action' =>
                    'override_classification',
                'attempts' => 0,
                'next_attempt_at' => null,
                'last_error' => null,
                'processed_at' => null
            ]
        );
    }

    private function markReviewed(
        int $eventId,
        int $userId,
        string $action
    ): void {
        $this->events->updateEvent($eventId, [
            'review_status' => 'RESOLVED',
            'reviewed_by' => $userId,
            'reviewed_at' => gmdate('Y-m-d H:i:sP'),
            'review_action' => $action
        ]);
    }

    /**
     * Who a hold/suppression for this event blocks:
     * the active hold created from it when present,
     * else the matched contact, else the sender.
     */
    private function recipientEmail(
        array $event
    ): ?string {
        $contactId = (int)(
            $event['sales_contact_id'] ?? 0
        );
        if ($contactId > 0) {
            $contact = $this->contacts
                ->findById($contactId);
            $email = strtolower(trim(
                (string)($contact['email'] ?? '')
            ));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $email;
            }
        }

        $from = strtolower(trim(
            (string)($event['from_email'] ?? '')
        ));

        return filter_var($from, FILTER_VALIDATE_EMAIL)
            ? $from : null;
    }

    /**
     * Sanitized operator view: no body text, no raw
     * headers, controlled codes only.
     */
    public static function publicView(array $row): array
    {
        $signals = $row['classification_signals'] ?? [];
        if (is_string($signals)) {
            $signals = json_decode($signals, true) ?: [];
        }

        return [
            'sales_inbound_event_id' =>
                (int)$row['sales_inbound_event_id'],
            'from_email' => $row['from_email'] ?? null,
            'to_email' => $row['to_email'] ?? null,
            'subject' => $row['subject'] ?? null,
            'email_date_at' =>
                $row['email_date_at'] ?? null,
            'processing_status' =>
                $row['processing_status'] ?? null,
            'match_status' => $row['match_status'] ?? null,
            'status_reason' =>
                $row['status_reason'] ?? null,
            'classification' =>
                $row['classification'] ?? null,
            'classification_reason' =>
                $row['classification_reason'] ?? null,
            'classification_policy_version' =>
                $row['classification_policy_version']
                ?? null,
            'classification_signals' =>
                array_values(array_filter(
                    (array)$signals,
                    'is_string'
                )),
            'review_status' =>
                $row['review_status'] ?? null,
            'review_action' =>
                $row['review_action'] ?? null,
            'conversation_id' =>
                isset($row['conversation_id'])
                    ? (int)$row['conversation_id'] : null,
            'sales_contact_id' =>
                isset($row['sales_contact_id'])
                    ? (int)$row['sales_contact_id'] : null,
            'created_at' => $row['created_at'] ?? null
        ];
    }
}
