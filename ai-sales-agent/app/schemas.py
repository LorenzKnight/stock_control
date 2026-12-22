from typing import Any, Literal

from pydantic import BaseModel, Field, field_validator, model_validator


class SalesAgentRequest(BaseModel):
    task: str
    context: dict[str, Any]


class SalesReply(BaseModel):
    subject: str | None = Field(
        default=None
    )

    message: str = Field(
        min_length=1
    )

    missing_information: list[str] = Field(
        default_factory=list
    )

    requires_human_input: bool = Field(
        default=False
    )


class SalesAgentResponse(BaseModel):
    subject: str | None
    message: str
    model: str
    missing_information: list[str]
    requires_human_input: bool


class CompanySearchCriteria(BaseModel):
    search_id: str = Field(
        min_length=1
    )

    market: str | None = None
    country: str | None = None
    city: str | None = None
    industry: str | None = None
    language: str | None = None

    limit: int = Field(
        default=10,
        ge=1,
        le=50
    )


class CompanySuggestion(BaseModel):
    name: str = Field(
        min_length=1
    )

    website: str | None = None
    country: str | None = None
    note: str | None = None


class CompanyDiscoveryRequest(BaseModel):
    searches: list[CompanySearchCriteria]

    suggestions: list[
        CompanySuggestion
    ] = Field(
        default_factory=list
    )


class CompanyCandidate(BaseModel):
    name: str
    website: str | None = None
    domain: str | None = None
    country: str | None = None
    city: str | None = None
    industry: str | None = None

    source_url: str
    source_text: str | None = None

    source_type: str

    search_id: str | None = None

    suggested_by_user: bool = False


class CompanyDiscoveryResponse(BaseModel):
    companies: list[
        CompanyCandidate
    ]


class CompanyAnalysisItem(BaseModel):
    result_index: int = Field(
        ge=0
    )

    is_company: bool

    matches_search: bool

    company_name: str = Field(
        min_length=1
    )

    industry: str | None = None

    city: str | None = None

    rejection_reason: str | None = None


class CompanyAnalysisResponse(BaseModel):
    results: list[
        CompanyAnalysisItem
    ]


ResearchExecutionProfile = Literal[
    "sync",
    "async_research",
]


class CompanyResearchRequest(BaseModel):
    name: str = Field(
        min_length=1
    )

    website: str | None = None
    domain: str | None = None

    market: str | None = None
    country: str | None = None
    country_code: str | None = None
    city: str | None = None
    industry: str | None = None
    language: str | None = None
    verified_name: str | None = None
    business_activity: str | None = None
    identity_source: str | None = None
    manually_verified_fields: list[str] = Field(
        default_factory=list
    )

    # Explicit execution-budget profile.  Omitted/"sync" preserves the
    # initial synchronous budgets (12s evidence / 28s total in Python);
    # "async_research" is for the asynchronous research-only worker
    # (45s evidence / 90s total).  ``research_execution_mode`` is an
    # accepted alias ("sync" | "async") so the PHP worker can use the
    # mode wording; when both are sent they must agree (see validator).
    execution_profile: ResearchExecutionProfile = "sync"
    research_execution_mode: Literal["sync", "async"] | None = None

    @model_validator(mode="after")
    def _resolve_execution_profile(self) -> "CompanyResearchRequest":
        if self.research_execution_mode is not None:
            alias_profile = (
                "async_research"
                if self.research_execution_mode == "async"
                else "sync"
            )
            # An explicitly sent execution_profile that disagrees with
            # the alias is a contract error, never a silent choice.
            if (
                "execution_profile" in self.model_fields_set
                and self.execution_profile != alias_profile
            ):
                raise ValueError(
                    "execution_profile and research_execution_mode disagree"
                )
            self.execution_profile = alias_profile
        return self


ResearchStatus = Literal[
    "verified",
    "insufficient_evidence",
]

ResearchOutcome = Literal[
    "VERIFIED",
    "INSUFFICIENT_EVIDENCE",
]

ClaimStatus = Literal[
    "verified",
    "inferred",
    "unknown",
]


ClaimStrength = Literal[
    "official",
    "external",
    "manual",
    "none",
]


