"""PR21 review corrections: strict budgets, RFC 9309 robots, evidence
contract and SSRF/IPv6.  Deterministic: fake clocks advance explicitly
and slow fakes assert the timeout they were handed, so a budget that
multiplies across attempts/retries/redirects fails these tests.
"""

import asyncio
import os
import time
import unittest
from pathlib import Path
from unittest.mock import AsyncMock, MagicMock, patch

import httpx
from openai import APIStatusError

from app.company_research_service import (
    EVIDENCE_PHASE_TIMEOUT_SECONDS,
    RESEARCH_TOTAL_TIMEOUT_SECONDS,
    CompanyResearchService,
)
from app.official_website import (
    OfficialWebsiteRetriever,
    PinnedHttpTransport,
    RawResponse,
    RetrievalError,
    RetrievalLimits,
    RetrievalResult,
    RetrievedPage,
    close_writer_bounded,
    extract_html,
    is_public_ip,
)
from app.providers.base import AIStructuredResult
from app.providers.openrouter_provider import OpenRouterProvider
from app.schemas import (
    CompanyResearchAnalysis,
    CompanyResearchClaim,
    CompanyResearchRequest,
)
from app.search.base import SearchResult
from app.search.brave_search_provider import BraveSearchProvider

FIXTURES = Path(__file__).parent / "fixtures" / "research"
PUBLIC_IP = "93.184.216.34"
PUBLIC_IP_2 = "93.184.216.35"
PUBLIC_IP_3 = "93.184.216.36"
PUBLIC_V6 = "2606:4700:4700::1111"


def fixture(name):
    return (FIXTURES / name).read_bytes()


def html(body, status=200):
    return RawResponse(status, {"content-type": "text/html; charset=utf-8"}, body)


def rodasi_routes(robots):
    return {
        "https://rodasi.com.do/robots.txt": robots,
        "https://rodasi.com.do/": html(fixture("rodasi_home.html")),
        "https://rodasi.com.do/nosotros": html(fixture("rodasi_about.html")),
        "https://rodasi.com.do/contacto": html(fixture("rodasi_contact.html")),
    }


class FakeClock:
    def __init__(self):
        self.now = 1000.0

    def __call__(self):
        return self.now

    def advance(self, seconds):
        self.now += seconds


class FakeResolver:
    def __init__(self, mapping=None, default=None):
        self.mapping = mapping or {}
        self.default = default or [PUBLIC_IP]
        self.calls = []

    async def resolve(self, host, port):
        self.calls.append(host)
        value = self.mapping.get(host, self.default)
        if isinstance(value, BaseException):
            raise value
        return list(value)


class FakeTransport:
    def __init__(self, routes):
        self.routes = routes
        self.calls = []

    async def fetch(self, url, pinned_ip, timeout, max_bytes):
        self.calls.append((url, pinned_ip, timeout, max_bytes))
        route = self.routes.get(url)
        if route is None:
            return RawResponse(404, {"content-type": "text/html"}, b"not found")
        if callable(route):
            return await route(url, pinned_ip, timeout, max_bytes)
        return route

    @property
    def urls(self):
        return [call[0] for call in self.calls]


def make_retriever(routes, resolver=None, limits=None, clock=None):
    transport = FakeTransport(routes)
    retriever = OfficialWebsiteRetriever(
        resolver=resolver or FakeResolver(),
        transport=transport,
        limits=limits or RetrievalLimits(),
        clock=clock or time.monotonic,
    )
    return retriever, transport


# ----------------------------------------------------------------------
# 1. Strict budgets
# ----------------------------------------------------------------------

