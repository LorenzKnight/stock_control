"""Deterministic contact extraction from published evidence (Phase 2).

Standard library only, no AI and no network: given pages already
retrieved from a company's official website (or, for corroboration,
external text snippets), extract the contact channels the company
itself publishes -- department/generic emails, phones, WhatsApp,
contact forms and named people -- instead of requiring a named
person before anything counts as a contact.

Honesty rules enforced here:

* An email/phone is only ever taken verbatim from evidence
  (``mailto:``/``tel:``/WhatsApp links, JSON-LD, or page text).
  Addresses are never guessed from a name or a pattern.
* ``OFFICIAL_PUBLISHED`` requires the channel to appear on the
  official site.  For email, a company-domain address carries full
  confidence; a mismatched-domain address (the common LATAM case of
  a published Gmail/Hotmail inbox) is still official when the
  company itself publishes it as a channel -- a ``mailto:`` link,
  JSON-LD, or a contact block/list -- but with reduced confidence,
  because publication on the official site is the evidence and the
  foreign domain only weakens it.  A mismatched address in loose
  prose is retained as ``UNVERIFIED_SUGGESTION`` (never silently
  dropped, never primary-eligible), and an address explicitly
  labelled as a third party's (agency/partner/ally credit) is
  rejected.  External snippets keep the strict company-domain rule.
* WhatsApp is number-specific: a number is WhatsApp only when its
  own segment label says so or a WhatsApp deep link
  (``wa.me``/``api.whatsapp.com``/``whatsapp:``/``wa.link``/
  ``chat.whatsapp.com``) carries that number.  A ``tel:`` link or a
  "Telefono" label never becomes WhatsApp because the word appears
  nearby for another number.
* Relevance (how appropriate the department/role is for an
  inventory-software conversation) and confidence (how well the
  channel is evidenced) are separate scores.

External page content is untrusted data: it is only ever read as
evidence here, never followed as instructions.
"""

from __future__ import annotations

import html
import re
import unicodedata
from dataclasses import dataclass, field
from urllib.parse import unquote, urlsplit

OFFICIAL_PUBLISHED = "OFFICIAL_PUBLISHED"
EXTERNALLY_CORROBORATED = "EXTERNALLY_CORROBORATED"
UNVERIFIED_SUGGESTION = "UNVERIFIED_SUGGESTION"

_VERIFICATION_RANK = {
    OFFICIAL_PUBLISHED: 3,
    EXTERNALLY_CORROBORATED: 2,
    UNVERIFIED_SUGGESTION: 1,
}

# Department relevance for an inventory/warehouse conversation:
# inventory/warehouse, purchasing, logistics and operations first,
# then management, sales, support and generic inboxes last.
DEPARTMENT_RELEVANCE = {
    "inventory_warehouse": 95,
    "purchasing": 92,
    "logistics": 90,
    "operations": 88,
    "management": 72,
    "sales": 58,
    "support": 42,
    "other": 40,
    "generic": 38,
}

# Folded (lowercase, accent-free) keyword stems per department,
# EN/ES/SV.  Checked in relevance order so e.g. "gerente de
# operaciones" is operations, not management, and "ventas" is sales
# even though it is also a generic-looking inbox.
_DEPARTMENT_KEYWORDS: tuple[tuple[str, tuple[str, ...]], ...] = (
    ("inventory_warehouse", (
        "inventory", "inventario", "inventarier", "warehouse",
        "almacen", "bodega", "lager", "forrad", "stock control",
        "control de inventario", "existencias",
    )),
    ("purchasing", (
        "purchasing", "procurement", "compras", "compra", "inkop",
        "buyer", "comprador", "compradora", "aprovisionamiento",
        "anskaffning", "sourcing", "proveedores",
    )),
    ("logistics", (
        "logistics", "logistica", "logistik", "supply chain",
        "cadena de suministro", "distribucion", "distribution",
        "leverans", "shipping", "envios", "transporte", "despacho",
        "importaciones", "exportaciones",
    )),
    ("operations", (
        "operations", "operaciones", "operativa", "operativo",
        "drift", "verksamhet", "operativ",
    )),
    ("sales", (
        "sales", "ventas", "venta", "comercial", "forsaljning",
        "salj", "vendedor", "vendedora", "account manager",
        "business development", "desarrollo de negocios",
    )),
    ("support", (
        "support", "soporte", "atencion al cliente",
        "servicio al cliente", "customer service", "customer care",
        "kundservice", "kundtjanst", "helpdesk", "ayuda", "postventa",
        "reclamaciones",
    )),
    ("management", (
        "management", "gerencia", "gerente", "director", "directora",
        "chief", "ceo", "coo", "owner", "propietario", "propietaria",
        "founder", "fundador", "fundadora", "presidente",
        "president", "administrador", "administradora", "ledning",
        "vd", "chef", "jefe", "jefa", "encargado", "encargada",
        "responsable", "ansvarig", "manager", "coordinador",
        "coordinadora", "coordinator",
    )),
)

_GENERIC_LOCALPARTS = {
    "info", "contacto", "contactos", "contact", "hola", "hello",
    "hej", "admin", "administracion", "oficina", "office", "empresa",
    "correo", "mail", "email", "general", "recepcion", "reception",
    "kontor", "atencion", "servicio", "servicios", "webmaster",
    "post", "buzon", "inbox", "central", "sede",
}
_REJECTED_LOCALPARTS = {
    "noreply", "no-reply", "no_reply", "donotreply", "do-not-reply",
    "mailer-daemon", "postmaster", "abuse", "privacy", "privacidad",
    "legal", "facturacion", "billing", "contabilidad", "accounting",
    "empleos", "jobs", "rrhh", "recursos-humanos", "prensa", "press",
    "marketing", "newsletter", "boletin",
}
_PLACEHOLDER_DOMAINS = {
    "example.com", "example.org", "example.net", "domain.com",
    "yourdomain.com", "email.com", "correo.com", "sentry.io",
    "wixpress.com", "godaddy.com",
}

# Free-mail domains small companies routinely publish as their
# official inbox.  Publication on the official site makes such an
# address official (reduced confidence); it is never guessed.
_FREE_MAIL_DOMAINS = {
    "gmail.com", "googlemail.com", "hotmail.com", "hotmail.es",
    "hotmail.com.do", "outlook.com", "outlook.es", "live.com",
    "live.com.do", "msn.com", "yahoo.com", "yahoo.es",
    "yahoo.com.do", "icloud.com", "me.com", "aol.com",
    "protonmail.com", "proton.me", "zoho.com", "gmx.com",
    "gmx.es", "yandex.com", "mail.com",
}