class CompanyResearchClaim(BaseModel):
    """One factual claim with its epistemic status and evidence sources.

    ``field`` names what the claim is about (an identity field such as
    ``verified_name`` or ``general``).  ``source_indexes`` refer to the
    evidence list supplied to the model (analysis) or returned in
    ``evidence`` (response); in a response ``source_urls`` carries the
    same sources resolved to URLs (``source_url`` is the first one, for
    consumers that keep a single URL) so the claim-to-source mapping
    survives consumers that drop indexes.  A ``verified`` or
    ``inferred`` claim must cite at least one source; an ``unknown``
    claim records something that could not be established and cites
    none.  ``strength`` is ``official`` when any cited source is the
    official website, ``external`` when only corroborated external
    sources support it, ``manual`` for human-verified data and ``none``
    for unknown claims.
    """

    field: str = "general"

    text: str = Field(
        min_length=1
    )

    status: ClaimStatus = "unknown"

    strength: ClaimStrength = "none"

    source_indexes: list[int] = Field(
        default_factory=list
    )

    source_urls: list[str] = Field(
        default_factory=list
    )

    source_url: str | None = None


class CompanyResearchEvidence(BaseModel):
    """Metadata for one accepted evidence source (never fabricated).

    ``index`` is the stable position claims cite via ``source_indexes``;
    ``url``/``source_url`` (same value, both spellings consumers use),
    ``domain``, ``source_type``, ``page_kind``, ``retrieved``,
    ``corroborated``, ``title`` and ``strength`` (``official`` for the
    company's own website/domain, ``external`` otherwise) describe the
    source without exposing its full text.
    """

    index: int = Field(
        ge=0
    )

    url: str

    source_url: str | None = None

    domain: str | None = None

    # official_website | official_search_result | external_search_result
    source_type: str

    strength: Literal["official", "external"] = "external"

    title: str | None = None

    # homepage | about | contact | search_result
    page_kind: str | None = None

    retrieved: bool = False

    corroborated: bool = False

    @model_validator(mode="after")
    def _fill_aliases(self) -> "CompanyResearchEvidence":
        if not self.source_url:
            self.source_url = self.url
        if not self.domain:
            host = self.url.split("://", 1)[-1].split("/", 1)[0]
            host = host.rsplit("@", 1)[-1].split(":", 1)[0].strip("[]").lower()
            self.domain = host or None
        if self.source_type.startswith("official"):
            self.strength = "official"
        return self


class CompanyResearchIdentityField(BaseModel):
    """State of one identity field in a research response.

    ``status`` distinguishes ``verified`` (directly supported by cited
    evidence, or human-verified), ``inferred`` (derived from verified
    data, e.g. a country code derived from a verified country) and
    ``unknown`` (value is null, nothing is cited).  ``strength``
    distinguishes ``official`` evidence, corroborated ``external``
    evidence, ``manual`` human verification and ``none``.
    """

    field: str

    value: str | None = None

    status: ClaimStatus = "unknown"

    strength: ClaimStrength = "none"

    source_indexes: list[int] = Field(
        default_factory=list
    )

    source_urls: list[str] = Field(
        default_factory=list
    )


def _clean_optional_text(value: Any) -> Any:
    if isinstance(value, str):
        cleaned = " ".join(value.split())
        return cleaned or None
    return value


def _clean_country_code(value: Any) -> Any:
    if isinstance(value, str):
        cleaned = value.strip().upper()
        if len(cleaned) == 2 and cleaned.isalpha():
            return cleaned
        return None
    return value


