<?php

namespace App\AiSales;

class SalesLeadRepository
{
	public function findByCompanyId(
		int $salesCompanyId
	): array {
		$result = \select_from(
			"sales_leads",
			[
				"sales_lead_id",
				"sales_company_id",
				"primary_contact_id",
				"market",
				"country",
				"language",
				"stage",
				"score",
				"score_reason",
				"source",
				"next_action",
				"next_action_at",
				"last_contact_at",
				"notes",
				"ai_summary",
				"created_by",
				"created_at",
				"updated_at"
			],
			[
				"sales_company_id" => $salesCompanyId
			],
			[
				"order_by" => "created_at",
				"order_direction" => "DESC",
				"return_type" => "array"
			]
		);

		if (!is_array($result)) {
			throw new \RuntimeException(
				"SalesLeadRepository expected an array response."
			);
		}

		return $result;
	}


	public function findById(
		int $salesLeadId
	): ?array {
		$result = \select_from(
			"sales_leads",
			[
				"sales_lead_id",
				"sales_company_id",
				"primary_contact_id",
				"market",
				"country",
				"language",
				"stage",
				"last_contact_at",
				"next_action",
				"next_action_at"
			],
			[
				"sales_lead_id" => $salesLeadId
			],
			[
				"fetch_first" => true,
				"return_type" => "array"
			]
		);

		if (!is_array($result)) {
			throw new \RuntimeException(
				"SalesLeadRepository expected an array response."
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
				"sales_leads",
				$data,
				[
					"id" =>
						"sales_lead_id",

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
					?? "Could not create sales lead."
			);
		}


		return (int)$result["id"];
	}


	public function updateAfterContact(
		int $salesLeadId,
		string $lastContactAt,
		?string $stage = null,
		?string $nextAction = null
	): void {
		$data = [
			"last_contact_at" => $lastContactAt,
			"updated_at" => $lastContactAt
		];

		if ($stage !== null) {
			$data["stage"] =
				$stage;
		}

		if ($nextAction !== null) {
			$data["next_action"] =
				$nextAction;
		}

		$result = \update_table(
			"sales_leads",
			$data,
			[
				"sales_lead_id" => $salesLeadId
			],
			[
				"return_type" => "array"
			]
		);

		if (
			!is_array($result) ||
			empty($result["success"])
		) {
			throw new \RuntimeException(
				"Could not update sales lead after contact."
			);
		}
	}


	public function markReplied(
		int $salesLeadId,
		string $repliedAt
	): void {
		$result = \update_table(
			"sales_leads",
			[
				"stage" => "REPLIED",
				"last_contact_at" => $repliedAt,
				"updated_at" => $repliedAt
			],
			[
				"sales_lead_id" => $salesLeadId
			],
			[
				"return_type" => "array"
			]
		);

		if (
			!is_array($result) ||
			empty($result["success"])
		) {
			throw new \RuntimeException(
				"Could not update sales lead after receiving reply."
			);
		}
	}

	/**
	 * Record contact without overwriting a more
	 * advanced stage (e.g. REPLIED) reached meanwhile.
	 */
	public function updateAfterContactIfNotAdvanced(
		int $salesLeadId,
		string $lastContactAt,
		?string $stage = null,
		?string $nextAction = null
	): bool {
		global $sql;

		if (!$sql) {
			$sql = \get_pg_connection();
		}

		$result = pg_query_params(
			$sql,
			"UPDATE sales_leads
			 SET last_contact_at = $2,
			     stage = COALESCE($3, stage),
			     next_action = COALESCE(
			         $4, next_action
			     ),
			     updated_at = $2
			 WHERE sales_lead_id = $1
			   AND stage IN (
			       'NEW', 'RESEARCHING', 'CONTACTED'
			   )
			   AND (
			       last_contact_at IS NULL
			       OR last_contact_at < $2
			   )
			 RETURNING sales_lead_id",
			[
				$salesLeadId,
				$lastContactAt,
				$stage,
				$nextAction
			]
		);

		if ($result === false) {
			throw new \RuntimeException(
				"Could not update sales lead."
			);
		}

		return pg_num_rows($result) === 1;
	}
}
