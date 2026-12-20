import unittest
from unittest.mock import AsyncMock, MagicMock, patch
import httpx
from openai import APIStatusError
from app.providers.openrouter_provider import OpenRouterProvider

def status_error(code):
    request=httpx.Request("POST","https://openrouter.ai/api/v1/chat/completions")
    return APIStatusError("provider body with secret",response=httpx.Response(code,request=request),body=None)

class OpenRouterProviderRetryTest(unittest.IsolatedAsyncioTestCase):
    def provider(self, side_effect):
        provider=OpenRouterProvider.__new__(OpenRouterProvider)
        provider.model="test"; provider.client=MagicMock()
        provider.client.chat.completions.create=AsyncMock(side_effect=side_effect)
        return provider
    async def testRetriesTransientOnce(self):
        provider=self.provider([status_error(503),{"ok":True}])
        with patch("app.providers.openrouter_provider.asyncio.sleep",new=AsyncMock()):
            result=await provider._create_completion(max_attempts=2,model="test",messages=[])
        self.assertEqual(result,{"ok":True}); self.assertEqual(provider.client.chat.completions.create.await_count,2)
    async def testDoesNotRetryPermanentAuthError(self):
        provider=self.provider([status_error(401)])
        with self.assertRaisesRegex(RuntimeError,"HTTP 401"):
            await provider._create_completion(max_attempts=2,model="test",messages=[])
        self.assertEqual(provider.client.chat.completions.create.await_count,1)
    async def testExhaustionRaisesSanitizedError(self):
        provider=self.provider([status_error(429),status_error(429)])
        with patch("app.providers.openrouter_provider.asyncio.sleep",new=AsyncMock()):
            with self.assertRaises(RuntimeError) as ctx:
                await provider._create_completion(max_attempts=2,model="test",messages=[])
        self.assertEqual(str(ctx.exception),"OpenRouter returned HTTP 429.")
        self.assertNotIn("secret",str(ctx.exception)); self.assertIsNone(ctx.exception.__cause__)
        self.assertEqual(provider.client.chat.completions.create.await_count,2)
