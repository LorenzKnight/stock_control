"""Async research profile, structured diagnostics and identity fallback.

All timing tests are deterministic: a fake clock is advanced by the
fakes, so >60s of simulated evidence+AI time runs instantly and the
budgets handed to each phase are asserted exactly.
"""

import json
import unittest
from pathlib import Path
from unittest.mock import AsyncMock

from pydantic import ValidationError

from app.company_research_service import (
    ASYNC_EVIDENCE_PHASE_TIMEOUT_SECONDS,
    ASYNC_RESEARCH_TOTAL_TIMEOUT_SECONDS,
    EVIDENCE_PHASE_TIMEOUT_SECONDS,
    RESEARCH_TOTAL_TIMEOUT_SECONDS,
    CompanyResearchService,
    _Evidence,
)
from app.company_research_validation import name_supported, phrase_supported
from app.official_website import (
    OfficialWebsiteRetriever,
    RawResponse,
    RetrievalError,
    RetrievalLimits,
    RetrievalResult,
    RetrievedPage,
    classify_link,
    extract_html,
    prioritize_identity_activity_text,
)
from app.providers.base import AIStructuredResult
from app.schemas import (
    CompanyResearchAnalysis,
    CompanyResearchClaim,
    CompanyResearchRequest,
)
from app.search.base import SearchResult

FIXTURES = Path(__file__).parent / "fixtures" / "research"
PUBLIC_IP = "93.184.216.34"
ALL_STAGES = {
    "dns", "ssrf_validation", "tls", "robots", "redirects", "http",
    "parsing", "extraction", "evidence_validation", "ai", "budget",
}


class FakeClock:
    def __init__(self):
        self.now = 1000.0

    def __call__(self):
        return self.now

    def advance(self, seconds):
        self.now += seconds


def fixture_page(url, fixture_name, kind="homepage"):
    body = (FIXTURES / fixture_name).read_bytes()
    title, text, links = extract_html(body, "text/html; charset=utf-8", url)
    return RetrievedPage(
        url=url, final_url=url, status=200, title=title, text=text,
        links=links, content_type="text/html", byte_count=len(body),
        page_kind=kind,
    )


def rodasi_retrieval():
    return RetrievalResult(
        start_url="https://rodasi.com.do/",
        pages=(
            fixture_page("https://rodasi.com.do/", "rodasi_home.html"),
            fixture_page("https://rodasi.com.do/nosotros", "rodasi_about.html", "about"),
            fixture_page("https://rodasi.com.do/contacto", "rodasi_contact.html", "contact"),
        ),
        robots_status="unavailable",
    )


def rodasi_analysis(**overrides):
    data = dict(
        status="verified",
        outcome="VERIFIED",
        summary=(
            "Rodasi SRL distributes auto parts in Santo Domingo, "
            "Dominican Republic. It supplies workshops and auto parts stores."
        ),
        description="Rodasi SRL distributes auto parts in Santo Domingo, Dominican Republic.",
        verified_name="Rodasi SRL",
        verified_country="Dominican Republic",
        verified_country_code="DO",
        verified_city="Santo Domingo",
        verified_activity="auto parts distribution",
        language="es",
        claims=[
            CompanyResearchClaim(
                text="Rodasi SRL distributes auto parts in Santo Domingo, Dominican Republic.",
                status="verified",
                source_indexes=[0],
            )
        ],
        source_indexes=[0, 1, 2],
    )
    data.update(overrides)
    return CompanyResearchAnalysis(**data)


class RecordingRetriever:
    def __init__(self, clock, result, advance=0.0):
        self.clock = clock
        self.result = result
        self.advance = advance
        self.calls = []

    async def retrieve(self, website=None, domain=None, timeout_seconds=None,
                       execution_profile="sync"):
        self.calls.append((timeout_seconds, execution_profile))
        self.clock.advance(self.advance)
        return self.result


class RecordingSearch:
    def __init__(self, results=()):
        self.results = list(results)
        self.calls = []

    async def search_companies(self, query, limit, timeout_seconds=None):
        self.calls.append(timeout_seconds)
        return self.results