class CompanyResearchAnalysis(BaseModel):
    """Structured LLM output for verified company research.

    Backward compatible with the previous shape: old payloads carrying only
    ``summary``/``source_indexes`` still validate, and ``summary`` is now
    nullable so insufficient evidence is explicit instead of fabricated.
    """

    status: ResearchStatus = "insufficient_evidence"

    outcome: ResearchOutcome = "INSUFFICIENT_EVIDENCE"

    summary: str | None = None

    description: str | None = None

    inventory_context: str | None = None

    verified_name: str | None = None

    verified_country: str | None = None

    verified_country_code: str | None = None

    verified_city: str | None = None

    verified_activity: str | None = None

    city: str | None = None
    industry: str | None = None
    language: str | None = None

    claims: list[CompanyResearchClaim] = Field(
        default_factory=list
    )

    unknowns: list[str] = Field(
        default_factory=list
    )

    source_indexes: list[int] = Field(
        default_factory=list
    )

    @field_validator(
        "summary",
        "description",
        "inventory_context",
        "verified_name",
        "verified_country",
        "verified_city",
        "verified_activity",
        "city",
        "industry",
        "language",
        mode="before",
    )
    @classmethod
    def _strip_text(cls, value: Any) -> Any:
        return _clean_optional_text(value)

    @field_validator("verified_country_code", mode="before")
    @classmethod
    def _normalise_country_code(cls, value: Any) -> Any:
        return _clean_country_code(value)

    @model_validator(mode="after")
    def _derive_status_from_summary(self) -> "CompanyResearchAnalysis":
        # Backward compatibility: pre-existing payloads carry a summary
        # without status/outcome.  A summary implies a verified proposal
        # (still subject to deterministic evidence validation); explicit
        # insufficient evidence must carry summary=null.
        if self.summary and self.status == "insufficient_evidence":
            self.status = "verified"
            self.outcome = "VERIFIED"
        elif not self.summary:
            self.status = "insufficient_evidence"
            self.outcome = "INSUFFICIENT_EVIDENCE"
        return self


DiagnosticStage = Literal[
    "dns",
    "ssrf_validation",
    "tls",
    "robots",
    "redirects",
    "http",
    "parsing",
    "extraction",
    "evidence_validation",
    "ai",
    "budget",
]

DiagnosticStatus = Literal[
    "ok",
    "partial",
    "failed",
    "rejected",
    "timeout",
    "skipped",
]

# Why a research run did not verify, for retry decisions:
# * ``genuine_insufficient_evidence`` -- retrieval/search/AI completed
#   and the evidence genuinely does not establish the company;
# * ``permanent`` -- a deterministic blocker (SSRF/security rejection,
#   robots disallow, TLS failure, a non-retryable provider 4xx, ...)
#   that re-running the same job cannot fix;
# * ``transient`` -- a timeout or provider/retrieval/infra failure
#   that a later attempt may succeed through (``retryable=True``).
# Verified responses carry ``failure_class=None``/``retryable=False``.
ResearchFailureClass = Literal[
    "genuine_insufficient_evidence",
    "permanent",
    "transient",
]


class CompanyResearchDiagnosticEvent(BaseModel):
    """One sanitised diagnostic event.

    Only controlled codes, counts, durations, an HTTP status and a page
    kind are carried -- never raw page/search/AI content, headers,
    credentials, tokens, IP addresses or exception messages.
    """

    stage: DiagnosticStage
    status: DiagnosticStatus
    code: str = Field(default="ok", pattern=r"^[a-z0-9_]+$")
    duration_ms: float = Field(default=0.0, ge=0)
    count: int = Field(default=0, ge=0)
    retrieved_count: int = Field(default=0, ge=0)
    rejected_count: int = Field(default=0, ge=0)
    http_status: int | None = Field(default=None, ge=100, le=599)
    page_kind: Literal["homepage", "about", "contact", "search_result", "robots"] | None = None


class CompanyResearchDiagnosticStageSummary(BaseModel):
    """Aggregate of every event for one stage (all stages always present)."""

    stage: DiagnosticStage
    status: DiagnosticStatus = "skipped"
    duration_ms: float = Field(default=0.0, ge=0)
    event_count: int = Field(default=0, ge=0)
    retrieved_count: int = Field(default=0, ge=0)
    rejected_count: int = Field(default=0, ge=0)
    codes: list[str] = Field(default_factory=list)


