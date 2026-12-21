import unittest

from unittest.mock import (
    AsyncMock,
    patch,
)

from app.company_research_service import (
    CompanyResearchService,
)
from app.official_website import (
    RetrievalFailure,
    RetrievalResult,
)
from app.providers.base import (
    AIStructuredResult,
)
from app.schemas import (
    CompanyResearchAnalysis,
    CompanyResearchRequest,
)
from app.search.base import SearchResult


def empty_retriever():
    retriever = AsyncMock()
    retriever.retrieve.return_value = RetrievalResult(
        start_url="https://www.eps.com.do/",
        pages=(),
        failures=(
            RetrievalFailure(
                url="https://www.eps.com.do/",
                code="connection_failed",
            ),
        ),
        robots_status="unavailable",
    )
    return retriever


class CompanyResearchServiceTest(
    unittest.IsolatedAsyncioTestCase
):

    async def testResearchesCompanyUsingSearchEvidence(
        self
    ) -> None:

        search_provider = AsyncMock()

        search_provider.search_companies.return_value = [
            SearchResult(
                title="EPS República Dominicana",
                url="https://www.eps.com.do/en/",
                snippet=(
                    "EPS ofrece servicios de mensajería, "
                    "envíos y <strong>logística</strong> para "
                    "clientes en la República Dominicana."
                ),
            ),
            SearchResult(
                title="EPS Servicios de Carga",
                url="https://www.eps.com.do/cargo/",
                snippet=(
                    "Servicios de carga y distribución local "
                    "para empresas y clientes comerciales."
                ),
            ),
        ]


        ai_provider = AsyncMock()

        ai_provider.generate_structured.return_value = (
            AIStructuredResult(
                data=CompanyResearchAnalysis(
                    status="verified",
                    outcome="VERIFIED",
                    summary=(
                        "EPS provides courier, cargo "
                        "and logistics services."
                    ),
                    inventory_context=(
                        "EPS provides cargo and local "
                        "distribution services."
                    ),
                    verified_name="EPS",
                    verified_country="Dominican Republic",
                    verified_country_code="DO",
                    verified_activity="logistics services",
                    city=None,
                    industry="Logistics",
                    language="es",
                    source_indexes=[
                        0,
                        1,
                    ],
                ),
                model="test-model",
            )
        )


        request = CompanyResearchRequest(
            name="EPS",
            website="https://www.eps.com.do",
            domain="eps.com.do",
            market="LATAM",
            country="Dominican Republic",
            city=None,
            industry="Logistics",
            language=None,
        )


        with patch(
            (
                "app.company_research_service."
                "create_company_search_provider"
            ),
            return_value=search_provider,
        ), patch(
            (
                "app.company_research_service."
                "create_ai_provider"
            ),
            return_value=ai_provider,
        ), patch(
            "app.company_research_service.OfficialWebsiteRetriever",
            return_value=empty_retriever(),
        ):
            service = CompanyResearchService()

            response = (
                await service.research_company(
                    request
                )
            )


        search_provider.search_companies.assert_awaited_once_with(
            query=(
                "EPS eps.com.do "
                "Dominican Republic Logistics "
                "company operations services"
            ),
            limit=8,
            timeout_seconds=12.0,
        )


        ai_provider.generate_structured.assert_awaited_once()

        ai_call = (
            ai_provider.generate_structured
            .await_args
        )

        user_input = (
            ai_call.kwargs[
                "user_input"
            ]
        )


        self.assertNotIn(
            "<strong>",
            user_input
        )

        self.assertIn(
            "logística",
            user_input
        )

        self.assertEqual(response.status, "verified")
        self.assertEqual(response.verified_name, "EPS")
        self.assertEqual(response.verified_country_code, "DO")
        self.assertEqual(
            response.evidence[0].source_type,
            "official_search_result",
        )


        self.assertEqual(
            response.summary,
            (
                "EPS provides courier, cargo "
                "and logistics services."
            )
        )

        self.assertEqual(
            response.inventory_context,
            (
                "EPS provides cargo and local "
                "distribution services."
            )
        )

        self.assertEqual(
            response.industry,
            "Logistics"
        )

        self.assertEqual(
            response.language,
            "es"
        )

        self.assertEqual(
            response.sources,
            [
                "https://www.eps.com.do/en/",
                "https://www.eps.com.do/cargo/",
            ]
        )

        self.assertEqual(
            response.model,
            "test-model"
        )


    async def testReturnsInsufficientEvidenceWhenNoSourcesAreFound(
        self
    ) -> None:

        search_provider = AsyncMock()

        search_provider.search_companies.return_value = []


        ai_provider = AsyncMock()


        request = CompanyResearchRequest(
            name="EPS",
            domain="eps.com.do",
            country="Dominican Republic",
            industry="Logistics",
        )


        with patch(
            (
                "app.company_research_service."
                "create_company_search_provider"
            ),
            return_value=search_provider,
        ), patch(
            (
                "app.company_research_service."
                "create_ai_provider"
            ),
            return_value=ai_provider,
        ), patch(
            "app.company_research_service.OfficialWebsiteRetriever",
            return_value=empty_retriever(),
        ):
            service = CompanyResearchService()

            response = await service.research_company(
                request
            )


        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertIsNone(response.summary)
        self.assertEqual(response.sources, [])
        ai_provider.generate_structured.assert_not_awaited()


    async def testIgnoresDuplicateAndInvalidSourceIndexes(
        self
    ) -> None:

        search_provider = AsyncMock()

        search_provider.search_companies.return_value = [
            SearchResult(
                title="EPS República Dominicana",
                url="https://www.eps.com.do/",
                snippet=(
                    "EPS ofrece mensajería, envíos y logística "
                    "para clientes en la República Dominicana."
                ),
            ),
            SearchResult(
                title="EPS Servicios",
                url="https://www.eps.com.do/services/",
                snippet=(
                    "Servicios de carga y distribución local "
                    "para empresas y clientes comerciales."
                ),
            ),
        ]


        ai_provider = AsyncMock()

        ai_provider.generate_structured.return_value = (
            AIStructuredResult(
                data=CompanyResearchAnalysis(
                    status="verified",
                    outcome="VERIFIED",
                    summary="EPS provides logistics services.",
                    inventory_context=None,
                    verified_name="EPS",
                    verified_country="Dominican Republic",
                    verified_country_code="DO",
                    verified_activity="logistics services",
                    city=None,
                    industry="Logistics",
                    language=None,
                    source_indexes=[
                        0,
                        0,
                        99,
                        -1,
                        1,
                    ],
                ),
                model="test-model",
            )
        )


        request = CompanyResearchRequest(
            name="EPS",
            domain="eps.com.do",
            country="Dominican Republic",
            industry="Logistics",
        )


        with patch(
            (
                "app.company_research_service."
                "create_company_search_provider"
            ),
            return_value=search_provider,
        ), patch(
            (
                "app.company_research_service."
                "create_ai_provider"
            ),
            return_value=ai_provider,
        ), patch(
            "app.company_research_service.OfficialWebsiteRetriever",
            return_value=empty_retriever(),
        ):
            service = CompanyResearchService()

            response = (
                await service.research_company(
                    request
                )
            )


        self.assertEqual(
            response.sources,
            [
                "https://www.eps.com.do/",
                "https://www.eps.com.do/services/",
            ]
        )


    async def testRecoversSupportingSourcesWhenAiIndexesAreInvalid(
        self
    ) -> None:

        search_provider = AsyncMock()

        search_provider.search_companies.return_value = [
            SearchResult(
                title="EPS República Dominicana",
                url="https://www.eps.com.do/",
                snippet=(
                    "EPS ofrece mensajería, envíos, carga y logística "
                    "para clientes y empresas en la República Dominicana, "
                    "con servicios de distribución local."
                ),
            )
        ]


        ai_provider = AsyncMock()

        ai_provider.generate_structured.return_value = (
            AIStructuredResult(
                data=CompanyResearchAnalysis(
                    status="verified",
                    outcome="VERIFIED",
                    summary="EPS provides logistics services.",
                    inventory_context=None,
                    verified_name="EPS",
                    verified_country="Dominican Republic",
                    verified_country_code="DO",
                    verified_activity="logistics services",
                    city=None,
                    industry="Logistics",
                    language=None,
                    source_indexes=[
                        99
                    ],
                ),
                model="test-model",
            )
        )


        request = CompanyResearchRequest(
            name="EPS",
            domain="eps.com.do",
            country="Dominican Republic",
            industry="Logistics",
        )


        with patch(
            (
                "app.company_research_service."
                "create_company_search_provider"
            ),
            return_value=search_provider,
        ), patch(
            (
                "app.company_research_service."
                "create_ai_provider"
            ),
            return_value=ai_provider,
        ), patch(
            "app.company_research_service.OfficialWebsiteRetriever",
            return_value=empty_retriever(),
        ):
            service = CompanyResearchService()

            response = await service.research_company(
                request
            )


        # The model's index was invalid, but deterministic validation
        # recovers the real supporting official source instead of
        # trusting or inventing one.
        self.assertEqual(response.status, "verified")
        self.assertEqual(
            response.sources,
            ["https://www.eps.com.do/"],
        )


if __name__ == "__main__":
    unittest.main()