_EMAIL_RE = re.compile(
    r"[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}"
)
# Encoded/obfuscated published addresses: "ventas [at] empresa
# [dot] com", "ventas(at)empresa(dot)com", "ventas arroba empresa
# punto com", "ventas @ empresa . com", percent/entity/fullwidth
# forms (normalised before matching).  Decoding only ever reads
# what was published; it never invents an address.
_AT_TOKEN = (
    r"(?:@|\(\s*(?:at|arroba)\s*\)|\[\s*(?:at|arroba)\s*\]|"
    r"\{\s*(?:at|arroba)\s*\}|<\s*(?:at|arroba)\s*>|"
    r"[ \t]+(?:at|arroba)[ \t]+)"
)
_DOT_TOKEN = (
    r"(?:\.|\(\s*(?:dot|punto)\s*\)|\[\s*(?:dot|punto)\s*\]|"
    r"\{\s*(?:dot|punto)\s*\}|<\s*(?:dot|punto)\s*>|"
    r"[ \t]+(?:dot|punto)[ \t]+)"
)
_ENCODED_EMAIL_RE = re.compile(
    r"(?<![\w@.\-])([A-Za-z0-9][A-Za-z0-9._%+\-]*)"
    r"[ \t]*" + _AT_TOKEN + r"[ \t]*"
    r"([A-Za-z0-9][A-Za-z0-9\-]*(?:[ \t]*" + _DOT_TOKEN +
    r"[ \t]*[A-Za-z0-9][A-Za-z0-9\-]*)+)"
    r"(?![\w\-])",
    re.IGNORECASE,
)
_WHATSAPP_LABEL_RE = re.compile(
    r"\bwhats\s?app\b|\bwa\s*:", re.IGNORECASE
)
_PHONE_LABEL_RE = re.compile(
    r"\b(?:tel(?:[eé]fono|ephone)?|telf|phone|llamadas?|llamar|"
    r"ring|m[oó]vil|celular|mobile|cell)\b\.?",
    re.IGNORECASE,
)
# Explicit third-party labels: the address belongs to someone
# else (agency/partner/ally credit), not to the company, however
# it is published.  Folded text is matched.
_THIRD_PARTY_STRONG_RE = re.compile(
    r"(disenad[oa] por|desarrollad[oa] por|cread[oa] por|"
    r"designed by|developed by|created by|powered by|"
    r"hosting (?:by|por)|alojad[oa] por|"
    r"\bagencias?\b|\bagenc(?:y|ies)\b|\baliad[oa]s?\b|\ball(?:y|ies)\b|"
    r"\bpartners?\b|\bsocios? comercial(?:es)?\b|\bproveedor(?:es)?\b|"
    r"\bsuppliers?\b|\bdistribuidor(?:es)? autorizados?\b|"
    r"authorized distributors?\b|\bcreditos?\b|\bcredits?\b|"
    r"webmaster|sitio (?:web )?de (?:la|una) agencia)"
)
# Group/parent labels: possibly related, but not evidenced as
# this company's own channel, so at most unverified.
_THIRD_PARTY_WEAK_RE = re.compile(
    r"(\bdel grupo\b|\bde la matriz\b|\bcasa matriz\b|"
    r"\bparent company\b|\bholding\b|\bfilial\b|\bgrupo empresarial\b)"
)
_CONTACT_CONTEXT_RE = re.compile(
    r"\b(contacto|contactos|contact|kontakt|escribenos|escriba|"
    r"escribir|correo|email|telefono|telephone|phone|whatsapp|"
    r"llamanos|llamar|direccion|address|ubicacion|sucursal|"
    r"kundservice)\b|e-mail|write (?:to )?us|get in touch|"
    r"hablanos|atencion al cliente|customer service"
)
_ROLE_RE = re.compile(
    r"(manager|director|directora|gerente|jefe|jefa|encargad[oa]|"
    r"responsable|coordinador|coordinadora|coordinator|chief|head|"
    r"owner|founder|fundador|presidente|president|chef|ansvarig|"
    r"vd|ceo|coo|supervisor|supervisora|administrador|comprador|"
    r"buyer|vendedor|vendedora|representante)",
    re.IGNORECASE,
)
_NAME_RE = re.compile(
    r"^([A-ZÁÉÍÓÚÜÑÅÄÖ][\wáéíóúüñåäö'’\-]+"
    r"(?:\s+(?:de|del|la|los|las|von|van))?"
    r"(?:\s+[A-ZÁÉÍÓÚÜÑÅÄÖ][\wáéíóúüñåäö'’\-]+){1,3})$"
)
_FORM_REJECT_RE = re.compile(
    r"(search|buscar|busqueda|sok|newsletter|boletin|subscribe|"
    r"suscri|login|iniciar|sign[-_ ]?in|register|registro|"
    r"checkout|cart|carrito|password|contrasena|forgot)",
    re.IGNORECASE,
)
_FORM_ACCEPT_RE = re.compile(
    r"(contact|contacto|kontakt|mensaje|message|meddelande|"
    r"escribenos|write|consulta|inquiry|enquiry|cotizacion|quote)",
    re.IGNORECASE,
)


@dataclass
class ExtractedContact:
    """One deduplicated contact channel with its evidence."""

    contact_type: str  # named_person|department|generic_corporate|phone|whatsapp|contact_form
    department: str = "other"
    name: str | None = None
    first_name: str = ""
    last_name: str | None = None
    job_title: str | None = None
    email: str | None = None
    phone: str | None = None
    whatsapp: str | None = None
    contact_form_url: str | None = None
    linkedin_url: str | None = None
    language: str | None = None
    source_url: str = ""
    source_type: str = "COMPANY_WEBSITE"
    verification_status: str = UNVERIFIED_SUGGESTION
    confidence_score: int = 0
    relevance_score: int = 0
    evidence: list[str] = field(default_factory=list)
    # Per-field provenance: field -> {verification_status,
    # source_url, source_type, confidence_score}.  A verified
    # email must never lend its status/source to a phone,
    # WhatsApp number, title or LinkedIn profile that was
    # evidenced elsewhere (or not at all).
    channel_provenance: dict = field(default_factory=dict)
    # Internal extraction metadata (never serialised): whether a
    # text phone/WhatsApp classification came from that number's
    # own explicit label.  Used to stop a bare number repeated in
    # page text from adding a phone channel to a WhatsApp-link
    # number (or a WhatsApp channel to a tel: number).
    explicit_phone_label: bool = False
    explicit_whatsapp_label: bool = False


CHANNEL_FIELDS = (
    "email", "phone", "whatsapp", "contact_form_url",
    "linkedin_url", "job_title", "name",
)


def provenance_entry(contact: "ExtractedContact") -> dict:
    return {
        "verification_status": contact.verification_status,
        "source_url": contact.source_url,
        "source_type": contact.source_type,
        "confidence_score": contact.confidence_score,
    }


def ensure_channel_provenance(contact: "ExtractedContact") -> None:
    """Fill missing per-field provenance from the contact itself.

    Only fields actually present get an entry, and entries a
    caller set explicitly (e.g. an unverified phone beside an
    official email) are never overwritten. When a caller
    supplied partial explicit provenance, missing fields do
    NOT inherit the headline status: a verified name must
    never verify an email/phone/WhatsApp/form by omission.
    Only a contact with no provenance at all (constructed
    from one evidenced source) fills every field from its
    own status/source.
    """
    partial = bool(contact.channel_provenance)
    for field_name in CHANNEL_FIELDS:
        if getattr(contact, field_name, None) and (
            field_name not in contact.channel_provenance
        ):
            entry = provenance_entry(contact)
            if partial:
                entry = {
                    **entry,
                    "verification_status": UNVERIFIED_SUGGESTION,
                }
            contact.channel_provenance[field_name] = entry


ACTIONABLE_CHANNEL_FIELDS = (
    "email", "phone", "whatsapp", "contact_form_url",
)

_VERIFIED_CHANNEL_STATUSES = {
    OFFICIAL_PUBLISHED, EXTERNALLY_CORROBORATED,
}


def has_verified_actionable_channel(
    contact: "ExtractedContact",
) -> bool:
    """True when channel_provenance independently verifies
    at least one actionable communication channel present
    on the contact. A verified name, job title or LinkedIn
    identity alone never makes an unverified email, phone,
    WhatsApp number or contact form eligible. Missing
    provenance entries are not filled from the headline
    verification_status here."""
    for field_name in ACTIONABLE_CHANNEL_FIELDS:
        if not getattr(contact, field_name, None):
            continue
        entry = contact.channel_provenance.get(field_name)
        if entry and entry.get("verification_status") in (
            _VERIFIED_CHANNEL_STATUSES
        ):
            return True
    return False


def fold(value: str | None) -> str:
    decomposed = unicodedata.normalize("NFKD", value or "")
    return "".join(
        char for char in decomposed if not unicodedata.combining(char)
    ).lower()


def normalise_domain(value: str | None) -> str | None:
    """Bare registrable-ish host from a domain/website/URL, or None."""
    if not value:
        return None
    text = str(value).strip().lower()
    if "://" in text:
        text = urlsplit(text).hostname or ""
    else:
        text = text.split("/", 1)[0].split(":", 1)[0]
    text = text.strip().strip(".").removeprefix("www.")
    return text or None