class RetrievalBudgetTest(unittest.IsolatedAsyncioTestCase):
    async def testTimeoutRecalculatedBeforeEveryIpAttempt(self):
        clock = FakeClock()

        async def slow_fail(url, pinned_ip, timeout, max_bytes):
            clock.advance(timeout)  # the attempt consumes its whole timeout
            raise RetrievalError("connection_failed")

        routes = rodasi_routes(RawResponse(404, {}, b""))
        routes["https://rodasi.com.do/"] = slow_fail
        resolver = FakeResolver(default=[PUBLIC_IP, PUBLIC_IP_2, PUBLIC_IP_3])
        retriever, transport = make_retriever(
            routes,
            resolver=resolver,
            limits=RetrievalLimits(
                total_timeout_seconds=7.0, request_timeout_seconds=4.0
            ),
            clock=clock,
        )
        result = await retriever.retrieve(website="https://rodasi.com.do")
        page_timeouts = [
            call[2] for call in transport.calls if call[0].endswith("rodasi.com.do/")
        ]
        # 7s global: first attempt 4s, second only the 3s remaining,
        # third never starts.  A fresh 4s per IP would give [4, 4, 4].
        self.assertEqual(page_timeouts, [4.0, 3.0])
        self.assertEqual(clock.now - 1000.0, 7.0)
        self.assertIn("total_timeout", result.failure_codes)
        self.assertEqual(result.pages, ())

    async def testTimeoutRecalculatedBeforeEveryRedirectHop(self):
        clock = FakeClock()

        async def redirect_slowly(url, pinned_ip, timeout, max_bytes):
            clock.advance(timeout)
            return RawResponse(302, {"location": "/inicio"}, b"")

        routes = rodasi_routes(RawResponse(404, {}, b""))
        routes["https://rodasi.com.do/"] = redirect_slowly
        routes["https://rodasi.com.do/inicio"] = html(fixture("rodasi_home.html"))
        retriever, transport = make_retriever(
            routes,
            limits=RetrievalLimits(
                total_timeout_seconds=6.0, request_timeout_seconds=4.0
            ),
            clock=clock,
        )
        await retriever.retrieve(website="https://rodasi.com.do")
        hop_timeouts = [
            call[2]
            for call in transport.calls
            if "robots" not in call[0]
        ]
        self.assertEqual(hop_timeouts[:2], [4.0, 2.0])

    async def testCallerBudgetCanOnlyShrinkRetrieval(self):
        clock = FakeClock()

        async def slow_fail(url, pinned_ip, timeout, max_bytes):
            clock.advance(timeout)
            raise RetrievalError("connection_failed")

        routes = rodasi_routes(RawResponse(404, {}, b""))
        routes["https://rodasi.com.do/"] = slow_fail
        retriever, transport = make_retriever(routes, clock=clock)
        result = await retriever.retrieve(
            website="https://rodasi.com.do", timeout_seconds=2.0
        )
        page_timeouts = [
            call[2] for call in transport.calls if call[0].endswith("rodasi.com.do/")
        ]
        self.assertEqual(page_timeouts, [2.0])
        self.assertIn("total_timeout", result.failure_codes)

    async def testWaitClosedBoundedByRemainingDeadline(self):
        writer = MagicMock()
        writer.transport = MagicMock()

        async def never_closes():
            await asyncio.sleep(5)

        writer.wait_closed = never_closes
        started = time.monotonic()
        await close_writer_bounded(writer, started + 0.05)
        self.assertLess(time.monotonic() - started, 1.0)
        writer.close.assert_called_once()
        writer.transport.abort.assert_called_once()

        # No time remaining: abort immediately, never await wait_closed.
        writer2 = MagicMock()
        writer2.transport = MagicMock()
        writer2.wait_closed = AsyncMock()
        await close_writer_bounded(writer2, time.monotonic() - 1)
        writer2.wait_closed.assert_not_awaited()
        writer2.transport.abort.assert_called_once()

    async def testPinnedTransportShutdownCannotStretchTimeout(self):
        reader = asyncio.StreamReader()
        body = b"<html><body>hello</body></html>"
        reader.feed_data(
            b"HTTP/1.1 200 OK\r\nContent-Type: text/html\r\n"
            + f"Content-Length: {len(body)}\r\n\r\n".encode()
            + body
        )
        reader.feed_eof()
        writer = MagicMock()
        writer.transport = MagicMock()
        writer.drain = AsyncMock()

        async def never_closes():
            await asyncio.sleep(5)

        writer.wait_closed = never_closes
        transport = PinnedHttpTransport()
        started = time.monotonic()
        with patch.object(
            asyncio, "open_connection", new=AsyncMock(return_value=(reader, writer))
        ):
            response = await transport.fetch(
                "https://rodasi.com.do/", PUBLIC_IP, 0.2, 1024
            )
        self.assertEqual(response.status, 200)
        self.assertLess(time.monotonic() - started, 1.0)
        writer.transport.abort.assert_called_once()