class RecordingAi:
    def __init__(self, clock, analysis, advance=0.0):
        self.clock = clock
        self.analysis = analysis
        self.advance = advance
        self.calls = []
        self.user_input = ""

    async def generate_structured(self, instructions, user_input,
                                  response_model, timeout_seconds=None):
        self.calls.append(timeout_seconds)
        self.user_input = user_input
        self.clock.advance(self.advance)
        return AIStructuredResult(data=self.analysis, model="test-model")


def make_service(clock, retrieval, analysis, search_results=(),
                 evidence_advance=0.0, ai_advance=0.0):
    retriever = RecordingRetriever(clock, retrieval, evidence_advance)
    search = RecordingSearch(search_results)
    ai = RecordingAi(clock, analysis, ai_advance)
    service = CompanyResearchService(
        retriever=retriever, search_provider=search, ai_provider=ai,
        clock=clock,
    )
    return service, retriever, search, ai


class ExecutionProfileBudgetTest(unittest.IsolatedAsyncioTestCase):
    def testProfileConstants(self):
        self.assertEqual(
            (EVIDENCE_PHASE_TIMEOUT_SECONDS, RESEARCH_TOTAL_TIMEOUT_SECONDS),
            (12.0, 28.0),
        )
        self.assertEqual(
            (ASYNC_EVIDENCE_PHASE_TIMEOUT_SECONDS,
             ASYNC_RESEARCH_TOTAL_TIMEOUT_SECONDS),
            (45.0, 90.0),
        )

    def testRequestProfileContract(self):
        self.assertEqual(
            CompanyResearchRequest(name="Rodasi SRL").execution_profile, "sync"
        )
        self.assertEqual(
            CompanyResearchRequest(
                name="Rodasi SRL", execution_profile="async_research"
            ).execution_profile,
            "async_research",
        )
        # PHP worker alias wording.
        self.assertEqual(
            CompanyResearchRequest(
                name="Rodasi SRL", research_execution_mode="async"
            ).execution_profile,
            "async_research",
        )
        self.assertEqual(
            CompanyResearchRequest(
                name="Rodasi SRL",
                execution_profile="async_research",
                research_execution_mode="async",
            ).execution_profile,
            "async_research",
        )
        with self.assertRaises(ValidationError):
            CompanyResearchRequest(
                name="Rodasi SRL",
                execution_profile="sync",
                research_execution_mode="async",
            )
        with self.assertRaises(ValidationError):
            CompanyResearchRequest(name="Rodasi SRL", execution_profile="fast")

    async def testSyncBudgetsPreserved(self):
        clock = FakeClock()
        service, retriever, search, ai = make_service(
            clock, rodasi_retrieval(), rodasi_analysis(), evidence_advance=11.0
        )
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do",
            )
        )
        self.assertEqual(response.status, "verified")
        self.assertEqual(retriever.calls, [(12.0, "sync")])
        self.assertEqual(search.calls, [12.0])
        self.assertAlmostEqual(ai.calls[0], 17.0)
        diagnostics = response.diagnostics
        self.assertEqual(diagnostics.execution_profile, "sync")
        self.assertEqual(diagnostics.evidence_budget_seconds, 12.0)
        self.assertEqual(diagnostics.total_budget_seconds, 28.0)
        self.assertEqual({stage.stage for stage in diagnostics.stages}, ALL_STAGES)

    async def testAsyncSimulatedOverSixtySeconds(self):
        clock = FakeClock()
        service, retriever, search, ai = make_service(
            clock, rodasi_retrieval(), rodasi_analysis(),
            evidence_advance=40.0, ai_advance=30.0,
        )
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do", research_execution_mode="async",
            )
        )
        self.assertEqual(response.status, "verified")
        self.assertEqual(retriever.calls, [(45.0, "async_research")])
        self.assertEqual(search.calls, [45.0])
        self.assertAlmostEqual(ai.calls[0], 50.0)  # 90 - 40 evidence
        diagnostics = response.diagnostics
        self.assertEqual(diagnostics.execution_profile, "async_research")
        self.assertEqual(diagnostics.evidence_budget_seconds, 45.0)
        self.assertEqual(diagnostics.total_budget_seconds, 90.0)
        self.assertAlmostEqual(diagnostics.ai_budget_seconds, 50.0)
        self.assertAlmostEqual(diagnostics.evidence_elapsed_ms, 40000.0)
        self.assertAlmostEqual(diagnostics.ai_elapsed_ms, 30000.0)
        self.assertAlmostEqual(diagnostics.elapsed_ms, 70000.0)
        self.assertGreater(diagnostics.elapsed_ms, 60000.0)
        self.assertEqual(diagnostics.retrieved_count, 3)
        self.assertEqual(diagnostics.accepted_evidence_count, 3)
        self.assertEqual({stage.stage for stage in diagnostics.stages}, ALL_STAGES)

    async def testAsyncAiTimeoutDiagnostics(self):
        clock = FakeClock()

        class TimingOutAi:
            async def generate_structured(self, **kwargs):
                clock.advance(kwargs["timeout_seconds"])
                raise RuntimeError("OpenRouter request timed out.")

        service = CompanyResearchService(
            retriever=RecordingRetriever(clock, rodasi_retrieval(), 44.0),
            search_provider=RecordingSearch(),
            ai_provider=TimingOutAi(),
            clock=clock,
        )
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do", execution_profile="async_research",
            )
        )
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertIn("research_timeout", response.retrieval_failures)
        self.assertTrue(response.evidence)
        stages = {stage.stage: stage for stage in response.diagnostics.stages}
        self.assertEqual(stages["ai"].status, "timeout")
        self.assertEqual(stages["budget"].status, "partial")
        self.assertAlmostEqual(response.diagnostics.elapsed_ms, 90000.0)


