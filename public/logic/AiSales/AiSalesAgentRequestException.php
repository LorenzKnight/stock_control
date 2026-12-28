<?php

namespace App\AiSales;

/**
 * The agent answered with a non-2xx HTTP status.
 *
 * Carries the HTTP status and any structured diagnostics the
 * agent included in the error body (already sanitized by
 * SalesResearchDiagnostics), so asynchronous workers can
 * persist an understandable failure reason and decide whether
 * the failure is retryable or definitive. An explicit boolean
 * `diagnostics.retryable` from the agent is authoritative;
 * without it, HTTP 408/429/5xx are retryable and other 4xx
 * are definitive. The exception message itself never contains the
 * response body, credentials or provider payloads. It extends
 * RuntimeException so existing synchronous callers keep
 * catching it exactly as before.
 */
class AiSalesAgentRequestException extends \RuntimeException
{
	/** @var null|array<string, mixed> */
	private ?array $diagnostics;

	public function __construct(
		string $message,
		private int $httpStatus,
		?array $diagnostics = null,
		private ?string $errorCategory = null,
		private ?string $correlationId = null
	) {
		parent::__construct($message);
		$this->diagnostics =
			SalesResearchDiagnostics::normalize($diagnostics);
	}

	public function httpStatus(): int
	{
		return $this->httpStatus;
	}

	/**
	 * Controlled agent failure category (provider_auth_config,
	 * provider_rate_limited, provider_timeout,
	 * provider_service_failure, invalid_structured_response,
	 * missing_subject, content_validation, internal_error), or
	 * null when an older agent did not report one.
	 */
	public function errorCategory(): ?string
	{
		return $this->errorCategory;
	}

	public function correlationId(): ?string
	{
		return $this->correlationId;
	}

	/** @return null|array<string, mixed> */
	public function diagnostics(): ?array
	{
		return $this->diagnostics;
	}

	public function isRetryable(): bool
	{
		if (
			is_bool($this->diagnostics['retryable'] ?? null)
		) {
			return $this->diagnostics['retryable'];
		}
		return $this->httpStatus === 408 ||
			$this->httpStatus === 429 ||
			$this->httpStatus >= 500;
	}
}
