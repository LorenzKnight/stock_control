import os
import unittest

from unittest.mock import (
    AsyncMock,
    patch,
)

from fastapi.testclient import TestClient

from app.main import app
from app.schemas import (
    CompanyResearchResponse,
)


class CompanyResearchEndpointTest(
    unittest.TestCase
):

    def setUp(
        self
    ) -> None:
        self.client = TestClient(
            app
        )


    def testRejectsMissingAuthorizationToken(
        self
    ) -> None:

        with patch.dict(
            os.environ,
            {
                "AI_SALES_AGENT_TOKEN":
                    "test-token"
            },
        ):
            response = self.client.post(
                "/research-company",
                json={
                    "name":
                        "EPS",

                    "domain":
                        "eps.com.do",

                    "country":
                        "Dominican Republic",

                    "industry":
                        "Logistics",
                },
            )


        self.assertEqual(
            response.status_code,
            401
        )

        self.assertEqual(
            response.json()["detail"],
            "Missing authorization token."
        )


    def testRejectsInvalidAuthorizationToken(
        self
    ) -> None:

        with patch.dict(
            os.environ,
            {
                "AI_SALES_AGENT_TOKEN":
                    "test-token"
            },
        ):
            response = self.client.post(
                "/research-company",
                headers={
                    "Authorization":
                        "Bearer wrong-token"
                },
                json={
                    "name":
                        "EPS",

                    "domain":
                        "eps.com.do",

                    "country":
                        "Dominican Republic",

                    "industry":
                        "Logistics",
                },
            )


        self.assertEqual(
            response.status_code,
            401
        )

        self.assertEqual(
            response.json()["detail"],
            "Invalid authorization token."
        )


    def testReturnsCompanyResearch(
        self
    ) -> None:

        service = AsyncMock()

        service.research_company.return_value = (
            CompanyResearchResponse(
                status="verified",
                outcome="VERIFIED",
                summary=(
                    "EPS provides courier, cargo "
                    "and logistics services."
                ),
                description=(
                    "EPS provides courier, cargo "
                    "and logistics services."
                ),
                inventory_context=(
                    "The company provides cargo "
                    "and distribution services."
                ),
                verified_name="EPS",
                verified_country="Dominican Republic",
                verified_country_code="DO",
                verified_activity="logistics services",
                country="Dominican Republic",
                country_code="DO",
                city=None,
                industry="Logistics",
                language="es",
                sources=[
                    "https://www.eps.com.do/en/",
                ],
                model="test-model",
            )
        )


        with patch.dict(
            os.environ,
            {
                "AI_SALES_AGENT_TOKEN":
                    "test-token"
            },
        ), patch(
            (
                "app.main."
                "CompanyResearchService"
            )
        ) as service_class:

            service_class.return_value = (
                service
            )

            response = self.client.post(
                "/research-company",
                headers={
                    "Authorization":
                        "Bearer test-token"
                },
                json={
                    "name":
                        "EPS",

                    "website":
                        "https://www.eps.com.do",

                    "domain":
                        "eps.com.do",

                    "market":
                        "LATAM",

                    "country":
                        "Dominican Republic",

                    "city":
                        None,

                    "industry":
                        "Logistics",

                    "language":
                        None,
                },
            )


        self.assertEqual(
            response.status_code,
            200
        )


        data = response.json()


        self.assertEqual(
            data["summary"],
            (
                "EPS provides courier, cargo "
                "and logistics services."
            )
        )

        self.assertEqual(
            data["inventory_context"],
            (
                "The company provides cargo "
                "and distribution services."
            )
        )

        self.assertEqual(
            data["industry"],
            "Logistics"
        )

        self.assertEqual(
            data["language"],
            "es"
        )

        self.assertEqual(
            data["sources"],
            [
                "https://www.eps.com.do/en/"
            ]
        )

        self.assertEqual(
            data["model"],
            "test-model"
        )

        self.assertEqual(data["status"], "verified")
        self.assertEqual(data["outcome"], "VERIFIED")
        self.assertEqual(data["verified_name"], "EPS")
        self.assertEqual(data["verified_country_code"], "DO")
        self.assertEqual(data["country_code"], "DO")
        self.assertIn("claims", data)
        self.assertIn("evidence", data)
        self.assertIn("unknowns", data)


        service.research_company.assert_awaited_once()


    def testReturnsInsufficientEvidenceWithNullableSummary(
        self
    ) -> None:

        service = AsyncMock()

        service.research_company.return_value = (
            CompanyResearchResponse(
                status="insufficient_evidence",
                outcome="INSUFFICIENT_EVIDENCE",
                summary=None,
                description=None,
                sources=[],
                unknowns=[
                    "Verified activity could not be established."
                ],
                model="",
            )
        )


        with patch.dict(
            os.environ,
            {
                "AI_SALES_AGENT_TOKEN":
                    "test-token"
            },
        ), patch(
            (
                "app.main."
                "CompanyResearchService"
            )
        ) as service_class:

            service_class.return_value = (
                service
            )

            response = self.client.post(
                "/research-company",
                headers={
                    "Authorization":
                        "Bearer test-token"
                },
                json={
                    "name":
                        "Unknown Company",
                },
            )


        self.assertEqual(
            response.status_code,
            200
        )

        data = response.json()

        self.assertEqual(data["status"], "insufficient_evidence")
        self.assertEqual(data["outcome"], "INSUFFICIENT_EVIDENCE")
        self.assertIsNone(data["summary"])
        self.assertIsNone(data["description"])
        self.assertEqual(data["sources"], [])
        self.assertTrue(data["unknowns"])


    def testReturnsServerErrorWhenResearchFails(
        self
    ) -> None:

        service = AsyncMock()

        service.research_company.side_effect = (
            RuntimeError(
                "Company research failed."
            )
        )


        with patch.dict(
            os.environ,
            {
                "AI_SALES_AGENT_TOKEN":
                    "test-token"
            },
        ), patch(
            (
                "app.main."
                "CompanyResearchService"
            )
        ) as service_class:

            service_class.return_value = (
                service
            )

            response = self.client.post(
                "/research-company",
                headers={
                    "Authorization":
                        "Bearer test-token"
                },
                json={
                    "name":
                        "EPS",

                    "domain":
                        "eps.com.do",

                    "country":
                        "Dominican Republic",

                    "industry":
                        "Logistics",
                },
            )


        self.assertEqual(
            response.status_code,
            500
        )

        self.assertEqual(
            response.json()["detail"]["message"],
            "AI Sales agent request failed."
        )


if __name__ == "__main__":
    unittest.main()