class FakeResolver:
    def __init__(self, default=None):
        self.default = default or [PUBLIC_IP]
        self.calls = []

    async def resolve(self, host, port):
        self.calls.append(host)
        return list(self.default)


class SlowTransport:
    """Deterministic latency: a request slower than its timeout fails."""

    def __init__(self, clock, routes, latency=0.0):
        self.clock = clock
        self.routes = routes
        self.latency = latency
        self.calls = []

    async def fetch(self, url, pinned_ip, timeout, max_bytes):
        self.calls.append((url, pinned_ip, timeout, max_bytes))
        route = self.routes.get(url)
        if route is None:
            return RawResponse(404, {"content-type": "text/html"}, b"not found")
        if url.endswith("/robots.txt"):
            return route
        if self.latency > timeout:
            self.clock.advance(timeout)
            raise RetrievalError("request_timeout")
        self.clock.advance(self.latency)
        return route


def html(body):
    return RawResponse(200, {"content-type": "text/html; charset=utf-8"}, body)


class SlowOfficialSiteTest(unittest.IsolatedAsyncioTestCase):
    async def _run_company(self, *, profile, routes, latency, website, name,
                           analysis):
        clock = FakeClock()
        transport = SlowTransport(clock, routes, latency=latency)
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(), transport=transport, clock=clock
        )
        ai = RecordingAi(clock, analysis, advance=40.0)
        service = CompanyResearchService(
            retriever=retriever,
            search_provider=RecordingSearch(),
            ai_provider=ai,
            clock=clock,
        )
        response = await service.research_company(
            CompanyResearchRequest(
                name=name, website=website, execution_profile=profile
            )
        )
        return response, transport, clock

    async def testRodasiSlowSiteSyncTimeoutAsyncVerified(self):
        routes = {
            "https://rodasi.com.do/robots.txt": RawResponse(404, {}, b""),
            "https://rodasi.com.do/": html((FIXTURES / "rodasi_home.html").read_bytes()),
            "https://rodasi.com.do/nosotros": html((FIXTURES / "rodasi_about.html").read_bytes()),
            "https://rodasi.com.do/contacto": html((FIXTURES / "rodasi_contact.html").read_bytes()),
        }
        sync_response, sync_transport, _ = await self._run_company(
            profile="sync", routes=routes, latency=9.0,
            website="https://rodasi.com.do", name="Rodasi SRL",
            analysis=rodasi_analysis(),
        )
        self.assertEqual(sync_response.outcome, "INSUFFICIENT_EVIDENCE")
        page_timeouts = [
            call[2] for call in sync_transport.calls
            if not call[0].endswith("/robots.txt")
        ]
        self.assertEqual(page_timeouts, [4.0])  # sync per-request cap

        async_response, async_transport, clock = await self._run_company(
            profile="async_research", routes=routes, latency=9.0,
            website="https://rodasi.com.do", name="Rodasi SRL",
            analysis=rodasi_analysis(),
        )
        self.assertEqual(async_response.status, "verified")
        self.assertEqual(async_response.verified_name, "Rodasi SRL")
        page_timeouts = [
            call[2] for call in async_transport.calls
            if not call[0].endswith("/robots.txt")
        ]
        self.assertTrue(all(timeout == 12.0 for timeout in page_timeouts))
        # 3 pages x 9s evidence + 40s AI = 67s simulated, inside 45/90.
        self.assertAlmostEqual(async_response.diagnostics.elapsed_ms, 67000.0)
        self.assertEqual(async_response.diagnostics.retrieved_count, 3)

    async def testProAmericanSlowSiteSyncTimeoutAsyncVerified(self):
        contact = (
            b"<html><head><title>Contactenos | Pro American VD SRL</title></head>"
            b"<body><h1>Pro American VD SRL</h1>"
            b"<address>Pro American VD SRL, Santo Domingo, Republica Dominicana</address>"
            b"<p>Distribuidora de autopartes y repuestos automotrices.</p></body></html>"
        )
        routes = {
            "https://proamericanvd.com.do/robots.txt": RawResponse(404, {}, b""),
            "https://proamericanvd.com.do/": html(
                (FIXTURES / "pro_american_home.html").read_bytes()
            ),
            "https://proamericanvd.com.do/sobre-nosotros": html(
                (FIXTURES / "pro_american_about.html").read_bytes()
            ),
            "https://proamericanvd.com.do/contactenos": html(contact),
        }
        analysis = CompanyResearchAnalysis(
            status="verified",
            outcome="VERIFIED",
            summary=(
                "Pro American VD SRL distributes auto parts in Santo "
                "Domingo, Dominican Republic. It sells to workshops."
            ),
            description="Pro American VD SRL distributes auto parts in Santo Domingo.",
            verified_name="Pro American VD SRL",
            verified_country="Dominican Republic",
            verified_country_code="DO",
            verified_city="Santo Domingo",
            verified_activity="auto parts distribution",
            claims=[
                CompanyResearchClaim(
                    text="Pro American VD SRL distributes auto parts in Santo Domingo, Dominican Republic.",
                    status="verified", source_indexes=[0],
                )
            ],
            source_indexes=[0, 1, 2],
        )
        sync_response, _, _ = await self._run_company(
            profile="sync", routes=routes, latency=8.0,
            website="https://proamericanvd.com.do",
            name="Pro American VD SRL", analysis=analysis,
        )
        self.assertEqual(sync_response.outcome, "INSUFFICIENT_EVIDENCE")

        async_response, _, _ = await self._run_company(
            profile="async_research", routes=routes, latency=8.0,
            website="https://proamericanvd.com.do",
            name="Pro American VD SRL", analysis=analysis,
        )
        self.assertEqual(async_response.status, "verified")
        self.assertEqual(async_response.verified_name, "Pro American VD SRL")
        self.assertGreater(async_response.diagnostics.elapsed_ms, 60000.0)

    async def testSyncCallerBudgetCannotExtendRetriever(self):
        clock = FakeClock()
        routes = {
            "https://rodasi.com.do/robots.txt": RawResponse(404, {}, b""),
            "https://rodasi.com.do/": html((FIXTURES / "rodasi_home.html").read_bytes()),
        }
        transport = SlowTransport(clock, routes, latency=9.0)
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(), transport=transport, clock=clock
        )
        result = await retriever.retrieve(
            website="https://rodasi.com.do", timeout_seconds=45.0
        )
        self.assertEqual(result.pages, ())
        self.assertLessEqual(clock.now - 1000.0, 12.0)


