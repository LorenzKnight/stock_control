import os
import unittest
from unittest.mock import AsyncMock, patch

os.environ.setdefault("AI_SALES_AGENT_TOKEN", "test-token")

from fastapi.testclient import TestClient

from app.agent_errors import (
    AgentFailure,
    CONTENT_VALIDATION,
    INVALID_STRUCTURED_RESPONSE,
    MISSING_SUBJECT,
    PROVIDER_AUTH_CONFIG,
    PROVIDER_RATE_LIMITED,
    PROVIDER_SERVICE_FAILURE,
    PROVIDER_TIMEOUT,
    classify,
)
from app.main import app
from app.providers.base import AIProviderResult
from app.schemas import SalesReply


CONTEXT = {
    "language": "es",
    "company": {"name": "Rodasi-like"},
    "contact": {},
    "conversation": {"channel": "EMAIL"},
    "product": {"capabilities": {"multi_location": "x"}},
}


def call(reply=None, error=None):
    provider = AsyncMock()
    if error is not None:
        provider.generate_reply.side_effect = error
    else:
        provider.generate_reply.return_value = AIProviderResult(
            reply=reply, model="test-model"
        )
    with patch(
        "app.sales_agent_service.create_ai_provider",
        return_value=provider,
    ):
        return TestClient(app, raise_server_exceptions=False).post(
            "/generate-outreach",
            json={
                "task": "generate_first_outreach",
                "context": CONTEXT,
            },
            headers={"Authorization": "Bearer test-token"},
        )


class OutreachAgentFailureTest(unittest.TestCase):
    def test_valid_outreach(self):
        response = call(SalesReply(
            subject="Inventario",
            message=(
                "Hola, AllStockControl ayuda con el inventario. "
                "Responda para dejar de recibir correos."
            ),
        ))
        self.assertEqual(response.status_code, 200)

    def test_failure_categories_are_distinguishable(self):
        cases = [
            (SalesReply(
                subject="Hola",
                message="Vimos [claim:0] algo. "
                        "Responda para dejar de recibir correos.",
            ), None, CONTENT_VALIDATION),
            (SalesReply(
                subject=None,
                message="Hola. Responda para dejar de recibir correos.",
            ), None, MISSING_SUBJECT),
            (None, RuntimeError("OpenRouter returned HTTP 429."),
             PROVIDER_RATE_LIMITED),
            (None, RuntimeError("OpenRouter returned HTTP 503."),
             PROVIDER_SERVICE_FAILURE),
            (None, RuntimeError("OpenRouter returned HTTP 401."),
             PROVIDER_AUTH_CONFIG),
            (None, RuntimeError("OpenRouter request timed out."),
             PROVIDER_TIMEOUT),
            (None, RuntimeError(
                "OpenRouter returned an invalid structured sales reply."
            ), INVALID_STRUCTURED_RESPONSE),
            (None, RuntimeError(
                "OPENROUTER_API_KEY is not configured."
            ), PROVIDER_AUTH_CONFIG),
        ]
        for reply, error, category in cases:
            with self.subTest(category=category):
                response = call(reply, error)
                self.assertEqual(response.status_code, 500)
                detail = response.json()["detail"]
                self.assertEqual(detail["error_category"], category)
                self.assertTrue(detail["correlation_id"])
                # No raw provider/customer detail leaks.
                self.assertNotIn("Rodasi-like", response.text)
                self.assertNotIn("claim:0", response.text)

    def test_classify_typed_failure(self):
        category, status = classify(AgentFailure(
            "OpenRouter returned HTTP 429.",
            PROVIDER_RATE_LIMITED,
            429,
        ))
        self.assertEqual(category, PROVIDER_RATE_LIMITED)
        self.assertEqual(status, 429)


if __name__ == "__main__":
    unittest.main()