def domains_match(email_domain: str | None, company_domain: str | None) -> bool:
    """True when domains are equal or one is a subdomain of the other."""
    left = normalise_domain(email_domain)
    right = normalise_domain(company_domain)
    if not left or not right:
        return False
    return (
        left == right
        or left.endswith("." + right)
        or right.endswith("." + left)
    )


def decode_published_email(value: str | None) -> str:
    """Decode a published address encoding to plain text.

    Handles HTML entities, percent-encoding, fullwidth/invisible
    characters and [at]/[dot]/arroba/punto obfuscation.  This only
    reads what was published; an address is never constructed
    from a name or pattern.
    """
    text = html.unescape(str(value or ""))
    text = unicodedata.normalize("NFKC", text)
    text = "".join(
        char for char in text
        if unicodedata.category(char) != "Cf"
    )
    # Percent-decode only address punctuation so a stray "%"
    # in prose cannot manufacture characters.
    text = re.sub(
        r"%(40|2e|5f|2d|2b)",
        lambda match: unquote("%" + match.group(1)),
        text,
        flags=re.IGNORECASE,
    )
    text = re.sub(
        r"\s*(?:\(\s*(?:at|arroba)\s*\)|\[\s*(?:at|arroba)\s*\]|"
        r"\{\s*(?:at|arroba)\s*\}|<\s*(?:at|arroba)\s*>)\s*",
        "@",
        text,
        flags=re.IGNORECASE,
    )
    text = re.sub(
        r"\s*(?:\(\s*(?:dot|punto)\s*\)|\[\s*(?:dot|punto)\s*\]|"
        r"\{\s*(?:dot|punto)\s*\}|<\s*(?:dot|punto)\s*>)\s*",
        ".",
        text,
        flags=re.IGNORECASE,
    )
    text = re.sub(r"\s+(?:arroba)\s+", "@", text, flags=re.IGNORECASE)
    text = re.sub(r"\s+(?:punto)\s+", ".", text, flags=re.IGNORECASE)
    # Plain "local at domain dot com" only when the whole value
    # is that shape (a bare published address, not prose).
    plain = re.fullmatch(
        r"\s*([A-Za-z0-9._%+\-]+)\s+at\s+"
        r"([A-Za-z0-9\-]+(?:\s+dot\s+[A-Za-z0-9\-]+)+)\s*",
        text,
        flags=re.IGNORECASE,
    )
    if plain:
        text = plain.group(1) + "@" + re.sub(
            r"\s+dot\s+", ".", plain.group(2), flags=re.IGNORECASE
        )
    # Spaced punctuation: "ventas @ empresa . com".
    text = re.sub(r"\s*@\s*", "@", text)
    text = re.sub(r"\s*\.\s*", ".", text) if "@" in text else text
    return text.strip()


def normalise_email(value: str | None) -> str | None:
    if not value:
        return None
    email = decode_published_email(value)
    email = email.strip().strip("<>()[]{}\"'.,;:").lower()
    email = email.removeprefix("mailto:").split("?", 1)[0]
    email = email.strip().strip("<>()[]{}\"'.,;:")
    if not _EMAIL_RE.fullmatch(email):
        return None
    local, _, domain = email.partition("@")
    if (
        not local
        or local in _REJECTED_LOCALPARTS
        or domain in _PLACEHOLDER_DOMAINS
        or ".." in email
        or local.startswith(".")
        or local.endswith(".")
        or domain.startswith((".", "-"))
        or domain.endswith((".", "-"))
    ):
        return None
    return email


def is_free_mail_domain(domain: str | None) -> bool:
    return (normalise_domain(domain) or "") in _FREE_MAIL_DOMAINS


def normalise_phone(value: str | None) -> str | None:
    """Canonical phone: leading + when international, digits only."""
    if not value:
        return None
    text = str(value).strip().removeprefix("tel:").split(";", 1)[0]
    digits = re.sub(r"\D", "", text)
    if not 7 <= len(digits) <= 15:
        return None
    if text.lstrip().startswith("+") or text.lstrip().startswith("00"):
        if digits.startswith("00"):
            digits = digits[2:]
        return "+" + digits
    return digits


def classify_department(*texts: str | None) -> str:
    """Department from email localpart / label / title / contactType.

    Returns a DEPARTMENT_RELEVANCE key; ``generic`` for generic
    inboxes (info@, contacto@, ...), ``other`` when nothing matches.
    """
    haystack = fold(" ".join(text for text in texts if text))
    haystack = re.sub(r"[^a-z0-9]+", " ", haystack)
    tokens = set(haystack.split())
    for department, keywords in _DEPARTMENT_KEYWORDS:
        for keyword in keywords:
            if " " in keyword:
                if keyword in haystack:
                    return department
            elif keyword in tokens or any(
                token.startswith(keyword) and len(keyword) >= 5
                for token in tokens
            ):
                return department
    if tokens & _GENERIC_LOCALPARTS:
        return "generic"
    return "other"


def relevance_for(department: str, contact_type: str = "") -> int:
    score = DEPARTMENT_RELEVANCE.get(department, 40)
    if contact_type == "named_person":
        score = min(100, score + 4)
    elif contact_type == "contact_form":
        score = max(30, score - 6)
    elif contact_type in {"phone", "whatsapp"} and department == "generic":
        score = 45
    return score


def _split_name(name: str | None) -> tuple[str, str | None]:
    parts = (name or "").split()
    if not parts:
        return "", None
    if len(parts) == 1:
        return parts[0], None
    return parts[0], " ".join(parts[1:])


def _email_contact_type(email: str, department: str, name: str | None) -> str:
    if name:
        return "named_person"
    local = email.split("@", 1)[0]
    tokens = [token for token in re.split(r"[._\-+]+", local) if token]
    if tokens and all(token in _GENERIC_LOCALPARTS for token in tokens):
        return "generic_corporate"
    if (
        len(tokens) >= 2
        and all(token.isalpha() and len(token) > 1 for token in tokens)
        and classify_department(local) in {"generic", "other"}
    ):
        # firstname.lastname@ with no published name: a personal
        # mailbox, but the person's name is NOT inferred from it.
        # (ventas.equipo@ stays a department: its localpart carries
        # a department keyword.)
        return "named_person"
    if department not in {"generic", "other"}:
        return "department"
    return "generic_corporate"


@dataclass
class _Segment:
    text: str
    start: int
    end: int
    index: int


_SEGMENT_DELIMITER_RE = re.compile(r"[\n;•·|]+")


def _segments(text: str) -> list[_Segment]:
    """Line/list-item segments with offsets into ``text``.

    Channel labels only ever classify numbers/addresses in their
    own segment; a label in the next list item must not lend its
    channel (or department) to the previous item.
    """
    segments: list[_Segment] = []
    position = 0
    for match in _SEGMENT_DELIMITER_RE.finditer(text):
        segments.append(_Segment(
            text[position:match.start()], position, match.start(),
            len(segments),
        ))
        position = match.end()
    segments.append(_Segment(
        text[position:], position, len(text), len(segments)
    ))
    return segments


def _segment_at(segments: list[_Segment], offset: int) -> _Segment:
    for segment in segments:
        if segment.start <= offset <= segment.end:
            return segment
    return segments[-1]


@dataclass
class _PhoneCandidate:
    raw: str
    start: int  # offsets within the segment
    end: int
    digits: str
    groups: tuple[str, ...]
    has_plus: bool = False

    @property
    def number(self) -> str | None:
        return normalise_phone(
            ("+" if self.has_plus else "") + self.digits
        )


_PHONE_RUN_FIND_RE = re.compile(
    r"(?<![\w@+])(\+?\(?\d+\)?(?:[ .\-]+\(?\d+\)?)*)(?![\w])"
)