class OneluxContactosTest(unittest.IsolatedAsyncioTestCase):
    def testClassifyContactos(self):
        self.assertEqual(
            classify_link("https://onelux.com.do/contactos/", "Contactos"),
            "contact",
        )
        self.assertEqual(
            classify_link("https://onelux.com.do/contactos", ""), "contact"
        )

    async def testLinkedContactosRetrieved(self):
        home = (
            b"<html><head><title>Onelux SRL | Iluminacion</title></head><body>"
            b"<nav><a href=\"/empresa\">Empresa</a> "
            b"<a href=\"/contactos/\">Contactos</a></nav>"
            b"<h1>Onelux SRL</h1><p>Onelux vende productos de iluminacion "
            b"y material electrico en Santo Domingo, Republica Dominicana.</p>"
            b"</body></html>"
        )
        empresa = (
            b"<html><body><h1>Empresa Onelux SRL</h1><p>Onelux SRL es una "
            b"empresa de iluminacion que comercializa luminarias LED.</p></body></html>"
        )
        contactos = (
            b"<html><body><h1>Contactos Onelux SRL</h1>"
            b"<address>Onelux SRL, Santo Domingo, Republica Dominicana</address>"
            b"<p>Tienda de iluminacion y productos electricos.</p></body></html>"
        )
        routes = {
            "https://onelux.com.do/robots.txt": RawResponse(404, {}, b""),
            "https://onelux.com.do/": html(home),
            "https://onelux.com.do/empresa": html(empresa),
            "https://onelux.com.do/contactos/": html(contactos),
        }
        clock = FakeClock()
        transport = SlowTransport(clock, routes)
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(), transport=transport, clock=clock
        )
        result = await retriever.retrieve(website="https://onelux.com.do")
        self.assertEqual(
            [page.page_kind for page in result.pages],
            ["homepage", "about", "contact"],
        )
        self.assertIn("Contactos Onelux SRL", result.pages[2].text)
        self.assertIn(
            "https://onelux.com.do/contactos/",
            [call[0] for call in transport.calls],
        )

    async def testCommonPathContactosFallback(self):
        home = (
            b"<html><head><title>Onelux SRL</title></head><body><h1>Onelux SRL</h1>"
            b"<p>Onelux vende iluminacion y productos electricos para hogares "
            b"y negocios en Santo Domingo.</p></body></html>"
        )
        contactos = (
            b"<html><body><h1>Contactos</h1><address>Onelux SRL, Santo Domingo, "
            b"Republica Dominicana</address><p>Productos de iluminacion.</p></body></html>"
        )
        routes = {
            "https://onelux.com.do/robots.txt": RawResponse(404, {}, b""),
            "https://onelux.com.do/": html(home),
            "https://onelux.com.do/contactos": html(contactos),
        }
        clock = FakeClock()
        transport = SlowTransport(clock, routes)
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(), transport=transport, clock=clock
        )
        result = await retriever.retrieve(website="https://onelux.com.do")
        self.assertIn("contact", [page.page_kind for page in result.pages])
        self.assertIn(
            "https://onelux.com.do/contactos",
            [call[0] for call in transport.calls],
        )


