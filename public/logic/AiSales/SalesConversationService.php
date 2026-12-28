<?php

namespace App\AiSales;

class SalesConversationService
{
	private SalesConversationRepository $repository;

	public function __construct(
		SalesConversationRepository $repository
	) {
		$this->repository = $repository;
	}

	public function getConversationsByLead(
		int $salesLeadId
	): array {
		if ($salesLeadId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales lead ID."
			);
		}

		$result = $this->repository->findByLeadId(
			$salesLeadId
		);

		if (
			empty($result["success"]) ||
			empty($result["data"])
		) {
			return [];
		}

		$conversations = array_values(
			$result["data"]
		);

		foreach ($conversations as &$conversation) {
			$conversation["conversation_id"] =
				(int)($conversation["conversation_id"] ?? 0);

			$conversation["sales_lead_id"] =
				(int)($conversation["sales_lead_id"] ?? 0);

			$salesContactId =
				$conversation["sales_contact_id"] ?? null;

			$conversation["sales_contact_id"] =
				$salesContactId !== null
					? (int)$salesContactId
					: null;

			$conversation["channel"] =
				(string)(
					$conversation["channel"] ?? "EMAIL"
				);

			$conversation["status"] =
				(string)(
					$conversation["status"] ?? "OPEN"
				);
		}

		unset($conversation);

		return $conversations;
	}


	/**
	 * Initial conversation for a contact. The conversation
	 * identity is (lead, exact contact, channel): a contact
	 * different from the lead primary contact is valid (the
	 * selected outreach recipient need not be primary), an
	 * existing conversation for another channel is never
	 * reused for this channel, and history is preserved.
	 */
	public function getOrCreateInitialConversation(
		array $lead,
		array $contact
	): array {
		$channel = $this->resolveInitialChannel($contact);
		return $this->getOrCreateConversationForChannel(
			$lead, $contact, $channel
		);
	}


	/**
	 * EMAIL conversation for the exact selected recipient,
	 * regardless of company/lead primary contacts.
	 */
	public function getOrCreateEmailConversation(
		array $lead,
		array $recipientContact
	): array {
		if (trim((string)($recipientContact["email"] ?? ''))
			=== '') {
			throw new \RuntimeException(
				"Outreach recipient has no email channel."
			);
		}
		return $this->getOrCreateConversationForChannel(
			$lead, $recipientContact, "EMAIL"
		);
	}


	private function getOrCreateConversationForChannel(
		array $lead,
		array $contact,
		string $channel
	): array {
		$salesLeadId = (int)($lead["sales_lead_id"] ?? 0);
		if ($salesLeadId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales lead ID."
			);
		}
		$salesContactId = (int)(
			$contact["sales_contact_id"] ?? 0
		);
		if ($salesContactId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales contact ID."
			);
		}
		// When the lead company is known, the contact must
		// belong to it; the lead primary contact is a
		// separate identity and is never compared here.
		$leadCompanyId = (int)(
			$lead["sales_company_id"] ?? 0
		);
		if ($leadCompanyId > 0
			&& (int)($contact["sales_company_id"] ?? 0)
				!== $leadCompanyId) {
			throw new \RuntimeException(
				"Sales contact does not belong to lead company."
			);
		}
		$existingResult = $this->repository->findByLeadId(
			$salesLeadId
		);
		if (!empty($existingResult["success"])
			&& !empty($existingResult["data"])) {
			foreach ($existingResult["data"] as $conversation) {
				if ((int)(
					$conversation["sales_contact_id"] ?? 0
				) === $salesContactId
					&& strtoupper((string)(
						$conversation["channel"] ?? ''
					)) === $channel) {
					return [
						"conversation_id" => (int)(
							$conversation["conversation_id"] ?? 0
						),
						"sales_lead_id" => $salesLeadId,
						"sales_contact_id" => $salesContactId,
						"channel" => $channel,
						"created" => false,
					];
				}
			}
		}
		$conversationId = $this->repository->create([
			"sales_lead_id" => $salesLeadId,
			"sales_contact_id" => $salesContactId,
			"channel" => $channel,
			"subject" => null,
			"status" => "OPEN",
		]);
		return [
			"conversation_id" => $conversationId,
			"sales_lead_id" => $salesLeadId,
			"sales_contact_id" => $salesContactId,
			"channel" => $channel,
			"created" => true,
		];
	}

	private function resolveInitialChannel(
		array $contact
	): string {
		$email =
			trim(
				(string)(
					$contact["email"]
						?? ''
				)
			);


		if ($email !== '') {
			return "EMAIL";
		}


		$linkedinUrl =
			trim(
				(string)(
					$contact["linkedin_url"]
						?? ''
				)
			);


		if ($linkedinUrl !== '') {
			return "LINKEDIN";
		}


		throw new \RuntimeException(
			"Sales contact has no supported outreach channel."
		);
	}
}