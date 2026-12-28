"""Sanitized, structured failure categories for AI agent calls.

Production outreach failures were indistinguishable because every
provider/validation problem surfaced as a bare ``RuntimeError`` and
the endpoint logged only the exception class.  ``AgentFailure``
carries a controlled category (never provider bodies, keys, prompts
or customer data) so logs, API responses and the PHP fallback can
tell a rate limit from a missing subject or a configuration error.
"""

import re

PROVIDER_AUTH_CONFIG = "provider_auth_config"
PROVIDER_RATE_LIMITED = "provider_rate_limited"
PROVIDER_TIMEOUT = "provider_timeout"
PROVIDER_SERVICE_FAILURE = "provider_service_failure"
INVALID_STRUCTURED_RESPONSE = "invalid_structured_response"
MISSING_SUBJECT = "missing_subject"
CONTENT_VALIDATION = "content_validation"
INTERNAL_ERROR = "internal_error"

CATEGORIES = frozenset({
    PROVIDER_AUTH_CONFIG,
    PROVIDER_RATE_LIMITED,
    PROVIDER_TIMEOUT,
    PROVIDER_SERVICE_FAILURE,
    INVALID_STRUCTURED_RESPONSE,
    MISSING_SUBJECT,
    CONTENT_VALIDATION,
    INTERNAL_ERROR,
})


class AgentFailure(RuntimeError):
    """RuntimeError with a controlled, log-safe failure category."""

    def __init__(
        self,
        message: str,
        category: str = INTERNAL_ERROR,
        provider_status: int | None = None,
    ) -> None:
        super().__init__(message)
        self.category = (
            category if category in CATEGORIES else INTERNAL_ERROR
        )
        self.provider_status = provider_status


def category_for_http_status(status: int) -> str:
    if status in (401, 403):
        return PROVIDER_AUTH_CONFIG
    if status == 429:
        return PROVIDER_RATE_LIMITED
    if status in (408, 504):
        return PROVIDER_TIMEOUT
    return PROVIDER_SERVICE_FAILURE


def classify(error: Exception) -> tuple[str, int | None]:
    """Map any agent exception to (category, provider_status).

    Typed ``AgentFailure`` values win.  Legacy ``RuntimeError``
    messages from providers are matched by their controlled wording
    only; the raw message is never propagated to logs or clients.
    """
    if isinstance(error, AgentFailure):
        return error.category, error.provider_status

    message = str(error)
    status_match = re.search(r"returned HTTP (\d{3})", message)
    if status_match:
        status = int(status_match.group(1))
        return category_for_http_status(status), status
    if "is not configured" in message or message.startswith(
        "Unsupported AI provider"
    ):
        return PROVIDER_AUTH_CONFIG, None
    if "timed out" in message:
        return PROVIDER_TIMEOUT, None
    if (
        "invalid structured" in message
        or "empty sales reply" in message
        or "empty structured" in message
        or "no structured" in message
        or "truncated the response" in message
    ):
        return INVALID_STRUCTURED_RESPONSE, None
    if "did not provide an email subject" in message:
        return MISSING_SUBJECT, None
    if "failed validation" in message:
        return CONTENT_VALIDATION, None
    if "request failed" in message:
        return PROVIDER_SERVICE_FAILURE, None
    return INTERNAL_ERROR, None
