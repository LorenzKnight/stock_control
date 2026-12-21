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
    CompanySuggestion,
)
from .discovery_terms import COUNTRY_ALIASES, INDUSTRY_ALIASES
from .search.base import SearchResult
from .text_utils import clean_plain_text


logger = logging.getLogger(__name__)

GENERIC_PAGE_NAMES = {
    "about", "about us", "acerca de", "acerca de nosotros", "bienvenido",
    "bienvenidos", "company", "contact", "contact us", "contacto",
    "empresa", "home", "inicio", "nosotros", "nuestra empresa",
    "quienes somos", "servicios", "services", "welcome",
}


def _norm_text(value):
    return "".join(
        c for c in unicodedata.normalize("NFKD", (value or "").lower())
        if not unicodedata.combining(c)
    )


def is_generic_page_name(value):
    return _norm_text(clean_plain_text(value)).strip(" .!") in GENERIC_PAGE_NAMES


def _identity_tokens(value):
    stop = {
        "company", "companies", "empresa", "empresas", "the", "and", "de",
        "la", "el", "en", "y", "los", "las", "del", "srl", "sa", "inc",
        "llc", "ltd", "corp", "group", "grupo",
    }
    return [
        token
        for token in re.findall(r"[a-z0-9]+", _norm_text(value))
        if len(token) > 1 and token not in stop
    ]


def _compact(value):
    return re.sub(r"[^a-z0-9]", "", _norm_text(value))


def _name_is_supported(name, result, domain, include_title=True, include_profile=True):
    """A name is verified only if its distinctive tokens are corroborated
    by title/snippet/profile evidence or by the domain itself. A bare
    domain label or an arbitrary page-title segment is not evidence."""
    if not name or len(name) > 120 or is_generic_page_name(name):
        return False
    tokens = _identity_tokens(name)
    if not tokens:
        return False
    evidence_parts = [result.snippet or ""]
    if include_title:
        evidence_parts.append(result.title)
    if include_profile:
        evidence_parts.append(getattr(result, "profile_name", None) or "")
    evidence_text = _norm_text(" ".join(evidence_parts))
    evidence_tokens = set(re.findall(r"[a-z0-9]+", evidence_text))
    domain_compact = _compact(domain)
    name_compact = _compact(name)
    if name_compact and name_compact in domain_compact:
        return True
    return all(
        token in evidence_tokens or token in domain_compact
        for token in tokens
    )


def derive_company_name(result, domain):
    profile = clean_plain_text(getattr(result, "profile_name", None) or "")
    if profile and _name_is_supported(profile, result, domain, include_profile=False):
        return profile
    geography = {
        "dominican republic", "republica dominicana", "mexico",
        "santo domingo", "guadalajara",
    }
    for segment in re.split(r"\s+[|\-–—:]\s+", clean_plain_text(result.title)):
        segment = segment.strip()
        if _norm_text(segment) in geography:
            continue
        if _name_is_supported(segment, result, domain, include_title=False):
            return segment
    # Never invent a name from an arbitrary domain label. It is usable only
    # when the same identity appears in the supplied evidence (e.g. a
    # verified profile_name, handled above).
    return None



