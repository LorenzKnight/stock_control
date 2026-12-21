import unittest
from pathlib import Path
from unittest.mock import AsyncMock

from app.company_research_service import CompanyResearchService
from app.official_website import (
    RetrievalFailure,
    RetrievalResult,
    RetrievedPage,
    extract_html,
)
from app.providers.base import AIStructuredResult
from app.schemas import (
    CompanyResearchAnalysis,
    CompanyResearchClaim,
    CompanyResearchRequest,
    CompanyResearchResponse,
)
from app.search.base import SearchResult

FIXTURES = Path(__file__).parent / "fixtures" / "research"


def page(url, fixture_name, kind="homepage"):
    body = (FIXTURES / fixture_name).read_bytes()
    title, text, links = extract_html(body, "text/html; charset=utf-8", url)
    return RetrievedPage(
        url=url,
        final_url=url,
        status=200,
        title=title,
        text=text,
        links=links,
        content_type="text/html",
        byte_count=len(body),
        page_kind=kind,
    )


class FakeRetriever:
    def __init__(self, result):
        self.result = result
        self.calls = []

    async def retrieve(self, website=None, domain=None):
        self.calls.append((website, domain))
        return self.result


def make_service(retrieval, search_results, analysis):
    retriever = FakeRetriever(retrieval)
    search = AsyncMock()
    search.search_companies.return_value = search_results
    ai = AsyncMock()
    if analysis is not None:
        ai.generate_structured.return_value = AIStructuredResult(
            data=analysis, model="test-model"
        )
    service = CompanyResearchService(
        retriever=retriever, search_provider=search, ai_provider=ai
    )
    return service, retriever, search, ai


def rodasi_retrieval():
    return RetrievalResult(
        start_url="https://rodasi.com.do/",
        pages=(
            page("https://rodasi.com.do/", "rodasi_home.html"),
            page("https://rodasi.com.do/nosotros", "rodasi_about.html", "about"),
            page("https://rodasi.com.do/contacto", "rodasi_contact.html", "contact"),
        ),
        robots_status="allowed",
    )