class StrictIdentityTest(unittest.TestCase):
    def testPunctuationAccentsAndLegalForm(self):
        self.assertTrue(name_supported(
            "Pro-American V.D., S.R.L.", "Pro American VD SRL | Autopartes"
        ))
        self.assertTrue(name_supported(
            "Repuestos Águila, S.R.L.", "REPUESTOS AGUILA SRL distribuye piezas"
        ))
        self.assertTrue(name_supported("One Lux", "Onelux SRL vende iluminacion"))
        self.assertTrue(name_supported("Onelux", "One Lux SRL vende iluminacion"))

    def testSingularPluralSpanishEnglish(self):
        self.assertTrue(name_supported(
            "Repuesto Águila", "Repuestos Águilas SRL"
        ))
        self.assertTrue(name_supported(
            "Motor Service", "Motors Services Inc"
        ))
        self.assertTrue(name_supported(
            "Sucursal Central", "Sucursales Centrales"
        ))
        self.assertTrue(name_supported(
            "Producto Eléctrico", "Productos Eléctricos"
        ))

    def testStrictIdentityRejects(self):
        evidence = "Rodasi SRL distribuye repuestos automotrices."
        self.assertFalse(name_supported("Rodasi International", evidence))
        self.assertFalse(name_supported("Rodasi Motors", evidence))
        self.assertFalse(name_supported("Rodasi Distribution", "Rodasi Distribuidora SRL"))
        self.assertFalse(name_supported("American Pro", "Pro American VD SRL"))
        self.assertFalse(name_supported(
            "Pro American", "Pro vende repuestos. American es una palabra."
        ))
        self.assertFalse(name_supported("Rodasi", "Rodasimple SRL vende repuestos"))

    def testStrictCityPhrase(self):
        self.assertTrue(phrase_supported(
            "Santo Domingo", "Sede en Santo Domingo, Republica Dominicana",
            strict=True,
        ))
        self.assertFalse(phrase_supported(
            "Santo Domingo", "Santo es un nombre. Domingo es otro dia.",
            strict=True,
        ))


