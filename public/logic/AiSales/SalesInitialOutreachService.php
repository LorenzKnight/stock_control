<?php

namespace App\AiSales;

/**
 * Queue an initial outreach draft for a selected recipient.
 *
 * Identity separation (the production defect this fixes):
 * the company primary contact (e.g. a WhatsApp/phone
 * contact), the lead primary contact, the selected email
 * recipient and the conversation contact/channel are four
 * separate identities. A verified eligible email recipient
 * does not need to be primary, is never promoted to
 * primary, and gets/reuses an EMAIL conversation for the
 * exact contact. Existing leads, primaries and conversation
 * history are preserved.
 *
 * Canonical generation eligibility (recipient restrictions
 * plus company lead prerequisites) is checked before, and
 * revalidated inside, one per-company serialized
 * transaction that creates/reuses lead + conversation and
 * enqueues the durable job atomically: a failure at any
 * step leaves no partial rows, and concurrent requests
 * cannot duplicate them. Generation is internal draft
 * preparation: no communication confirmation is required,
 * accepted or recorded here; approval confirms explicitly
 * and sending revalidates (Phase 4 separation, PR #34).
 */
class SalesInitialOutreachService
{
	public function __construct(
		private SalesCompanyRepository $companies,
		private SalesContactRepository $contacts,
		private SalesLeadService $leads,
		private SalesConversationService $conversations,
		private SalesConversationRepository $conversationRepository,
		private SalesOutreachJobRepository $jobs
	) {
	}

	public static function makeDefault(): self
	{
		return new self(
			new SalesCompanyRepository(),
			new SalesContactRepository(),
			new SalesLeadService(new SalesLeadRepository()),
			new SalesConversationService(
				new SalesConversationRepository()
			),
			new SalesConversationRepository(),
			new SalesOutreachJobRepository()
		);
	}

	/**
	 * @return array{job:array,sales_lead_id:int,
	 *   conversation_id:int,sales_contact_id:int,
	 *   language:string,lead_created:bool,
	 *   conversation_created:bool}
	 */
	public function queueInitialOutreach(
		int $userId,
		int $companyId,
		int $contactId,
		string $requestKey,
		?string $language = null
	): array {
		if ($userId <= 0 || $companyId <= 0
			|| $requestKey === ''
			|| strlen($requestKey) > 128) {
			throw new \InvalidArgumentException(
				'sales_company_id and request_key are required.'
			);
		}
		$company = $this->companies->findById($companyId);
		if ($company === null) {
			throw new \RuntimeException(
				'Sales company not found.'
			);
		}
		$contact = $this->resolveRecipient(
			$company, $contactId
		);
		$this->assertGenerationEligible($company, $contact);
		$resolvedLanguage = SalesOutreachPolicy::language(
			$language, $contact, $company
		);
		$recipientId = (int)$contact['sales_contact_id'];

		return $this->jobs->withCompanyRecipientLock(
			$companyId,
			function () use (
				$userId, $companyId, $recipientId,
				$requestKey, $resolvedLanguage
			): array {
				// Revalidate exact identities and canonical
				// eligibility inside the transaction: state
				// may have changed since the pre-check, and
				// a displayed-eligible recipient must not be
				// rejected by a hidden prerequisite, nor an
				// ineligible one queued.
				$company = $this->companies->findById(
					$companyId
				);
				$contact = $this->contacts->findById(
					$recipientId
				);
				if ($company === null || $contact === null
					|| (int)($contact['sales_company_id'] ?? 0)
						!== $companyId) {
					throw new \RuntimeException(
						'Sales contact not found for company.'
					);
				}
				$this->assertGenerationEligible(
					$company, $contact
				);

				// Reuse the existing EMAIL conversation for
				// the exact company + recipient scope, with
				// its lead and history, when one exists.
				$existingConversation = $this->conversationRepository
					->findByCompanyContactChannel(
						$companyId, $recipientId, 'EMAIL'
					);
				if ($existingConversation !== null) {
					$leadId = (int)(
						$existingConversation['sales_lead_id']
							?? 0
					);
					$conversationId = (int)(
						$existingConversation['conversation_id']
							?? 0
					);
					$leadCreated = false;
					$conversationCreated = false;
				} else {
					$primary = $this->companyPrimaryContact(
						$companyId
					);
					$lead = $this->leads->ensureLeadForOutreach(
						$company, $contact, $primary, $userId
					);
					$leadId = (int)$lead['sales_lead_id'];
					$leadCreated = !empty($lead['created']);
					$conversation = $this->conversations
						->getOrCreateEmailConversation(
							[
								'sales_lead_id' => $leadId,
								'sales_company_id' => $companyId,
								'primary_contact_id' =>
									$lead['primary_contact_id']
										?? null,
							],
							$contact
						);
					$conversationId = (int)(
						$conversation['conversation_id'] ?? 0
					);
					$conversationCreated = !empty(
						$conversation['created']
					);
				}
				if ($leadId <= 0 || $conversationId <= 0) {
					throw new \RuntimeException(
						'Could not resolve outreach recipient.'
					);
				}
				$job = $this->jobs->enqueue(
					$userId,
					$companyId,
					$conversationId,
					$recipientId,
					$requestKey,
					[
						'language' => $resolvedLanguage,
						'operator_confirmation' => null,
					]
				);
				return [
					'job' => $job,
					'sales_lead_id' => $leadId,
					'conversation_id' => $conversationId,
					'sales_contact_id' => $recipientId,
					'language' => $resolvedLanguage,
					'lead_created' => $leadCreated,
					'conversation_created' =>
						$conversationCreated,
				];
			}
		);
	}