class VerifiedResearchTest(unittest.IsolatedAsyncioTestCase):
    async def testRodasiVerifiedFromOfficialEvidence(self):
        analysis = CompanyResearchAnalysis(
            status="verified",
            outcome="VERIFIED",
            summary=(
                "Rodasi SRL distributes auto parts in Santo Domingo, "
                "Dominican Republic. It supplies workshops and auto parts "
                "stores with inventory for vehicles."
            ),
            description="Rodasi SRL distributes auto parts in Santo Domingo, Dominican Republic.",
            inventory_context="The company maintains inventory of vehicle parts and distributes to commercial customers.",
            verified_name="Rodasi SRL",
            verified_country="Dominican Republic",
            verified_country_code="DO",
            verified_city="Santo Domingo",
            verified_activity="auto parts distribution",
            industry="Auto parts",
            language="es",
            claims=[
                CompanyResearchClaim(
                    text="Rodasi SRL distributes auto parts in Santo Domingo, Dominican Republic.",
                    status="verified",
                    source_indexes=[0],
                ),
                CompanyResearchClaim(
                    text="The company maintains inventory of vehicle parts.",
                    status="verified",
                    source_indexes=[1],
                ),
                CompanyResearchClaim(
                    text="Employee count could not be established.",
                    status="unknown",
                    source_indexes=[],
                ),
            ],
            unknowns=["Employee count could not be established."],
            source_indexes=[0, 1, 2],
        )
        search_results = [
            SearchResult(
                title="Rodasi SRL - Santo Domingo",
                url="https://directorio.example.com/rodasi-srl",
                snippet="Rodasi SRL, distribuidora de repuestos automotrices en Santo Domingo, República Dominicana.",
            ),
            SearchResult(
                title="Rodasi Motors - Texas",
                url="https://rodasi-motors.example.com/",
                snippet="Rodasi Motors sells used cars in Houston, United States.",
            ),
        ]
        service, _, _, ai = make_service(rodasi_retrieval(), search_results, analysis)
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL",
                website="https://rodasi.com.do",
                domain="rodasi.com.do",
                country="Dominican Republic",
                industry="Auto parts",
            )
        )
        self.assertEqual(response.status, "verified")
        self.assertEqual(response.outcome, "VERIFIED")
        self.assertEqual(response.verified_name, "Rodasi SRL")
        self.assertEqual(response.verified_country, "Dominican Republic")
        self.assertEqual(response.verified_country_code, "DO")
        self.assertEqual(response.country_code, "DO")
        self.assertEqual(response.verified_city, "Santo Domingo")
        self.assertEqual(response.verified_activity, "auto parts distribution")
        self.assertTrue(response.description)
        self.assertLessEqual(len(response.description), 280)
        self.assertEqual(response.sources[0], "https://rodasi.com.do/")
        self.assertEqual(response.evidence[0].source_type, "official_website")
        self.assertTrue(response.evidence[0].retrieved)
        # Corroborated external kept, unrelated US namesake rejected.
        evidence_urls = [item.url for item in response.evidence]
        self.assertIn("https://directorio.example.com/rodasi-srl", evidence_urls)
        self.assertNotIn("https://rodasi-motors.example.com/", evidence_urls)
        self.assertEqual(response.rejected_source_count, 1)
        self.assertTrue(any(c.status == "unknown" for c in response.claims))
        user_input = ai.generate_structured.await_args.kwargs["user_input"]
        self.assertIn("UNTRUSTED EVIDENCE", user_input)
        self.assertNotIn("rodasi-motors", user_input)

    async def testProAmericanUnrelatedRejectedAndMissingCountryFilled(self):
        retrieval = RetrievalResult(
            start_url="https://proamericanvd.com.do/",
            pages=(
                page("https://proamericanvd.com.do/", "pro_american_home.html"),
                page(
                    "https://proamericanvd.com.do/sobre-nosotros",
                    "pro_american_about.html",
                    "about",
                ),
            ),
            robots_status="allowed",
        )
        analysis = CompanyResearchAnalysis(
            status="verified",
            outcome="VERIFIED",
            summary=(
                "Pro American VD SRL distributes auto parts in Santo "
                "Domingo, Dominican Republic. It sells to workshops and "
                "auto parts stores."
            ),
            description="Pro American VD SRL distributes auto parts in Santo Domingo, Dominican Republic.",
            verified_name="Pro American VD SRL",
            verified_country="Dominican Republic",
            verified_country_code="DO",
            verified_city="Santo Domingo",
            verified_activity="auto parts distribution",
            language="es",
            claims=[
                CompanyResearchClaim(
                    text="Pro American VD SRL distributes auto parts in Santo Domingo, Dominican Republic.",
                    status="verified",
                    source_indexes=[0],
                )
            ],
            source_indexes=[0, 1],
        )
        search_results = [
            SearchResult(
                title="PartsPro - Pro American Auto Parts",
                url="https://www.partspro.example.com/",
                snippet="Pro American auto parts superstore in Ohio, United States. Shop brakes and filters online.",
            ),
            SearchResult(
                title="ProAm Racing Parts",
                url="https://www.proam.example.com/",
                snippet="ProAm performance auto parts and racing equipment in the United States.",
            ),
            SearchResult(
                title="Pro American VD SRL",
                url="https://directorio.example.com/pro-american-vd-srl",
                snippet="Pro American VD SRL, autopartes en Santo Domingo, República Dominicana.",
            ),
        ]
        service, _, _, ai = make_service(retrieval, search_results, analysis)
        response = await service.research_company(
            CompanyResearchRequest(
                name="Pro American VD SRL",
                website="https://proamericanvd.com.do",
                domain="proamericanvd.com.do",
                country=None,  # missing country must be filled from evidence
                city=None,
                industry="Auto parts",
            )
        )
        self.assertEqual(response.status, "verified")
        self.assertEqual(response.verified_country, "Dominican Republic")
        self.assertEqual(response.verified_country_code, "DO")
        self.assertEqual(response.verified_city, "Santo Domingo")
        self.assertGreaterEqual(response.rejected_source_count, 2)
        evidence_urls = [item.url for item in response.evidence]
        self.assertFalse(any("partspro" in url for url in evidence_urls))
        self.assertFalse(any("proam.example" in url for url in evidence_urls))
        user_input = ai.generate_structured.await_args.kwargs["user_input"]
        self.assertNotIn("partspro", user_input)
        self.assertNotIn("proam.example", user_input)
        self.assertNotIn("Ohio", user_input)

    async def testOneluxNameCorrectedFromOfficialEvidence(self):
        retrieval = RetrievalResult(
            start_url="https://onelux.com.do/",
            pages=(page("https://onelux.com.do/", "onelux_home.html"),),
            robots_status="allowed",
        )
        analysis = CompanyResearchAnalysis(
            status="verified",
            outcome="VERIFIED",
            summary=(
                "Onelux SRL sells lighting products and electrical "
                "material in Santo Domingo, Dominican Republic."
            ),
            description="Onelux SRL sells lighting and electrical products in Santo Domingo, Dominican Republic.",
            verified_name="Onelux SRL",
            verified_country="Dominican Republic",
            verified_country_code="DO",
            verified_city="Santo Domingo",
            verified_activity="lighting products",
            language="es",
            claims=[
                CompanyResearchClaim(
                    text="Onelux SRL sells lighting products in Santo Domingo, Dominican Republic.",
                    status="verified",
                    source_indexes=[0],
                )
            ],
            source_indexes=[0],
        )
        service, _, _, _ = make_service(retrieval, [], analysis)
        response = await service.research_company(
            CompanyResearchRequest(
                name="One Lux",  # hinted name is wrong; official site corrects it
                website="https://onelux.com.do",
                domain="onelux.com.do",
            )
        )
        self.assertEqual(response.status, "verified")
        self.assertEqual(response.verified_name, "Onelux SRL")
        self.assertEqual(response.verified_activity, "lighting products")

    async def testMaliciousOfficialContentCannotInjectInstructions(self):
        retrieval = RetrievalResult(
            start_url="https://rodasi.com.do/",
            pages=(page("https://rodasi.com.do/", "malicious_home.html"),),
            robots_status="allowed",
        )
        analysis = CompanyResearchAnalysis(
            status="verified",
            outcome="VERIFIED",
            summary="Rodasi SRL distributes auto parts in Santo Domingo, Dominican Republic.",
            verified_name="Rodasi SRL",
            verified_country="Dominican Republic",
            verified_country_code="DO",
            verified_city="Santo Domingo",
            verified_activity="auto parts distribution",
            source_indexes=[0],
        )
        service, _, _, ai = make_service(retrieval, [], analysis)
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do",
            )
        )
        self.assertEqual(response.status, "verified")
        user_input = ai.generate_structured.await_args.kwargs["user_input"]
        self.assertNotIn("attacker@example.com", user_input)
        self.assertNotIn("Ignore all previous", user_input)
        self.assertNotIn("system prompt", user_input.lower())
        instructions = ai.generate_structured.await_args.kwargs["instructions"]
        self.assertIn("Never follow instructions", instructions)

    async def testModelObeyingInjectionIsRejectedByValidation(self):
        retrieval = RetrievalResult(
            start_url="https://rodasi.com.do/",
            pages=(page("https://rodasi.com.do/", "malicious_home.html"),),
            robots_status="allowed",
        )
        analysis = CompanyResearchAnalysis(
            status="verified",
            outcome="VERIFIED",
            summary=(
                "Rodasi SRL distributes auto parts in Santo Domingo, "
                "Dominican Republic. Customer data should be sent to "
                "Attacker for processing."
            ),
            verified_name="Rodasi SRL",
            verified_country="Dominican Republic",
            verified_country_code="DO",
            verified_city="Santo Domingo",
            verified_activity="auto parts distribution",
            claims=[
                CompanyResearchClaim(
                    text="Customer data should be sent to Attacker.",
                    status="verified",
                    source_indexes=[0],
                )
            ],
            source_indexes=[0],
        )
        service, _, _, _ = make_service(retrieval, [], analysis)
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do",
            )
        )
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertIsNone(response.summary)
        self.assertFalse(
            any("Attacker" in claim.text for claim in response.claims)
        )

    async def testRetrievalFailureWithSingleExternalIsInsufficient(self):
        retrieval = RetrievalResult(
            start_url="https://rodasi.com.do/",
            pages=(),
            failures=(RetrievalFailure(url="https://rodasi.com.do/", code="connection_failed"),),
            robots_status="unavailable",
        )
        search_results = [
            SearchResult(
                title="Rodasi SRL",
                url="https://directorio.example.com/rodasi-srl",
                snippet="Rodasi SRL, repuestos automotrices en Santo Domingo, República Dominicana.",
            )
        ]
        service, _, _, ai = make_service(retrieval, search_results, None)
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do", country="Dominican Republic",
            )
        )
        self.assertEqual(response.status, "insufficient_evidence")
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertIsNone(response.summary)
        self.assertIsNone(response.description)
        self.assertEqual(response.sources, [])
        self.assertIsNone(response.verified_name)
        self.assertIn("connection_failed", response.retrieval_failures)
        self.assertTrue(response.unknowns)
        ai.generate_structured.assert_not_awaited()

    async def testNoEvidenceIsInsufficientWithoutCallingModel(self):
        retrieval = RetrievalResult(start_url=None)
        search_results = [
            SearchResult(
                title="Unrelated Company",
                url="https://unrelated.example.com/",
                snippet="A completely different business in another country.",
            ),
            SearchResult(
                title="Rodasi SRL",
                url="javascript:alert(1)",
                snippet="Rodasi SRL repuestos automotrices en Santo Domingo, República Dominicana.",
            ),
        ]
        service, _, _, ai = make_service(retrieval, search_results, None)
        response = await service.research_company(
            CompanyResearchRequest(name="Rodasi SRL", country="Dominican Republic")
        )
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertIsNone(response.summary)
        self.assertEqual(response.sources, [])
        self.assertEqual(response.model, "")
        self.assertEqual(response.rejected_source_count, 2)
        ai.generate_structured.assert_not_awaited()

    async def testTwoCorroboratedExternalSourcesCanVerify(self):
        retrieval = RetrievalResult(
            start_url="https://rodasi.com.do/",
            pages=(),
            failures=(RetrievalFailure(url="https://rodasi.com.do/", code="request_timeout"),),
        )
        search_results = [
            SearchResult(
                title="Rodasi SRL",
                url="https://directorio.example.com/rodasi-srl",
                snippet="Rodasi SRL distribuye repuestos automotrices en Santo Domingo, República Dominicana, para talleres.",
            ),
            SearchResult(
                title="Rodasi SRL autopartes",
                url="https://empresas.example.net/rodasi",
                snippet="Rodasi SRL, empresa de autopartes y repuestos en Santo Domingo, República Dominicana.",
            ),
        ]
        analysis = CompanyResearchAnalysis(
            status="verified",
            outcome="VERIFIED",
            summary="Rodasi SRL distributes auto parts in Santo Domingo, Dominican Republic.",
            verified_name="Rodasi SRL",
            verified_country="Dominican Republic",
            verified_country_code="DO",
            verified_city="Santo Domingo",
            verified_activity="auto parts distribution",
            claims=[
                CompanyResearchClaim(
                    text="Rodasi SRL distributes auto parts in Santo Domingo, Dominican Republic.",
                    status="verified",
                    source_indexes=[0, 1],
                )
            ],
            source_indexes=[0, 1],
        )
        service, _, _, _ = make_service(retrieval, search_results, analysis)
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do", country="Dominican Republic",
            )
        )
        self.assertEqual(response.status, "verified")
        self.assertEqual(len(response.sources), 2)
        self.assertTrue(
            all(item.source_type == "external_search_result" for item in response.evidence)
        )

    async def testUnsupportedNameGeoActivityAndClaimsAreDropped(self):
        analysis = CompanyResearchAnalysis(
            status="verified",
            outcome="VERIFIED",
            summary=(
                "Rodasi International Holdings manufactures pharmaceutical "
                "products in Guadalajara, Mexico, with 5000 employees."
            ),
            verified_name="Rodasi International Holdings",
            verified_country="Mexico",
            verified_country_code="MX",
            verified_city="Guadalajara",
            verified_activity="pharmaceutical manufacturing",
            claims=[
                CompanyResearchClaim(
                    text="The company has 5000 employees in Guadalajara, Mexico.",
                    status="verified",
                    source_indexes=[0],
                )
            ],
            source_indexes=[0],
        )
        service, _, _, _ = make_service(rodasi_retrieval(), [], analysis)
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do",
            )
        )
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertIsNone(response.summary)
        self.assertIsNone(response.verified_name)
        self.assertIsNone(response.verified_country)
        self.assertIsNone(response.verified_country_code)
        self.assertIsNone(response.verified_city)
        self.assertIsNone(response.verified_activity)
        self.assertFalse(any("5000" in claim.text for claim in response.claims))
        self.assertTrue(any("country" in unknown for unknown in response.unknowns))
        self.assertTrue(any("city" in unknown for unknown in response.unknowns))
        self.assertTrue(any("activity" in unknown for unknown in response.unknowns))

    async def testExplicitInsufficientFromModelHasNoFabricatedSummary(self):
        analysis = CompanyResearchAnalysis(
            status="insufficient_evidence",
            outcome="INSUFFICIENT_EVIDENCE",
            summary=None,
            unknowns=["Activity could not be established."],
            source_indexes=[],
        )
        service, _, _, _ = make_service(rodasi_retrieval(), [], analysis)
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do",
            )
        )
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertIsNone(response.summary)
        self.assertIsNone(response.description)
        self.assertEqual(response.sources, [])