class ProviderBudgetTest(unittest.IsolatedAsyncioTestCase):
    async def testBraveRetriesDrawOnOneDeadline(self):
        clock = FakeClock()
        client_timeouts = []
        attempts = []

        async def get(url, headers, params):
            attempts.append(url)
            clock.advance(7.0)
            return MagicMock(status_code=503)

        client = MagicMock()
        client.get = get
        ctx = AsyncMock()
        ctx.__aenter__.return_value = client
        ctx.__aexit__.return_value = None

        def make_client(timeout):
            client_timeouts.append(timeout)
            return ctx

        async def fake_sleep(seconds):
            clock.advance(seconds)

        with patch.dict(os.environ, {"BRAVE_SEARCH_API_KEY": "test-key"}):
            provider = BraveSearchProvider(clock=clock)
        with patch(
            "app.search.brave_search_provider.httpx.AsyncClient",
            side_effect=make_client,
        ), patch(
            "app.search.brave_search_provider.asyncio.sleep", new=fake_sleep
        ):
            with self.assertRaisesRegex(RuntimeError, "HTTP 503"):
                await provider.search_companies(
                    query="rodasi", limit=5, timeout_seconds=12.0
                )
        # Attempt 1 capped at 8s, consumed 7s + 0.5s backoff, so the
        # retry gets only the 4.5s remaining of the 12s budget.
        self.assertEqual(client_timeouts, [8.0, 4.5])
        self.assertEqual(len(attempts), 2)

    async def testBraveDoesNotRetryPastDeadline(self):
        clock = FakeClock()
        attempts = []

        async def get(url, headers, params):
            attempts.append(url)
            clock.advance(11.8)
            return MagicMock(status_code=503)

        client = MagicMock()
        client.get = get
        ctx = AsyncMock()
        ctx.__aenter__.return_value = client
        ctx.__aexit__.return_value = None

        async def fake_sleep(seconds):
            clock.advance(seconds)

        with patch.dict(os.environ, {"BRAVE_SEARCH_API_KEY": "test-key"}):
            provider = BraveSearchProvider(clock=clock)
        with patch(
            "app.search.brave_search_provider.httpx.AsyncClient",
            return_value=ctx,
        ), patch(
            "app.search.brave_search_provider.asyncio.sleep", new=fake_sleep
        ):
            with self.assertRaisesRegex(RuntimeError, "timed out"):
                await provider.search_companies(
                    query="rodasi", limit=5, timeout_seconds=12.0
                )
        self.assertEqual(len(attempts), 1)

    async def testOpenRouterRetriesDrawOnOneDeadline(self):
        clock = FakeClock()
        timeouts = []
        request = httpx.Request("POST", "https://openrouter.ai/api/v1/chat/completions")
        error = APIStatusError(
            "body", response=httpx.Response(503, request=request), body=None
        )
        calls = []

        async def create(timeout=None, **kwargs):
            timeouts.append(timeout)
            calls.append(kwargs)
            if len(calls) == 1:
                clock.advance(10.0)
                raise error
            return {"ok": True}

        provider = OpenRouterProvider.__new__(OpenRouterProvider)
        provider.model = "test"
        provider._clock = clock
        provider.client = MagicMock()
        provider.client.chat.completions.create = create

        async def fake_sleep(seconds):
            clock.advance(seconds)

        with patch(
            "app.providers.openrouter_provider.asyncio.sleep", new=fake_sleep
        ):
            result = await provider._create_completion(
                max_attempts=2, timeout_seconds=16.0, model="test", messages=[]
            )
        self.assertEqual(result, {"ok": True})
        # 16s budget: first attempt gets 16, consumes 10 + 0.5 backoff,
        # retry gets only the 5.5s remaining.
        self.assertEqual(timeouts, [16.0, 5.5])


# ----------------------------------------------------------------------
# 2. Robots RFC 9309
# ----------------------------------------------------------------------