class CompanyResearchDiagnostics(BaseModel):
    """Structured, secret-free research diagnostics for persistence/UI.

    ``retryable``/``failure_class``/``failure_code`` (mirrored as
    ``code`` so existing diagnostics consumers that derive a reason
    from a top-level code keep working) state the retry decision
    explicitly.  Under ``async_research`` a transient failure is not
    returned as a 200 ``INSUFFICIENT_EVIDENCE`` at all: it is raised
    and the HTTP layer answers 503 with this diagnostics object in
    the error body, which is exactly the shape the PHP job worker
    already treats as retryable (408/429/5xx) while preserving
    diagnostics.  Genuine/permanent insufficient evidence stays a
    200 outcome with ``retryable=False``.
    """

    retryable: bool = False
    failure_class: ResearchFailureClass | None = None
    failure_code: str | None = Field(
        default=None, pattern=r"^[a-z0-9_]+$"
    )
    code: str | None = Field(
        default=None, pattern=r"^[a-z0-9_]+$"
    )
    execution_profile: ResearchExecutionProfile = "sync"
    evidence_budget_seconds: float = Field(default=12.0, ge=0)
    total_budget_seconds: float = Field(default=28.0, ge=0)
    ai_budget_seconds: float = Field(default=0.0, ge=0)
    elapsed_ms: float = Field(default=0.0, ge=0)
    evidence_elapsed_ms: float = Field(default=0.0, ge=0)
    ai_elapsed_ms: float = Field(default=0.0, ge=0)
    retrieved_count: int = Field(default=0, ge=0)
    accepted_evidence_count: int = Field(default=0, ge=0)
    rejected_count: int = Field(default=0, ge=0)
    # Exact pre-AI evidence-gate condition that decided whether the
    # AI ran (e.g. official_retrieved_relevant,
    # official_content_unrelated, external_uncorroborated_only), so
    # an INSUFFICIENT_EVIDENCE with accepted official sources is
    # explainable instead of opaque.  Controlled code, never content.
    gate_code: str | None = Field(
        default=None, pattern=r"^[a-z0-9_]+$"
    )
    # Accepted/rejected *sources* (evidence items) are distinct from
    # verified/rejected *claims* (post-AI proposals): a run can
    # accept official sources yet verify no claim, and vice versa a
    # claim can be rejected while its source stays accepted.
    accepted_source_count: int = Field(default=0, ge=0)
    rejected_source_count: int = Field(default=0, ge=0)
    verified_claim_count: int = Field(default=0, ge=0)
    inferred_claim_count: int = Field(default=0, ge=0)
    unknown_claim_count: int = Field(default=0, ge=0)
    rejected_claim_count: int = Field(default=0, ge=0)
    rejected_field_count: int = Field(default=0, ge=0)
    # AI lifecycle: ai_started records that the provider call began;
    # ai_status is the terminal state (skipped when the evidence
    # gate stopped the run before the AI, completed/failed/timeout
    # otherwise).  ai_elapsed_ms stays 0 exactly when skipped.
    ai_started: bool = False
    ai_status: Literal[
        "not_started", "started", "skipped", "completed",
        "failed", "timeout",
    ] = "not_started"
    stages: list[CompanyResearchDiagnosticStageSummary] = Field(
        default_factory=list
    )
    events: list[CompanyResearchDiagnosticEvent] = Field(
        default_factory=list
    )

    @model_validator(mode="after")
    def _mirror_failure_code(self) -> "CompanyResearchDiagnostics":
        # ``code`` and ``failure_code`` are the same controlled code;
        # never let the two spellings disagree.
        if self.failure_code and not self.code:
            self.code = self.failure_code
        elif self.code and not self.failure_code:
            self.failure_code = self.code
        elif self.code and self.failure_code and self.code != self.failure_code:
            self.code = self.failure_code
        if self.failure_class == "transient":
            self.retryable = True
        elif self.failure_class is not None:
            self.retryable = False
        return self