class NameFallbackTest(unittest.IsolatedAsyncioTestCase):
    async def testRodasiRejectedAiNameFallsBackToStructuredName(self):
        clock = FakeClock()
        service, *_ = make_service(
            clock, rodasi_retrieval(),
            rodasi_analysis(verified_name="Rodasi International Holdings"),
        )
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do", execution_profile="async_research",
            )
        )
        self.assertEqual(response.status, "verified")
        self.assertEqual(response.verified_name, "Rodasi SRL")
        codes = [event.code for event in response.diagnostics.events]
        self.assertIn("ai_name_rejected", codes)
        self.assertIn("evidence_supported_name_fallback", codes)
        identity = {field.field: field for field in response.identity_fields}
        self.assertEqual(identity["verified_name"].value, "Rodasi SRL")
        self.assertEqual(identity["verified_name"].strength, "official")

    async def testOneluxRejectedAiNameFallsBackToTitle(self):
        retrieval = RetrievalResult(
            start_url="https://onelux.com.do/",
            pages=(fixture_page("https://onelux.com.do/", "onelux_home.html"),),
            robots_status="unavailable",
        )
        analysis = CompanyResearchAnalysis(
            status="verified",
            outcome="VERIFIED",
            summary=(
                "Onelux SRL sells lighting products and electrical "
                "material in Santo Domingo, Dominican Republic."
            ),
            description="Onelux SRL sells lighting products in Santo Domingo.",
            verified_name="One Lux International",
            verified_country="Dominican Republic",
            verified_country_code="DO",
            verified_city="Santo Domingo",
            verified_activity="lighting products",
            claims=[
                CompanyResearchClaim(
                    text="Onelux SRL sells lighting products in Santo Domingo, Dominican Republic.",
                    status="verified", source_indexes=[0],
                )
            ],
            source_indexes=[0],
        )
        clock = FakeClock()
        service, *_ = make_service(clock, retrieval, analysis)
        response = await service.research_company(
            CompanyResearchRequest(
                name="One Lux", website="https://onelux.com.do",
                domain="onelux.com.do", execution_profile="async_research",
            )
        )
        self.assertEqual(response.status, "verified")
        self.assertEqual(response.verified_name, "Onelux SRL")


class PrioritisedTruncationTest(unittest.IsolatedAsyncioTestCase):
    def testIdentityActivitySurvivesTruncation(self):
        catalogue = "\n".join(
            f"Producto numero {index} precio oferta comprar carrito SKU-{index}."
            for index in range(80)
        )
        text = (
            catalogue
            + "\nOnelux SRL es una empresa de iluminacion que vende "
              "productos electricos en Santo Domingo, Republica Dominicana."
        )
        excerpt = prioritize_identity_activity_text(text, 600, ["Onelux"])
        self.assertLessEqual(len(excerpt), 600)
        self.assertIn("Onelux SRL es una empresa de iluminacion", excerpt)

    async def testRetrieverPageTruncationPrioritisesIdentity(self):
        catalogue = "".join(
            f"<p>Producto {index} precio oferta comprar carrito.</p>"
            for index in range(80)
        )
        home = (
            "<html><head><title>Onelux SRL</title></head><body>"
            + catalogue
            + "<p>Onelux SRL es una empresa de iluminacion que vende "
              "productos electricos en Santo Domingo, Republica Dominicana.</p>"
              "</body></html>"
        ).encode()
        routes = {
            "https://onelux.com.do/robots.txt": RawResponse(404, {}, b""),
            "https://onelux.com.do/": html(home),
        }
        clock = FakeClock()
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(),
            transport=SlowTransport(clock, routes),
            limits=RetrievalLimits(max_pages=1, max_text_chars_per_page=600),
            clock=clock,
        )
        result = await retriever.retrieve(website="https://onelux.com.do")
        self.assertEqual(len(result.pages), 1)
        self.assertIn("empresa de iluminacion", result.pages[0].text)

    def testPromptAllocationPrioritisesAboutIdentity(self):
        catalogue = "\n".join(
            f"Producto {index} precio oferta comprar carrito SKU."
            for index in range(300)
        )
        evidence = [
            _Evidence(
                index=index, url=f"https://onelux.com.do/p{index}",
                title="Catalogo", text=catalogue,
                source_type="official_website", page_kind="homepage",
                retrieved=True, corroborated=True,
            )
            for index in range(5)
        ]
        evidence.append(_Evidence(
            index=5, url="https://onelux.com.do/empresa", title="Empresa",
            text=(
                "Onelux SRL es una empresa de iluminacion que vende "
                "productos electricos en Santo Domingo, Republica Dominicana."
            ),
            source_type="official_website", page_kind="about",
            retrieved=True, corroborated=True,
        ))
        user_input = CompanyResearchService._user_input(
            CompanyResearchRequest(name="Onelux SRL", domain="onelux.com.do"),
            evidence,
        )
        self.assertIn("empresa de iluminacion", user_input)