class RobotsTest(unittest.IsolatedAsyncioTestCase):
    async def testMissing4xxRobotsAllowsCrawling(self):
        for status in (400, 401, 403, 404, 410):
            retriever, transport = make_retriever(
                rodasi_routes(RawResponse(status, {}, b"no robots"))
            )
            result = await retriever.retrieve(website="https://rodasi.com.do")
            self.assertEqual(result.robots_status, "unavailable", status)
            self.assertEqual(len(result.pages), 3, status)

    async def test429And5xxRobotsDisallowEverything(self):
        for status in (429, 500, 502, 503):
            retriever, transport = make_retriever(
                rodasi_routes(RawResponse(status, {}, b"error"))
            )
            result = await retriever.retrieve(website="https://rodasi.com.do")
            self.assertEqual(result.robots_status, "unreachable", status)
            self.assertEqual(result.pages, (), status)
            self.assertEqual(
                transport.urls, ["https://rodasi.com.do/robots.txt"], status
            )
            self.assertIn(f"robots_http_{status}", result.failure_codes)

    async def testUnreachableRobotsDisallowsEverything(self):
        async def connection_failed(url, pinned_ip, timeout, max_bytes):
            raise RetrievalError("connection_failed")

        retriever, transport = make_retriever(
            rodasi_routes(connection_failed)
        )
        result = await retriever.retrieve(website="https://rodasi.com.do")
        self.assertEqual(result.robots_status, "unreachable")
        self.assertEqual(result.pages, ())
        self.assertEqual(transport.urls, ["https://rodasi.com.do/robots.txt"])

        # DNS failure for the robots host is likewise unreachable.
        retriever, transport = make_retriever(
            rodasi_routes(RawResponse(404, {}, b"")),
            resolver=FakeResolver(default=OSError("dns down")),
        )
        result = await retriever.retrieve(website="https://rodasi.com.do")
        self.assertEqual(result.robots_status, "unreachable")
        self.assertEqual(result.pages, ())
        self.assertEqual(transport.calls, [])

    async def testRobotsRedirectChainOfFiveFollowed(self):
        routes = rodasi_routes(
            RawResponse(301, {"location": "/r1"}, b"")
        )
        for index in range(1, 5):
            routes[f"https://rodasi.com.do/r{index}"] = RawResponse(
                301, {"location": f"/r{index + 1}"}, b""
            )
        routes["https://rodasi.com.do/r5"] = RawResponse(
            200, {"content-type": "text/plain"},
            b"User-agent: *\nDisallow: /nosotros\n",
        )
        retriever, transport = make_retriever(routes)
        result = await retriever.retrieve(website="https://rodasi.com.do")
        self.assertEqual(result.robots_status, "allowed")
        self.assertNotIn("https://rodasi.com.do/nosotros", transport.urls)
        self.assertIn("contact", [page.page_kind for page in result.pages])

    async def testRobotsRedirectChainBeyondFiveIsUnreachable(self):
        routes = rodasi_routes(RawResponse(301, {"location": "/r1"}, b""))
        for index in range(1, 7):
            routes[f"https://rodasi.com.do/r{index}"] = RawResponse(
                301, {"location": f"/r{index + 1}"}, b""
            )
        retriever, transport = make_retriever(routes)
        result = await retriever.retrieve(website="https://rodasi.com.do")
        self.assertEqual(result.robots_status, "unreachable")
        self.assertEqual(result.pages, ())
        self.assertNotIn("https://rodasi.com.do/", transport.urls)

    async def testRobotsRedirectToForeignHostNotFollowed(self):
        routes = rodasi_routes(
            RawResponse(301, {"location": "https://evil.example.net/robots.txt"}, b"")
        )
        retriever, transport = make_retriever(routes)
        result = await retriever.retrieve(website="https://rodasi.com.do")
        self.assertEqual(result.robots_status, "unreachable")
        self.assertEqual(result.pages, ())
        self.assertTrue(all("evil" not in url for url in transport.urls))

    async def testRedirectDestinationRobotsCheckedBeforeFetch(self):
        # Homepage redirects to the www variant, whose robots disallows /.
        routes = rodasi_routes(RawResponse(404, {}, b""))
        routes["https://rodasi.com.do/"] = RawResponse(
            301, {"location": "https://www.rodasi.com.do/"}, b""
        )
        routes["https://www.rodasi.com.do/robots.txt"] = RawResponse(
            200, {"content-type": "text/plain"},
            b"User-agent: *\nDisallow: /\n",
        )
        routes["https://www.rodasi.com.do/"] = html(fixture("rodasi_home.html"))
        retriever, transport = make_retriever(routes)
        result = await retriever.retrieve(website="https://rodasi.com.do")
        self.assertEqual(result.pages, ())
        self.assertIn("https://www.rodasi.com.do/robots.txt", transport.urls)
        self.assertNotIn("https://www.rodasi.com.do/", transport.urls)
        self.assertIn("robots_disallowed", result.failure_codes)

    async def testWwwRobotsRulesApplyToWwwPages(self):
        routes = rodasi_routes(RawResponse(404, {}, b""))
        routes["https://rodasi.com.do/"] = RawResponse(
            301, {"location": "https://www.rodasi.com.do/"}, b""
        )
        routes["https://www.rodasi.com.do/robots.txt"] = RawResponse(
            200, {"content-type": "text/plain"},
            b"User-agent: *\nDisallow: /nosotros\n",
        )
        routes["https://www.rodasi.com.do/"] = html(fixture("rodasi_home.html"))
        routes["https://www.rodasi.com.do/nosotros"] = html(
            fixture("rodasi_about.html")
        )
        routes["https://www.rodasi.com.do/contacto"] = html(
            fixture("rodasi_contact.html")
        )
        retriever, transport = make_retriever(routes)
        result = await retriever.retrieve(website="https://rodasi.com.do")
        self.assertNotIn("https://www.rodasi.com.do/nosotros", transport.urls)
        self.assertIn("contact", [page.page_kind for page in result.pages])
        # Robots fetched once per origin, not once per page.
        self.assertEqual(
            transport.urls.count("https://www.rodasi.com.do/robots.txt"), 1
        )

    async def testRedirectToDisallowedPathNotFetched(self):
        routes = rodasi_routes(
            RawResponse(
                200, {"content-type": "text/plain"},
                b"User-agent: *\nDisallow: /private\n",
            )
        )
        routes["https://rodasi.com.do/"] = RawResponse(
            302, {"location": "/private"}, b""
        )
        routes["https://rodasi.com.do/private"] = html(
            fixture("rodasi_home.html")
        )
        retriever, transport = make_retriever(routes)
        result = await retriever.retrieve(website="https://rodasi.com.do")
        self.assertEqual(result.pages, ())
        self.assertNotIn("https://rodasi.com.do/private", transport.urls)
        self.assertIn("robots_disallowed", result.failure_codes)


