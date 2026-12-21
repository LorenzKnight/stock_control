import asyncio
import logging
import html
import os
import re

import httpx

from .base import (
    CompanySearchProvider,
    SearchResult,
)


logger = logging.getLogger(__name__)


def clean_plain_text(value: str) -> str:
    text = re.sub(r"<[^>]+>", " ", value or "")
    return " ".join(html.unescape(text).split())


class BraveSearchProvider(
    CompanySearchProvider
):

    def __init__(
        self
    ) -> None:

        self.api_key = os.getenv(
            "BRAVE_SEARCH_API_KEY",
            ""
        ).strip()

        if self.api_key == "":
            raise RuntimeError(
                "BRAVE_SEARCH_API_KEY "
                "is not configured."
            )


        self.base_url = (
            "https://api.search.brave.com"
            "/res/v1/web/search"
        )


    async def search_companies(
        self,
        query: str,
        limit: int,
    ) -> list[SearchResult]:

        if query.strip() == "":
            raise ValueError(
                "Search query cannot be empty."
            )


        count = min(
            max(
                limit,
                1
            ),
            20
        )


        headers = {
            "Accept":
                "application/json",

            "X-Subscription-Token":
                self.api_key,
        }


        params = {
            "q":
                query,

            "count":
                count,

            "safesearch":
                "moderate",
        }


        response = None
        for attempt in range(2):
            try:
                async with httpx.AsyncClient(timeout=8.0) as client:
                    response = await client.get(self.base_url, headers=headers, params=params)
            except httpx.TransportError as error:
                if attempt == 1:
                    raise RuntimeError("Brave Search API request failed.") from None
                logger.warning("Brave Search transport failure; retrying (%s)", type(error).__name__)
                await asyncio.sleep(0.5 * (attempt + 1))
                continue
            if response.status_code not in (408, 429, 500, 502, 503, 504) or attempt == 1:
                break
            logger.warning("Brave Search HTTP %s; retrying", response.status_code)
            await asyncio.sleep(0.5 * (attempt + 1))


        if response.status_code < 200 \
                or response.status_code >= 300:

            raise RuntimeError(
                "Brave Search API returned "
                f"HTTP {response.status_code}."
            )


        try:
            data = response.json()

        except ValueError as error:
            raise RuntimeError(
                "Brave Search API returned "
                "invalid JSON."
            ) from error


        web = data.get(
            "web",
            {}
        )

        results = web.get(
            "results",
            []
        )


        if not isinstance(
            results,
            list
        ):
            return []


        search_results = []


        for result in results:

            title = clean_plain_text(str(result.get("title", "")))

            url = str(
                result.get(
                    "url",
                    ""
                )
            ).strip()

            description = clean_plain_text(str(result.get("description", "")))
            profile = result.get("profile") or {}
            profile_name = clean_plain_text(str(profile.get("name", ""))) if isinstance(profile, dict) else ""


            if title == "" or url == "":
                continue


            search_results.append(
                SearchResult(
                    title=title,
                    url=url,
                    snippet=description or None,
                    profile_name=profile_name or None,
                )
            )


        return search_results