class DiagnosticsContentTest(unittest.IsolatedAsyncioTestCase):
    async def testAllStagesAndNoSecretsOrRawContent(self):
        clock = FakeClock()
        routes = {
            "https://rodasi.com.do/robots.txt": RawResponse(404, {}, b""),
            "https://rodasi.com.do/": RawResponse(
                301, {"location": "https://www.rodasi.com.do/"}, b""
            ),
            "https://www.rodasi.com.do/robots.txt": RawResponse(404, {}, b""),
            "https://www.rodasi.com.do/": html(
                (FIXTURES / "rodasi_home.html").read_bytes()
            ),
            "https://www.rodasi.com.do/nosotros": html(
                (FIXTURES / "rodasi_about.html").read_bytes()
            ),
            "https://www.rodasi.com.do/contacto": html(
                (FIXTURES / "rodasi_contact.html").read_bytes()
            ),
        }
        transport = SlowTransport(clock, routes)
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(), transport=transport, clock=clock
        )
        search = RecordingSearch([
            SearchResult(
                title="Unrelated Bearer secret-token-123",
                url="https://unrelated.example.com/?token=secret-token-123",
                snippet="Unrelated company secret-token-123 127.0.0.1 raw snippet text.",
            ),
            SearchResult(
                title="Rodasi Motors",
                url="https://rodasi-motors.example.com/",
                snippet="Rodasi Motors sells cars in Houston, United States.",
            ),
        ])
        service = CompanyResearchService(
            retriever=retriever, search_provider=search,
            ai_provider=RecordingAi(clock, rodasi_analysis()), clock=clock,
        )
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do", country="Dominican Republic",
                execution_profile="async_research",
            )
        )
        self.assertEqual(response.status, "verified")
        diagnostics = response.diagnostics
        self.assertEqual({stage.stage for stage in diagnostics.stages}, ALL_STAGES)
        codes = {event.code for event in diagnostics.events}
        for expected in (
            "dns_resolved", "addresses_validated", "tls_ok",
            "robots_unavailable", "redirect_301", "http_response",
            "html_parsed", "text_extracted", "evidence_built",
            "ai_analysis_completed", "execution_profile_async_research",
            "name_mismatch",
        ):
            self.assertIn(expected, codes)
        stages = {stage.stage: stage for stage in diagnostics.stages}
        self.assertEqual(stages["extraction"].retrieved_count, 3)
        self.assertGreaterEqual(stages["evidence_validation"].rejected_count, 1)
        dumped = json.dumps(diagnostics.model_dump())
        for forbidden in (
            "secret-token-123", "127.0.0.1", PUBLIC_IP, "rodasi.com.do",
            "distribuye repuestos", "Bearer", "token=",
        ):
            self.assertNotIn(forbidden, dumped)

    async def testFakeIpAndMixedDnsRejectedWithDiagnostics(self):
        clock = FakeClock()
        transport = SlowTransport(clock, {})
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(default=[PUBLIC_IP, "100.64.0.1"]),
            transport=transport, clock=clock,
        )
        result = await retriever.retrieve(
            website="https://rodasi.com.do", execution_profile="async_research",
            timeout_seconds=45.0,
        )
        self.assertEqual(result.pages, ())
        self.assertEqual(transport.calls, [])
        self.assertIn("non_public_address", result.failure_codes)
        events = {(event.stage, event.code) for event in result.diagnostics}
        self.assertIn(("dns", "dns_resolved"), events)
        self.assertIn(("ssrf_validation", "non_public_address"), events)
        dumped = json.dumps([event.__dict__ for event in result.diagnostics])
        self.assertNotIn("100.64.0.1", dumped)
        self.assertNotIn(PUBLIC_IP, dumped)

    async def testRobotsAndTlsDiagnosticsPreserved(self):
        clock = FakeClock()
        routes = {
            "https://rodasi.com.do/robots.txt": RawResponse(
                200, {"content-type": "text/plain"},
                b"User-agent: *\nDisallow: /\n",
            ),
        }
        transport = SlowTransport(clock, routes)
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(), transport=transport, clock=clock
        )
        result = await retriever.retrieve(website="https://rodasi.com.do")
        self.assertEqual(result.pages, ())
        self.assertIn("robots_disallowed", result.failure_codes)
        self.assertIn(
            ("robots", "robots_disallowed"),
            {(event.stage, event.code) for event in result.diagnostics},
        )
        self.assertEqual(
            [call[0] for call in transport.calls],
            ["https://rodasi.com.do/robots.txt"],
        )

        class TlsTransport(SlowTransport):
            async def fetch(self, url, pinned_ip, timeout, max_bytes):
                self.calls.append((url, pinned_ip, timeout, max_bytes))
                if url.endswith("/robots.txt"):
                    return RawResponse(404, {}, b"")
                raise RetrievalError("tls_failed")

        clock = FakeClock()
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(), transport=TlsTransport(clock, {}),
            clock=clock,
        )
        result = await retriever.retrieve(website="https://rodasi.com.do")
        self.assertEqual(result.pages, ())
        self.assertIn(
            ("tls", "tls_failed"),
            {(event.stage, event.code) for event in result.diagnostics},
        )


