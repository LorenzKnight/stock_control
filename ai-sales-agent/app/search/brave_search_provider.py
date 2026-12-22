import asyncio
import logging
import os
import time
from typing import Callable

import httpx

from ..text_utils import clean_plain_text
from .base import (
    CompanySearchProvider,
    SearchResult,
)


logger = logging.getLogger(__name__)



class BraveSearchProvider(
    CompanySearchProvider
):

    # Per-attempt cap; the global budget below bounds attempts+backoff.
    attempt_timeout_seconds = 8.0
    max_attempts = 2

    def __init__(
        self,
        clock: Callable[[], float] = time.monotonic,
    ) -> None:
        self._clock = clock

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
        timeout_seconds: float | None = None,
    ) -> list[SearchResult]:
        # One global deadline for every attempt and backoff sleep.
        # Default preserves the previous worst case (2 x 8s + 0.5s)
        # as an explicit bound instead of a multiplication.
        budget = (
            timeout_seconds
            if timeout_seconds is not None
            else self.attempt_timeout_seconds * self.max_attempts + 0.5
        )
        if budget <= 0:
            raise RuntimeError("Brave Search API request timed out.")
        deadline = self._clock() + budget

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
        for attempt in range(self.max_attempts):
            # Recalculate before every attempt: a slow attempt consumes
            # budget, it never grants the retry a fresh timeout.
            remaining = deadline - self._clock()
            if remaining <= 0:
                raise RuntimeError("Brave Search API request timed out.")
            # Per-attempt cap scales with the caller's global budget:
            # sync evidence (12s) keeps the 8s cap, async evidence
            # (45s) allows up to 15s per attempt.  Attempts/backoff
            # still draw on the one deadline.
            attempt_cap = min(
                15.0, max(self.attempt_timeout_seconds, budget / 3.0)
            )
            attempt_timeout = min(attempt_cap, remaining)
            try:
                async with httpx.AsyncClient(timeout=attempt_timeout) as client:
                    response = await asyncio.wait_for(
                        client.get(self.base_url, headers=headers, params=params),
                        timeout=remaining,
                    )
            except (asyncio.TimeoutError, TimeoutError, httpx.TimeoutException):
                if deadline - self._clock() <= 0 or attempt == self.max_attempts - 1:
                    raise RuntimeError("Brave Search API request timed out.") from None
                logger.warning("Brave Search attempt timed out; retrying")
            except httpx.TransportError as error:
                if attempt == self.max_attempts - 1:
                    raise RuntimeError("Brave Search API request failed.") from None
                logger.warning("Brave Search transport failure; retrying (%s)", type(error).__name__)
            else:
                if response.status_code not in (408, 429, 500, 502, 503, 504) or attempt == self.max_attempts - 1:
                    break
                logger.warning("Brave Search HTTP %s; retrying", response.status_code)
            # Backoff also draws on the same deadline; if it would
            # exhaust the budget there is no further attempt.
            backoff = 0.5 * (attempt + 1)
            remaining = deadline - self._clock()
            if remaining <= backoff:
                raise RuntimeError("Brave Search API request timed out.")
            await asyncio.sleep(backoff)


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