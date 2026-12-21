import unittest

from unittest.mock import (
    AsyncMock,
    patch,
)

from app.company_analyzer_service import (
    CompanyAnalyzerService,
)
from app.providers.base import (
    AIStructuredResult,
)
from app.schemas import (
    CompanyAnalysisItem,
    CompanyAnalysisResponse,
    CompanySearchCriteria,
    CompanySuggestion,
)
from app.search.base import SearchResult


class CompanyAnalyzerServiceTest(
    unittest.IsolatedAsyncioTestCase
):

    async def testReturnsEmptyListWhenThereAreNoResults(
        self
    ) -> None:

        service = CompanyAnalyzerService()

        search = CompanySearchCriteria(
            search_id="dr-logistics",
            country="Dominican Republic",
            industry="Logistics",
            limit=5,
        )


        with patch(
            (
                "app.company_analyzer_service."
                "create_ai_provider"
            )
        ) as provider_factory:

            result = await service.analyze_results(
                search=search,
                results=[],
            )


        self.assertEqual(
            result,
            []
        )

        provider_factory.assert_not_called()


    async def testRejectsDirectoryAndCreatesCompanyCandidate(
        self
    ) -> None:

        provider = AsyncMock()

        provider.generate_structured.return_value = (
            AIStructuredResult(
                data=CompanyAnalysisResponse(
                    results=[
                        CompanyAnalysisItem(
                            result_index=0,
                            is_company=False,
                            matches_search=False,
                            company_name="Freightnet",
                            industry=None,
                            city=None,
                            rejection_reason=(
                                "Directory / aggregator"
                            ),
                        ),
                        CompanyAnalysisItem(
                            result_index=1,
                            is_company=True,
                            matches_search=True,
                            company_name="Schad Logistics",
                            industry="Logistics",
                            city="Santo Domingo",
                            rejection_reason=None,
                        ),
                    ]
                ),
                model="test-model",
            )
        )


        search = CompanySearchCriteria(
            search_id="dr-logistics",
            market="LATAM",
            country="Dominican Republic",
            industry="Logistics",
            limit=5,
        )


        results = [
            SearchResult(
                title=(
                    "Freight and Logistics Companies "
                    "in Dominican Republic | Freightnet"
                ),
                url=(
                    "https://www.freightnet.com/"
                    "directory/p1/cDO/s99.htm"
                ),
                snippet=(
                    "Directory of freight and "
                    "logistics companies."
                ),
            ),
            SearchResult(
                title=(
                    "Schad Logistics – Llegas Primero"
                ),
                url="https://www.schad.do/en/",
                snippet=(
                    "Full service logistics operator "
                    "based in Santo Domingo, "
                    "Dominican Republic."
                ),
            ),
        ]


        with patch(
            (
                "app.company_analyzer_service."
                "create_ai_provider"
            ),
            return_value=provider,
        ):
            service = CompanyAnalyzerService()

            candidates = (
                await service.analyze_results(
                    search=search,
                    results=results,
                )
            )


        self.assertEqual(
            len(candidates),
            1
        )

        candidate = candidates[0]


        self.assertEqual(
            candidate.name,
            "Schad Logistics"
        )

        self.assertEqual(
            candidate.website,
            "https://www.schad.do"
        )

        self.assertEqual(
            candidate.domain,
            "schad.do"
        )

        self.assertEqual(
            candidate.country,
            "Dominican Republic"
        )

        self.assertEqual(
            candidate.city,
            "Santo Domingo"
        )

        self.assertEqual(
            candidate.industry,
            "Logistics"
        )

        self.assertEqual(
            candidate.source_url,
            "https://www.schad.do/en/"
        )

        self.assertEqual(
            candidate.source_type,
            "DISCOVERY"
        )

        self.assertEqual(
            candidate.search_id,
            "dr-logistics"
        )

        self.assertFalse(
            candidate.suggested_by_user
        )


    async def testRejectsCompanyThatDoesNotMatchSearch(
        self
    ) -> None:

        provider = AsyncMock()

        provider.generate_structured.return_value = (
            AIStructuredResult(
                data=CompanyAnalysisResponse(
                    results=[
                        CompanyAnalysisItem(
                            result_index=0,
                            is_company=True,
                            matches_search=False,
                            company_name="Example Company",
                            industry="Software",
                            city=None,
                            rejection_reason=(
                                "Company does not match "
                                "the requested industry."
                            ),
                        ),
                    ]
                ),
                model="test-model",
            )
        )


        search = CompanySearchCriteria(
            search_id="dr-logistics",
            country="Dominican Republic",
            industry="Logistics",
            limit=5,
        )


        results = [
            SearchResult(
                title="Example Company",
                url="https://example.com",
                snippet=(
                    "Software development company."
                ),
            )
        ]


        with patch(
            (
                "app.company_analyzer_service."
                "create_ai_provider"
            ),
            return_value=provider,
        ):
            service = CompanyAnalyzerService()

            candidates = (
                await service.analyze_results(
                    search=search,
                    results=results,
                )
            )


        self.assertEqual(
            candidates,
            []
        )

    async def testFallsBackWhenAiFails(self) -> None:
        provider=AsyncMock(); provider.generate_structured.side_effect=RuntimeError("provider unavailable")
        search=CompanySearchCriteria(search_id="gdl",country="Mexico",city="Guadalajara",industry="Ferreterías y materiales",limit=5)
        results=[SearchResult(title="Ferretería Central | Guadalajara",url="https://ferreteriacentral.mx/sucursales",snippet="Ferretería y materiales en Guadalajara"),SearchResult(title="Directory",url="https://facebook.com/example",snippet="Guadalajara ferreteria")]
        with patch("app.company_analyzer_service.create_ai_provider",return_value=provider), patch("app.company_analyzer_service.logger"):
            candidates=await CompanyAnalyzerService().analyze_results(search=search,results=results)
        self.assertEqual(provider.generate_structured.await_count,1)
        self.assertEqual([c.domain for c in candidates],["ferreteriacentral.mx"])

    async def testFallbackRejectsGeoOnlyDirectoryArticleAndRespectsLimit(self) -> None:
        provider=AsyncMock(); provider.generate_structured.side_effect=RuntimeError("secret-token-should-not-log")
        search=CompanySearchCriteria(search_id="gdl",country="Mexico",city="Guadalajara",industry="Ferreterías",limit=1)
        results=[
            SearchResult(title="Restaurante Central | Guadalajara",url="https://restaurante.mx",snippet="Comida en Guadalajara, Mexico"),
            SearchResult(title="Directorio de ferreterías en Guadalajara",url="https://directorio.example.mx",snippet="Listado de ferreterías en Guadalajara"),
            SearchResult(title="Las mejores ferreterías de Guadalajara",url="https://noticias.example.mx",snippet="Blog: ferreterías en Guadalajara"),
            SearchResult(title="Ferretería Uno | Guadalajara",url="https://ferreteriauno.mx",snippet="Ferretería en Guadalajara"),
            SearchResult(title="Ferretería Dos | Guadalajara",url="https://ferreteriados.mx",snippet="Ferretería en Guadalajara"),
        ]
        with patch("app.company_analyzer_service.create_ai_provider",return_value=provider):
            candidates=await CompanyAnalyzerService().analyze_results(search=search,results=results)
        self.assertEqual([c.domain for c in candidates],["ferreteriauno.mx"])
        self.assertEqual(candidates[0].city,"Guadalajara")
        self.assertIsNone(candidates[0].country)


    async def testSuggestionFallbackRequiresIdentityDomainAndGeography(self) -> None:
        provider=AsyncMock(); provider.generate_structured.side_effect=RuntimeError("down")
        search=CompanySearchCriteria(search_id="suggestion-1",country="Dominican Republic",industry=None,limit=5)
        suggestion=CompanySuggestion(name="DSV",website="https://www.dsv.com",country="Dominican Republic")
        results=[
            SearchResult(title="DSV Dominican Republic",url="https://example.com/dsv",snippet="DSV in Dominican Republic"),
            SearchResult(title="DSV | Global",url="https://www.dsv.com/en",snippet="Global logistics"),
            SearchResult(title="Dominican Republic | DSV",url="https://www.dsv.com/en/do",snippet="DSV Dominican Republic office"),
            SearchResult(title="Dominican Republic | DSV",url="https://www.dsv.com/en/do2",snippet="DSV Dominican Republic office"),
        ]
        with patch("app.company_analyzer_service.create_ai_provider",return_value=provider):
            candidates=await CompanyAnalyzerService().analyze_results(search=search,results=results,suggestion=suggestion)
        self.assertEqual(len(candidates),1)
        self.assertEqual(candidates[0].name,"DSV")
        self.assertEqual(candidates[0].domain,"dsv.com")
        self.assertEqual(candidates[0].country,"Dominican Republic")
        self.assertIsNone(candidates[0].industry)


    async def testDimaprGenericTitleAndRawHtmlAreNormalizedInFallback(self) -> None:
        provider=AsyncMock(); provider.generate_structured.side_effect=RuntimeError("down")
        search=CompanySearchCriteria(search_id="do",country="Dominican Republic",city="Santo Domingo",industry="Automotive Parts Wholesale and Distribution",language="es",limit=5)
        results=[SearchResult(title="About Us",url="https://dimapr.com/aboutus.aspx",snippet="The &lt;strong&gt;Santo Domingo&lt;/strong&gt; warehouse &amp; automotive parts distribution",profile_name="DIMAPR")]
        with patch("app.company_analyzer_service.create_ai_provider",return_value=provider):
            candidates=await CompanyAnalyzerService().analyze_results(search=search,results=results)
        self.assertEqual(len(candidates),1)
        self.assertEqual(candidates[0].name,"DIMAPR")
        self.assertNotIn("<strong>",candidates[0].source_text)
        self.assertIn("Santo Domingo warehouse & automotive",candidates[0].source_text)
        self.assertNotIn("&lt;",candidates[0].source_text)

    async def testAiGenericNameReplacedByProfileNameAndCapped(self) -> None:
        from app.schemas import CompanyAnalysisItem, CompanyAnalysisResponse
        provider=AsyncMock()
        provider.generate_structured.return_value=AIStructuredResult(data=CompanyAnalysisResponse(results=[
            CompanyAnalysisItem(result_index=0,is_company=True,matches_search=True,company_name="About Us"),
            CompanyAnalysisItem(result_index=1,is_company=True,matches_search=True,company_name="Home"),
        ]),model="test")
        search=CompanySearchCriteria(search_id="do",country="Dominican Republic",city="Santo Domingo",industry="Automotive Parts",limit=1)
        results=[
            SearchResult(title="About Us",url="https://dimapr.com/aboutus.aspx",snippet="Automotive parts Santo Domingo",profile_name="DIMAPR"),
            SearchResult(title="Home",url="https://otra.example.do",snippet="Automotive parts Santo Domingo"),
        ]
        with patch("app.company_analyzer_service.create_ai_provider",return_value=provider):
            candidates=await CompanyAnalyzerService().analyze_results(search=search,results=results)
        self.assertEqual([c.name for c in candidates],["DIMAPR"])

    async def testFallbackRejectsDomainOnlyAndArbitraryTitleIdentity(self) -> None:
        provider=AsyncMock(); provider.generate_structured.side_effect=RuntimeError("down")
        search=CompanySearchCriteria(search_id="do",country="Dominican Republic",city="Santo Domingo",industry="Automotive Parts",language="es",limit=5)
        results=[
            SearchResult(title="About Us",url="https://dimapr.com/aboutus.aspx",snippet="Automotive parts warehouse Santo Domingo Republica Dominicana"),
            SearchResult(title="Repuestos del Caribe | Inicio",url="https://empresa123.example.do",snippet="Automotive parts warehouse Santo Domingo Republica Dominicana"),
        ]
        with patch("app.company_analyzer_service.create_ai_provider",return_value=provider):
            candidates=await CompanyAnalyzerService().analyze_results(search=search,results=results)
        self.assertEqual(candidates,[])

    async def testSpanishFallbackSatisfiesEnglishCriteria(self) -> None:
        provider=AsyncMock(); provider.generate_structured.side_effect=RuntimeError("down")
        search=CompanySearchCriteria(search_id="do",country="Dominican Republic",city="Santo Domingo",industry="Automotive Parts Wholesale and Distribution",language="es",limit=5)
        results=[SearchResult(title="About Us",url="https://dimapr.com/aboutus.aspx",snippet="Distribuidora mayorista de repuestos automotrices en Santo Domingo, Republica Dominicana",profile_name="DIMAPR")]
        with patch("app.company_analyzer_service.create_ai_provider",return_value=provider):
            candidates=await CompanyAnalyzerService().analyze_results(search=search,results=results)
        self.assertEqual([c.name for c in candidates],["DIMAPR"])
        self.assertEqual(candidates[0].country,"Dominican Republic")
        self.assertEqual(candidates[0].city,"Santo Domingo")

    async def testProfileNameIsSuppliedToAiAnalyzer(self) -> None:
        provider=AsyncMock()
        provider.generate_structured.return_value=AIStructuredResult(data=CompanyAnalysisResponse(results=[CompanyAnalysisItem(result_index=0,is_company=True,matches_search=True,company_name="DIMAPR")]),model="test")
        search=CompanySearchCriteria(search_id="do",country="Dominican Republic",industry="Automotive Parts",limit=5)
        results=[SearchResult(title="About Us",url="https://dimapr.com/aboutus.aspx",snippet="Automotive parts Dominican Republic",profile_name="DIMAPR")]
        with patch("app.company_analyzer_service.create_ai_provider",return_value=provider):
            candidates=await CompanyAnalyzerService().analyze_results(search=search,results=results)
        self.assertIn('"profile_name": "DIMAPR"',provider.generate_structured.await_args.kwargs["user_input"])
        self.assertEqual([c.name for c in candidates],["DIMAPR"])

if __name__ == "__main__":
    unittest.main()