class ProviderFailureDiagnosticsTest(unittest.IsolatedAsyncioTestCase):
    async def testAiProviderFailureCarriesDiagnostics(self):
        clock = FakeClock()

        class FailingAi:
            async def generate_structured(self, **kwargs):
                raise RuntimeError("provider unavailable secret-token-123")

        service = CompanyResearchService(
            retriever=RecordingRetriever(clock, rodasi_retrieval()),
            search_provider=RecordingSearch(),
            ai_provider=FailingAi(),
            clock=clock,
        )
        with self.assertRaises(RuntimeError) as raised:
            await service.research_company(
                CompanyResearchRequest(
                    name="Rodasi SRL", website="https://rodasi.com.do",
                    domain="rodasi.com.do",
                    execution_profile="async_research",
                )
            )
        diagnostics = raised.exception.diagnostics
        self.assertEqual(diagnostics.execution_profile, "async_research")
        stages = {stage.stage: stage for stage in diagnostics.stages}
        self.assertEqual(set(stages), ALL_STAGES)
        self.assertEqual(stages["ai"].status, "failed")
        self.assertNotIn(
            "secret-token-123", json.dumps(diagnostics.model_dump())
        )

    def testEndpointErrorBodyHasTopLevelDiagnostics(self):
        import os
        from unittest.mock import patch

        from fastapi.testclient import TestClient

        from app.main import app
        from app.schemas import CompanyResearchDiagnostics

        error = RuntimeError("provider unavailable")
        error.diagnostics = CompanyResearchDiagnostics(
            execution_profile="async_research",
            evidence_budget_seconds=45.0,
            total_budget_seconds=90.0,
        )
        service = AsyncMock()
        service.research_company.side_effect = error
        client = TestClient(app, raise_server_exceptions=False)
        with patch.dict(os.environ, {"AI_SALES_AGENT_TOKEN": "test-token"}), patch(
            "app.main.CompanyResearchService"
        ) as service_class:
            service_class.return_value = service
            response = client.post(
                "/research-company",
                headers={"Authorization": "Bearer test-token"},
                json={
                    "name": "Rodasi SRL",
                    "execution_profile": "async_research",
                },
            )
        self.assertEqual(response.status_code, 500)
        body = response.json()
        self.assertEqual(body["detail"], "AI Sales agent request failed.")
        self.assertEqual(
            body["diagnostics"]["execution_profile"], "async_research"
        )
        self.assertEqual(body["diagnostics"]["total_budget_seconds"], 90.0)


if __name__ == "__main__":
    unittest.main()