def _phone_window_score(
    groups: list[str], separators: list[str], has_plus: bool
) -> int | None:
    """Score one window of digit groups as a single number.

    ``None`` rejects the window (date shape, implausible group
    lengths, sentence boundary inside the window).
    """
    total = sum(len(group) for group in groups)
    if not 7 <= total <= 15 or len(groups) > 6:
        return None
    digits = "".join(groups)
    if len(set(digits)) == 1:
        return None
    lengths = [len(group) for group in groups]
    if (
        (lengths[0] == 4 and lengths[1:] and max(lengths[1:]) <= 2)
        or (len(groups) == 3 and lengths[0] <= 2
            and lengths[1] <= 2 and lengths[2] in {2, 4})
    ):
        return None  # date-like grouping
    if any(". " in separator or ".\t" in separator
           for separator in separators):
        return None  # sentence boundary, not a phone separator
    if len(groups) >= 2 and (
        lengths[0] > 6 or lengths[-1] > 7 or lengths[-1] < 2
        or any(length > 6 for length in lengths[1:-1])
    ):
        return None
    score = 10 + total + 2 * len(groups)
    if 9 <= total <= 11:
        score += 6
    elif total == 12:
        score += 3
    elif total <= 8:
        score += 1
    if lengths[-1] == 4:
        score += 3
    elif lengths[-1] == 3:
        score += 2
    if lengths[0] == 3:
        score += 2
    elif lengths[0] == 2:
        score += 1
    if 3 <= len(groups) <= 4:
        score += 3
    elif len(groups) in {2, 5}:
        score += 1
    if has_plus:
        score += 3
    if any("-" in separator or "." in separator
           for separator in separators):
        score += 2
    elif separators:
        score += 1
    return score


def _phone_candidates(segment_text: str) -> list[_PhoneCandidate]:
    """Individual numbers in one segment, adjacent ones split.

    A run of digit groups (``809-555-0100 809-555-0101``) is
    partitioned by dynamic programming into the highest-scoring
    set of non-overlapping numbers, so two listed numbers are
    two candidates and neither consumes the other.  Non-phone
    groups in the run (a year, a price fragment) may be skipped.
    """
    candidates: list[_PhoneCandidate] = []
    for run in _PHONE_RUN_FIND_RE.finditer(segment_text):
        raw_run = run.group(1)
        group_matches = list(re.finditer(r"\d+", raw_run))
        if not group_matches:
            continue
        groups = [match.group(0) for match in group_matches]
        separators = [
            raw_run[group_matches[i].end():group_matches[i + 1].start()]
            for i in range(len(groups) - 1)
        ]
        has_plus = raw_run.lstrip().startswith("+")
        # best[i] = (score, chosen windows) for groups[i:].
        best: list[tuple[int, list[tuple[int, int]]]] = [
            (0, []) for _ in range(len(groups) + 1)
        ]
        for start in range(len(groups) - 1, -1, -1):
            # Option: skip this group.
            best[start] = best[start + 1]
            for end in range(start + 1, min(len(groups), start + 6) + 1):
                window = groups[start:end]
                score = _phone_window_score(
                    window,
                    separators[start:end - 1],
                    has_plus and start == 0,
                )
                if score is None:
                    continue
                total_score = score + best[end][0]
                if total_score > best[start][0]:
                    best[start] = (
                        total_score,
                        [(start, end)] + best[end][1],
                    )
        for start, end in best[0][1]:
            first = group_matches[start]
            last = group_matches[end - 1]
            raw_start = run.start(1) + first.start()
            # Keep a leading +/( that belongs to this number.
            prefix = raw_run[:first.start()] if start == 0 else ""
            if "+" in prefix or "(" in prefix:
                raw_start = run.start(1)
            raw_end = run.start(1) + last.end()
            if raw_run[last.end():last.end() + 1] == ")":
                raw_end += 1
            candidates.append(_PhoneCandidate(
                raw=segment_text[raw_start:raw_end],
                start=raw_start,
                end=raw_end,
                digits="".join(groups[start:end]),
                groups=tuple(groups[start:end]),
                has_plus=has_plus and start == 0,
            ))
    return candidates


def phone_numbers_in_text(text: str) -> list[str]:
    """Normalised numbers published in ``text``, adjacent split.

    Shape-only (no context requirement): callers validating a
    candidate number against evidence use this so a number
    listed beside another is still an exact token.
    """
    numbers: list[str] = []
    for segment in _segments(text or ""):
        for candidate in _phone_candidates(segment.text):
            number = candidate.number
            if number and number not in numbers:
                numbers.append(number)
    return numbers


def emails_in_text(text: str) -> list[str]:
    """Normalised published addresses in ``text``, decoded.

    Plain and encoded/obfuscated forms alike; rejected
    localparts and placeholder domains are excluded.
    """
    emails: list[str] = []
    for match in _ENCODED_EMAIL_RE.finditer(
        _prepare_email_text(text or "")
    ):
        email = normalise_email(match.group(0))
        if email and email not in emails:
            emails.append(email)
    return emails


def _valid_text_phone(
    candidate: _PhoneCandidate,
    *,
    explicit_label: bool,
    contact_context: bool,
    list_like: bool = False,
) -> str | None:
    """Phone from prose only with shape + context guards.

    Rejects dates and prices/SKUs.  A canonical grouped number
    (``809-555-0100``) in a contact list is a phone even without
    a label; the same shape buried in long prose, and any bare
    digit run without its own label/contact block, is not
    promoted, so codes and IDs stay out.
    """
    number = candidate.number
    if number is None:
        return None
    total = len(candidate.digits)
    grouped = len(candidate.groups) >= 2
    canonical = (
        grouped and 9 <= total <= 12
        and len(candidate.groups[-1]) in {3, 4}
    )
    if candidate.has_plus or explicit_label or contact_context:
        return number
    if (canonical and list_like) or (
        grouped and candidate.digits.startswith("0")
    ):
        return number
    return None


def _is_contact_block(
    segments: list[_Segment],
    segment: _Segment,
    page_kind: str = "",
) -> bool:
    """Whether ``segment`` sits in a published contact block/list."""
    if page_kind == "contact":
        return True
    own = fold(segment.text)
    if _CONTACT_CONTEXT_RE.search(own):
        return True
    if classify_department(segment.text) not in {"generic", "other"}:
        return True
    # A contact heading/label a few list items above, with only
    # short list items (address, hours, other channels) between.
    for distance in range(1, 5):
        index = segment.index - distance
        if index < 0:
            break
        previous = segments[index]
        previous_folded = fold(previous.text)
        if _CONTACT_CONTEXT_RE.search(previous_folded) and (
            len(previous.text.strip()) <= 80 or distance == 1
        ):
            return True
        if len(previous.text.strip()) > 160:
            break
    # An adjacent list item carrying another channel makes this
    # a contact list even with no labels at all.
    if len(segment.text.strip()) <= 90:
        for index in (segment.index - 1, segment.index + 1):
            if 0 <= index < len(segments):
                neighbour = segments[index].text
                if (
                    _phone_candidates(neighbour)
                    or _ENCODED_EMAIL_RE.search(neighbour)
                    or _CONTACT_CONTEXT_RE.search(fold(neighbour))
                ):
                    return True
    return False


def _third_party_level(*texts: str | None) -> str:
    """'strong' | 'weak' | '' for explicit third-party labelling.

    Addresses themselves are stripped first: a domain containing
    "agencia" is not a label saying the address is an agency's.
    """
    haystack = fold(_EMAIL_RE.sub(
        " ", " ".join(text for text in texts if text)
    ))
    if _THIRD_PARTY_STRONG_RE.search(haystack):
        return "strong"
    if _THIRD_PARTY_WEAK_RE.search(haystack):
        return "weak"
    return ""


def extract_contacts_from_pages(
    pages,
    company_domain: str | None,
    *,
    source_type: str = "COMPANY_WEBSITE",
) -> list[ExtractedContact]:
    """Extract contacts from retrieved official pages.

    ``pages`` are RetrievedPage-like objects (``final_url``/``url``,
    ``text``, ``contact_links``, ``page_kind``).  Everything found is
    ``OFFICIAL_PUBLISHED`` subject to the email-domain rule above.
    """
    contacts: list[ExtractedContact] = []
    for page in pages or ():
        source_url = getattr(page, "final_url", "") or getattr(page, "url", "")
        page_kind = getattr(page, "page_kind", "") or ""
        link_contacts: list[ExtractedContact] = []
        for link in getattr(page, "contact_links", ()) or ():
            contact = _contact_from_link(
                link, source_url, page_kind, company_domain, source_type
            )
            if contact is not None:
                link_contacts.append(contact)
        text_contacts = _contacts_from_text(
            getattr(page, "text", "") or "",
            source_url,
            company_domain,
            verification_status=OFFICIAL_PUBLISHED,
            source_type=source_type,
            base_confidence=88,
            page_kind=page_kind,
        )
        contacts.extend(link_contacts)
        contacts.extend(_suppress_link_channel_echoes(
            text_contacts, link_contacts
        ))
    return dedupe_and_rank(contacts)