# ----------------------------------------------------------------------
# 5. SSRF / IPv6
# ----------------------------------------------------------------------

class SsrfIpv6Test(unittest.IsolatedAsyncioTestCase):
    def testPublicIpv6AllowedPrivateFormsRejected(self):
        self.assertTrue(is_public_ip(PUBLIC_V6))
        self.assertTrue(is_public_ip("2800:280:2c0::1"))
        for value in (
            "fd00::1", "fc00::1",  # ULA
            "fe80::1", "fe80::1%eth0",  # link-local (+ zone)
            "::1", "::", "ff02::1",  # loopback/unspecified/multicast
            "2001:db8::1",  # documentation
            "::ffff:127.0.0.1", "::ffff:8.8.8.8",  # mapped, any embedded
            "2002:7f00:1::1",  # 6to4 embedding 127.0.0.1
            "2001:0:4136:e378:8000:63bf:3fff:fdd2",  # Teredo
            f"{PUBLIC_V6}%eth0",
        ):
            self.assertFalse(is_public_ip(value), value)

    async def testMixedDnsAnswersPoisonWholeResult(self):
        for addresses in (
            [PUBLIC_IP, "fd00::1"],
            [PUBLIC_V6, "10.0.0.5"],
            [PUBLIC_V6, "::ffff:127.0.0.1"],
            [PUBLIC_IP, PUBLIC_V6, "fe80::1"],
        ):
            retriever, transport = make_retriever(
                rodasi_routes(RawResponse(404, {}, b"")),
                resolver=FakeResolver(default=addresses),
            )
            result = await retriever.retrieve(website="https://rodasi.com.do")
            self.assertEqual(result.pages, (), addresses)
            self.assertEqual(transport.calls, [], addresses)
            self.assertIn("non_public_address", result.failure_codes)

    async def testPublicIpv6PinnedConnection(self):
        retriever, transport = make_retriever(
            rodasi_routes(RawResponse(404, {}, b"")),
            resolver=FakeResolver(default=[PUBLIC_V6]),
        )
        result = await retriever.retrieve(website="https://rodasi.com.do")
        self.assertEqual(len(result.pages), 3)
        self.assertTrue(all(call[1] == PUBLIC_V6 for call in transport.calls))

    async def testRedirectToPrivateIpv6LiteralRejected(self):
        for location in (
            "https://[::1]/admin",
            "https://[fd00::1]/admin",
            "https://[fe80::1]/admin",
            "https://[::ffff:127.0.0.1]/admin",
        ):
            routes = rodasi_routes(RawResponse(404, {}, b""))
            routes["https://rodasi.com.do/"] = RawResponse(
                302, {"location": location}, b""
            )
            retriever, transport = make_retriever(routes)
            result = await retriever.retrieve(website="https://rodasi.com.do")
            self.assertEqual(result.pages, (), location)
            self.assertTrue(
                all("rodasi.com.do" in url for url in transport.urls), location
            )

    async def testWwwVariantResolvingPrivateIsNotFetched(self):
        routes = rodasi_routes(RawResponse(404, {}, b""))
        routes["https://rodasi.com.do/"] = RawResponse(
            301, {"location": "https://www.rodasi.com.do/"}, b""
        )
        resolver = FakeResolver(
            mapping={"www.rodasi.com.do": ["fd00::1"]}, default=[PUBLIC_IP]
        )
        retriever, transport = make_retriever(routes, resolver=resolver)
        result = await retriever.retrieve(website="https://rodasi.com.do")
        self.assertEqual(result.pages, ())
        self.assertTrue(
            all(call[1] == PUBLIC_IP for call in transport.calls)
        )


