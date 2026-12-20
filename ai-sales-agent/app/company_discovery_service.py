import asyncio
import time

from .schemas import (
    CompanyDiscoveryRequest,
    CompanyDiscoveryResponse,
    CompanySearchCriteria,
)
from .search.factory import (
    create_company_search_provider,
)
from .company_analyzer_service import (
    CompanyAnalyzerService,
)


class CompanyDiscoveryService:
    # Global request budget: Python 70s < PHP 80s < JS 90s < Nginx 150s.
    GLOBAL_BUDGET_SECONDS = 70.0

    def __init__(self, budget_seconds=None):
        self.budget_seconds = self.GLOBAL_BUDGET_SECONDS if budget_seconds is None else budget_seconds


    def deduplicate_companies(
        self,
        companies: list,
    ) -> list:

        unique_companies = []

        domain_indexes = {}


        for company in companies:

            domain = (
                company.domain
                or ""
            ).strip().lower()


            if not domain:
                unique_companies.append(
                    company
                )

                continue


            if domain in domain_indexes:

                existing_index = (
                    domain_indexes[
                        domain
                    ]
                )

                existing_company = (
                    unique_companies[
                        existing_index
                    ]
                )


                if company.suggested_by_user:

                    unique_companies[
                        existing_index
                    ] = (
                        existing_company
                        .model_copy(
                            update={
                                "suggested_by_user":
                                    True,
                            }
                        )
                    )


                continue


            domain_indexes[
                domain
            ] = len(
                unique_companies
            )

            unique_companies.append(
                company
            )


        return unique_companies
    

    async def find_companies(
        self,
        request: CompanyDiscoveryRequest,
    ) -> CompanyDiscoveryResponse:

        search_provider = (
            create_company_search_provider()
        )

        analyzer = CompanyAnalyzerService()

        companies = []
        deadline = time.monotonic() + self.budget_seconds

        async def within_budget(coro):
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                coro.close()
                raise asyncio.TimeoutError()
            return await asyncio.wait_for(coro, timeout=remaining)

        for search in request.searches:
            if time.monotonic() >= deadline:
                break
            query_parts = []


            if search.industry:
                query_parts.append(
                    search.industry
                )

            if search.city:
                query_parts.append(
                    search.city
                )

            if search.country:
                query_parts.append(
                    search.country
                )


            query_parts.append(
                "company"
            )


            query = " ".join(
                query_parts
            )


            try:
                results = await within_budget(search_provider.search_companies(query=query, limit=search.limit))
            except asyncio.TimeoutError:
                break
            try:
                candidates = await within_budget(analyzer.analyze_results(search=search, results=results))
            except asyncio.TimeoutError:
                candidates = analyzer.fallback_candidates(search, results)


            companies.extend(
                candidates
            )


        for index, suggestion in enumerate(
            request.suggestions
        ):
            if time.monotonic() >= deadline:
                break
            query_parts = [
                suggestion.name
            ]


            if suggestion.website:
                query_parts.append(
                    suggestion.website
                )

            if suggestion.country:
                query_parts.append(
                    suggestion.country
                )


            query = " ".join(
                query_parts
            )


            try:
                results = await within_budget(search_provider.search_companies(query=query, limit=5))
            except asyncio.TimeoutError:
                break


            suggestion_search = (
                CompanySearchCriteria(
                    search_id=(
                        f"suggestion-{index + 1}"
                    ),
                    country=suggestion.country,
                    industry=None,
                    limit=5,
                )
            )


            try:
                candidates = await within_budget(analyzer.analyze_results(search=suggestion_search, results=results, suggestion=suggestion))
            except asyncio.TimeoutError:
                candidates = analyzer.fallback_candidates(suggestion_search, results, suggestion)


            for candidate in candidates:

                companies.append(
                    candidate.model_copy(
                        update={
                            "source_type":
                                "SUGGESTION",

                            "search_id":
                                None,

                            "suggested_by_user":
                                True,
                        }
                    )
                )


        companies = (
            self.deduplicate_companies(
                companies
            )
        )


        return CompanyDiscoveryResponse(
            companies=companies
        )