class CompanyResearchResponse(BaseModel):
    """Verified research result.

    ``summary`` is nullable: when ``status`` is ``insufficient_evidence``
    (``outcome`` ``INSUFFICIENT_EVIDENCE``) summary/description are null and
    ``sources`` is empty rather than invented.  Legacy fields (``city``,
    ``industry``, ``language``, ``sources``, ``model``) are preserved.
    """

    status: ResearchStatus = "insufficient_evidence"

    outcome: ResearchOutcome = "INSUFFICIENT_EVIDENCE"

    # Retry decision, mirrored in ``diagnostics``.  A 200
    # INSUFFICIENT_EVIDENCE under async_research is always
    # ``retryable=False`` (genuine or permanent); transient async
    # failures are raised as a retryable HTTP error instead.  The
    # synchronous profile keeps returning the structured
    # insufficient outcome, with ``retryable=True`` /
    # ``failure_class="transient"`` when a transient cause produced
    # it, so sync callers can tell the two apart too.
    retryable: bool = False

    failure_class: ResearchFailureClass | None = None

    failure_code: str | None = Field(
        default=None, pattern=r"^[a-z0-9_]+$"
    )

    summary: str | None = None

    description: str | None = None

    inventory_context: str | None = None

    verified_name: str | None = None

    verified_country: str | None = None

    verified_country_code: str | None = None

    verified_city: str | None = None

    verified_activity: str | None = None

    # Mirror of verified_activity under the name persistence uses.
    business_activity: str | None = None

    # MANUAL | VERIFIED | INFERRED | None (no identity established).
    identity_source: str | None = None

    # Per-field verified/inferred/unknown state with official/external/
    # manual strength and claim-to-source indexes + URLs.  Always
    # present, including for INSUFFICIENT_EVIDENCE (fields unknown or
    # manual, never silently absent).
    identity_fields: list[CompanyResearchIdentityField] = Field(
        default_factory=list
    )

    # Convenience mirrors of the verified geo fields for existing consumers.
    country: str | None = None

    country_code: str | None = None

    city: str | None = None
    industry: str | None = None
    language: str | None = None

    claims: list[CompanyResearchClaim] = Field(
        default_factory=list
    )

    unknowns: list[str] = Field(
        default_factory=list
    )

    evidence: list[CompanyResearchEvidence] = Field(
        default_factory=list
    )

    sources: list[str] = Field(
        default_factory=list
    )

    rejected_source_count: int = Field(
        default=0,
        ge=0,
    )

    retrieval_failures: list[str] = Field(
        default_factory=list
    )

    diagnostics: CompanyResearchDiagnostics = Field(
        default_factory=CompanyResearchDiagnostics
    )

    model: str = ""

    @field_validator(
        "summary",
        "description",
        "inventory_context",
        "verified_name",
        "verified_country",
        "verified_city",
        "verified_activity",
        "business_activity",
        "country",
        "city",
        "industry",
        "language",
        mode="before",
    )
    @classmethod
    def _strip_text(cls, value: Any) -> Any:
        return _clean_optional_text(value)

    @field_validator(
        "verified_country_code",
        "country_code",
        mode="before",
    )
    @classmethod
    def _normalise_country_code(cls, value: Any) -> Any:
        return _clean_country_code(value)

    @model_validator(mode="after")
    def _enforce_summary_status_invariant(self) -> "CompanyResearchResponse":
        # A summary exists only for verified research; insufficient
        # evidence always carries summary=null.  This also keeps legacy
        # constructors (summary/sources/model only) coherent.
        if self.summary:
            self.status = "verified"
            self.outcome = "VERIFIED"
            self.retryable = False
            self.failure_class = None
            self.failure_code = None
        else:
            self.status = "insufficient_evidence"
            self.outcome = "INSUFFICIENT_EVIDENCE"
            self.description = None
            if self.failure_class is None:
                # Legacy constructors carry no classification; an
                # unclassified insufficient outcome is the genuine
                # one, never silently retryable.
                self.failure_class = "genuine_insufficient_evidence"
                self.failure_code = (
                    self.failure_code or "insufficient_evidence"
                )
                self.retryable = False
            elif self.failure_class == "transient":
                self.retryable = True
                self.failure_code = (
                    self.failure_code or "transient_failure"
                )
            else:
                self.retryable = False
        # Diagnostics mirror the same decision unless the caller
        # already classified them (they must never disagree).
        if self.diagnostics.failure_class is None:
            self.diagnostics.failure_class = self.failure_class
            self.diagnostics.failure_code = self.failure_code
            self.diagnostics.code = self.failure_code
            self.diagnostics.retryable = self.retryable
        return self


class CompanyQualificationRequest(BaseModel):
    name: str = Field(
        min_length=1
    )

    market: str | None = None
    country: str | None = None
    city: str | None = None
    industry: str | None = None
    language: str | None = None

    research_summary: str = Field(
        min_length=1
    )

    inventory_context: str | None = None


class CompanyQualificationAnalysis(BaseModel):
    score: int = Field(
        ge=0,
        le=100
    )

    reason: str = Field(
        min_length=1
    )


class CompanyQualificationResponse(BaseModel):
    score: int

    level: str

    reason: str

    model: str


class CompanyContactSearchRequest(BaseModel):
    name: str = Field(
        min_length=1
    )

    website: str | None = None
    domain: str | None = None

    market: str | None = None
    country: str | None = None
    city: str | None = None
    industry: str | None = None
    language: str | None = None

    research_summary: str | None = None

    # Evidence URLs already verified by company research.  Official
    # ones are fetched directly (no homepage/about/contact
    # rediscovery); external ones are ignored for official retrieval.
    evidence_urls: list[str] = Field(
        default_factory=list
    )