# ----------------------------------------------------------------------
# 1 + 3. Research global budget and evidence contract
# ----------------------------------------------------------------------

def page(url, fixture_name, kind="homepage"):
    body = fixture(fixture_name)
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
            page("https://rodasi.com.do/", "rodasi_home.html"),
            page("https://rodasi.com.do/nosotros", "rodasi_about.html", "about"),
            page("https://rodasi.com.do/contacto", "rodasi_contact.html", "contact"),
        ),
        robots_status="unavailable",
    )


def rodasi_analysis():
    return CompanyResearchAnalysis(
        status="verified",
        outcome="VERIFIED",
        summary=(
            "Rodasi SRL distributes auto parts in Santo Domingo, "
            "Dominican Republic. It supplies workshops and auto parts "
            "stores with inventory for vehicles."
        ),
        description="Rodasi SRL distributes auto parts in Santo Domingo, Dominican Republic.",
        verified_name="Rodasi SRL",
        verified_country="Dominican Republic",
        verified_country_code="DO",
        verified_city="Santo Domingo",
        verified_activity="auto parts distribution",
        industry="Auto parts",
        language="es",
        claims=[
            CompanyResearchClaim(
                field="verified_name",
                text="Rodasi SRL distributes auto parts in Santo Domingo, Dominican Republic.",
                status="verified",
                source_indexes=[0],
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


class ResearchBudgetContractTest(unittest.IsolatedAsyncioTestCase):
    def testBudgetNumbersAreCoherentWithPhpClient(self):
        self.assertEqual(RESEARCH_TOTAL_TIMEOUT_SECONDS, 28.0)
        self.assertEqual(EVIDENCE_PHASE_TIMEOUT_SECONDS, 12.0)
        self.assertLess(RESEARCH_TOTAL_TIMEOUT_SECONDS, 30.0)  # PHP client

    async def testEvidenceAndAiShareOneGlobalDeadline(self):
        clock = FakeClock()
        seen = {}

        class Retriever:
            async def retrieve(self, website=None, domain=None, timeout_seconds=None):
                seen["retrieval_timeout"] = timeout_seconds
                clock.advance(11.0)  # evidence phase consumes 11s
                return rodasi_retrieval()

        class Search:
            async def search_companies(self, query, limit, timeout_seconds=None):
                seen["search_timeout"] = timeout_seconds
                return []

        class Ai:
            async def generate_structured(
                self, instructions, user_input, response_model, timeout_seconds=None
            ):
                seen["ai_timeout"] = timeout_seconds
                return AIStructuredResult(data=rodasi_analysis(), model="test")

        service = CompanyResearchService(
            retriever=Retriever(), search_provider=Search(), ai_provider=Ai(),
            clock=clock,
        )
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do",
            )
        )
        self.assertEqual(response.status, "verified")
        self.assertEqual(seen["retrieval_timeout"], 12.0)
        self.assertEqual(seen["search_timeout"], 12.0)
        # AI gets the remainder of the 28s global budget: 28 - 11 = 17.
        self.assertAlmostEqual(seen["ai_timeout"], 17.0, places=6)

    async def testSlowAiTimesOutInsideGlobalBudget(self):
        class Retriever:
            async def retrieve(self, website=None, domain=None, timeout_seconds=None):
                return rodasi_retrieval()

        class Search:
            async def search_companies(self, query, limit, timeout_seconds=None):
                return []

        class Ai:
            async def generate_structured(self, **kwargs):
                await asyncio.sleep(2)  # ignores its timeout entirely
                raise AssertionError("unreachable")

        service = CompanyResearchService(
            retriever=Retriever(), search_provider=Search(), ai_provider=Ai(),
            total_timeout_seconds=0.3, evidence_timeout_seconds=0.1,
        )
        started = time.monotonic()
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do",
            )
        )
        self.assertLess(time.monotonic() - started, 1.0)
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertIsNone(response.summary)
        self.assertIn("research_timeout", response.retrieval_failures)
        # Evidence and identity structure survive the timeout.
        self.assertTrue(response.evidence)
        self.assertTrue(response.identity_fields)

    async def testSlowEvidencePhaseIsParallelAndBounded(self):
        class Retriever:
            async def retrieve(self, website=None, domain=None, timeout_seconds=None):
                await asyncio.sleep(2)
                return rodasi_retrieval()

        class Search:
            async def search_companies(self, query, limit, timeout_seconds=None):
                await asyncio.sleep(2)
                return []

        ai = AsyncMock()
        service = CompanyResearchService(
            retriever=Retriever(), search_provider=Search(), ai_provider=ai,
            total_timeout_seconds=0.3, evidence_timeout_seconds=0.1,
        )
        started = time.monotonic()
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do",
            )
        )
        elapsed = time.monotonic() - started
        # Parallel: ~0.1s evidence budget, not 0.1 + 0.1 sequential.
        self.assertLess(elapsed, 0.25)
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertIn("official_retrieval_timeout", response.retrieval_failures)
        self.assertIn("external_search_timeout", response.retrieval_failures)
        ai.generate_structured.assert_not_awaited()

    async def _rodasi_response(self, request=None, analysis=None, search=None):
        class Retriever:
            async def retrieve(self, website=None, domain=None, timeout_seconds=None):
                return rodasi_retrieval()

        search_provider = AsyncMock()
        search_provider.search_companies.return_value = search or []
        ai = AsyncMock()
        ai.generate_structured.return_value = AIStructuredResult(
            data=analysis or rodasi_analysis(), model="test-model"
        )
        service = CompanyResearchService(
            retriever=Retriever(), search_provider=search_provider, ai_provider=ai
        )
        return await service.research_company(
            request
            or CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do", country="Dominican Republic",
            )
        )

    async def testVerifiedContractIdentityClaimsEvidence(self):
        response = await self._rodasi_response()
        self.assertEqual(response.status, "verified")
        self.assertEqual(response.business_activity, response.verified_activity)
        self.assertEqual(response.identity_source, "VERIFIED")

        identity = {field.field: field for field in response.identity_fields}
        self.assertEqual(
            set(identity),
            {
                "verified_name", "verified_country", "verified_country_code",
                "verified_city", "verified_activity", "industry", "language",
            },
        )
        name = identity["verified_name"]
        self.assertEqual((name.status, name.strength), ("verified", "official"))
        self.assertEqual(name.value, "Rodasi SRL")
        self.assertIn("https://rodasi.com.do/", name.source_urls)
        self.assertEqual(identity["verified_country"].status, "verified")
        self.assertEqual(identity["verified_country_code"].value, "DO")
        self.assertEqual(identity["verified_city"].status, "verified")
        self.assertEqual(identity["verified_activity"].strength, "official")
        # Detected language is inferred, not verified.
        self.assertEqual(identity["language"].status, "inferred")
        self.assertEqual(identity["language"].value, "es")

        by_index = {item.index: item for item in response.evidence}
        for claim in response.claims:
            self.assertTrue(claim.field)
            # Claim-to-source mapping preserved in indexes and URLs.
            self.assertEqual(
                claim.source_urls,
                [by_index[index].url for index in claim.source_indexes],
            )
            self.assertEqual(
                claim.source_url, claim.source_urls[0] if claim.source_urls else None
            )
            if claim.status == "unknown":
                self.assertEqual(claim.strength, "none")
                self.assertEqual(claim.source_indexes, [])
        verified_claims = [c for c in response.claims if c.status == "verified"]
        self.assertTrue(verified_claims)
        self.assertEqual(verified_claims[0].field, "verified_name")
        self.assertEqual(verified_claims[0].strength, "official")

        for item in response.evidence:
            dumped = item.model_dump()
            for key in (
                "index", "url", "source_url", "domain", "source_type",
                "page_kind", "retrieved", "corroborated", "title", "strength",
            ):
                self.assertIn(key, dumped)
            self.assertEqual(item.source_url, item.url)
        official = response.evidence[0]
        self.assertEqual(official.domain, "rodasi.com.do")
        self.assertEqual(official.strength, "official")
        self.assertTrue(official.retrieved)
        self.assertTrue(official.corroborated)
        self.assertEqual(official.page_kind, "homepage")

    async def testManualIdentityFieldIsDistinguishable(self):
        response = await self._rodasi_response(
            request=CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do",
                verified_name="Rodasi SRL (manual)",
                manually_verified_fields=["verified_name"],
            )
        )
        identity = {field.field: field for field in response.identity_fields}
        self.assertEqual(identity["verified_name"].status, "verified")
        self.assertEqual(identity["verified_name"].strength, "manual")
        self.assertEqual(identity["verified_name"].value, "Rodasi SRL (manual)")
        self.assertEqual(response.identity_source, "MANUAL")

    async def testExternalOnlyIdentityStrengthIsExternal(self):
        retrieval = RetrievalResult(
            start_url="https://rodasi.com.do/", pages=(),
            robots_status="unreachable",
        )

        class Retriever:
            async def retrieve(self, website=None, domain=None, timeout_seconds=None):
                return retrieval

        search = AsyncMock()
        search.search_companies.return_value = [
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
        ai = AsyncMock()
        ai.generate_structured.return_value = AIStructuredResult(
            data=rodasi_analysis(), model="test-model"
        )
        service = CompanyResearchService(
            retriever=Retriever(), search_provider=search, ai_provider=ai
        )
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL", website="https://rodasi.com.do",
                domain="rodasi.com.do", country="Dominican Republic",
            )
        )
        self.assertEqual(response.status, "verified")
        identity = {field.field: field for field in response.identity_fields}
        self.assertEqual(identity["verified_name"].status, "verified")
        self.assertEqual(identity["verified_name"].strength, "external")
        self.assertTrue(
            all(item.strength == "external" for item in response.evidence)
        )
        verified_claims = [c for c in response.claims if c.status == "verified"]
        self.assertTrue(verified_claims)
        self.assertTrue(all(c.strength == "external" for c in verified_claims))

    async def testInsufficientResponseIsStillStructured(self):
        class Retriever:
            async def retrieve(self, website=None, domain=None, timeout_seconds=None):
                return RetrievalResult(start_url=None)

        search = AsyncMock()
        search.search_companies.return_value = []
        ai = AsyncMock()
        service = CompanyResearchService(
            retriever=Retriever(), search_provider=search, ai_provider=ai
        )
        response = await service.research_company(
            CompanyResearchRequest(
                name="Rodasi SRL",
                verified_name="Rodasi SRL",
                manually_verified_fields=["verified_name"],
            )
        )
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertIsNone(response.summary)
        self.assertEqual(response.sources, [])
        identity = {field.field: field for field in response.identity_fields}
        self.assertEqual(len(identity), 7)
        self.assertEqual(
            (identity["verified_name"].status, identity["verified_name"].strength),
            ("verified", "manual"),
        )
        for field_name in ("verified_country", "verified_city", "verified_activity"):
            field = identity[field_name]
            self.assertEqual((field.status, field.strength), ("unknown", "none"))
            self.assertIsNone(field.value)
            self.assertEqual(field.source_indexes, [])
            self.assertEqual(field.source_urls, [])
        unknown_claims = [c for c in response.claims if c.status == "unknown"]
        self.assertTrue(unknown_claims)
        self.assertTrue(all(c.field for c in response.claims))
        self.assertIn(
            "verified_name",
            [c.field for c in response.claims if c.strength == "manual"],
        )
        ai.generate_structured.assert_not_awaited()


if __name__ == "__main__":
    unittest.main()
