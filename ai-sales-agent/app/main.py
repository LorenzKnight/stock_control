import logging
import os
import secrets

from fastapi import (
    FastAPI,
    Header,
    HTTPException,
)
from fastapi.responses import JSONResponse

from .company_discovery_service import (
    CompanyDiscoveryService,
)
from .sales_agent_service import (
    SalesAgentService,
)
from .schemas import (
    CompanyDiscoveryRequest,
    CompanyDiscoveryResponse,
    CompanyResearchRequest,
    CompanyResearchResponse,
    SalesAgentRequest,
    SalesAgentResponse,
    CompanyQualificationRequest,
    CompanyQualificationResponse,
    CompanyContactSearchRequest,
    CompanyContactSearchResponse,
)
from .company_research_service import (
    CompanyResearchService,
)
from .company_qualification_service import (
    CompanyQualificationService,
)
from .company_contact_service import (
    CompanyContactService,
)


logger = logging.getLogger(__name__)


def agent_failure(operation: str, error: Exception, status_code: int = 500) -> HTTPException:
    logger.error("AI Sales %s failed: %s", operation, type(error).__name__)
    return HTTPException(status_code=status_code, detail="AI Sales agent request failed.")


app = FastAPI(
    title="AllStockControl AI Sales Agent",
    version="1.0.0",
)


def validate_agent_token(
    authorization: str | None,
) -> None:
    expected_token = os.getenv(
        "AI_SALES_AGENT_TOKEN",
        "",
    ).strip()

    if expected_token == "":
        raise HTTPException(status_code=503, detail="AI Sales agent authentication is not configured.")

    if not authorization:
        raise HTTPException(
            status_code=401,
            detail="Missing authorization token.",
        )

    prefix = "Bearer "

    if not authorization.startswith(prefix):
        raise HTTPException(
            status_code=401,
            detail="Invalid authorization token.",
        )

    provided_token = authorization[
        len(prefix):
    ].strip()

    if not secrets.compare_digest(
        provided_token,
        expected_token,
    ):
        raise HTTPException(
            status_code=401,
            detail="Invalid authorization token.",
        )


@app.get("/health")
async def health() -> dict[str, str]:
    return {
        "status": "ok"
    }


@app.post(
    "/generate-reply",
    response_model=SalesAgentResponse,
)
async def generate_reply(
    request: SalesAgentRequest,
    authorization: str | None = Header(
        default=None
    ),
) -> SalesAgentResponse:

    validate_agent_token(
        authorization
    )

    if request.task != "generate_sales_reply":
        raise HTTPException(
            status_code=400,
            detail="Unsupported AI Sales task.",
        )

    try:
        service = SalesAgentService()

        return await service.generate_reply(
            request
        )

    except Exception as error:
        raise agent_failure("generate-reply", error) from None



@app.post(
    "/generate-outreach",
    response_model=SalesAgentResponse,
)
async def generate_outreach(
    request: SalesAgentRequest,
    authorization: str | None = Header(
        default=None
    ),
) -> SalesAgentResponse:

    validate_agent_token(
        authorization
    )

    if request.task != "generate_first_outreach":
        raise HTTPException(
            status_code=400,
            detail="Unsupported AI Sales task.",
        )

    try:
        service = SalesAgentService()

        return await service.generate_outreach(
            request
        )

    except Exception as error:
        raise agent_failure("generate-outreach", error) from None


    
@app.post(
    "/discover-companies",
    response_model=CompanyDiscoveryResponse,
)
async def discover_companies(
    request: CompanyDiscoveryRequest,
    authorization: str | None = Header(
        default=None
    ),
) -> CompanyDiscoveryResponse:

    validate_agent_token(
        authorization
    )

    try:
        service = CompanyDiscoveryService()

        return await service.find_companies(
            request
        )

    except Exception as error:
        raise agent_failure("discover-companies", error, 502) from None


@app.post(
    "/research-company",
    response_model=CompanyResearchResponse,
)
async def research_company(
    request: CompanyResearchRequest,
    authorization: str | None = Header(
        default=None
    ),
) -> CompanyResearchResponse:

    validate_agent_token(
        authorization
    )

    try:
        service = CompanyResearchService()

        return await service.research_company(
            request
        )

    except Exception as error:
        diagnostics = getattr(error, "diagnostics", None)
        if diagnostics is not None:
            # Secret-free structured diagnostics at the top level of
            # the error body; the message stays generic.  The retry
            # decision is explicit (``retryable``/``failure_class``/
            # ``failure_code``, also inside diagnostics) and the HTTP
            # status carries it for existing consumers: under
            # async_research a transient AI/retrieval/infra failure
            # answers 503 so the PHP research-job worker retries it
            # with backoff instead of completing the job as
            # INSUFFICIENT_EVIDENCE, and a permanent provider failure
            # answers 422 (definitive).  Failures without an explicit
            # status keep the previous 500.  Partial evidence metadata
            # gathered before the failure is preserved alongside.
            logger.error(
                "AI Sales research-company failed: %s", type(error).__name__
            )
            diagnostics_dump = (
                diagnostics.model_dump()
                if hasattr(diagnostics, "model_dump")
                else diagnostics
            )
            failure_code = getattr(error, "failure_code", None) or (
                diagnostics_dump.get("failure_code")
                if isinstance(diagnostics_dump, dict)
                else None
            )
            failure_class = getattr(error, "failure_class", None) or (
                diagnostics_dump.get("failure_class")
                if isinstance(diagnostics_dump, dict)
                else None
            )
            retryable = getattr(error, "retryable", None)
            if retryable is None and isinstance(diagnostics_dump, dict):
                retryable = diagnostics_dump.get("retryable")
            status_code = getattr(error, "status_code", 500) or 500
            if failure_class is None and not retryable:
                # No explicit classification (legacy failure):
                # retryability follows the HTTP status, as before.
                retryable = status_code in {408, 429} or status_code >= 500
                if isinstance(diagnostics_dump, dict):
                    diagnostics_dump = {
                        **diagnostics_dump,
                        "retryable": bool(retryable),
                    }
            evidence = getattr(error, "evidence", None) or []
            return JSONResponse(
                status_code=status_code,
                content={
                    "detail": "AI Sales agent request failed.",
                    "code": failure_code,
                    "failure_code": failure_code,
                    "failure_class": failure_class,
                    "retryable": bool(retryable),
                    "diagnostics": diagnostics_dump,
                    "evidence": [
                        item.model_dump()
                        if hasattr(item, "model_dump")
                        else item
                        for item in evidence
                    ],
                    "retrieval_failures": list(
                        getattr(error, "retrieval_failures", None) or []
                    ),
                },
            )
        raise agent_failure("research-company", error) from None



@app.post(
    "/qualify-company",
    response_model=CompanyQualificationResponse,
)
async def qualify_company(
    request: CompanyQualificationRequest,
    authorization: str | None = Header(
        default=None
    ),
) -> CompanyQualificationResponse:

    validate_agent_token(
        authorization
    )

    try:
        service = CompanyQualificationService()

        return await service.qualify_company(
            request
        )

    except Exception as error:
        raise agent_failure("qualify-company", error) from None



@app.post(
    "/find-company-contacts",
    response_model=CompanyContactSearchResponse,
)
async def find_company_contacts(
    request: CompanyContactSearchRequest,
    authorization: str | None = Header(
        default=None
    ),
) -> CompanyContactSearchResponse:

    validate_agent_token(
        authorization
    )

    try:
        service = CompanyContactService()

        return await service.find_contacts(
            request
        )

    except Exception as error:
        raise agent_failure("find-company-contacts", error) from None