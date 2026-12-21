import os
import httpx
import unittest

from unittest.mock import (
    AsyncMock,
    MagicMock,
    patch,
)

from app.search.brave_search_provider import (
    BraveSearchProvider,
)


class BraveSearchProviderTest(
    unittest.IsolatedAsyncioTestCase
):

    def testRejectsMissingApiKey(
        self
    ) -> None:

        with patch.dict(
            os.environ,
            {
                "BRAVE_SEARCH_API_KEY": ""
            },
        ):
            with self.assertRaisesRegex(
                RuntimeError,
                "BRAVE_SEARCH_API_KEY"
            ):
                BraveSearchProvider()


    async def testReturnsStructuredSearchResults(
        self
    ) -> None:

        response = MagicMock()

        response.status_code = 200

        response.json.return_value = {
            "web": {
                "results": [
                    {
                        "title":
                            "Example Logistics",

                        "url":
                            "https://example.com",

                        "description":
                            "Logistics <strong>company</strong> &amp; services.",
                        "profile": {"name": "Example Logistics"},
                    }
                ]
            }
        }


        client = AsyncMock()

        client.get.return_value = (
            response
        )


        client_context = AsyncMock()

        client_context.__aenter__.return_value = (
            client
        )

        client_context.__aexit__.return_value = (
            None
        )


        with patch.dict(
            os.environ,
            {
                "BRAVE_SEARCH_API_KEY":
                    "test-key"
            },
        ):
            provider = (
                BraveSearchProvider()
            )


        with patch(
            (
                "app.search."
                "brave_search_provider."
                "httpx.AsyncClient"
            ),
            return_value=client_context,
        ):
            results = await provider.search_companies(
                query=(
                    "Logistics "
                    "Dominican Republic "
                    "company"
                ),
                limit=10,
            )


        self.assertEqual(
            len(results),
            1
        )

        self.assertEqual(
            results[0].title,
            "Example Logistics"
        )

        self.assertEqual(
            results[0].url,
            "https://example.com"
        )

        self.assertEqual(
            results[0].snippet,
            "Logistics company & services."
        )
        self.assertEqual(results[0].profile_name, "Example Logistics")
    async def testRetriesTransientHttpFailure(self) -> None:
        failed=MagicMock(status_code=503); ok=MagicMock(status_code=200)
        ok.json.return_value={"web":{"results":[{"title":"Ferreteria Guadalajara","url":"https://example.mx","description":"Materiales"}]}}
        client=AsyncMock(); client.get.side_effect=[failed,ok]
        ctx=AsyncMock(); ctx.__aenter__.return_value=client; ctx.__aexit__.return_value=None
        with patch.dict(os.environ,{"BRAVE_SEARCH_API_KEY":"test-key"}): provider=BraveSearchProvider()
        with patch("app.search.brave_search_provider.httpx.AsyncClient",return_value=ctx), patch("app.search.brave_search_provider.asyncio.sleep",new=AsyncMock()):
            results=await provider.search_companies(query="ferreterias Guadalajara",limit=5)
        self.assertEqual(len(results),1); self.assertEqual(client.get.await_count,2)
