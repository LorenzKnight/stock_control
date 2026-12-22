"""Identity consistency: unknowns/claims never contradict verified fields.

Production findings covered: Rodasi had a verified city claim while
the identity grid showed city unknown; ProAmerican had verified
country/city claims, a grid showing unknown/inferred, and unknowns
saying country/city could not be established.
"""

import unittest

from app.schemas import (
    CompanyResearchAnalysis,
    CompanyResearchClaim,
    CompanyResearchRequest,
)
from app.search.base import SearchResult
from app.official_website import RetrievalResult
from tests.test_company_research_verified import (
    make_service,
    page,
    rodasi_retrieval,
)


def identity(response, field):
    return next(
        entry for entry in response.identity_fields if entry.field == field
    )


class IdentityConsistencyTest(unittest.IsolatedAsyncioTestCase):
    async def testRodasiContradictoryUnknownsPrunedAndCityClaimCanonical(self):
        analysis = CompanyResearchAnalysis(
            status="verified",
            outcome="VERIFIED",
            summary=(
                "Rodasi SRL distributes auto parts in Santo Domingo, "
                "Dominican Republic. It supplies workshops and auto "
                "parts stores."
            ),
            verified_name="Rodasi SRL",
            verified_country="Dominican Republic",
            verified_country_code="DO",
            verified_city="Santo Domingo",
            verified_activity="auto parts distribution",
            industry="Auto parts",
            language="es",
            claims=[
                CompanyResearchClaim(
                    field="location",
                    text="Verified city: Santo Domingo",
                    status="verified",
                    source_indexes=[2],
                ),
                CompanyResearchClaim(
                    field="city",
                    text="Verified city could not be established from the evidence.",
                    status="unknown",
                    source_indexes=[],
                ),
                CompanyResearchClaim(
                    field="general",
                    text="Employee count could not be established.",
                    status="unknown",
                    source_indexes=[],
                ),
            ],
            unknowns=[
                "Verified city could not be established from the evidence.",
                "Verified country could not be established from the evidence.",
                "Verified activity could not be established from the evidence.",
                "Employee count could not be established.",
                "Employee count could not be established",
            ],
            source_indexes=[0, 1, 2],
        )
        service, _, _, _ = make_service(rodasi_retrieval(), [], analysis)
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
        city = identity(response, "verified_city")
        self.assertEqual(city.value, "Santo Domingo")
        self.assertEqual(city.status, "verified")
        # No unknown contradicts a verified field; duplicates collapse.
        self.assertEqual(
            response.unknowns,
            ["Employee count could not be established."],
        )
        unknown_claims = [
            claim for claim in response.claims if claim.status == "unknown"
        ]
        self.assertEqual(
            [claim.text for claim in unknown_claims], response.unknowns
        )
        # The city claim carries the canonical field name.
        city_claims = [
            claim
            for claim in response.claims
            if claim.status == "verified" and "Santo Domingo" in claim.text
        ]
        self.assertTrue(city_claims)
        self.assertTrue(
            all(claim.field == "verified_city" for claim in city_claims)
        )
        # Every verified identity field has a canonical verified claim.
        for field in (
            "verified_name",
            "verified_country",
            "verified_city",
            "verified_activity",
        ):
            self.assertTrue(
                any(
                    claim.field == field and claim.status == "verified"
                    for claim in response.claims
                ),
                field,
            )
        # Sources are de-duplicated.
        self.assertEqual(len(response.sources), len(set(response.sources)))

    async def testProAmericanVerifiedClaimsFillFlatFields(self):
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
                "Domingo, Dominican Republic. It sells to workshops "
                "and auto parts stores."
            ),
            verified_name="Pro American VD SRL",
            # Flat country/city omitted; only claims carry them.
            verified_activity="auto parts distribution",
            language="es",
            claims=[
                CompanyResearchClaim(
                    field="country",
                    text="Verified country: Dominican Republic",
                    status="verified",
                    source_indexes=[0],
                ),
                CompanyResearchClaim(
                    field="headquarters_city",
                    text="Verified city: Santo Domingo",
                    status="verified",
                    source_indexes=[0],
                ),
            ],
            unknowns=[
                "Verified country could not be established from the evidence.",
                "Verified city could not be established from the evidence.",
            ],
            source_indexes=[0, 1],
        )
        service, _, _, _ = make_service(retrieval, [], analysis)
        response = await service.research_company(
            CompanyResearchRequest(
                name="Pro American VD SRL",
                website="https://proamericanvd.com.do",
                domain="proamericanvd.com.do",
                country="Dominican Republic",
                industry="Auto parts",
            )
        )
        self.assertEqual(response.verified_country, "Dominican Republic")
        self.assertEqual(response.verified_country_code, "DO")
        self.assertEqual(response.verified_city, "Santo Domingo")
        self.assertEqual(identity(response, "verified_country").status, "verified")
        self.assertEqual(identity(response, "verified_city").status, "verified")
        self.assertEqual(response.unknowns, [])
        self.assertFalse(
            any(claim.status == "unknown" for claim in response.claims)
        )


if __name__ == "__main__":
    unittest.main()