ContactType = Literal[
    "named_person",
    "department",
    "generic_corporate",
    "phone",
    "whatsapp",
    "contact_form",
]

ContactDepartment = Literal[
    "inventory_warehouse",
    "purchasing",
    "logistics",
    "operations",
    "management",
    "sales",
    "support",
    "generic",
    "other",
]

ContactVerificationStatus = Literal[
    "OFFICIAL_PUBLISHED",
    "EXTERNALLY_CORROBORATED",
    "UNVERIFIED_SUGGESTION",
]

ContactDiscoveryOutcome = Literal[
    "COMPLETED",
    "NO_CONTACTS_FOUND",
    "INSUFFICIENT_EVIDENCE",
]


class ContactChannelProvenance(BaseModel):
    """Verification/source for one contact field.

    Channel-specific on purpose: an officially published
    email never verifies a different phone, WhatsApp number,
    job title or LinkedIn profile.
    """

    verification_status: ContactVerificationStatus = (
        "UNVERIFIED_SUGGESTION"
    )
    source_url: str | None = None
    source_type: str | None = None
    confidence_score: int = Field(default=0, ge=0, le=100)


class CompanyContactCandidate(BaseModel):
    first_name: str = Field(
        min_length=1
    )

    last_name: str | None = None

    job_title: str | None = None

    email: str | None = None
    phone: str | None = None
    linkedin_url: str | None = None

    language: str | None = None

    source_index: int = Field(
        ge=0
    )

    relevance_score: int = Field(
        ge=0,
        le=100
    )


class CompanyContactAnalysis(BaseModel):
    contacts: list[
        CompanyContactCandidate
    ]


class CompanyContactResult(BaseModel):
    """One contact channel; a named person is not required.

    Legacy fields keep their meaning.  ``first_name`` may be ``""``
    for department/generic/phone/WhatsApp/form contacts (``name`` is
    the full published name when a person is known, else null).
    ``verification_status`` states how the channel is evidenced --
    it never claims deliverability.  ``confidence_score`` (evidence
    strength) is separate from ``relevance_score`` (role/department
    fit).  ``evidence`` lists human-readable provenance entries
    naming the source page; ``discovered_at`` is an ISO-8601 UTC
    timestamp string.
    """

    first_name: str = ""
    last_name: str | None = None
    job_title: str | None = None

    email: str | None = None
    phone: str | None = None
    linkedin_url: str | None = None

    language: str | None = None

    source_url: str
    source_type: str

    relevance_score: int = Field(
        default=0,
        ge=0,
        le=100,
    )

    is_primary: bool = False

    contact_type: ContactType = "named_person"
    department: ContactDepartment = "other"
    name: str | None = None
    whatsapp: str | None = None
    contact_form_url: str | None = None
    verification_status: ContactVerificationStatus = (
        "UNVERIFIED_SUGGESTION"
    )
    confidence_score: int = Field(
        default=0,
        ge=0,
        le=100,
    )
    evidence: list[str] = Field(
        default_factory=list
    )
    # field -> provenance for email/phone/whatsapp/
    # contact_form_url/linkedin_url/job_title/name.
    channel_provenance: dict[str, ContactChannelProvenance] = Field(
        default_factory=dict
    )
    discovered_at: str | None = None


class CompanyContactSearchResponse(BaseModel):
    contacts: list[
        CompanyContactResult
    ]

    model: str = ""

    # COMPLETED: at least one contact.  NO_CONTACTS_FOUND: evidence
    # was retrieved/searched and published no usable channel.
    # INSUFFICIENT_EVIDENCE: no official page and no search evidence
    # could be obtained at all.
    outcome: ContactDiscoveryOutcome = "NO_CONTACTS_FOUND"

    # Sanitised counts/codes only (pages retrieved, channels found
    # per source, rejection/failure codes); never raw page content,
    # addresses or exception messages.
    diagnostics: dict[str, Any] = Field(
        default_factory=dict
    )

    @model_validator(mode="after")
    def _derive_outcome(self) -> "CompanyContactSearchResponse":
        if "outcome" not in self.model_fields_set:
            self.outcome = (
                "COMPLETED" if self.contacts else "NO_CONTACTS_FOUND"
            )
        return self