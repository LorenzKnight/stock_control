<?php

namespace App\AiSales;

/**
 * Global time budget for one synchronous research workflow
 * request (research -> qualification -> contacts -> outreach).
 *
 * The Python research stage bounds itself to <= 28s, so the PHP
 * research client timeout is 32s (28s of work plus transport
 * slack). The whole endpoint must answer well inside the 60s
 * browser/proxy window, so the overall deadline is 52s and every
 * downstream stage only receives a slice of the time that is
 * actually left. A stage whose minimum useful slice no longer
 * fits is deferred (null allocation) instead of being started
 * and then marked failed: its persisted status stays untouched
 * so it can be retried through its own endpoint.
 *
 * The allocation math is a pure function of elapsed seconds so
 * it can be regression-tested deterministically without sleep.
 */
final class AiSalesWorkflowBudget
{
	/** Overall endpoint deadline, seconds. */
	public const OVERALL_DEADLINE_SECONDS = 52;

	/** Research client timeout: Python budget (<=28s) + slack. */
	public const RESEARCH_TIMEOUT_SECONDS = 32;

	/**
	 * Seconds kept back from every downstream allocation for
	 * persistence and rendering the JSON response.
	 */
	public const RESPONSE_RESERVE_SECONDS = 2;

	/**
	 * Per-stage caps and minimum useful slices, seconds.
	 * Worst case: research 32 + qualification 10 +
	 * contacts 8 (what remains) = 50, plus the 2s reserve
	 * = the 52s deadline; outreach is then deferred rather
	 * than started doomed. When research is fast the caps
	 * still leave every stage a useful slice.
	 */
	private const STAGES = [
		"research" => [
			"cap" => self::RESEARCH_TIMEOUT_SECONDS,
			"minimum" => 1
		],
		"qualification" => [
			"cap" => 10,
			"minimum" => 5
		],
		"contacts" => [
			"cap" => 12,
			"minimum" => 6
		],
		"outreach" => [
			"cap" => 10,
			"minimum" => 5
		]
	];


	private float $startedAt;

	/** @var callable(): float */
	private $clock;


	public function __construct(
		?float $startedAt = null,
		?callable $clock = null
	) {
		$this->clock =
			$clock ??
			static fn (): float => microtime(true);

		$this->startedAt =
			$startedAt ?? ($this->clock)();
	}


	public function elapsed(): float
	{
		return max(
			0.0,
			($this->clock)() - $this->startedAt
		);
	}


	public function remaining(): float
	{
		return max(
			0.0,
			self::OVERALL_DEADLINE_SECONDS -
				$this->elapsed()
		);
	}


	/**
	 * Timeout in whole seconds for the next stage, or null
	 * when the stage must be deferred because its minimum
	 * useful slice no longer fits before the deadline.
	 */
	public function timeoutFor(
		string $stage
	): ?int {
		return self::allocation(
			$this->elapsed(),
			$stage
		);
	}


	/**
	 * Pure allocation: given the seconds already spent in
	 * this request, how long may $stage run?
	 *
	 * Research is the primary stage and always runs with its
	 * full coherent timeout (bounded by the deadline itself);
	 * downstream stages share only what remains, minus the
	 * response reserve, and defer below their minimum.
	 */
	public static function allocation(
		float $elapsedSeconds,
		string $stage
	): ?int {
		$spec =
			self::STAGES[$stage] ?? null;

		if ($spec === null) {
			throw new \InvalidArgumentException(
				"Unknown AI Sales workflow stage: " .
				$stage .
				"."
			);
		}

		$remaining =
			self::OVERALL_DEADLINE_SECONDS -
			max(0.0, $elapsedSeconds);

		if ($stage === "research") {
			$timeout =
				(int)floor(
					min(
						(float)$spec["cap"],
						$remaining
					)
				);

			return $timeout >= $spec["minimum"]
				? $timeout
				: null;
		}

		$available =
			(int)floor(
				$remaining -
				self::RESPONSE_RESERVE_SECONDS
			);

		$timeout =
			min(
				$spec["cap"],
				$available
			);

		return $timeout >= $spec["minimum"]
			? $timeout
			: null;
	}
}