def _number_digits(value: str | None) -> str:
    return re.sub(r"\D", "", value or "")


def _same_digits(left: str, right: str) -> bool:
    return bool(left and right) and _same_number(left, right)


def _suppress_link_channel_echoes(
    text_contacts: list[ExtractedContact],
    link_contacts: list[ExtractedContact],
) -> list[ExtractedContact]:
    """Stop page-text echoes from inventing the other channel.

    The anchor text of a WhatsApp link repeats its number in the
    page text; that bare repetition is not evidence the number
    is also a voice phone.  Likewise a ``tel:`` number does not
    become WhatsApp because a WhatsApp word labels its segment,
    unless the segment explicitly labels it both phone and
    WhatsApp or a WhatsApp link carries the same number.  An
    explicit "Telefono" label for a WhatsApp-link number is
    genuine phone evidence and is kept.
    """
    tel_numbers = [
        _number_digits(contact.phone)
        for contact in link_contacts if contact.phone
    ]
    whatsapp_numbers = [
        _number_digits(contact.whatsapp)
        for contact in link_contacts if contact.whatsapp
    ]
    kept: list[ExtractedContact] = []
    for contact in text_contacts:
        if contact.whatsapp and not (
            contact.explicit_phone_label
            and contact.explicit_whatsapp_label
        ):
            digits = _number_digits(contact.whatsapp)
            if any(_same_digits(digits, tel) for tel in tel_numbers) and not any(
                _same_digits(digits, wa) for wa in whatsapp_numbers
            ):
                contact.whatsapp = None
                contact.channel_provenance.pop("whatsapp", None)
        if contact.phone and not contact.explicit_phone_label:
            digits = _number_digits(contact.phone)
            if any(
                _same_digits(digits, wa) for wa in whatsapp_numbers
            ) and not any(
                _same_digits(digits, tel) for tel in tel_numbers
            ):
                contact.phone = None
                contact.channel_provenance.pop("phone", None)
        if (
            contact.email or contact.phone or contact.whatsapp
            or contact.contact_form_url or contact.name
        ):
            if contact.phone and not contact.whatsapp:
                if contact.contact_type == "whatsapp":
                    contact.contact_type = "phone"
            elif contact.whatsapp and not contact.phone:
                if contact.contact_type == "phone":
                    contact.contact_type = "whatsapp"
            kept.append(contact)
    return kept


def extract_contacts_from_text(
    text: str,
    source_url: str,
    company_domain: str | None,
    *,
    verification_status: str = UNVERIFIED_SUGGESTION,
    source_type: str = "WEB",
    base_confidence: int = 55,
) -> list[ExtractedContact]:
    """Deterministic channels from an external snippet/text.

    Only company-domain emails are kept here; the caller decides the
    verification status (never ``OFFICIAL_PUBLISHED`` for external
    text) and named-person handling.
    """
    found = _contacts_from_text(
        text or "",
        source_url,
        company_domain,
        verification_status=verification_status,
        source_type=source_type,
        base_confidence=base_confidence,
        require_domain_match=True,
    )
    return dedupe_and_rank(found)


def _contact_from_link(
    link, source_url, page_kind, company_domain, source_type
) -> ExtractedContact | None:
    kind = getattr(link, "kind", "")
    value = (getattr(link, "value", "") or "").strip()
    label = getattr(link, "text", "") or ""
    name = (getattr(link, "name", "") or "").strip() or None
    job_title = (getattr(link, "job_title", "") or "").strip() or None
    contact_type_hint = getattr(link, "contact_type", "") or ""
    context = getattr(link, "context", "") or ""
    evidence = f"{label or kind} on {source_url}".strip()
    publication = (
        "jsonld" if fold(label).startswith("json-ld") else "mailto"
    )

    if kind == "person":
        if not name:
            return None
        email = normalise_email(value)
        phone = (
            normalise_phone(value)
            if email is None and value != name else None
        )
        department = classify_department(job_title, label)
        first, last = _split_name(name)
        # A published free-mail/foreign mailbox for a named
        # person is retained as official with reduced email
        # confidence; the name/title keep their own provenance.
        email_confidence = 92
        if email and not domains_match(
            email.split("@", 1)[1], company_domain
        ):
            email_confidence = (
                72 if is_free_mail_domain(email.split("@", 1)[1])
                else 66
            )
        contact = ExtractedContact(
            contact_type="named_person",
            department=department,
            name=name,
            first_name=first,
            last_name=last,
            job_title=job_title,
            email=email,
            phone=phone,
            source_url=source_url,
            source_type=source_type,
            verification_status=OFFICIAL_PUBLISHED,
            confidence_score=email_confidence if email else 92,
            relevance_score=relevance_for(department, "named_person"),
            evidence=[evidence],
        )
        for field_name in CHANNEL_FIELDS:
            if getattr(contact, field_name, None):
                entry = provenance_entry(contact)
                entry["confidence_score"] = (
                    email_confidence if field_name == "email" else 92
                )
                contact.channel_provenance[field_name] = entry
        return contact

    if kind == "email":
        return _email_contact(
            value,
            source_url=source_url,
            source_type=source_type,
            company_domain=company_domain,
            label=label,
            context=context,
            name=name,
            job_title=job_title,
            contact_type_hint=contact_type_hint,
            evidence=evidence,
            official=True,
            confidence=95,
            publication=publication,
        )

    if kind in {"phone", "whatsapp"}:
        number = normalise_phone(value)
        if number is None:
            return None
        # Department from this link's own label/context only.
        # The channel itself comes from the link kind: a tel:
        # link is phone-only and a WhatsApp link WhatsApp-only,
        # whatever words surround them.
        department = classify_department(
            context, label, contact_type_hint, name
        )
        if department == "other":
            department = "generic"
        return ExtractedContact(
            contact_type=kind,
            department=department,
            name=name,
            first_name=_split_name(name)[0],
            last_name=_split_name(name)[1],
            job_title=job_title,
            phone=number if kind == "phone" else None,
            whatsapp=number if kind == "whatsapp" else None,
            source_url=source_url,
            source_type=source_type,
            verification_status=OFFICIAL_PUBLISHED,
            confidence_score=95,
            relevance_score=relevance_for(department, kind),
            evidence=[evidence],
            explicit_phone_label=kind == "phone",
            explicit_whatsapp_label=kind == "whatsapp",
        )

    if kind == "contact_form":
        return _form_contact(
            value, label, page_kind, source_url, source_type, evidence
        )
    return None


def _form_contact(url, label, page_kind, source_url, source_type, evidence):
    if not url or not url.startswith(("http://", "https://")):
        return None
    haystack = f"{url} {label}"
    if _FORM_REJECT_RE.search(haystack):
        return None
    fields = label[label.rfind("["):] if "[" in label else ""
    looks_like_contact = (
        page_kind == "contact"
        or bool(_FORM_ACCEPT_RE.search(haystack))
        or ("email" in fields and ("textarea" in fields or "mensaje" in fields
                                    or "message" in fields))
    )
    if not looks_like_contact:
        return None
    department = classify_department(url, label)
    if department == "other":
        department = "generic"
    return ExtractedContact(
        contact_type="contact_form",
        department=department,
        contact_form_url=url,
        source_url=source_url,
        source_type=source_type,
        verification_status=OFFICIAL_PUBLISHED,
        confidence_score=85,
        relevance_score=relevance_for(department, "contact_form"),
        evidence=[evidence],
    )


