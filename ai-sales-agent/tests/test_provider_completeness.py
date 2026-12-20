"""F-09 behavioral provider completeness tests (mocked SDK boundary)."""
import asyncio
import json
import unittest
from types import SimpleNamespace
from unittest.mock import AsyncMock

from app.providers.openai_provider import OpenAIProvider
from app.providers.openrouter_provider import OpenRouterProvider
from app.schemas import SalesReply


def openrouter_provider(finish_reason, message):
    provider = OpenRouterProvider.__new__(OpenRouterProvider)
    provider.model = "test-model"
    choice = SimpleNamespace(
        finish_reason=finish_reason,
        message=SimpleNamespace(content=json.dumps({"message": message})),
    )
    response = SimpleNamespace(choices=[choice], model="test-model")
    provider.client = SimpleNamespace(
        chat=SimpleNamespace(
            completions=SimpleNamespace(create=AsyncMock(return_value=response))
        )
    )
    return provider


def openai_provider(status, message):
    provider = OpenAIProvider.__new__(OpenAIProvider)
    provider.model = "test-model"
    response = SimpleNamespace(
        status=status,
        output_parsed=SalesReply(message=message),
        model="test-model",
    )
    provider.client = SimpleNamespace(
        responses=SimpleNamespace(parse=AsyncMock(return_value=response))
    )
    return provider


class ProviderCompletenessTest(unittest.TestCase):
    def test_openrouter_length_truncation_rejected(self):
        provider = openrouter_provider("length", "Hola Anna, much")
        with self.assertRaises(RuntimeError):
            asyncio.run(provider.generate_reply("i", "u"))

    def test_openrouter_short_and_legit_ellipsis_accepted(self):
        for message in ("Ok.", "Quedo atento..."):
            provider = openrouter_provider("stop", message)
            result = asyncio.run(provider.generate_reply("i", "u"))
            self.assertEqual(result.reply.message, message)

    def test_openai_incomplete_rejected(self):
        provider = openai_provider("incomplete", "Hola Anna, much")
        with self.assertRaises(RuntimeError):
            asyncio.run(provider.generate_reply("i", "u"))

    def test_openai_complete_short_accepted(self):
        provider = openai_provider("completed", "Ok.")
        result = asyncio.run(provider.generate_reply("i", "u"))
        self.assertEqual(result.reply.message, "Ok.")


if __name__ == "__main__":
    unittest.main()
