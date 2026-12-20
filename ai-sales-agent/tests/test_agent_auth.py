"""F-R01/F-R07: agent authentication must fail closed."""
import os
import unittest
from unittest.mock import patch

from fastapi import HTTPException
from fastapi.testclient import TestClient

from app.main import app, validate_agent_token

PAYLOAD = {"task": "unsupported_task", "context": {}}


class AgentAuthTest(unittest.TestCase):
    def test_unconfigured_token_fails_closed(self):
        with patch.dict(os.environ, {"AI_SALES_AGENT_TOKEN": ""}):
            with self.assertRaises(HTTPException) as ctx:
                validate_agent_token("Bearer anything")
            self.assertEqual(ctx.exception.status_code, 503)
            with self.assertRaises(HTTPException) as ctx:
                validate_agent_token(None)
            self.assertEqual(ctx.exception.status_code, 503)

    def test_missing_and_invalid_credentials_rejected(self):
        with patch.dict(os.environ, {"AI_SALES_AGENT_TOKEN": "s3cret-test"}):
            for header in (None, "", "s3cret-test", "Bearer wrong", "Bearer "):
                with self.assertRaises(HTTPException) as ctx:
                    validate_agent_token(header)
                self.assertEqual(ctx.exception.status_code, 401, header)

    def test_valid_credentials_accepted(self):
        with patch.dict(os.environ, {"AI_SALES_AGENT_TOKEN": "s3cret-test"}):
            validate_agent_token("Bearer s3cret-test")  # no raise

    def test_endpoints_enforce_auth_and_health_is_open(self):
        client = TestClient(app, raise_server_exceptions=False)
        self.assertEqual(client.get("/health").status_code, 200)
        with patch.dict(os.environ, {"AI_SALES_AGENT_TOKEN": ""}):
            response = client.post(
                "/generate-reply",
                json=PAYLOAD,
                headers={"Authorization": "Bearer anything"},
            )
            self.assertEqual(response.status_code, 503)
        with patch.dict(os.environ, {"AI_SALES_AGENT_TOKEN": "s3cret-test"}):
            self.assertEqual(
                client.post("/generate-reply", json=PAYLOAD).status_code, 401
            )
            self.assertEqual(
                client.post(
                    "/generate-reply",
                    json=PAYLOAD,
                    headers={"Authorization": "Bearer wrong"},
                ).status_code,
                401,
            )
            # Valid auth reaches task validation (400), proving
            # authentication passed without calling a provider.
            self.assertEqual(
                client.post(
                    "/generate-reply",
                    json=PAYLOAD,
                    headers={"Authorization": "Bearer s3cret-test"},
                ).status_code,
                400,
            )


if __name__ == "__main__":
    unittest.main()