	/**
	 * Selected recipient, or a default when none was
	 * selected: the primary contact when it is itself
	 * generation-eligible, otherwise the first eligible
	 * email recipient. Primary status alone never makes a
	 * contact the recipient, and an ineligible primary
	 * (e.g. WhatsApp-only) never blocks an eligible email
	 * recipient. With no eligible recipient, the primary /
	 * first email contact is returned so canonical
	 * eligibility reports the actionable reasons.
	 */
	private function resolveRecipient(
		array $company,
		int $contactId
	): array {
		$companyId = (int)$company['sales_company_id'];
		if ($contactId > 0) {
			$contact = $this->contacts->findById($contactId);
			if ($contact === null
				|| (int)($contact['sales_company_id'] ?? 0)
					!== $companyId) {
				throw new \RuntimeException(
					'Sales contact not found for company.'
				);
			}
			return $contact;
		}
		$result = $this->contacts->findByCompanyId($companyId);
		$candidates = array_values($result['data'] ?? []);
		$suppressed = $this->suppressedEmailsOrNull();
		$fallback = null;
		foreach ($candidates as $candidate) {
			if (trim((string)($candidate['email'] ?? ''))
				=== '') {
				continue;
			}
			$fallback ??= $candidate;
			if (SalesOutreachPolicy::generationEligibility(
				$company, $candidate, $suppressed
			)['eligible']) {
				return $candidate;
			}
		}
		if ($fallback === null) {
			throw new \RuntimeException(
				'Sales contact not found for company.'
			);
		}
		return $fallback;
	}

	private function companyPrimaryContact(
		int $companyId
	): ?array {
		$result = $this->contacts->findByCompanyId($companyId);
		foreach ($result['data'] ?? [] as $candidate) {
			if (SalesOutreachPolicy::truthy(
				$candidate['is_primary'] ?? false
			)) {
				return $candidate;
			}
		}
		return null;
	}

	/** @return string[]|null null = unverifiable, fail closed */
	private function suppressedEmailsOrNull(): ?array
	{
		try {
			return $this->jobs->suppressedEmails();
		} catch (\Throwable $e) {
			return null;
		}
	}

	private function assertGenerationEligible(
		array $company,
		array $contact
	): void {
		$eligibility =
			SalesOutreachPolicy::generationEligibility(
				$company,
				$contact,
				$this->suppressedEmailsOrNull()
			);
		if (!$eligibility['eligible']) {
			throw new DraftGenerationDefinitiveException(
				'OUTREACH_INELIGIBLE: '
				. implode(',', $eligibility['reasons'])
			);
		}
	}
}
