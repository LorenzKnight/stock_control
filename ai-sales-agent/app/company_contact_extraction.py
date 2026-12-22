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
  official site *and*, for email, its domain to match the company
  domain (or a subdomain of it).  A mismatched-domain email found on
  the official site is at best ``UNVERIFIED_SUGGESTION`` and only
  kept with explicit department/named context; plain unrelated
  addresses are rejected.
* Relevance (how appropriate the department/role is for an
  inventory-software conversation) and confidence (how well the
  channel is evidenced) are separate scores.

External page content is untrusted data: it is only ever read as
evidence here, never followed as instructions.
"""

from __future__ import annotations

import re
import unicodedata
from dataclasses import dataclass, field
from urllib.parse import urlsplit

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

_EMAIL_RE = re.compile(
    r"[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}"
)
# Phone candidates in prose: optional +, digit groups separated by
# space/dot/dash/parentheses.  Validated further in _valid_phone.
_PHONE_RE = re.compile(
    r"(?<![\w@])(\+?\d[\d\s().\-]{5,}\d)(?![\w])"
)
_PHONE_CONTEXT_RE = re.compile(
    r"(tel|telefono|telephone|phone|llam|ring|whatsapp|movil|celular|"
    r"mobile|kontakt|contacto|contact)",
    re.IGNORECASE,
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


def normalise_email(value: str | None) -> str | None:
    if not value:
        return None
    email = str(value).strip().strip("<>()[]{}\"'.,;:").lower()
    email = email.removeprefix("mailto:").split("?", 1)[0]
    if not _EMAIL_RE.fullmatch(email):
        return None
    local, _, domain = email.partition("@")
    if (
        not local
        or local in _REJECTED_LOCALPARTS
        or domain in _PLACEHOLDER_DOMAINS
        or ".." in email
    ):
        return None
    return email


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


def _valid_text_phone(raw: str, context: str) -> str | None:
    """Phone from prose only with shape + context guards.

    Rejects dates, prices/SKUs and bare digit runs: a candidate needs
    an international prefix, separators, or a phone/contact keyword
    in the surrounding text.
    """
    candidate = raw.strip(" .()-")
    digits = re.sub(r"\D", "", candidate)
    if not 7 <= len(digits) <= 15:
        return None
    if re.fullmatch(r"\d{4}[-/.]\d{1,2}[-/.]\d{1,2}", candidate):
        return None  # date
    if re.fullmatch(r"\d{1,2}[-/.]\d{1,2}[-/.]\d{2,4}", candidate):
        return None  # date
    if len(set(digits)) == 1:
        return None
    has_prefix = candidate.startswith("+")
    has_separators = bool(re.search(r"[\s().\-]", candidate[1:]))
    if not has_prefix and not has_separators:
        return None
    if not has_prefix and not _PHONE_CONTEXT_RE.search(context):
        # National-format numbers in prose need a phone keyword
        # nearby; otherwise they are as likely prices or codes.
        if not re.match(r"0\d", candidate):
            return None
    return normalise_phone(candidate)


def _context_around(text: str, start: int, end: int, width: int = 90) -> str:
    return text[max(0, start - width):min(len(text), end + width)]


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
        for link in getattr(page, "contact_links", ()) or ():
            contact = _contact_from_link(
                link, source_url, page_kind, company_domain, source_type
            )
            if contact is not None:
                contacts.append(contact)
        contacts.extend(_contacts_from_text(
            getattr(page, "text", "") or "",
            source_url,
            company_domain,
            verification_status=OFFICIAL_PUBLISHED,
            source_type=source_type,
            base_confidence=88,
        ))
    return dedupe_and_rank(contacts)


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
    evidence = f"{label or kind} on {source_url}".strip()

    if kind == "person":
        if not name:
            return None
        email = normalise_email(value) if "@" in value else None
        phone = normalise_phone(value) if email is None and value != name else None
        if email and not domains_match(email.split("@", 1)[1], company_domain):
            email = None  # person is official; foreign mailbox is not
        department = classify_department(job_title, label)
        first, last = _split_name(name)
        return ExtractedContact(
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
            confidence_score=92,
            relevance_score=relevance_for(department, "named_person"),
            evidence=[evidence],
        )

    if kind == "email":
        return _email_contact(
            value,
            source_url=source_url,
            source_type=source_type,
            company_domain=company_domain,
            label=label,
            name=name,
            job_title=job_title,
            contact_type_hint=contact_type_hint,
            evidence=evidence,
            official=True,
            confidence=95,
        )

    if kind in {"phone", "whatsapp"}:
        number = normalise_phone(value)
        if number is None:
            return None
        department = classify_department(label, contact_type_hint, name)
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
    name=None,
    job_title=None,
    contact_type_hint="",
    evidence="",
    official=False,
    confidence=90,
    verification_status=None,
    require_domain_match=False,
) -> ExtractedContact | None:
    email = normalise_email(raw_email)
    if email is None:
        return None
    local, _, domain = email.partition("@")
    department = classify_department(local, job_title, contact_type_hint)
    if department in {"generic", "other"} and label:
        # A generic inbox can still be a department channel when its
        # own label says so ("Compras" -> info@...).  The label is
        # the anchor text or the words immediately preceding the
        # address, never a wide page context: that would lend a
        # department to unrelated third-party addresses.
        labelled = classify_department(label)
        if labelled not in {"generic", "other"}:
            department = labelled
    matched = domains_match(domain, company_domain)
    if not matched:
        # Never official.  Keep only with explicit department/named
        # context as an unverified suggestion; plain unrelated
        # addresses (partners, agencies, directories) are rejected.
        if require_domain_match or not (
            name or department not in {"generic", "other"}
        ):
            return None
        status = UNVERIFIED_SUGGESTION
        confidence = min(confidence, 40)
    elif official:
        status = OFFICIAL_PUBLISHED
    else:
        status = verification_status or UNVERIFIED_SUGGESTION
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


def _contacts_from_text(
    text,
    source_url,
    company_domain,
    *,
    verification_status,
    source_type,
    base_confidence,
    require_domain_match=False,
) -> list[ExtractedContact]:
    contacts: list[ExtractedContact] = []
    official = verification_status == OFFICIAL_PUBLISHED
    for match in _EMAIL_RE.finditer(text):
        # Only the label immediately before the address ("Ventas:",
        # "Compras -") may classify it; see _email_contact.
        preceding = text[max(0, match.start() - 40):match.start()]
        label = re.split(r"[\n;•·]", preceding)[-1]
        contact = _email_contact(
            match.group(0),
            source_url=source_url,
            source_type=source_type,
            company_domain=company_domain,
            label=label,
            evidence=f"published on {source_url}",
            official=official,
            confidence=base_confidence,
            verification_status=verification_status,
            require_domain_match=require_domain_match,
        )
        if contact is not None:
            contacts.append(contact)
    for match in _PHONE_RE.finditer(text):
        context = _context_around(text, match.start(), match.end())
        number = _valid_text_phone(match.group(1), context)
        if number is None:
            continue
        department = classify_department(context)
        if department == "other":
            department = "generic"
        is_whatsapp = "whatsapp" in fold(context)
        contacts.append(ExtractedContact(
            contact_type="whatsapp" if is_whatsapp else "phone",
            department=department,
            phone=None if is_whatsapp else number,
            whatsapp=number if is_whatsapp else None,
            source_url=source_url,
            source_type=source_type,
            verification_status=verification_status,
            confidence_score=max(40, base_confidence - 5),
            relevance_score=relevance_for(
                department, "whatsapp" if is_whatsapp else "phone"
            ),
            evidence=[f"published on {source_url}"],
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


def dedupe_and_rank(
    contacts: list[ExtractedContact],
) -> list[ExtractedContact]:
    """Merge duplicates by normalised channel; rank by relevance.

    Merging keeps the strongest verification status and confidence,
    fills missing fields from the duplicate (e.g. a name from
    JSON-LD plus the same email from a mailto), and unions evidence.
    Ranking is relevance first, then verification, then confidence:
    confidence never disguises a low-relevance channel as relevant.
    """
    merged: dict[str, ExtractedContact] = {}
    by_name: dict[str, ExtractedContact] = {}
    for contact in contacts:
        ensure_channel_provenance(contact)
        key = _merge_key(contact)
        existing = merged.get(key)
        if existing is None and contact.name:
            # The same person found with and without a channel
            # (JSON-LD Person vs 'Name – Title' line vs mailto with
            # a name label) is one contact.
            existing = by_name.get(fold(contact.name))
        if existing is None:
            merged[key] = contact
            if contact.name:
                by_name[fold(contact.name)] = contact
            continue
        _merge_into(existing, contact)
        if existing.name:
            by_name[fold(existing.name)] = existing
    ranked = sorted(
        merged.values(),
        key=lambda item: (
            -item.relevance_score,
            -_VERIFICATION_RANK.get(item.verification_status, 0),
            -item.confidence_score,
            fold(item.name or item.email or item.contact_form_url or ""),
        ),
    )
    # A phone and the same number on WhatsApp are one channel set:
    # fold the whatsapp number into the phone contact (and vice
    # versa) instead of listing the number twice.
    numbered: list[tuple[str, ExtractedContact]] = []
    result: list[ExtractedContact] = []
    for contact in ranked:
        number = re.sub(r"\D", "", contact.phone or contact.whatsapp or "")
        twin = None
        if number:
            for known_number, known in numbered:
                if _same_number(known_number, number):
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
    """Same subscriber number, national vs international format."""
    if left == right:
        return True
    shorter, longer = sorted((left, right), key=len)
    return len(shorter) >= 9 and longer.endswith(shorter)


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