class CompanyAnalyzerService:


    def _fallback_candidates(self, search, results, suggestion=None):
        # Conservative fallback: require BOTH sector and geography evidence in
        # title/snippet/domain. Prefer fewer candidates over wrong prospects.
        blocked_domains = ("facebook.com","instagram.com","linkedin.com","youtube.com","wikipedia.org","google.com","bing.com","yelp.com","tripadvisor.com","indeed.com","glassdoor.com","paginasamarillas.com","seccionamarilla.com.mx","hotfrog.com","cylex.com","infoisinfo.com","empresite.com","dnb.com","zoominfo.com","crunchbase.com")
        non_company = ("directorio","directory","listado","lista de","mejores ","top ","ranking","noticias","news","blog","guia de","guía de","comparativa","que es","qué es","empleo","empleos","vacantes","jobs","aggregator","marketplace")
        stop = {"company","companies","empresa","empresas","varias","sucursales","sucursal","con","the","and","para","de","la","el","en","y","los","las","del"}
        def norm(value):
            return "".join(c for c in unicodedata.normalize("NFKD", (value or "").lower()) if not unicodedata.combining(c))
        def terms(value):
            return [t for t in re.findall(r"[a-z0-9]+", norm(value)) if len(t) > 2 and t not in stop]
        def supported(value, evidence):
            wanted = terms(value)
            return bool(wanted) and all(t in evidence for t in wanted)
        industry_terms = terms(search.industry)
        candidates = []
        seen_domains = set()
        for result in results:
            if len(candidates) >= max(0, search.limit):
                break
            parsed = urlparse(result.url)
            domain = parsed.netloc.lower().removeprefix("www.")
            if parsed.scheme not in ("http", "https") or not domain or domain in seen_domains:
                continue
            if any(domain == b or domain.endswith("." + b) for b in blocked_domains):
                continue
            text = norm(clean_plain_text(f"{result.title} {result.snippet or ''}"))
            evidence = norm(f"{text} {domain}")
            if any(marker in text for marker in non_company):
                continue
            city_ok = supported(search.city, text) if search.city else False
            country_ok = supported(search.country, text) if search.country else False
            if search.country and not country_ok:
                for alias in COUNTRY_ALIASES.get(norm(search.country).strip(), ()):
                    if supported(alias, text):
                        country_ok = True
                        break
            if suggestion is not None:
                # Suggestion fallback: identity + domain + available geography.
                identity_terms = terms(suggestion.name)
                identity_ok = bool(identity_terms) and all(t in norm(f"{result.title} {domain}") for t in identity_terms)
                suggested_domain = ""
                if suggestion.website:
                    raw = suggestion.website if "://" in suggestion.website else f"https://{suggestion.website}"
                    suggested_domain = urlparse(raw).netloc.lower().removeprefix("www.")
                domain_ok = not suggested_domain or domain == suggested_domain or domain.endswith("." + suggested_domain)
                # If a website was supplied, require its domain. If country
                # was supplied, require explicit country evidence in text.
                if not identity_ok or not domain_ok:
                    continue
                if suggestion.country and not supported(suggestion.country, text):
                    continue
                if candidates:
                    break
            else:
                # Sector: at least one distinctive industry term; geography:
                # explicit city or country. Geo-only/sector-only rejected.
                evidence_terms = list(industry_terms)
                for term in industry_terms:
                    evidence_terms.extend(INDUSTRY_ALIASES.get(term, ()))
                if not industry_terms or not any(t.rstrip("s") in evidence or t in evidence for t in evidence_terms):
                    continue
                if not city_ok and not country_ok:
                    continue
            name = suggestion.name.strip() if suggestion is not None else derive_company_name(result, domain)
            if not name or len(name) > 120 or is_generic_page_name(name):
                continue
            seen_domains.add(domain)
            candidates.append(CompanyCandidate(
                name=name,
                website=f"{parsed.scheme}://{parsed.netloc}",
                domain=domain,
                country=search.country if country_ok else None,
                city=search.city if city_ok else None,
                industry=None if suggestion is not None else search.industry,
                source_url=result.url,
                source_text=clean_plain_text(result.snippet) or None,
                source_type="DISCOVERY",
                search_id=search.search_id,
                suggested_by_user=False,
            ))
        return candidates

    def fallback_candidates(self, search, results, suggestion=None):
        return self._fallback_candidates(search, results, suggestion)

    async def analyze_results(
        self,
        search: CompanySearchCriteria,
        results: list[SearchResult],
        suggestion: CompanySuggestion | None = None,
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

                    "profile_name":
                        getattr(result, "profile_name", None),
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

            "suggestion":
                None if suggestion is None else {
                    "name": suggestion.name,
                    "website": suggestion.website,
                    "country": suggestion.country,
                },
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
- Never use generic page titles such as About Us, Home, Contact Us or Welcome as company_name; use profile_name when supplied; if identity evidence is insufficient, reject the result instead of guessing from the domain or page title.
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


        # Single analyzer call: transient retries live only in the provider
        # layer, so attempts cannot multiply (no 2 x 3 = 6 calls).
        try:
            analysis = await provider.generate_structured(
                instructions=instructions,
                user_input=user_input,
                response_model=CompanyAnalysisResponse,
            )
        except Exception as error:
            logger.warning(
                "Company analyzer AI failure (%s); using deterministic fallback",
                type(error).__name__,
            )
            return self._fallback_candidates(search, results, suggestion)


        candidates = []
        seen_domains = set()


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


            if domain in seen_domains:
                continue
            if len(candidates) >= max(0, search.limit):
                break
            company_name = clean_plain_text(analyzed.company_name or "")
            if not _name_is_supported(company_name, source, domain, include_title=False):
                company_name = derive_company_name(source, domain) or ""
            if not _name_is_supported(company_name, source, domain, include_title=False):
                continue
            seen_domains.add(domain)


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
                    source_text=clean_plain_text(source.snippet) or None,
                    source_type="DISCOVERY",
                    search_id=search.search_id,
                    suggested_by_user=False,
                )
            )


        return candidates