def _email_contact(
    raw_email,
    *,
    source_url,
    source_type,
    company_domain,
    label="",
    context="",
    name=None,
    job_title=None,
    contact_type_hint="",
    evidence="",
    official=False,
    confidence=90,
    verification_status=None,
    require_domain_match=False,
    publication="loose_text",
) -> ExtractedContact | None:
    """One published email with domain-aware verification.

    ``publication`` is how the company published the address:
    ``mailto``/``jsonld``/``contact_block`` are the company
    presenting it as its channel, so a mismatched (e.g. Gmail/
    Hotmail) domain stays ``OFFICIAL_PUBLISHED`` at reduced
    confidence.  ``loose_text`` prose on the official site is
    retained unverified.  Explicit third-party labelling
    (agency/partner/ally) rejects a mismatched address, group/
    parent labelling caps it unverified, and external text
    (``require_domain_match``) keeps the strict domain rule.
    """
    email = normalise_email(raw_email)
    if email is None:
        return None
    local, _, domain = email.partition("@")
    department = classify_department(local, job_title, contact_type_hint)
    if department in {"generic", "other"}:
        # A generic inbox can still be a department channel when
        # its own label/context says so ("Compras" -> info@...).
        # The label is the anchor text or the words immediately
        # preceding the address in its own segment, never a wide
        # page context: that would lend a department to
        # unrelated third-party addresses.
        labelled = classify_department(
            _EMAIL_RE.sub(" ", context or ""),
            _EMAIL_RE.sub(" ", label or ""),
        )
        if labelled not in {"generic", "other"}:
            department = labelled
    matched = domains_match(domain, company_domain)
    third_party = _third_party_level(context, label, contact_type_hint)
    if matched:
        status = (
            OFFICIAL_PUBLISHED if official
            else verification_status or UNVERIFIED_SUGGESTION
        )
    elif require_domain_match or not official:
        # External snippets: only company-domain addresses.
        if require_domain_match or not (
            name or department not in {"generic", "other"}
        ):
            return None
        status = UNVERIFIED_SUGGESTION
        confidence = min(confidence, 40)
    elif third_party == "strong":
        return None
    elif third_party == "weak":
        status = UNVERIFIED_SUGGESTION
        confidence = min(confidence, 40)
    elif publication in {"mailto", "jsonld", "contact_block"}:
        status = OFFICIAL_PUBLISHED
        # Reduced confidence: publication is the evidence, the
        # foreign domain weakens it.  Free-mail inboxes are the
        # deliberate-channel case; another company's domain is
        # weaker still.  A named/department context helps a
        # little, never up to company-domain confidence.
        base = 74 if is_free_mail_domain(domain) else 66
        if publication == "contact_block":
            base -= 4
        if name or department not in {"generic", "other"}:
            base += 4
        confidence = min(confidence, base)
    else:
        # Loose prose on the official site: retained, but not
        # evidenced as the company's channel.
        status = UNVERIFIED_SUGGESTION
        confidence = min(confidence, 45)
    if department == "other" and not name:
        department = "generic"
    contact_type = _email_contact_type(email, department, name)
    first, last = _split_name(name)
    return ExtractedContact(
        contact_type=contact_type,
        department=department,
        name=name,
        first_name=first,
        last_name=last,
        job_title=job_title,
        email=email,
        source_url=source_url,
        source_type=source_type,
        verification_status=status,
        confidence_score=confidence,
        relevance_score=relevance_for(department, contact_type),
        evidence=[evidence or f"{email} on {source_url}"],
    )


def _prepare_email_text(text: str) -> str:
    """Decode address encodings that survive HTML parsing.

    Entities/fullwidth/invisible/percent forms are normalised;
    a spaced-dot address split by sentence sanitisation
    (``empresa .`` / ``com``) is rejoined only before a known
    TLD on its own line.
    """
    prepared = html.unescape(text or "")
    prepared = unicodedata.normalize("NFKC", prepared)
    prepared = "".join(
        char for char in prepared
        if unicodedata.category(char) != "Cf"
    )
    prepared = re.sub(
        r"%(40|2e|5f|2d|2b)",
        lambda match: unquote("%" + match.group(1)),
        prepared,
        flags=re.IGNORECASE,
    )
    prepared = re.sub(
        r"([@.])[ \t]*\n[ \t]*"
        r"(com|net|org|info|biz|co|io|me|do|es|se|mx|ar|cl|pe|"
        r"gt|hn|sv|ni|cr|pa|uy|py|bo|ec|ve|br|pt|de|fr|it|nl|"
        r"uk|us|ca|au)\b",
        r"\1\2",
        prepared,
        flags=re.IGNORECASE,
    )
    # Spaced-dot form split by sentence sanitisation, with the
    # final label alone on the next line ("empresa ." / "example").
    prepared = re.sub(
        r"[ \t]\.[ \t]*\n[ \t]*([A-Za-z]{2,24})(?=[ \t]*(?:\n|$))",
        r".\1",
        prepared,
    )
    prepared = re.sub(r"[ \t]*\n[ \t]*@", "@", prepared)
    return prepared


def _channel_label_owners(
    segment_text: str, candidates: list[_PhoneCandidate]
) -> list[set[str]]:
    """Assign each Telefono/WhatsApp label to its own number.

    A label in label position before a number (``WhatsApp: X``,
    ``Telefono de ventas: X``) belongs to that number; a suffix
    label (``X (WhatsApp)``, ``X - Telefono``) belongs to the
    preceding number.  A label for one number in a list never
    classifies its neighbours.
    """
    owners: list[set[str]] = [set() for _ in candidates]
    if not candidates:
        return owners
    labels: list[tuple[int, int, str]] = []
    for match in _WHATSAPP_LABEL_RE.finditer(segment_text):
        labels.append((match.start(), match.end(), "whatsapp"))
    for match in _PHONE_LABEL_RE.finditer(segment_text):
        # "whatsapp" contains no phone label; a "tel" inside a
        # longer word is already excluded by \b.
        labels.append((match.start(), match.end(), "phone"))
    separator_only = re.compile(r"^[\s:：\-–—/()\[\],]*$")
    prefix_words = {
        "de", "del", "para", "es", "son", "is", "la", "el", "los",
        "las", "oficina", "contacto", "ventas", "compras",
    }
    for label_start, label_end, kind in labels:
        previous = None
        following = None
        for index, candidate in enumerate(candidates):
            if candidate.end <= label_start:
                previous = index
            if candidate.start >= label_end and following is None:
                following = index
        between_previous = (
            segment_text[candidates[previous].end:label_start]
            if previous is not None else ""
        )
        between_following = (
            segment_text[label_end:candidates[following].start]
            if following is not None else ""
        )
        prefix = False
        colon_prefix = False
        if following is not None:
            words = re.findall(r"[a-z]+", fold(between_following))
            prefix = bool(
                separator_only.match(between_following)
                or (
                    len(between_following) <= 30
                    and (
                        ":" in between_following
                        or set(words) <= prefix_words
                    )
                )
            )
            colon_prefix = ":" in between_following and prefix
        suffix = False
        paren_suffix = False
        if previous is not None:
            suffix = bool(
                separator_only.match(between_previous)
                or (
                    following is None
                    and len(between_previous) <= 30
                )
            )
            paren_suffix = (
                "(" in between_previous
                and ")" in between_following
            )
        if colon_prefix:
            owners[following].add(kind)
        elif paren_suffix and previous is not None:
            owners[previous].add(kind)
        elif prefix and following is not None:
            owners[following].add(kind)
        elif suffix and previous is not None:
            owners[previous].add(kind)
    return owners


