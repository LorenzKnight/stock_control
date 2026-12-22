<?php

namespace App\AiSales;

class SalesContactRepository
{
	public function findByCompanyId(
		int $salesCompanyId,
		string $search = ''
	): array {
		$where = [
			"sales_company_id" => $salesCompanyId
		];

		if ($search !== '') {
			$where["OR"] = [
				"first_name ILIKE" => $search,
				"last_name ILIKE" => $search,
				"job_title ILIKE" => $search,
				"email ILIKE" => $search
			];
		}

		$result = \select_from(
			"sales_contacts",
			[
				"sales_contact_id",
				"sales_company_id",
				"first_name",
				"last_name",
				"job_title",
				"email",
				"phone",
				"linkedin_url",
				"source_url",
				"source_type",
				"language",
				"is_primary",
				"do_not_contact",
				"contact_type",
				"department",
				"whatsapp",
				"contact_form_url",
				"verification_status",
				"confidence_score",
				"relevance_score",
				"evidence",
				"channel_provenance",
				"discovered_at",
				"created_by",
				"created_at",
				"updated_at"
			],
			$where,
			[
				// Primary contact first, then newest
				// first; sales_contact_id breaks
				// created_at ties so the order is
				// stable across calls. select_from
				// appends the direction to the raw
				// order_by, hence the trailing column
				// without its own direction.
				"order_by" =>
					"is_primary DESC, " .
					"created_at DESC NULLS LAST, " .
					"sales_contact_id",
				"order_direction" => "DESC",
				"return_type" => "array"
			]
		);

		if (!is_array($result)) {
			throw new \RuntimeException(
				"SalesContactRepository expected an array response."
			);
		}

		return $result;
	}


	public function findById(
		int $salesContactId
	): ?array {
		$result = \select_from(
			"sales_contacts",
			[
				"sales_contact_id",
				"sales_company_id",
				"first_name",
				"last_name",
				"job_title",
				"email",
				"phone",
				"linkedin_url",
				"source_url",
				"source_type",
				"language",
				"is_primary",
				"do_not_contact",
				"contact_type",
				"department",
				"whatsapp",
				"contact_form_url",
				"verification_status",
				"confidence_score",
				"relevance_score",
				"evidence",
				"channel_provenance",
				"discovered_at",
				"created_by",
				"created_at",
				"updated_at"
			],
			[
				"sales_contact_id" =>
					$salesContactId
			],
			[
				"fetch_first" => true,
				"return_type" => "array"
			]
		);

		if (!is_array($result)) {
			throw new \RuntimeException(
				"SalesContactRepository expected an array response."
			);
		}

		if (
			empty($result["success"]) ||
			empty($result["data"])
		) {
			return null;
		}

		return $result["data"];
	}


	public function create(
		array $data
	): int {
		$result =
			\insert_into(
				"sales_contacts",
				$data,
				[
					"id" =>
						"sales_contact_id",

					"return_type" =>
						"array"
				]
			);


		if (
			!is_array($result) ||
			empty($result["success"]) ||
			empty($result["id"])
		) {
			throw new \RuntimeException(
				$result["message"]
					?? "Could not create sales contact."
			);
		}


		return (int)$result["id"];
	}

	public function update(
		int $salesContactId,
		array $data
	): void {
		if ($salesContactId <= 0) {
			throw new \InvalidArgumentException(
				"Invalid sales contact ID."
			);
		}

		if ($data === []) {
			return;
		}

		$result =
			\update_table(
				"sales_contacts",
				$data,
				[
					"sales_contact_id" =>
						$salesContactId
				],
				[
					"return_type" =>
						"array"
				]
			);

		if (
			!is_array($result) ||
			empty($result["success"])
		) {
			throw new \RuntimeException(
				"Could not update sales contact."
			);
		}
	}
}
