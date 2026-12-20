import asyncio
import json
import logging
import re
import unicodedata

from textwrap import dedent
from urllib.parse import urlparse

from .providers.factory import (
    create_ai_provider,
)
from .schemas import (
    CompanyAnalysisResponse,
    CompanyCandidate,
    CompanySearchCriteria,
)
from .search.base import SearchResult


logger = logging.getLogger(__name__)


class CompanyAnalyzerService:


    def _fallback_candidates(self, search, results):
        blocked = ("facebook.com","instagram.com","linkedin.com","youtube.com","wikipedia.org","google.com","bing.com","yelp.com","tripadvisor.com","indeed.com","glassdoor.com")
        stop = {"company","companies","empresa","empresas","varias","sucursales","distribuidoras","distribuidora","materiales","con","the","and","para","de","la","el","en","y"}
        def norm(value):
            return "".join(c for c in unicodedata.normalize("NFKD", (value or "").lower()) if not unicodedata.combining(c))
        terms = [t for t in re.findall(r"[a-z0-9]+", norm(" ".join(filter(None,[search.industry,search.city,search.country])))) if len(t)>2 and t not in stop]
        candidates=[]
        for result in results:
            parsed=urlparse(result.url); domain=parsed.netloc.lower().removeprefix("www.")
            if not parsed.scheme or not domain or any(domain==b or domain.endswith("."+b) for b in blocked):
                continue
            evidence=norm(f"{result.title} {result.snippet or ''} {result.url}")
            if terms and not any(term in evidence for term in terms):
                continue
            name=re.split(r"\s+[|\-–—:]\s+", result.title.strip())[0].strip()
            if not name or len(name)>120:
                continue
            candidates.append(CompanyCandidate(name=name, website=f"{parsed.scheme}://{parsed.netloc}", domain=domain, country=search.country, city=search.city, industry=search.industry, source_url=result.url, source_text=result.snippet, source_type="DISCOVERY", search_id=search.search_id, suggested_by_user=False))
        return candidates

    async def analyze_results(
        self,
        search: CompanySearchCriteria,
        results: list[SearchResult],
    ) -> list[CompanyCandidate]:

        if not results:
            return []


        provider = create_ai_provider()


        result_data = []

        for index, result in enumerate(
            results
        ):
            result_data.append(
                {
                    "result_index":
                        index,

                    "title":
                        result.title,

                    "url":
                        result.url,

                    "snippet":
                        result.snippet,
                }
            )


        search_context = {
            "search_id":
                search.search_id,

            "market":
                search.market,

            "country":
                search.country,

            "city":
                search.city,

            "industry":
                search.industry,
        }


        instructions = dedent("""
You analyze web search results to identify real companies
that could be sales prospects for AllStockControl.

STRICT RULES:

- Only analyze the supplied search results.
- Never invent companies.
- Never invent URLs.
- Never invent facts that are not supported by the supplied
  title, URL, snippet, or search criteria.
- Direct company websites may be accepted.
- Company-specific pages on official company websites may
  be accepted.
- Reject directories, aggregators, list articles, search
  result pages, social networks, news articles, government
  pages, job boards, and unrelated websites.
- is_company must only be true when the result appears to
  represent a real identifiable company.
- matches_search must only be true when the available
  evidence supports the requested country/location and
  industry criteria.
- If evidence is insufficient, reject the result.
- Every result must be represented exactly once using its
  original result_index.

COMPANY NAME RULES:

- company_name is required for every result.
- company_name must come only from the supplied evidence.
- When is_company is true, company_name must contain only
  the identifiable company or brand name.
- Do not use the complete web page title as company_name.
- Remove country labels, page descriptions, slogans,
  separators, service descriptions, and page-specific wording.
- For rejected results such as directories or aggregators,
  company_name should contain the identifiable website,
  organization, or brand name supported by the result.
- Never invent a company_name.
- Examples:
  "Dominican Republic | DSV" -> "DSV"
  "Logistics Services In The Dominican Republic | DP World"
  -> "DP World"
  "Freight and Logistics Companies in Dominican Republic | Freightnet"
  -> "Freightnet"

INDUSTRY AND LOCATION RULES:

- Do not guess city or industry when they are not supported.
- When matches_search is true and an industry criterion was
  supplied, industry should contain the supported company
  industry when the evidence confirms that criterion.
- If a city is not explicitly supported by the supplied
  evidence, city must be null.
- If an industry cannot be determined from the supplied
  evidence, industry must be null.

REJECTION RULES:

- When a result is rejected, set is_company or matches_search
  to false as appropriate.
- rejection_reason should briefly explain why the result was
  rejected.
- Do not reject a direct company website merely because the
  page title contains a country, service, or marketing phrase.
""").strip()


        user_input = dedent(f"""
SEARCH CRITERIA:

{json.dumps(
    search_context,
    ensure_ascii=False,
    indent=2,
)}

WEB SEARCH RESULTS:

{json.dumps(
    result_data,
    ensure_ascii=False,
    indent=2,
)}

Classify every supplied result.
""").strip()


        analysis = None
        for attempt in range(2):
            try:
                analysis = await provider.generate_structured(instructions=instructions, user_input=user_input, response_model=CompanyAnalysisResponse)
                break
            except Exception as error:
                logger.warning("Company analyzer AI failure attempt %s (%s)", attempt + 1, type(error).__name__)
                if attempt == 0:
                    await asyncio.sleep(0.5)
        if analysis is None:
            logger.warning("Company analyzer using deterministic fallback")
            return self._fallback_candidates(search, results)


        candidates = []


        result_map = {
            index: result
            for index, result
            in enumerate(results)
        }


        for analyzed in analysis.data.results:

            if not analyzed.is_company:
                continue

            if not analyzed.matches_search:
                continue

            source = result_map.get(
                analyzed.result_index
            )

            if source is None:
                continue


            parsed_url = urlparse(
                source.url
            )

            if not parsed_url.scheme \
                    or not parsed_url.netloc:
                continue


            website = (
                f"{parsed_url.scheme}://"
                f"{parsed_url.netloc}"
            )

            domain = (
                parsed_url.netloc
                .lower()
            )

            if domain.startswith(
                "www."
            ):
                domain = domain[4:]


            company_name = (
                analyzed.company_name
                or ""
            ).strip()

            if company_name == "":
                continue


            candidates.append(
                CompanyCandidate(
                    name=company_name,
                    website=website,
                    domain=domain,
                    country=search.country,
                    city=analyzed.city,
                    industry=(
                        analyzed.industry
                        or search.industry
                    ),
                    source_url=source.url,
                    source_text=source.snippet,
                    source_type="DISCOVERY",
                    search_id=search.search_id,
                    suggested_by_user=False,
                )
            )


        return candidates