def _contacts_from_text(
    text,
    source_url,
    company_domain,
    *,
    verification_status,
    source_type,
    base_confidence,
    require_domain_match=False,
    page_kind="",
) -> list[ExtractedContact]:
    contacts: list[ExtractedContact] = []
    official = verification_status == OFFICIAL_PUBLISHED
    prepared = _prepare_email_text(text or "")
    segments = _segments(prepared)
    # Phone candidates per segment, computed once: they also
    # delimit label zones for neighbouring addresses/numbers.
    segment_phones = [
        _phone_candidates(segment.text) for segment in segments
    ]

    for match in _ENCODED_EMAIL_RE.finditer(prepared):
        segment = _segment_at(segments, match.start())
        local_start = match.start() - segment.start
        local_end = match.end() - segment.start
        # Label zone: this segment's text since the previous
        # channel value, plus a parenthesised/short suffix when
        # no other channel follows in the segment.
        zone_start = 0
        for candidate in segment_phones[segment.index]:
            if candidate.end <= local_start:
                zone_start = max(zone_start, candidate.end)
        previous_email_end = 0
        for other in _ENCODED_EMAIL_RE.finditer(segment.text):
            if other.end() <= local_start:
                previous_email_end = max(previous_email_end, other.end())
        zone_start = max(zone_start, previous_email_end)
        label = segment.text[zone_start:local_start]
        suffix = segment.text[local_end:]
        next_channel = any(
            candidate.start >= local_end
            for candidate in segment_phones[segment.index]
        ) or bool(_ENCODED_EMAIL_RE.search(suffix))
        if not next_channel and len(suffix.strip()) <= 60:
            label = label + " " + suffix
        elif suffix.lstrip().startswith("("):
            closing = suffix.find(")")
            if closing > 0:
                label = label + " " + suffix[:closing + 1]
        # A short third-party heading directly above a list
        # item ("Aliados" / "info@socio.example") labels it.
        heading = ""
        if segment.index > 0:
            previous_segment = segments[segment.index - 1].text.strip()
            if len(previous_segment) <= 60 and len(
                segment.text.strip()
            ) <= 140 and not (
                _ENCODED_EMAIL_RE.search(previous_segment)
                or segment_phones[segment.index - 1]
            ):
                heading = previous_segment
        contact_block = _is_contact_block(
            segments, segment, page_kind
        )
        if len(segment.text.strip()) > 220 and not re.search(
            r"(contacto|contact|correo|e-?mail|escribenos|ventas|"
            r"compras)\W{0,30}$",
            fold(label),
        ):
            # Long prose mentioning contact details is not a
            # contact block merely for containing the word.
            contact_block = page_kind == "contact"
        email = normalise_email(match.group(0))
        if email is None:
            continue
        plain_word_form = bool(re.search(
            r"[ \t](?:at|arroba|dot|punto)[ \t]",
            match.group(0),
            flags=re.IGNORECASE,
        )) and "@" not in match.group(0)
        if plain_word_form and not (
            contact_block
            or is_free_mail_domain(email.split("@", 1)[1])
            or classify_department(email.split("@", 1)[0])
            not in {"generic", "other"}
            or email.split("@", 1)[0] in _GENERIC_LOCALPARTS
        ):
            # "look at empresa dot com" in prose is not an
            # address; bracketed/arroba forms in a contact
            # context are.
            continue
        contact = _email_contact(
            email,
            source_url=source_url,
            source_type=source_type,
            company_domain=company_domain,
            label=label,
            context=heading,
            evidence=f"published on {source_url}",
            official=official,
            confidence=base_confidence,
            verification_status=verification_status,
            require_domain_match=require_domain_match,
            publication=(
                "contact_block" if contact_block else "loose_text"
            ),
        )
        if contact is not None:
            contacts.append(contact)

    for segment in segments:
        candidates = segment_phones[segment.index]
        if not candidates:
            continue
        owners = _channel_label_owners(segment.text, candidates)
        contact_context = _is_contact_block(
            segments, segment, page_kind
        )
        folded_segment = fold(segment.text)
        for index, candidate in enumerate(candidates):
            labels = owners[index]
            explicit_phone = "phone" in labels
            explicit_whatsapp = "whatsapp" in labels
            if not labels and re.search(
                r"\b(precio|price|sku|codigo de barras|barcode|"
                r"pedido|order number)\b",
                folded_segment,
            ):
                continue
            if segment.text[max(0, candidate.start - 1):candidate.start] in {
                "$", "€", "£",
            }:
                continue
            number = _valid_text_phone(
                candidate,
                explicit_label=bool(labels),
                contact_context=contact_context,
                list_like=len(segment.text.strip()) <= 60,
            )
            if number is None:
                continue
            # Department from this number's own label zone:
            # segment text since the previous number/address.
            zone_start = (
                candidates[index - 1].end if index > 0 else 0
            )
            for other in _ENCODED_EMAIL_RE.finditer(segment.text):
                if other.end() <= candidate.start:
                    zone_start = max(zone_start, other.end())
            zone = segment.text[zone_start:candidate.start]
            department = classify_department(zone)
            if department in {"generic", "other"} and index == len(
                candidates
            ) - 1:
                suffix = segment.text[candidate.end:]
                if len(suffix.strip()) <= 60:
                    labelled = classify_department(suffix)
                    if labelled not in {"generic", "other"}:
                        department = labelled
            if department == "other":
                department = "generic"
            # No label means voice phone only; WhatsApp is
            # never inferred from a nearby word or a mobile
            # looking number.  Both labels means both channels.
            is_whatsapp = explicit_whatsapp
            is_phone = explicit_phone or not explicit_whatsapp
            contact_type = (
                "whatsapp" if is_whatsapp and not is_phone else "phone"
            )
            contacts.append(ExtractedContact(
                contact_type=contact_type,
                department=department,
                phone=number if is_phone else None,
                whatsapp=number if is_whatsapp else None,
                source_url=source_url,
                source_type=source_type,
                verification_status=verification_status,
                confidence_score=max(40, base_confidence - 5),
                relevance_score=relevance_for(
                    department, contact_type
                ),
                evidence=[f"published on {source_url}"],
                explicit_phone_label=explicit_phone,
                explicit_whatsapp_label=explicit_whatsapp,
            ))
    if official:
        contacts.extend(_named_people_from_text(text, source_url, source_type))
    return contacts


def _named_people_from_text(text, source_url, source_type):
    """'Name – Title' / 'Name | Title' / 'Name, Title' lines."""
    people: list[ExtractedContact] = []
    for line in re.split(r"[\n;•·]+", text):
        line = " ".join(line.split()).strip(" -–—|,")
        if not 8 <= len(line) <= 120:
            continue
        parts = re.split(r"\s+[–—\-|]\s+|,\s+", line, maxsplit=1)
        if len(parts) != 2:
            continue
        name, title = parts[0].strip(), parts[1].strip()
        if not _NAME_RE.match(name) or not _ROLE_RE.search(title):
            continue
        if fold(name) == fold(title) or len(title.split()) > 8:
            continue
        department = classify_department(title)
        first, last = _split_name(name)
        people.append(ExtractedContact(
            contact_type="named_person",
            department=department,
            name=name,
            first_name=first,
            last_name=last,
            job_title=title[:120],
            source_url=source_url,
            source_type=source_type,
            verification_status=OFFICIAL_PUBLISHED,
            confidence_score=82,
            relevance_score=relevance_for(department, "named_person"),
            evidence=[f"named on {source_url}"],
        ))
    return people


def _merge_key(contact: ExtractedContact) -> str:
    if contact.email:
        return "email:" + contact.email.lower()
    if contact.whatsapp:
        return "whatsapp:" + re.sub(r"\D", "", contact.whatsapp)
    if contact.phone:
        return "phone:" + re.sub(r"\D", "", contact.phone)
    if contact.contact_form_url:
        return "form:" + contact.contact_form_url.split("#", 1)[0].lower()
    if contact.name:
        return "name:" + fold(contact.name)
    return "source:" + contact.source_url


