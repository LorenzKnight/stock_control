from abc import (
    ABC,
    abstractmethod,
)
from dataclasses import dataclass


@dataclass
class SearchResult:
    title: str
    url: str
    snippet: str | None = None
    profile_name: str | None = None


class CompanySearchProvider(ABC):

    @abstractmethod
    async def search_companies(
        self,
        query: str,
        limit: int,
        timeout_seconds: float | None = None,
    ) -> list[SearchResult]:
        """``timeout_seconds`` is one global budget for the whole call,
        retries included: attempts and backoff draw on it and never
        multiply it.  ``None`` keeps the provider's own bounded default.
        """
        pass