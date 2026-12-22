"""Async research profile, structured diagnostics and identity fallback.

All timing tests are deterministic: a fake clock is advanced by the
fakes, so >60s of simulated evidence+AI time runs instantly and the
budgets handed to each phase are asserted exactly.
"""

import asyncio
import json
import time
import unittest
from pathlib import Path
from unittest.mock import AsyncMock

from pydantic import ValidationError

from app.company_research_service import (
    ASYNC_EVIDENCE_PHASE_TIMEOUT_SECONDS,
    ASYNC_RESEARCH_TOTAL_TIMEOUT_SECONDS,
    EVIDENCE_PHASE_TIMEOUT_SECONDS,
    RESEARCH_TOTAL_TIMEOUT_SECONDS,
    CompanyResearchFailure,
    CompanyResearchService,
    _Evidence,
    _FailureDecision,
    _classify_failure_codes,
)
from app.company_research_validation import name_supported, phrase_supported
from app.official_website import (
    OfficialWebsiteRetriever,
    RawResponse,
    RetrievalError,
    RetrievalFailure,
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
        # Async AI timeout is transient, not genuine insufficient
        # evidence: it raises retryable (503) so the PHP job retry
        # activates, with evidence + diagnostics preserved.
        with self.assertRaises(CompanyResearchFailure) as raised:
            await service.research_company(
                CompanyResearchRequest(
                    name="Rodasi SRL", website="https://rodasi.com.do",
                    domain="rodasi.com.do", execution_profile="async_research",
                )
            )
        error = raised.exception
        self.assertTrue(error.retryable)
        self.assertEqual(error.failure_class, "transient")
        self.assertEqual(error.failure_code, "research_timeout")
        self.assertEqual(error.status_code, 503)
        self.assertIn("research_timeout", error.retrieval_failures)
        self.assertTrue(error.evidence)
        diagnostics = error.diagnostics
        self.assertTrue(diagnostics.retryable)
        self.assertEqual(diagnostics.failure_class, "transient")
        self.assertEqual(diagnostics.failure_code, "research_timeout")
        self.assertEqual(diagnostics.code, "research_timeout")
        stages = {stage.stage: stage for stage in diagnostics.stages}
        self.assertEqual(stages["ai"].status, "timeout")
        self.assertEqual(stages["budget"].status, "partial")
        self.assertAlmostEqual(diagnostics.elapsed_ms, 90000.0)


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


class RetryableVsGenuineTest(unittest.IsolatedAsyncioTestCase):
    """Genuine/permanent insufficient completes; transient async raises.

    The PHP worker completes a job on 200 INSUFFICIENT_EVIDENCE and
    retries only non-2xx 408/429/5xx (definitive on other 4xx), so
    these assertions pin the exact contract that activates retry.
    """

    def _request(self, profile="async_research"):
        return CompanyResearchRequest(
            name="Rodasi SRL", website="https://rodasi.com.do",
            domain="rodasi.com.do", execution_profile=profile,
        )

    def _service(self, clock, retrieval, search=None, ai=None):
        return CompanyResearchService(
            retriever=RecordingRetriever(clock, retrieval),
            search_provider=search or RecordingSearch(),
            ai_provider=ai or RecordingAi(clock, rodasi_analysis()),
            clock=clock,
        )

    @staticmethod
    def _empty_retrieval(*codes):
        return RetrievalResult(
            start_url="https://rodasi.com.do/",
            failures=tuple(
                RetrievalFailure(url="https://rodasi.com.do/", code=code)
                for code in codes
            ),
        )

    def testClassificationTable(self):
        cases = {
            "total_timeout": "transient",
            "evidence_budget_exhausted": "transient",
            "dns_resolution_failed": "transient",
            "connection_failed": "transient",
            "http_408": "transient",
            "http_429": "transient",
            "http_503": "transient",
            "robots_http_503": "transient",
            "robots_total_timeout": "transient",
            "non_public_address": "permanent",
            "robots_non_public_address": "permanent",
            "robots_disallowed": "permanent",
            "tls_failed": "permanent",
            "http_403": "permanent",
            "http_404": "permanent",
            "insufficient_page_text": "genuine_insufficient_evidence",
            "name_mismatch": "genuine_insufficient_evidence",
            "some_unknown_code": "genuine_insufficient_evidence",
        }
        for code, expected in cases.items():
            with self.subTest(code=code):
                decision = _classify_failure_codes([code])
                self.assertEqual(decision.failure_class, expected)
                self.assertEqual(decision.retryable, expected == "transient")
                self.assertEqual(
                    decision.raise_async, expected == "transient"
                )
        # A transient source wins over a permanent one: a later
        # attempt through that source may still succeed, and the
        # permanent check is re-run, never bypassed.
        mixed = _classify_failure_codes(["non_public_address", "http_503"])
        self.assertTrue(mixed.retryable)
        self.assertEqual(mixed.failure_code, "http_503")

    async def testAsyncGenuineInsufficientCompletes(self):
        clock = FakeClock()
        ai = RecordingAi(clock, rodasi_analysis())
        service = self._service(
            clock, self._empty_retrieval("insufficient_page_text"), ai=ai
        )
        response = await service.research_company(self._request())
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertFalse(response.retryable)
        self.assertEqual(
            response.failure_class, "genuine_insufficient_evidence"
        )
        self.assertEqual(response.failure_code, "insufficient_evidence")
        self.assertFalse(response.diagnostics.retryable)
        self.assertEqual(
            response.diagnostics.failure_class,
            "genuine_insufficient_evidence",
        )
        self.assertEqual(ai.calls, [])

    async def testAsyncPermanentSecurityAndRobotsComplete(self):
        for code in ("non_public_address", "robots_disallowed", "http_404"):
            with self.subTest(code=code):
                clock = FakeClock()
                service = self._service(
                    clock, self._empty_retrieval(code)
                )
                response = await service.research_company(self._request())
                self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
                self.assertFalse(response.retryable)
                self.assertEqual(response.failure_class, "permanent")
                self.assertEqual(response.failure_code, code)
                self.assertFalse(response.diagnostics.retryable)
                self.assertEqual(response.diagnostics.code, code)

    async def testAsyncTransientRetrievalRaisesSyncKeepsOutcome(self):
        class TimingOutRetriever:
            async def retrieve(self, website=None, domain=None,
                               timeout_seconds=None,
                               execution_profile="sync"):
                raise TimeoutError()

        for profile in ("async_research", "sync"):
            with self.subTest(profile=profile):
                clock = FakeClock()
                service = CompanyResearchService(
                    retriever=TimingOutRetriever(),
                    search_provider=RecordingSearch(),
                    ai_provider=RecordingAi(clock, rodasi_analysis()),
                    clock=clock,
                )
                if profile == "async_research":
                    with self.assertRaises(
                        CompanyResearchFailure
                    ) as raised:
                        await service.research_company(
                            self._request(profile)
                        )
                    error = raised.exception
                    self.assertTrue(error.retryable)
                    self.assertEqual(error.failure_class, "transient")
                    self.assertEqual(
                        error.failure_code, "official_retrieval_timeout"
                    )
                    self.assertEqual(error.status_code, 503)
                    codes = {
                        event.code for event in error.diagnostics.events
                    }
                    self.assertIn("evidence_budget_exhausted", codes)
                    self.assertTrue(error.diagnostics.retryable)
                else:
                    # Sync compatibility: same structured outcome,
                    # now explicitly marked transient/retryable.
                    response = await service.research_company(
                        self._request(profile)
                    )
                    self.assertEqual(
                        response.outcome, "INSUFFICIENT_EVIDENCE"
                    )
                    self.assertTrue(response.retryable)
                    self.assertEqual(response.failure_class, "transient")
                    self.assertEqual(
                        response.failure_code, "official_retrieval_timeout"
                    )
                    self.assertTrue(response.diagnostics.retryable)

    async def testAsyncTransientHttp503Raises(self):
        clock = FakeClock()
        service = self._service(clock, self._empty_retrieval("http_503"))
        with self.assertRaises(CompanyResearchFailure) as raised:
            await service.research_company(self._request())
        self.assertTrue(raised.exception.retryable)
        self.assertEqual(raised.exception.failure_code, "http_503")
        self.assertEqual(raised.exception.status_code, 503)

    async def testAsyncSearchTransientVsPermanentProvider(self):
        class FailingSearch:
            def __init__(self, message):
                self.message = message

            async def search_companies(self, query, limit,
                                       timeout_seconds=None):
                raise RuntimeError(self.message)

        clock = FakeClock()
        service = self._service(
            clock,
            self._empty_retrieval("insufficient_page_text"),
            search=FailingSearch(
                "Brave Search API returned HTTP 503."
            ),
        )
        with self.assertRaises(CompanyResearchFailure) as raised:
            await service.research_company(self._request())
        self.assertTrue(raised.exception.retryable)
        self.assertEqual(
            raised.exception.failure_code, "external_search_failed"
        )
        self.assertEqual(raised.exception.status_code, 503)

        clock = FakeClock()
        service = self._service(
            clock,
            self._empty_retrieval("insufficient_page_text"),
            search=FailingSearch(
                "Brave Search API returned HTTP 401."
            ),
        )
        with self.assertRaises(CompanyResearchFailure) as raised:
            await service.research_company(self._request())
        self.assertFalse(raised.exception.retryable)
        self.assertEqual(raised.exception.failure_class, "permanent")
        self.assertEqual(
            raised.exception.failure_code, "external_search_failed"
        )
        self.assertEqual(raised.exception.status_code, 422)

    async def testAsyncAiProviderTransientVsPermanent(self):
        class FailingAi:
            def __init__(self, message):
                self.message = message

            async def generate_structured(self, **kwargs):
                raise RuntimeError(self.message)

        for message, retryable, status, code in (
            ("OpenRouter returned HTTP 429.", True, 503,
             "ai_provider_failed"),
            ("OpenRouter returned HTTP 503.", True, 503,
             "ai_provider_failed"),
            ("OpenRouter returned HTTP 401.", False, 422,
             "provider_error"),
        ):
            with self.subTest(message=message):
                clock = FakeClock()
                service = self._service(
                    clock, rodasi_retrieval(), ai=FailingAi(message)
                )
                with self.assertRaises(
                    CompanyResearchFailure
                ) as raised:
                    await service.research_company(self._request())
                error = raised.exception
                self.assertEqual(error.retryable, retryable)
                self.assertEqual(error.status_code, status)
                self.assertEqual(error.failure_code, code)
                self.assertEqual(len(error.evidence), 3)
                self.assertEqual(
                    error.diagnostics.accepted_evidence_count, 3
                )

    async def testAsyncAiSdkStatusErrorClassified(self):
        # SDK status errors are not RuntimeErrors; they still carry
        # diagnostics and the permanent/transient classification.
        class SdkError(Exception):
            status_code = 401

        class FailingAi:
            async def generate_structured(self, **kwargs):
                raise SdkError("unauthorized")

        clock = FakeClock()
        service = self._service(
            clock, rodasi_retrieval(), ai=FailingAi()
        )
        with self.assertRaises(CompanyResearchFailure) as raised:
            await service.research_company(self._request())
        self.assertFalse(raised.exception.retryable)
        self.assertEqual(raised.exception.failure_code, "provider_error")
        self.assertEqual(raised.exception.status_code, 422)
        self.assertEqual(len(raised.exception.evidence), 3)

    async def testSyncAiTimeoutKeepsInsufficientOutcome(self):
        clock = FakeClock()

        class TimingOutAi:
            async def generate_structured(self, **kwargs):
                raise RuntimeError("OpenRouter request timed out.")

        service = self._service(
            clock, rodasi_retrieval(), ai=TimingOutAi()
        )
        response = await service.research_company(self._request("sync"))
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertTrue(response.retryable)
        self.assertEqual(response.failure_class, "transient")
        self.assertEqual(response.failure_code, "research_timeout")
        self.assertIn("research_timeout", response.retrieval_failures)
        self.assertTrue(response.evidence)

    async def testAsyncSufficientDespiteTransientSubpageVerifies(self):
        clock = FakeClock()
        retrieval = rodasi_retrieval()
        retrieval = RetrievalResult(
            start_url=retrieval.start_url,
            pages=retrieval.pages,
            failures=(
                RetrievalFailure(
                    url="https://rodasi.com.do/contacto", code="http_503"
                ),
            ),
            robots_status=retrieval.robots_status,
        )
        service = self._service(clock, retrieval)
        response = await service.research_company(self._request())
        self.assertEqual(response.status, "verified")
        self.assertFalse(response.retryable)
        self.assertIsNone(response.failure_class)
        self.assertIsNone(response.diagnostics.failure_class)

    async def testAsyncAnalysisRejectedIsGenuine(self):
        clock = FakeClock()
        analysis = CompanyResearchAnalysis(
            status="insufficient_evidence",
            outcome="INSUFFICIENT_EVIDENCE",
            summary=None,
            unknowns=["Verified activity could not be established."],
        )
        service = self._service(
            clock, rodasi_retrieval(),
            ai=RecordingAi(clock, analysis),
        )
        response = await service.research_company(self._request())
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertFalse(response.retryable)
        self.assertEqual(
            response.failure_class, "genuine_insufficient_evidence"
        )

    def testEndpointRetryableAndPermanentErrorBodies(self):
        import os
        from unittest.mock import patch

        from fastapi.testclient import TestClient

        from app.main import app
        from app.schemas import (
            CompanyResearchDiagnostics,
            CompanyResearchEvidence,
        )

        for retryable, status, failure_class, code in (
            (True, 503, "transient", "research_timeout"),
            (False, 422, "permanent", "provider_error"),
        ):
            with self.subTest(status=status):
                error = CompanyResearchFailure(
                    "controlled failure",
                    decision=_FailureDecision(
                        retryable=retryable,
                        failure_class=failure_class,
                        failure_code=code,
                        raise_async=True,
                    ),
                    diagnostics=CompanyResearchDiagnostics(
                        retryable=retryable,
                        failure_class=failure_class,
                        failure_code=code,
                        execution_profile="async_research",
                        evidence_budget_seconds=45.0,
                        total_budget_seconds=90.0,
                        retrieved_count=1,
                        accepted_evidence_count=1,
                    ),
                    status_code=status,
                    evidence=[
                        CompanyResearchEvidence(
                            index=0,
                            url="https://rodasi.com.do/",
                            source_type="official_website",
                            page_kind="homepage",
                            retrieved=True,
                            corroborated=True,
                        )
                    ],
                    retrieval_failures=[code],
                )
                service = AsyncMock()
                service.research_company.side_effect = error
                client = TestClient(app, raise_server_exceptions=False)
                with patch.dict(
                    os.environ, {"AI_SALES_AGENT_TOKEN": "test-token"}
                ), patch("app.main.CompanyResearchService") as cls:
                    cls.return_value = service
                    response = client.post(
                        "/research-company",
                        headers={"Authorization": "Bearer test-token"},
                        json={
                            "name": "Rodasi SRL",
                            "execution_profile": "async_research",
                        },
                    )
                self.assertEqual(response.status_code, status)
                body = response.json()
                self.assertEqual(body["retryable"], retryable)
                self.assertEqual(body["failure_class"], failure_class)
                self.assertEqual(body["failure_code"], code)
                self.assertEqual(body["code"], code)
                self.assertEqual(
                    body["diagnostics"]["failure_code"], code
                )
                self.assertEqual(
                    body["diagnostics"]["retryable"], retryable
                )
                self.assertEqual(len(body["evidence"]), 1)
                self.assertEqual(body["retrieval_failures"], [code])


class PartialEvidenceBudgetTest(unittest.IsolatedAsyncioTestCase):
    """Partial pages + diagnostics survive evidence-budget exhaustion."""

    async def testRetrieverReturnsPartialOnInternalBudgetExhaustion(self):
        clock = FakeClock()
        routes = {
            "https://rodasi.com.do/robots.txt": RawResponse(404, {}, b""),
            "https://rodasi.com.do/": html(
                (FIXTURES / "rodasi_home.html").read_bytes()
            ),
            "https://rodasi.com.do/nosotros": html(
                (FIXTURES / "rodasi_about.html").read_bytes()
            ),
        }
        # Homepage takes 4s of a 5s budget; the about page then runs
        # out of budget.  The homepage must still be returned.
        transport = SlowTransport(clock, routes, latency=4.0)
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(), transport=transport, clock=clock
        )
        result = await retriever.retrieve(
            website="https://rodasi.com.do",
            execution_profile="async_research",
            timeout_seconds=5.0,
        )
        self.assertEqual([page.page_kind for page in result.pages],
                         ["homepage"])
        self.assertIn("total_timeout", result.failure_codes)
        codes = {event.code for event in result.diagnostics}
        self.assertIn("text_extracted", codes)
        self.assertIn("total_timeout", codes)
        self.assertLessEqual(clock.now - 1000.0, 5.0)

    def _hanging_transport(self, homepage_body):
        class HangingTransport:
            def __init__(self):
                self.calls = []

            async def fetch(self, url, pinned_ip, timeout, max_bytes):
                self.calls.append(url)
                if url.endswith("/robots.txt"):
                    return RawResponse(404, {}, b"")
                if url == "https://rodasi.com.do/":
                    return html(homepage_body)
                # A page that never answers inside the budget; the
                # outer evidence deadline cancels retrieval here.
                await asyncio.sleep(10)
                raise AssertionError("unreachable")

        return HangingTransport()

    async def testPartialHomepageVerifiesAfterOuterDeadlineCancels(self):
        transport = self._hanging_transport(
            (FIXTURES / "rodasi_home.html").read_bytes()
        )
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(), transport=transport
        )
        clock = FakeClock()
        service = CompanyResearchService(
            retriever=retriever,
            search_provider=RecordingSearch(),
            ai_provider=RecordingAi(clock, rodasi_analysis()),
            # Small real budgets: evidence deadline cancels the
            # hanging about page; total budget is not extended.
            evidence_timeout_seconds=0.3,
            total_timeout_seconds=2.0,
        )
        started = time.monotonic()
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do", execution_profile="async_research",
            )
        )
        self.assertLess(time.monotonic() - started, 1.5)
        self.assertEqual(response.status, "verified")
        self.assertEqual(len(response.evidence), 1)
        self.assertEqual(response.evidence[0].page_kind, "homepage")
        self.assertIn(
            "official_retrieval_timeout", response.retrieval_failures
        )
        self.assertEqual(response.diagnostics.retrieved_count, 1)
        codes = {event.code for event in response.diagnostics.events}
        self.assertIn("text_extracted", codes)
        self.assertIn("evidence_budget_exhausted", codes)

    async def testPartialInsufficientPagePreservedOnRetryableRaise(self):
        body = (
            b"<html><head><title>Welcome</title></head><body>"
            b"<p>Welcome to our website. Please browse our pages "
            b"and services.</p></body></html>"
        )
        transport = self._hanging_transport(body)
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(), transport=transport
        )
        clock = FakeClock()
        service = CompanyResearchService(
            retriever=retriever,
            search_provider=RecordingSearch(),
            ai_provider=RecordingAi(clock, rodasi_analysis()),
            evidence_timeout_seconds=0.3,
            total_timeout_seconds=2.0,
        )
        started = time.monotonic()
        with self.assertRaises(CompanyResearchFailure) as raised:
            await service.research_company(
                CompanyResearchRequest(
                    name="Rodasi SRL", website="https://rodasi.com.do",
                    domain="rodasi.com.do",
                    execution_profile="async_research",
                )
            )
        self.assertLess(time.monotonic() - started, 1.5)
        error = raised.exception
        self.assertTrue(error.retryable)
        self.assertEqual(error.status_code, 503)
        # The already-retrieved homepage survives in the failure,
        # with its diagnostics, instead of being discarded with the
        # cancelled retrieval coroutine.
        self.assertEqual(len(error.evidence), 1)
        self.assertEqual(error.evidence[0].page_kind, "homepage")
        self.assertEqual(error.diagnostics.retrieved_count, 1)
        self.assertEqual(error.diagnostics.accepted_evidence_count, 1)
        codes = {event.code for event in error.diagnostics.events}
        self.assertIn("text_extracted", codes)
        self.assertIn("evidence_budget_exhausted", codes)
        self.assertIn("official_retrieval_timeout",
                      error.retrieval_failures)

    async def testPartialSnapshotCallbackSurvivesCancellation(self):
        transport = self._hanging_transport(
            (FIXTURES / "rodasi_home.html").read_bytes()
        )
        retriever = OfficialWebsiteRetriever(
            resolver=FakeResolver(), transport=transport
        )
        snapshots = []
        task = asyncio.create_task(
            retriever.retrieve(
                website="https://rodasi.com.do",
                execution_profile="async_research",
                timeout_seconds=45.0,
                partial_result_callback=snapshots.append,
            )
        )
        await asyncio.sleep(0.2)
        task.cancel()
        with self.assertRaises(asyncio.CancelledError):
            await task
        self.assertTrue(snapshots)
        last = snapshots[-1]
        self.assertEqual([page.page_kind for page in last.pages],
                         ["homepage"])
        self.assertIn(
            "text_extracted",
            {event.code for event in last.diagnostics},
        )



if __name__ == "__main__":
    unittest.main()