def _can_merge(
    target: ExtractedContact, other: ExtractedContact
) -> bool:
    """True when merging discards no distinct channel.

    A person or department may publish several emails or
    numbers; the contact model holds one value per channel,
    so records carrying different values for the same
    channel stay separate instead of silently losing the
    additional valid channel and its provenance.
    """
    for field_name in ("email", "contact_form_url", "linkedin_url"):
        left = getattr(target, field_name, None)
        right = getattr(other, field_name, None)
        if left and right and _normalised_field(
            field_name, left
        ) != _normalised_field(field_name, right):
            return False
    for field_name in ("phone", "whatsapp"):
        left = _number_digits(getattr(target, field_name, None))
        right = _number_digits(getattr(other, field_name, None))
        if left and right and not _same_number(left, right):
            return False
    return True


def _shares_number(
    target: ExtractedContact, other: ExtractedContact
) -> bool:
    left = [
        _number_digits(value)
        for value in (target.phone, target.whatsapp) if value
    ]
    right = [
        _number_digits(value)
        for value in (other.phone, other.whatsapp) if value
    ]
    return any(
        _same_number(a, b) for a in left for b in right
    )


def dedupe_and_rank(
    contacts: list[ExtractedContact],
) -> list[ExtractedContact]:
    """Merge duplicates by normalised channel; rank by relevance.

    Merging keeps the strongest verification status and confidence,
    fills missing fields from the duplicate (e.g. a name from
    JSON-LD plus the same email from a mailto), and unions evidence.
    Records that would lose a distinct published email, number,
    form or profile by merging are kept separate. Ranking is
    relevance first, then verification, then confidence:
    confidence never disguises a low-relevance channel as relevant.
    """
    merged: list[ExtractedContact] = []
    for contact in contacts:
        ensure_channel_provenance(contact)
        existing = None
        for candidate in merged:
            same_identity = (
                _merge_key(candidate) == _merge_key(contact)
                or (
                    candidate.name and contact.name
                    and fold(candidate.name) == fold(contact.name)
                )
                or _shares_number(candidate, contact)
            )
            if same_identity and _can_merge(candidate, contact):
                existing = candidate
                break
        if existing is None:
            merged.append(contact)
            continue
        _merge_into(existing, contact)
    ranked = sorted(
        merged,
        key=lambda item: (
            -item.relevance_score,
            -_VERIFICATION_RANK.get(item.verification_status, 0),
            -item.confidence_score,
            fold(item.name or item.email or item.contact_form_url or ""),
        ),
    )
    # A phone and the same number on WhatsApp are one channel set:
    # fold the whatsapp number into the phone contact (and vice
    # versa) instead of listing the number twice, unless folding
    # would discard a distinct channel of either record.
    numbered: list[tuple[str, ExtractedContact]] = []
    result: list[ExtractedContact] = []
    for contact in ranked:
        number = re.sub(r"\D", "", contact.phone or contact.whatsapp or "")
        twin = None
        if number:
            for known_number, known in numbered:
                if _same_number(known_number, number) and _can_merge(
                    known, contact
                ):
                    twin = known
                    break
        if twin is not None and twin is not contact:
            _merge_into(twin, contact)
            continue
        if number:
            numbered.append((number, contact))
        result.append(contact)
    result.sort(
        key=lambda item: (
            -item.relevance_score,
            -_VERIFICATION_RANK.get(item.verification_status, 0),
            -item.confidence_score,
        )
    )
    return result


def _same_number(left: str, right: str) -> bool:
    """Same subscriber number, national vs international format.

    A suffix match only counts when the shorter form can be
    a national number (at most 10 digits, optionally with a
    trunk 0) and the longer adds a 1-3 digit country code.
    Two international-length numbers that merely share a
    suffix are distinct numbers in different countries and
    are never merged.
    """
    if not left or not right:
        return False
    if left == right:
        return True
    shorter, longer = sorted((left, right), key=len)
    if len(shorter) < 7 or len(shorter) > 10:
        return False
    national = shorter[1:] if shorter.startswith("0") else shorter
    if len(national) < 7:
        return False
    return (
        1 <= len(longer) - len(national) <= 3
        and longer.endswith(national)
    )


def _normalised_field(field_name: str, value) -> str:
    if value is None:
        return ""
    if field_name in {"phone", "whatsapp"}:
        return re.sub(r"\D", "", str(value))
    if field_name == "email":
        return str(value).strip().lower()
    if field_name in {"contact_form_url", "linkedin_url"}:
        return str(value).strip().rstrip("/").lower()
    return fold(str(value)).strip()


def _refresh_overall_provenance(target: ExtractedContact) -> None:
    """Overall status/source follow the strongest channel.

    The headline verification_status and source_url always
    describe the same evidenced field, so an official email
    is never paired with an unrelated historical source, and
    weaker channels keep their own provenance entries.
    """
    entries = [
        (field_name, target.channel_provenance[field_name])
        for field_name in CHANNEL_FIELDS
        if field_name in target.channel_provenance
        and getattr(target, field_name, None)
    ]
    if not entries:
        return
    entries.sort(
        key=lambda item: (
            -_VERIFICATION_RANK.get(
                item[1].get("verification_status", ""), 0
            ),
            CHANNEL_FIELDS.index(item[0]),
        )
    )
    _, strongest = entries[0]
    target.verification_status = strongest.get(
        "verification_status", target.verification_status
    )
    if strongest.get("source_url"):
        target.source_url = strongest["source_url"]
    if strongest.get("source_type"):
        target.source_type = strongest["source_type"]
    confidence = strongest.get("confidence_score")
    if isinstance(confidence, int):
        target.confidence_score = confidence


def _merge_into(target: ExtractedContact, other: ExtractedContact) -> None:
    ensure_channel_provenance(target)
    ensure_channel_provenance(other)
    # Channel-by-channel merge: a field is adopted only with
    # its own provenance; the same value keeps the stronger
    # provenance; a different value never overwrites, and a
    # weaker field never contaminates a stronger one.
    for field_name in CHANNEL_FIELDS:
        target_value = getattr(target, field_name, None)
        other_value = getattr(other, field_name, None)
        if not other_value:
            continue
        other_entry = other.channel_provenance.get(field_name)
        if not target_value:
            setattr(target, field_name, other_value)
            if other_entry:
                target.channel_provenance[field_name] = dict(other_entry)
            continue
        same_value = _normalised_field(
            field_name, target_value
        ) == _normalised_field(field_name, other_value) or (
            field_name in {"phone", "whatsapp"}
            and _same_number(
                _normalised_field(field_name, target_value),
                _normalised_field(field_name, other_value),
            )
        )
        if same_value:
            target_entry = target.channel_provenance.get(field_name)
            if other_entry and (
                target_entry is None
                or _VERIFICATION_RANK.get(
                    other_entry.get("verification_status", ""), 0
                )
                > _VERIFICATION_RANK.get(
                    target_entry.get("verification_status", ""), 0
                )
                or (
                    field_name in {"phone", "whatsapp"}
                    and str(other_value).startswith("+")
                    and not str(target_value).startswith("+")
                )
            ):
                target.channel_provenance[field_name] = dict(other_entry)
                # Prefer the better-evidenced representation
                # (e.g. international phone format).
                setattr(target, field_name, other_value)
    # Fill name parts only when they support the retained
    # name, so name provenance never describes a hybrid
    # identity assembled from two different people.
    retained = fold(target.name or "")
    candidate_first = target.first_name or other.first_name
    candidate_last = target.last_name or other.last_name
    candidate = fold(
        " ".join(
            part for part in (candidate_first, candidate_last)
            if part
        )
    )
    if not retained or candidate == retained:
        target.first_name = candidate_first
        target.last_name = candidate_last
    if not target.language and other.language:
        target.language = other.language
    target.relevance_score = max(
        target.relevance_score, other.relevance_score
    )
    if target.department in {"generic", "other"} and other.department not in {
        "generic", "other"
    }:
        target.department = other.department
    if other.contact_type == "named_person" and target.name:
        target.contact_type = "named_person"
    elif target.contact_type in {"phone", "whatsapp"} and other.contact_type in {
        "department", "generic_corporate",
    }:
        target.contact_type = other.contact_type
    for item in other.evidence:
        if item not in target.evidence and len(target.evidence) < 6:
            target.evidence.append(item)
    _refresh_overall_provenance(target)