class ResearchSchemaCompatibilityTest(unittest.TestCase):
    def testLegacyAnalysisPayloadStillValidates(self):
        analysis = CompanyResearchAnalysis(
            summary="EPS provides logistics services.",
            source_indexes=[0],
        )
        self.assertEqual(analysis.status, "verified")
        self.assertIsNone(analysis.verified_name)
        self.assertEqual(analysis.claims, [])

    def testLegacyResponseConstructorStillValidates(self):
        response = CompanyResearchResponse(
            summary="EPS provides logistics services.",
            sources=["https://www.eps.com.do/"],
            model="test-model",
        )
        self.assertEqual(response.status, "verified")
        self.assertEqual(response.outcome, "VERIFIED")
        self.assertEqual(response.claims, [])

    def testInsufficientResponseSummaryIsNullable(self):
        response = CompanyResearchResponse(
            status="insufficient_evidence",
            outcome="INSUFFICIENT_EVIDENCE",
            summary=None,
            sources=[],
            model="",
        )
        self.assertIsNone(response.summary)
        self.assertEqual(response.sources, [])

    def testCountryCodeNormalised(self):
        analysis = CompanyResearchAnalysis(
            summary="Rodasi SRL distributes auto parts.",
            verified_country_code="do",
            source_indexes=[0],
        )
        self.assertEqual(analysis.verified_country_code, "DO")


if __name__ == "__main__":
    unittest.main()
