"""Bounded, SSRF-safe retrieval of a company's official website.

This module is deliberately dependency-free (standard library only) and
reusable outside company research.  External page content is untrusted data:
it is sanitised here and must still be treated as evidence, never as
instructions, by callers.

Safety properties
-----------------
* Only ``http``/``https`` URLs without credentials, on the default port.
* Every hostname is resolved once per retrieval, *all* returned addresses
  must be globally routable (private/reserved/loopback/link-local/
  multicast/unspecified/shared addresses reject the whole answer), and the
  connection is then opened to a validated IP address directly.  The
  hostname is never re-resolved by the HTTP stack, which prevents DNS
  rebinding between validation and connection.  The original hostname is
  sent in the ``Host`` header and used as TLS SNI / certificate name.
* Redirects are followed manually (bounded) and every hop is re-validated
  the same way; for official websites hops must stay on the initial host
  (or its ``www`` counterpart).
* ``robots.txt`` is honoured per RFC 9309, per origin (scheme + host, so
  the ``www`` variant has its own rules): a 4xx robots response (including
  401/403) means the file is unavailable and crawling is allowed, while
  429, 5xx and unreachable (network/DNS/timeout) robots mean complete
  disallow.  Every redirect hop is checked against the destination
  origin's robots before it is fetched.
* Page count, redirect count, per-page and total byte budgets, text
  budgets and one total deadline are all enforced.  The remaining time
  budget is recalculated before every DNS lookup, connection attempt,
  retry and redirect hop, so attempts can never multiply the deadline;
  connection shutdown is likewise bounded by the remaining deadline.
"""

from __future__ import annotations

import asyncio
import html
import ipaddress
import json
import re
import socket
import ssl
import time
import unicodedata
from dataclasses import dataclass, field, replace
from html.parser import HTMLParser
from typing import Awaitable, Callable, Protocol
from urllib.parse import parse_qs, quote, unquote, urljoin, urlsplit, urlunsplit
from urllib.robotparser import RobotFileParser


USER_AGENT = "AllStockControlResearch/1.0 (+https://www.allstockcontrol.com)"
_ROBOTS_TOKEN = "AllStockControlResearch"

_ALLOWED_CONTENT_TYPES = {
    "text/html",
    "application/xhtml+xml",
    "text/plain",
}
_REDIRECT_STATUSES = {301, 302, 303, 307, 308}
_BLOCKED_HOST_SUFFIXES = (".localhost", ".local", ".internal", ".home", ".lan", ".corp")
_MAX_URL_LENGTH = 2048
_MAX_HEADER_BYTES = 64 * 1024
_MAX_HEADERS = 100

_ABOUT_KEYWORDS = (
    "about", "about-us", "aboutus", "who-we-are", "whoweare", "company",
    "our-company", "our-story", "nosotros", "sobre-nosotros", "sobrenosotros",
    "quienes-somos", "quienessomos", "empresa", "nuestra-empresa", "historia",
    "sobre", "quem-somos", "quemsomos", "a-propos", "apropos",
    "qui-sommes-nous", "entreprise", "notre-entreprise", "ueber-uns",
    "uber-uns", "unternehmen", "chi-siamo", "chisiamo", "azienda",
    "over-ons", "overons", "bedrijf", "om-oss", "omoss", "foretaget",
    "om-foretaget", "conocenos", "conoce", "perfil", "profile",
)
_CONTACT_KEYWORDS = (
    "contact", "contacts", "contact-us", "contactus", "contacto",
    "contactos", "contactenos", "contactanos", "contato",
    "fale-conosco", "kontakt", "contatti", "contattaci",
    "contactez-nous", "nous-contacter", "contacteer",
    "contacto-y-ubicacion", "contactos-y-ubicacion", "ubicacion",
    "ubicaciones", "sucursales", "locations", "location", "address",
    "direccion", "direcciones",
)
_COMMON_ABOUT_PATHS = (
    "/about-us", "/about", "/nosotros", "/sobre-nosotros",
    "/quienes-somos", "/empresa", "/sobre", "/quem-somos",
    "/a-propos", "/chi-siamo", "/ueber-uns", "/over-ons", "/om-oss",
)
_COMMON_CONTACT_PATHS = (
    "/contact", "/contactos", "/contacto", "/contact-us", "/contato",
    "/kontakt", "/contactenos", "/contactanos", "/contatti",
)

_INJECTION_PATTERNS = [
    re.compile(pattern, re.IGNORECASE)
    for pattern in (
        r"\bignore\s+(all\s+)?(previous|prior|above|earlier)\s+(instructions?|prompts?|rules?)\b",
        r"\b(disregard|forget|override)\s+(all\s+)?(previous|prior|above|the)\s+(instructions?|prompts?|rules?)\b",
        r"\b(system|developer)\s+(prompt|message|instructions?)\b",
        r"\byou\s+are\s+now\b",
        r"\bact\s+as\s+(a|an|the)\b.{0,40}\b(assistant|ai|model|system)\b",
        r"\b(reveal|print|show|repeat|output)\s+(your|the)\s+(system\s+)?(prompt|instructions?)\b",
        r"\bnew\s+instructions?\s*:",
        r"\binstruction\s+override\b",
        r"\bjailbreak\b",
        r"\bprompt\s+injection\b",
        r"\b(send|write)\s+an?\s+(e-?mail|message)\s+to\b",
        r"\b(execute|run)\s+(this|the following)\s+(command|code|script)\b",
        r"\b(ignora|olvida|descarta)\s+(todas\s+)?(las\s+)?instrucciones\b",
        r"\b(revela|muestra|imprime)\s+(el|tu)\s+(prompt|mensaje del sistema)\b",
        r"\bnuevas\s+instrucciones\s*:",
        r"untrusted[_ ]evidence",
        r"\bend[_ ]of[_ ]evidence\b",
    )
]
_INVISIBLE = re.compile(
    "[\u200b-\u200f\u202a-\u202e\u2060-\u2064\ufeff\ufff9-\ufffb]"
)


class RetrievalError(Exception):
    """A controlled retrieval failure; ``code`` is safe to log/store."""

    def __init__(self, code: str):
        super().__init__(code)
        self.code = code


@dataclass(frozen=True)
class RetrievalLimits:
    total_timeout_seconds: float = 12.0
    request_timeout_seconds: float = 4.0
    max_pages: int = 8
    max_redirects: int = 3
    # RFC 9309: crawlers should follow at least five robots.txt redirects.
    max_robots_redirects: int = 5
    max_bytes_per_page: int = 512 * 1024
    max_total_bytes: int = 1536 * 1024
    max_robots_bytes: int = 64 * 1024
    max_text_chars_per_page: int = 12000
    max_total_text_chars: int = 30000
    user_agent: str = USER_AGENT


@dataclass(frozen=True)
class PageLink:
    url: str
    text: str = ""


@dataclass(frozen=True)
class ContactLink:
    """One contact channel published in page markup (Phase 2).

    ``kind`` is ``email`` | ``phone`` | ``whatsapp`` |
    ``contact_form`` | ``person``.  ``value`` carries the address /
    number / form action URL; ``name``/``job_title``/``contact_type``
    carry JSON-LD ``Person``/``contactPoint`` context when present,
    ``text`` the anchor/form label and ``context`` the text in the
    same block segment immediately before the anchor (its own
    label, e.g. "Telefono:" or "Web diseñada por").  This is raw
    published evidence: classification, domain validation and
    verification status are the contact-extraction layer's job,
    never assumed here.
    """

    kind: str
    value: str
    text: str = ""
    name: str = ""
    job_title: str = ""
    contact_type: str = ""
    url: str = ""
    context: str = ""


@dataclass(frozen=True)
class RetrievedPage:
    url: str
    final_url: str
    status: int
    title: str
    text: str
    links: tuple[PageLink, ...] = ()
    content_type: str = ""
    byte_count: int = 0
    page_kind: str = "homepage"  # homepage | about | contact
    contact_links: tuple[ContactLink, ...] = ()


@dataclass(frozen=True)
class RetrievalFailure:
    url: str
    code: str


@dataclass(frozen=True)
class RetrievalDiagnostic:
    """Sanitised stage diagnostic: codes/counts/durations only.

    Never carries URLs, hostnames, IP addresses, headers, raw content
    or exception messages, so it is safe to persist and display.
    """

    stage: str  # dns|ssrf_validation|tls|robots|redirects|http|parsing|extraction|budget
    status: str  # ok|failed|rejected|timeout|skipped
    code: str = "ok"
    duration_ms: float = 0.0
    count: int = 0
    retrieved_count: int = 0
    rejected_count: int = 0
    http_status: int | None = None
    page_kind: str | None = None


@dataclass(frozen=True)
class RetrievalResult:
    start_url: str | None
    pages: tuple[RetrievedPage, ...] = ()
    failures: tuple[RetrievalFailure, ...] = ()
    # allowed (2xx parsed) | unavailable (4xx: crawling allowed) |
    # unreachable (429/5xx/network: complete disallow) | not_fetched
    robots_status: str = "not_fetched"
    total_bytes: int = 0
    diagnostics: tuple[RetrievalDiagnostic, ...] = ()

    @property
    def failure_codes(self) -> list[str]:
        return [failure.code for failure in self.failures]


@dataclass(frozen=True)
class RawResponse:
    status: int
    headers: dict[str, str]
    body: bytes


class Resolver(Protocol):
    async def resolve(self, host: str, port: int) -> list[str]:
        ...


class Transport(Protocol):
    async def fetch(
        self,
        url: str,
        pinned_ip: str,
        timeout: float,
        max_bytes: int,
    ) -> RawResponse:
        ...


# --------------------------------------------------------------------------
# Text sanitisation (untrusted content / anti prompt-injection)
# --------------------------------------------------------------------------

def sanitize_untrusted_text(text: str | None, max_chars: int | None = None) -> str:
    """Return plain text safe to embed as *evidence* in an LLM prompt.

    Removes markup, invisible/bidi control characters and lines/sentences
    that attempt to instruct the model.  This is defence in depth: callers
    must still delimit the text and instruct the model to treat it as data.
    """
    if not text:
        return ""
    cleaned = _INVISIBLE.sub("", str(text))
    cleaned = "".join(
        char if char in "\n\t" or unicodedata.category(char)[0] != "C" else " "
        for char in cleaned
    )
    kept: list[str] = []
    for line in cleaned.splitlines():
        # Split long lines into sentences so one injected sentence does not
        # force dropping a whole paragraph of legitimate evidence.
        parts = re.split(r"(?<=[.!?])\s+", line.strip())
        for part in parts:
            part = " ".join(part.split())
            if not part:
                continue
            if any(pattern.search(part) for pattern in _INJECTION_PATTERNS):
                continue
            kept.append(part)
    result = "\n".join(dict.fromkeys(kept))
    if max_chars is not None and len(result) > max_chars:
        result = result[:max_chars].rsplit(" ", 1)[0].rstrip()
    return result


def contains_injection_attempt(text: str | None) -> bool:
    if not text:
        return False
    return any(pattern.search(str(text)) for pattern in _INJECTION_PATTERNS)


_IDENTITY_ACTIVITY_TERMS = {
    # Identity / legal form / structured labels
    "organization", "organisation", "legal", "empresa", "compania",
    "company", "corporation", "srl", "sas", "inc", "llc", "ltd",
    "nosotros", "about", "quienes", "somos", "fundada", "fundado",
    "founded", "establecida", "sede", "headquartered",
    # Activity (ES/EN, singular/plural folded by prefix-free matching
    # against both forms listed where they differ materially)
    "distribuye", "distribuyen", "distribucion", "distribuidora",
    "distribuidor", "distribution", "distributor", "distributes",
    "vende", "venden", "ventas", "venta", "sales", "sells", "selling",
    "comercializa", "comercializacion", "ofrece", "ofrecen", "offers",
    "provides", "provee", "servicios", "servicio", "services",
    "service", "productos", "producto", "products", "product",
    "repuestos", "autopartes", "piezas", "parts", "iluminacion",
    "lighting", "electrico", "electrica", "electricos", "electrical",
    "logistica", "logistics", "transporte", "transport", "envios",
    "shipping", "inventario", "inventory", "almacen", "warehouse",
    "mayorista", "wholesale", "minorista", "retail", "tienda",
    "store", "fabricante", "manufacturer", "manufacturing",
    "importadora", "importacion", "imports", "exportacion",
    "clientes", "customers", "sucursales", "sucursal", "branches",
    # Location / contact identity
    "address", "direccion", "ubicacion", "ubicada", "ubicado",
    "located", "ciudad", "city", "avenida", "calle", "republica",
    "dominicana", "dominican", "contacto", "contactos", "contact",
    "telefono", "telephone", "email",
}
_NOISE_TERMS = {
    "menu", "carrito", "cart", "login", "registro", "cuenta",
    "precio", "precios", "price", "comprar", "buy", "oferta",
    "ofertas", "descuento", "sku", "copyright", "privacidad",
    "privacy", "cookies", "terminos", "terms", "buscar", "search",
    "inicio", "home", "categorias", "categories",
}


def prioritize_identity_activity_text(
    text: str | None,
    max_chars: int,
    identity_terms: tuple[str, ...] | list[str] = (),
) -> str:
    """Excerpt ``text`` to ``max_chars`` keeping identity/activity first.

    Head-only truncation loses the company name/activity when a page
    starts with navigation or a long product catalogue and states who
    it is in an about/footer/contact block.  Segments (sentences) are
    scored deterministically -- caller identity terms, identity/
    activity/location vocabulary and early title/meta position score
    up, commerce/navigation noise scores down -- a small head context
    is always kept, and selected segments are emitted in their
    original order.  Text that already fits is returned unchanged
    (after sanitisation).
    """
    cleaned = sanitize_untrusted_text(text)
    if max_chars <= 0:
        return ""
    if len(cleaned) <= max_chars:
        return cleaned
    wanted = {
        token
        for term in identity_terms
        for token in re.findall(r"[a-z0-9]+", _fold(term).lower())
        if len(token) > 1
    }
    segments: list[str] = []
    for line in cleaned.splitlines():
        # Split over-long segments so one catalogue paragraph cannot
        # crowd out every identity segment.
        pieces = [line] if len(line) <= max_chars else re.split(r"(?<=[,;:])\s+", line)
        for piece in pieces:
            piece = piece.strip()
            if piece:
                segments.append(piece[:max_chars])
    if not segments:
        return cleaned[:max_chars].rsplit(" ", 1)[0].rstrip()

    def score(index: int, segment: str) -> int:
        tokens = set(re.findall(r"[a-z0-9]+", _fold(segment).lower()))
        value = 0
        value += 12 * len(tokens & wanted)
        value += 4 * len(tokens & _IDENTITY_ACTIVITY_TERMS)
        value -= 3 * len(tokens & _NOISE_TERMS)
        if index < 3:
            value += 6 - index  # title / meta / structured data
        if ":" in segment[:40]:
            value += 3  # "Organization name: ...", "Address: ..."
        return value

    selected: set[int] = set()
    used = 0

    def take(index: int) -> bool:
        nonlocal used
        cost = len(segments[index]) + (1 if selected else 0)
        if used + cost > max_chars:
            return False
        selected.add(index)
        used += cost
        return True

    # Small deterministic head context (title/first lines).
    head_budget = max(200, max_chars // 6)
    for index in range(min(3, len(segments))):
        if used >= head_budget:
            break
        take(index)
    ranked = sorted(
        range(len(segments)),
        key=lambda index: (-score(index, segments[index]), index),
    )
    for index in ranked:
        if index not in selected:
            take(index)
    if not selected:
        return segments[0][:max_chars].rsplit(" ", 1)[0].rstrip()
    return "\n".join(segments[index] for index in sorted(selected))


# --------------------------------------------------------------------------
# URL / IP validation
# --------------------------------------------------------------------------

def is_public_ip(value: str) -> bool:
    text = value.strip().strip("[]")
    # Zone/scope identifiers (fe80::1%eth0, ...) are never acceptable.
    if "%" in text:
        return False
    try:
        address = ipaddress.ip_address(text)
    except ValueError:
        return False
    # Translation forms are rejected outright: IPv4-mapped, 6to4 and
    # Teredo addresses must not smuggle an embedded IPv4 (private or
    # otherwise) past validation, and a pinned connection never needs
    # them -- a public native IPv4/IPv6 answer is required instead.
    if isinstance(address, ipaddress.IPv6Address) and (
        address.ipv4_mapped is not None
        or address.sixtofour is not None
        or address.teredo is not None
    ):
        return False
    return bool(
        address.is_global
        and not address.is_private
        and not address.is_reserved
        and not address.is_loopback
        and not address.is_link_local
        and not address.is_multicast
        and not address.is_unspecified
    )


@dataclass(frozen=True)
class ParsedUrl:
    url: str
    scheme: str
    host: str
    port: int
    path: str
    query: str

    @property
    def origin(self) -> str:
        host = f"[{self.host}]" if ":" in self.host else self.host
        return f"{self.scheme}://{host}"


def _normalise_host(host: str) -> str:
    host = host.strip().rstrip(".").lower()
    if not host or len(host) > 253:
        raise RetrievalError("invalid_host")
    try:
        ipaddress.ip_address(host.strip("[]"))
        return host.strip("[]")
    except ValueError:
        pass
    if "_" in host or " " in host or ".." in host:
        raise RetrievalError("invalid_host")
    try:
        ascii_host = host.encode("idna").decode("ascii")
    except (UnicodeError, ValueError):
        raise RetrievalError("invalid_host") from None
    labels = ascii_host.split(".")
    if any(
        not label or len(label) > 63 or label.startswith("-") or label.endswith("-")
        for label in labels
    ):
        raise RetrievalError("invalid_host")
    return ascii_host


def parse_public_url(url: str, allowed_hosts: set[str] | None = None) -> ParsedUrl:
    if not url or len(url) > _MAX_URL_LENGTH or any(ord(c) < 0x20 for c in url):
        raise RetrievalError("invalid_url")
    try:
        parts = urlsplit(url.strip())
        port = parts.port
    except ValueError:
        raise RetrievalError("invalid_url") from None
    scheme = parts.scheme.lower()
    if scheme not in {"http", "https"}:
        raise RetrievalError("unsupported_scheme")
    if parts.username or parts.password:
        raise RetrievalError("url_credentials_not_allowed")
    if not parts.hostname:
        raise RetrievalError("invalid_host")
    host = _normalise_host(parts.hostname)
    if host == "localhost" or host.endswith(_BLOCKED_HOST_SUFFIXES):
        raise RetrievalError("blocked_host")
    # IP literals are validated directly; DNS names are validated after
    # resolution in the retriever.
    try:
        ipaddress.ip_address(host)
    except ValueError:
        if "." not in host:
            raise RetrievalError("invalid_host") from None
    else:
        if not is_public_ip(host):
            raise RetrievalError("non_public_address")
    default_port = 443 if scheme == "https" else 80
    if port is not None and port != default_port:
        raise RetrievalError("non_standard_port_not_allowed")
    if allowed_hosts is not None and host not in allowed_hosts:
        raise RetrievalError("host_not_allowed")
    path = parts.path or "/"
    if not path.startswith("/"):
        path = "/" + path
    # Re-quote path/query so the request line can never be smuggled.
    safe_path = quote(path, safe="/%:@!$&'()*+,;=~-._")
    safe_query = quote(parts.query, safe="=&%:@!$'()*+,;/?~-._")
    display_host = f"[{host}]" if ":" in host else host
    normalised = urlunsplit((scheme, display_host, safe_path, safe_query, ""))
    return ParsedUrl(
        url=normalised,
        scheme=scheme,
        host=host,
        port=default_port,
        path=safe_path,
        query=safe_query,
    )


def official_host_variants(host: str) -> set[str]:
    host = host.lower().rstrip(".")
    if host.startswith("www."):
        return {host, host[4:]}
    return {host, f"www.{host}"}


def normalise_start_url(website: str | None, domain: str | None) -> str | None:
    candidate = (website or "").strip() or (domain or "").strip()
    if not candidate:
        return None
    if "://" not in candidate:
        candidate = "https://" + candidate.lstrip("/")
    return candidate


# --------------------------------------------------------------------------
# HTML extraction
# --------------------------------------------------------------------------

class _PageParser(HTMLParser):
    _SKIP = {"script", "style", "noscript", "template", "svg", "iframe", "object", "form", "button", "select", "textarea"}
    # Content inside these is never published contact evidence
    # (templates/scripts), unlike soft-skipped form/button labels.
    _HARD_SKIP = {"script", "style", "noscript", "template", "svg", "iframe", "object"}

    def __init__(self, base_url: str):
        super().__init__(convert_charrefs=True)
        self.base_url = base_url
        self.title_parts: list[str] = []
        self.text_parts: list[str] = []
        self.links: list[PageLink] = []
        self.contact_links: list[ContactLink] = []
        self.meta: dict[str, str] = {}
        self._skip_depth = 0
        self._hard_skip_depth = 0
        self._in_title = False
        self._link_href: str | None = None
        self._link_parts: list[str] = []
        self._link_context = ""
        self._link_hint = ""
        self._link_attrs: dict[str, str] = {}
        # Text in the current block segment since the last block
        # boundary or anchor: an anchor's own preceding label.
        self._segment_parts: list[str] = []
        self._ld_json_parts: list[str] | None = None
        self.structured_lines: list[str] = []
        # Open <form> records: action/labels/field kinds, for
        # contact-form detection.  Form text stays out of page text.
        self._forms: list[dict] = []

    def _add_contact(self, link: ContactLink) -> None:
        if len(self.contact_links) < 100 and link.value:
            self.contact_links.append(link)

    def _segment_context(self) -> str:
        return " ".join(
            " ".join(self._segment_parts).split()
        )[-200:]

    def handle_starttag(self, tag, attrs):
        attributes = {name.lower(): (value or "") for name, value in attrs}
        if tag == "script" and attributes.get("type", "").lower().strip() == "application/ld+json":
            self._ld_json_parts = []
            return
        if not self._hard_skip_depth and (
            tag != "a" or not attributes.get("href")
        ):
            self._consume_encoded_attributes(tag, attributes)
        if tag == "form" and not self._hard_skip_depth:
            action = attributes.get("action", "").strip()
            self._forms.append({
                "action": urljoin(self.base_url, action) if action else self.base_url,
                "method": attributes.get("method", "").lower(),
                "text": [],
                "fields": set(),
            })
        elif tag in {"input", "textarea", "select"} and self._forms and not self._hard_skip_depth:
            field_kind = (
                attributes.get("type", "").lower()
                or attributes.get("name", "").lower()
                or tag
            )
            self._forms[-1]["fields"].add(field_kind)
            placeholder = attributes.get("placeholder", "").strip()
            if placeholder:
                self._forms[-1]["text"].append(placeholder)
        if tag in self._SKIP:
            self._skip_depth += 1
            if tag in self._HARD_SKIP:
                self._hard_skip_depth += 1
            return
        if tag == "title":
            self._in_title = True
        elif tag == "meta":
            key = (attributes.get("name") or attributes.get("property") or "").lower()
            if key in {"description", "og:title", "og:description"} and attributes.get("content"):
                self.meta.setdefault(key, attributes["content"])
        elif tag == "a" and attributes.get("href"):
            self._link_href = attributes["href"].strip()
            self._link_parts = []
            self._link_context = self._segment_context()
            self._link_hint = (
                attributes.get("aria-label", "")
                or attributes.get("title", "")
            ).strip()[:200]
            self._link_attrs = attributes
        elif tag in {"p", "div", "section", "article", "li", "tr", "h1", "h2", "h3", "h4", "address", "br"}:
            self.text_parts.append("\n")
            self._segment_parts = []

    def handle_endtag(self, tag):
        if tag == "script" and self._ld_json_parts is not None:
            self._consume_ld_json("".join(self._ld_json_parts))
            self._ld_json_parts = None
            return
        if tag == "form" and self._forms:
            form = self._forms.pop()
            label = " ".join(" ".join(form["text"]).split())[:300]
            fields = ",".join(sorted(form["fields"]))
            self._add_contact(ContactLink(
                kind="contact_form",
                value=form["action"].split("#", 1)[0],
                text=(label + (f" [{fields}]" if fields else "")).strip(),
                url=form["action"].split("#", 1)[0],
            ))
        if tag in self._SKIP:
            self._skip_depth = max(0, self._skip_depth - 1)
            if tag in self._HARD_SKIP:
                self._hard_skip_depth = max(0, self._hard_skip_depth - 1)
            return
        if tag == "title":
            self._in_title = False
        elif tag == "a" and self._link_href is not None:
            href = self._link_href
            self._link_href = None
            label = " ".join(" ".join(self._link_parts).split())[:200]
            self._link_parts = []
            if self._link_hint and self._link_hint not in label:
                # Icon anchors often carry the channel/number
                # only in aria-label/title.
                label = (label + " " + self._link_hint).strip()[:200]
            if href and not self._hard_skip_depth:
                self._consume_anchor(
                    href, label, self._link_context, self._link_attrs
                )
            self._link_context = ""
            self._link_hint = ""
            self._link_attrs = {}
            # Following text is the next channel's label zone.
            self._segment_parts = []
        elif tag in {"p", "div", "section", "article", "li", "tr", "h1", "h2", "h3", "h4", "address"}:
            self.text_parts.append("\n")
            self._segment_parts = []

    def _consume_encoded_attributes(self, tag, attributes) -> None:
        """Encoded/structured channels in element attributes.

        Cloudflare ``data-cfemail`` (XOR-encoded), ``data-email``
        style attributes and microdata ``itemprop`` content are
        published channels even when the visible text is a
        placeholder such as "[email protected]".
        """
        if tag in {"input", "textarea", "select", "option"}:
            return
        if attributes.get("type", "").lower() == "hidden":
            return
        label = (
            attributes.get("aria-label", "")
            or attributes.get("title", "")
        ).strip()[:200]
        context = self._segment_context()
        cfemail = _decode_cfemail(attributes.get("data-cfemail", ""))
        if cfemail:
            self._add_contact(ContactLink(
                kind="email", value=cfemail,
                text=label or "encoded email", context=context,
            ))
            return
        for attribute in (
            "data-email", "data-mail", "data-contact-email",
            "data-correo",
        ):
            value = html.unescape(
                unquote(attributes.get(attribute, ""))
            ).strip()
            if value:
                self._add_contact(ContactLink(
                    kind="email", value=value,
                    text=label or "encoded email", context=context,
                ))
                return
        itemprop = attributes.get("itemprop", "").lower()
        content = html.unescape(
            attributes.get("content", "")
        ).strip()
        if content and itemprop == "email":
            self._add_contact(ContactLink(
                kind="email",
                value=content.removeprefix("mailto:"),
                text=label or "microdata email", context=context,
            ))
        elif content and itemprop in {"telephone", "phone"}:
            self._add_contact(ContactLink(
                kind="phone",
                value=content.removeprefix("tel:"),
                text=label or "microdata telephone",
                context=context,
            ))

    def _consume_anchor(
        self, href: str, label: str, context: str = "",
        attributes: dict | None = None,
    ) -> None:
        attributes = attributes or {}
        lowered = href.lower()
        cfemail = _decode_cfemail(attributes.get("data-cfemail", ""))
        if not cfemail and "email-protection#" in lowered:
            cfemail = _decode_cfemail(
                href.rsplit("#", 1)[-1].strip()
            )
        if cfemail:
            self._add_contact(ContactLink(
                kind="email", value=cfemail,
                text=label or "encoded email", context=context,
            ))
            return
        if lowered.startswith("mailto:"):
            raw = html.unescape(
                unquote(href[7:].split("?", 1)[0])
            )
            for address in re.split(r"[,;]", raw):
                address = address.strip()
                if address:
                    self._add_contact(ContactLink(
                        kind="email", value=address, text=label,
                        context=context,
                    ))
            return
        if lowered.startswith("tel:"):
            # A tel: link is voice phone only, whatever label
            # or nearby WhatsApp word surrounds it.
            number = unquote(href[4:].split(";", 1)[0]).strip()
            if number:
                self._add_contact(ContactLink(
                    kind="phone", value=number, text=label,
                    context=context,
                ))
            return
        whatsapp_numbers = _whatsapp_numbers_from_link(href, label)
        if whatsapp_numbers is not None:
            for number in whatsapp_numbers:
                self._add_contact(ContactLink(
                    kind="whatsapp", value=number, text=label,
                    url=href, context=context,
                ))
            return
        if lowered.startswith(("javascript:", "#", "data:", "whatsapp:")):
            return
        resolved = urljoin(self.base_url, href)
        if len(self.links) < 200:
            self.links.append(PageLink(url=resolved, text=label))

    def handle_data(self, data):
        if self._ld_json_parts is not None:
            if sum(len(part) for part in self._ld_json_parts) < 32768:
                self._ld_json_parts.append(data)
            return
        if self._forms and not self._hard_skip_depth and data.strip():
            if sum(len(part) for part in self._forms[-1]["text"]) < 600:
                self._forms[-1]["text"].append(data.strip())
        if self._skip_depth:
            # Anchor labels inside soft-skipped regions (e.g. a
            # mailto inside a button) still name the contact link.
            if (
                not self._hard_skip_depth
                and self._link_href is not None
                and data.strip()
            ):
                self._link_parts.append(data)
            return
        if self._in_title:
            self.title_parts.append(data)
            return
        if data.strip():
            self.text_parts.append(data)
            if self._link_href is not None:
                self._link_parts.append(data)
            elif sum(len(part) for part in self._segment_parts) < 600:
                self._segment_parts.append(data)

    def _consume_ld_json(self, raw: str) -> None:
        try:
            payload = json.loads(raw)
        except (ValueError, TypeError):
            return
        stack = [payload]
        seen = 0
        while stack and seen < 40:
            item = stack.pop()
            seen += 1
            if isinstance(item, list):
                stack.extend(item)
                continue
            if not isinstance(item, dict):
                continue
            stack.extend(value for value in item.values() if isinstance(value, (dict, list)))
            item_type = str(item.get("@type", ""))
            if re.search(r"ContactPoint", item_type) or (
                "contactType" in item and ("email" in item or "telephone" in item)
            ):
                self._consume_ld_contact_point(item)
                continue
            if re.search(r"\bPerson\b", item_type):
                self._consume_ld_person(item)
                continue
            if not re.search(r"Organization|LocalBusiness|Corporation|Store|Company", item_type):
                continue
            for label, key in (("Organization name", "name"), ("Legal name", "legalName"),
                               ("Description", "description"), ("Telephone", "telephone"),
                               ("Email", "email")):
                if isinstance(item.get(key), str) and item[key].strip():
                    self.structured_lines.append(f"{label}: {item[key].strip()}")
            for email in self._ld_texts(item, "email"):
                self._add_contact(ContactLink(
                    kind="email",
                    value=email.removeprefix("mailto:"),
                    text="JSON-LD organization email",
                ))
            for telephone in self._ld_texts(item, "telephone"):
                self._add_contact(ContactLink(
                    kind="phone",
                    value=telephone.removeprefix("tel:"),
                    text="JSON-LD organization telephone",
                ))
            for same_as in self._ld_texts(item, "sameAs"):
                for number in (
                    _whatsapp_numbers_from_link(same_as, "") or []
                ):
                    self._add_contact(ContactLink(
                        kind="whatsapp", value=number,
                        text="JSON-LD organization WhatsApp",
                        url=same_as,
                    ))
            address = item.get("address")
            if isinstance(address, dict):
                pieces = [
                    str(address.get(key, "")).strip()
                    for key in ("streetAddress", "addressLocality", "addressRegion",
                                "postalCode", "addressCountry")
                ]
                pieces = [piece for piece in pieces if piece]
                if pieces:
                    self.structured_lines.append("Address: " + ", ".join(pieces))
            elif isinstance(address, str) and address.strip():
                self.structured_lines.append(f"Address: {address.strip()}")

    @staticmethod
    def _ld_text(item: dict, key: str) -> str:
        value = item.get(key)
        return value.strip()[:200] if isinstance(value, str) else ""

    @staticmethod
    def _ld_texts(item: dict, key: str) -> list[str]:
        value = item.get(key)
        if isinstance(value, str):
            return [value.strip()[:500]] if value.strip() else []
        if isinstance(value, list):
            return [
                entry.strip()[:500]
                for entry in value
                if isinstance(entry, str) and entry.strip()
            ][:10]
        return []

    def _consume_ld_contact_point(self, item: dict) -> None:
        contact_type = self._ld_text(item, "contactType")
        name = self._ld_text(item, "name")
        url = self._ld_text(item, "url")
        emails = self._ld_texts(item, "email")
        telephones = self._ld_texts(item, "telephone")
        for email in emails:
            self._add_contact(ContactLink(
                kind="email", value=email.removeprefix("mailto:"),
                text="JSON-LD contactPoint", name=name,
                contact_type=contact_type, url=url,
            ))
        for telephone in telephones:
            self._add_contact(ContactLink(
                kind="phone", value=telephone.removeprefix("tel:"),
                text="JSON-LD contactPoint", name=name,
                contact_type=contact_type, url=url,
            ))
        whatsapp_numbers = (
            _whatsapp_numbers_from_link(url, name) if url else None
        )
        if whatsapp_numbers:
            for number in whatsapp_numbers:
                self._add_contact(ContactLink(
                    kind="whatsapp", value=number,
                    text="JSON-LD contactPoint", name=name,
                    contact_type=contact_type, url=url,
                ))
        elif url and not emails and not telephones:
            self._add_contact(ContactLink(
                kind="contact_form", value=urljoin(self.base_url, url),
                text="JSON-LD contactPoint", name=name,
                contact_type=contact_type, url=urljoin(self.base_url, url),
            ))

    def _consume_ld_person(self, item: dict) -> None:
        name = self._ld_text(item, "name")
        if not name:
            return
        emails = [
            email.removeprefix("mailto:")
            for email in self._ld_texts(item, "email")
        ]
        telephones = [
            telephone.removeprefix("tel:")
            for telephone in self._ld_texts(item, "telephone")
        ]
        email = emails[0] if emails else ""
        telephone = telephones[0] if telephones else ""
        self._add_contact(ContactLink(
            kind="person", value=email or telephone or name,
            text="JSON-LD Person", name=name,
            job_title=self._ld_text(item, "jobTitle"),
            contact_type=email and "email" or (telephone and "phone" or ""),
            url=self._ld_text(item, "url"),
        ))
        for extra_email in emails[1:]:
            self._add_contact(ContactLink(
                kind="email", value=extra_email,
                text="JSON-LD Person", name=name,
                job_title=self._ld_text(item, "jobTitle"),
            ))
        for extra_telephone in telephones[1:] + (
            telephones[:1] if email and telephone else []
        ):
            self._add_contact(ContactLink(
                kind="phone", value=extra_telephone,
                text="JSON-LD Person",
                name=name, job_title=self._ld_text(item, "jobTitle"),
            ))


_WHATSAPP_HOSTS = {
    "wa.me", "www.wa.me",
    "api.whatsapp.com", "www.api.whatsapp.com",
    "chat.whatsapp.com", "www.chat.whatsapp.com",
    "wa.link", "www.wa.link",
}


def _anchor_phone_numbers(label: str) -> list[str]:
    """Numbers written in a WhatsApp anchor's own text.

    ``wa.link``/``chat.whatsapp.com`` short links carry no
    number in the URL; the anchor text is then the published
    number evidence.  Adjacent numbers are split, never merged.
    """
    numbers: list[str] = []
    for chunk in re.split(r"[/;|\n]+", label or ""):
        groups = re.findall(r"\d+", chunk)
        if not groups:
            continue
        has_plus = "+" in chunk.split(groups[0], 1)[0]
        current: list[str] = []
        current_digits = 0

        def emit() -> None:
            nonlocal current, current_digits
            if 7 <= current_digits <= 15:
                digits = "".join(current)
                number = ("+" if has_plus and not numbers else "") + digits
                if number not in numbers:
                    numbers.append(number)
            current = []
            current_digits = 0

        for group in groups:
            if current and (
                current_digits + len(group) > 15
                or (
                    current_digits >= 9
                    and current_digits + len(group) > 11
                )
            ):
                emit()
            current.append(group)
            current_digits += len(group)
        emit()
    return numbers


def _whatsapp_numbers_from_link(
    href: str, label: str = ""
) -> list[str] | None:
    """WhatsApp numbers for a deep link, ``None`` if not one.

    Recognised, number-specific forms: ``whatsapp:`` scheme,
    ``wa.me``, ``api.whatsapp.com``, ``chat.whatsapp.com`` and
    ``wa.link`` (exact hosts only, so lookalike hosts never
    qualify).  The number comes from the URL when present,
    otherwise from the anchor text; a short link with no
    published number yields ``[]`` -- no number is invented.
    """
    try:
        parts = urlsplit((href or "").strip())
    except ValueError:
        return None
    host = (parts.hostname or "").lower()
    scheme = parts.scheme.lower()
    if scheme != "whatsapp" and host not in _WHATSAPP_HOSTS:
        return None
    if scheme not in {"whatsapp", "http", "https"}:
        return None
    query = parse_qs(parts.query)
    candidates = [
        (query.get("phone") or [""])[0],
        parts.path.strip("/").split("/", 1)[0],
        parts.netloc if scheme == "whatsapp" else "",
    ]
    for candidate in candidates:
        digits = re.sub(r"\D", "", unquote(candidate or ""))
        # A short-link code is alphanumeric; only a purely
        # numeric path/query value is a published number.
        if candidate and re.fullmatch(
            r"\+?[\d\s().\-]+", unquote(candidate).strip()
        ) and 7 <= len(digits) <= 15:
            return ["+" + digits]
    return _anchor_phone_numbers(label)


def _whatsapp_number_from_url(href: str) -> str:
    """First WhatsApp number in the URL itself, else ''."""
    numbers = _whatsapp_numbers_from_link(href, "")
    return numbers[0] if numbers else ""


def _decode_cfemail(value: str) -> str:
    """Decode a Cloudflare ``data-cfemail`` XOR-encoded address."""
    text = (value or "").strip()
    if len(text) < 6 or len(text) % 2 or not re.fullmatch(
        r"[0-9a-fA-F]+", text
    ):
        return ""
    try:
        raw = bytes.fromhex(text)
    except ValueError:
        return ""
    key = raw[0]
    decoded = bytes(byte ^ key for byte in raw[1:]).decode(
        "utf-8", errors="ignore"
    ).strip()
    return decoded if "@" in decoded else ""


def extract_html(body: bytes, content_type: str, base_url: str) -> tuple[str, str, tuple[PageLink, ...]]:
    """Title, sanitised text and page links (legacy 3-tuple contract)."""
    title, text, links, _contacts = extract_html_with_contacts(
        body, content_type, base_url
    )
    return title, text, links


def extract_html_with_contacts(
    body: bytes, content_type: str, base_url: str
) -> tuple[str, str, tuple[PageLink, ...], tuple[ContactLink, ...]]:
    """Like :func:`extract_html` plus published contact channels.

    Contact links (mailto/tel/WhatsApp anchors, form actions, JSON-LD
    ``contactPoint``/``Person``) are returned separately so contact
    extraction never depends on the truncated/sanitised page text.
    """
    charset = "utf-8"
    match = re.search(r"charset=([\w.-]+)", content_type or "", re.IGNORECASE)
    if match:
        charset = match.group(1)
    try:
        decoded = body.decode(charset, errors="replace")
    except LookupError:
        decoded = body.decode("utf-8", errors="replace")
    if "text/plain" in (content_type or ""):
        return "", sanitize_untrusted_text(html.unescape(decoded)), (), ()
    parser = _PageParser(base_url)
    try:
        parser.feed(decoded)
        parser.close()
    except Exception:
        # Malformed HTML still yields whatever was collected before the error.
        pass
    title = sanitize_untrusted_text(" ".join(parser.title_parts) or parser.meta.get("og:title", ""), 300)
    pieces: list[str] = []
    if title:
        pieces.append(title)
    for key in ("description", "og:description"):
        if parser.meta.get(key):
            pieces.append(parser.meta[key])
    pieces.extend(parser.structured_lines)
    pieces.append(" ".join(parser.text_parts))
    text = sanitize_untrusted_text("\n".join(pieces))
    # Dedupe links by URL without fragment, preserving order.
    links: dict[str, PageLink] = {}
    for link in parser.links:
        clean = link.url.split("#", 1)[0]
        links.setdefault(clean, PageLink(url=clean, text=link.text))
    contacts: dict[tuple[str, ...], ContactLink] = {}
    for contact in parser.contact_links:
        # Same channel published twice with different own-label
        # context (contact block vs third-party credit) keeps
        # both evidences; extraction merges/rejects by context.
        key = (
            contact.kind, contact.value.lower(),
            contact.name.lower(), contact.text.lower(),
            contact.context.lower(), contact.contact_type.lower(),
        )
        contacts.setdefault(key, contact)
    return title, text, tuple(links.values()), tuple(contacts.values())


def classify_link(url: str, text: str = "") -> str | None:
    try:
        path = urlsplit(url).path.lower()
    except ValueError:
        return None
    segments = [segment for segment in re.split(r"[^a-z0-9]+", path) if segment]
    haystack = "-".join(segments)
    anchor = re.sub(r"[^a-z0-9]+", "-", _fold(text).lower()).strip("-")

    def matches(keywords: tuple[str, ...]) -> bool:
        return any(
            keyword == haystack
            or f"-{keyword}-" in f"-{haystack}-"
            or keyword == anchor
            or (len(keyword) >= 5 and keyword in anchor)
            for keyword in keywords
        )

    if matches(_CONTACT_KEYWORDS):
        return "contact"
    if matches(_ABOUT_KEYWORDS):
        return "about"
    return None


def _fold(value: str) -> str:
    decomposed = unicodedata.normalize("NFKD", value or "")
    return "".join(char for char in decomposed if not unicodedata.combining(char))


# --------------------------------------------------------------------------
# Default resolver + pinned manual HTTP transport
# --------------------------------------------------------------------------

class SystemResolver:
    async def resolve(self, host: str, port: int) -> list[str]:
        loop = asyncio.get_running_loop()
        infos = await loop.getaddrinfo(host, port, type=socket.SOCK_STREAM)
        addresses: list[str] = []
        for info in infos:
            sockaddr = info[4]
            if sockaddr and sockaddr[0] not in addresses:
                addresses.append(str(sockaddr[0]))
        return addresses


def _remaining(deadline: float, clock: Callable[[], float] = time.monotonic) -> float:
    return deadline - clock()


async def _read_exactly(
    reader: asyncio.StreamReader,
    count: int,
    deadline: float,
    clock: Callable[[], float] = time.monotonic,
) -> bytes:
    chunks: list[bytes] = []
    remaining = count
    while remaining > 0:
        timeout = _remaining(deadline, clock)
        if timeout <= 0:
            raise RetrievalError("request_timeout")
        chunk = await asyncio.wait_for(
            reader.read(min(65536, remaining)),
            timeout=timeout,
        )
        if not chunk:
            raise RetrievalError("truncated_response")
        chunks.append(chunk)
        remaining -= len(chunk)
    return b"".join(chunks)


async def _read_line(
    reader: asyncio.StreamReader,
    deadline: float,
    limit: int = 8192,
    clock: Callable[[], float] = time.monotonic,
) -> bytes:
    timeout = _remaining(deadline, clock)
    if timeout <= 0:
        raise RetrievalError("request_timeout")
    line = await asyncio.wait_for(reader.readline(), timeout=timeout)
    if len(line) > limit:
        raise RetrievalError("response_headers_too_large")
    return line


async def read_http_response(
    reader: asyncio.StreamReader,
    max_bytes: int,
    deadline: float,
    clock: Callable[[], float] = time.monotonic,
) -> RawResponse:
    """Parse one HTTP/1.1 response with strict header/body caps.

    Every read is bounded by the time remaining until ``deadline``,
    recalculated before the read, never by a fresh per-read timeout.
    """
    status_line = await _read_line(reader, deadline, clock=clock)
    match = re.match(rb"HTTP/1\.[01]\s+(\d{3})\b", status_line)
    if not match:
        raise RetrievalError("invalid_http_response")
    status = int(match.group(1))
    headers: dict[str, str] = {}
    header_bytes = len(status_line)
    while True:
        line = await _read_line(reader, deadline, clock=clock)
        header_bytes += len(line)
        if header_bytes > _MAX_HEADER_BYTES or len(headers) > _MAX_HEADERS:
            raise RetrievalError("response_headers_too_large")
        if line in {b"\r\n", b"\n", b""}:
            break
        if b":" not in line:
            raise RetrievalError("invalid_http_response")
        name, value = line.split(b":", 1)
        key = name.decode("latin-1").strip().lower()
        val = value.decode("latin-1").strip()
        if key in headers and key == "content-length" and headers[key] != val:
            raise RetrievalError("invalid_http_response")
        headers.setdefault(key, val)
    if status in {204, 304} or 100 <= status < 200:
        return RawResponse(status=status, headers=headers, body=b"")
    transfer_encoding = headers.get("transfer-encoding", "").lower()
    if "chunked" in transfer_encoding:
        body = bytearray()
        while True:
            size_line = await _read_line(reader, deadline, clock=clock)
            try:
                size = int(size_line.split(b";", 1)[0].strip(), 16)
            except ValueError:
                raise RetrievalError("invalid_http_response") from None
            if size == 0:
                # Consume trailers up to the blank line, bounded.
                for _ in range(_MAX_HEADERS):
                    trailer = await _read_line(reader, deadline, clock=clock)
                    if trailer in {b"\r\n", b"\n", b""}:
                        break
                break
            if len(body) + size > max_bytes:
                raise RetrievalError("response_too_large")
            body.extend(await _read_exactly(reader, size, deadline, clock))
            if await _read_exactly(reader, 2, deadline, clock) != b"\r\n":
                raise RetrievalError("invalid_http_response")
        return RawResponse(status=status, headers=headers, body=bytes(body))
    content_length = headers.get("content-length")
    if content_length is not None:
        try:
            length = int(content_length)
        except ValueError:
            raise RetrievalError("invalid_http_response") from None
        if length < 0:
            raise RetrievalError("invalid_http_response")
        if length > max_bytes:
            raise RetrievalError("response_too_large")
        body = await _read_exactly(reader, length, deadline, clock) if length else b""
        return RawResponse(status=status, headers=headers, body=body)
    # No length: read to EOF (we sent Connection: close), capped.
    body = bytearray()
    while True:
        timeout = _remaining(deadline, clock)
        if timeout <= 0:
            raise RetrievalError("request_timeout")
        chunk = await asyncio.wait_for(reader.read(65536), timeout=timeout)
        if not chunk:
            break
        body.extend(chunk)
        if len(body) > max_bytes:
            raise RetrievalError("response_too_large")
    return RawResponse(status=status, headers=headers, body=bytes(body))


async def close_writer_bounded(
    writer,
    deadline: float,
    clock: Callable[[], float] = time.monotonic,
) -> None:
    """Close ``writer`` without ever exceeding ``deadline``.

    ``wait_closed()`` gets only the time remaining until the deadline;
    if none remains (or it does not finish in time) the transport is
    aborted instead of awaited, so a peer that never completes the
    shutdown handshake cannot stretch the retrieval budget.
    """
    try:
        writer.close()
    except Exception:
        pass
    remaining = _remaining(deadline, clock)
    if remaining > 0:
        try:
            await asyncio.wait_for(writer.wait_closed(), timeout=remaining)
            return
        except Exception:
            pass
    transport = getattr(writer, "transport", None)
    abort = getattr(transport, "abort", None)
    if callable(abort):
        try:
            abort()
        except Exception:
            pass


class PinnedHttpTransport:
    """Manual HTTP(S) to a pre-validated IP; Host/SNI keep the real name."""

    def __init__(
        self,
        user_agent: str = USER_AGENT,
        clock: Callable[[], float] = time.monotonic,
    ):
        self.user_agent = user_agent
        self.clock = clock
        self._ssl_context = ssl.create_default_context()

    async def fetch(self, url: str, pinned_ip: str, timeout: float, max_bytes: int) -> RawResponse:
        parsed = parse_public_url(url)
        if not is_public_ip(pinned_ip):
            raise RetrievalError("non_public_address")
        if timeout <= 0:
            raise RetrievalError("request_timeout")
        deadline = self.clock() + timeout
        host_header = f"[{parsed.host}]" if ":" in parsed.host else parsed.host
        target = parsed.path + (f"?{parsed.query}" if parsed.query else "")
        request = (
            f"GET {target} HTTP/1.1\r\n"
            f"Host: {host_header}\r\n"
            f"User-Agent: {self.user_agent}\r\n"
            "Accept: text/html,application/xhtml+xml,text/plain\r\n"
            "Accept-Language: es,en;q=0.8,pt;q=0.6\r\n"
            "Accept-Encoding: identity\r\n"
            "Connection: close\r\n\r\n"
        ).encode("ascii", errors="ignore")
        writer: asyncio.StreamWriter | None = None
        try:
            # Connect, drain and every read each get only the budget
            # remaining at that moment, recalculated before the step.
            connect_timeout = _remaining(deadline, self.clock)
            if connect_timeout <= 0:
                raise RetrievalError("request_timeout")
            if parsed.scheme == "https":
                reader, writer = await asyncio.wait_for(
                    asyncio.open_connection(
                        pinned_ip,
                        parsed.port,
                        ssl=self._ssl_context,
                        server_hostname=parsed.host,
                        limit=_MAX_HEADER_BYTES,
                    ),
                    timeout=connect_timeout,
                )
            else:
                reader, writer = await asyncio.wait_for(
                    asyncio.open_connection(pinned_ip, parsed.port, limit=_MAX_HEADER_BYTES),
                    timeout=connect_timeout,
                )
            drain_timeout = _remaining(deadline, self.clock)
            if drain_timeout <= 0:
                raise RetrievalError("request_timeout")
            writer.write(request)
            await asyncio.wait_for(writer.drain(), timeout=drain_timeout)
            return await read_http_response(reader, max_bytes, deadline, self.clock)
        except RetrievalError:
            raise
        except (asyncio.TimeoutError, TimeoutError):
            raise RetrievalError("request_timeout") from None
        except ssl.SSLError:
            # Certificate/handshake failures are a distinct diagnostic
            # stage from plain TCP connection failures; the controlled
            # code carries no certificate/host details.
            raise RetrievalError("tls_failed") from None
        except OSError:
            raise RetrievalError("connection_failed") from None
        finally:
            if writer is not None:
                await close_writer_bounded(writer, deadline, self.clock)


# --------------------------------------------------------------------------
# Retriever
# --------------------------------------------------------------------------

@dataclass
class _Budget:
    deadline: float
    clock: Callable[[], float] = time.monotonic
    total_bytes: int = 0
    failures: list[RetrievalFailure] = field(default_factory=list)
    diagnostics: list[RetrievalDiagnostic] = field(default_factory=list)
    limits: RetrievalLimits = field(default_factory=RetrievalLimits)
    # Invoked after every diagnostic event so a caller enforcing the
    # same deadline from outside can keep a partial-result snapshot:
    # if that outer deadline cancels retrieval at exactly the budget
    # limit, the pages/diagnostics gathered so far are already in the
    # caller's hands instead of being discarded with the cancelled
    # coroutine.  It never extends the deadline.
    on_record: Callable[[], None] | None = None

    def remaining(self) -> float:
        """Seconds left in the one global retrieval budget (may be <= 0)."""
        return self.deadline - self.clock()

    def record(
        self,
        stage: str,
        status: str,
        code: str = "ok",
        *,
        started: float | None = None,
        count: int = 0,
        retrieved_count: int = 0,
        rejected_count: int = 0,
        http_status: int | None = None,
        page_kind: str | None = None,
    ) -> None:
        if len(self.diagnostics) >= 200:
            return
        duration_ms = 0.0
        if started is not None:
            duration_ms = max(0.0, (self.clock() - started) * 1000.0)
        self.diagnostics.append(
            RetrievalDiagnostic(
                stage=stage,
                status=status,
                code=re.sub(r"[^a-z0-9_]+", "_", code.lower()).strip("_") or "ok",
                duration_ms=round(duration_ms, 3),
                count=max(0, count),
                retrieved_count=max(0, retrieved_count),
                rejected_count=max(0, rejected_count),
                http_status=http_status,
                page_kind=page_kind,
            )
        )
        if self.on_record is not None:
            self.on_record()


@dataclass(frozen=True)
class _RobotsDecision:
    """RFC 9309 outcome for one origin (scheme + host).

    ``status`` is ``allowed`` (2xx parsed; ``parser`` decides per path),
    ``unavailable`` (4xx other than 429, including 401/403: no rules,
    crawling allowed) or ``unreachable`` (429, 5xx, network/DNS/timeout:
    complete disallow).
    """

    status: str
    parser: RobotFileParser | None = None
    crawl_delay: float = 0.0

    def can_fetch(self, url: str) -> bool:
        if self.status == "unavailable":
            return True
        if self.status == "unreachable" or self.parser is None:
            return False
        return self.parser.can_fetch(_ROBOTS_TOKEN, url)


def _diagnostic_stage_for_code(code: str) -> tuple[str, str]:
    """Map a controlled retrieval code to (diagnostic stage, status)."""
    if code in {"tls_failed", "ssl_failed", "certificate_failed"}:
        return "tls", "failed"
    if code in {
        "non_public_address", "blocked_host", "host_not_allowed",
        "unsupported_scheme", "url_credentials_not_allowed",
        "non_standard_port_not_allowed", "invalid_host", "invalid_url",
    }:
        return "ssrf_validation", "rejected"
    if code in {
        "invalid_http_response", "response_headers_too_large",
        "truncated_response", "response_too_large",
        "unsupported_content_encoding", "unsupported_content_type",
    }:
        return "parsing", "rejected"
    if code in {"redirect_loop", "too_many_redirects", "insecure_redirect"}:
        return "redirects", "rejected"
    if code.startswith("robots"):
        return "robots", "rejected"
    if code in {"dns_timeout", "dns_resolution_failed"}:
        return "dns", "timeout" if code.endswith("timeout") else "failed"
    if code in {"total_timeout", "total_byte_budget_exceeded",
                "total_text_budget_exceeded"}:
        return "budget", "timeout" if code == "total_timeout" else "rejected"
    if "timeout" in code:
        return "http", "timeout"
    return "http", "failed"


class OfficialWebsiteRetriever:
    """Retrieve homepage + about/contact pages from an official website."""

    def __init__(
        self,
        resolver: Resolver | None = None,
        transport: Transport | None = None,
        limits: RetrievalLimits | None = None,
        clock: Callable[[], float] = time.monotonic,
    ):
        self.limits = limits or RetrievalLimits()
        self.clock = clock
        self.resolver = resolver or SystemResolver()
        self.transport = transport or PinnedHttpTransport(
            self.limits.user_agent, clock=clock
        )

    async def retrieve(
        self,
        website: str | None = None,
        domain: str | None = None,
        timeout_seconds: float | None = None,
        execution_profile: str = "sync",
        partial_result_callback: Callable[[RetrievalResult], None] | None = None,
        discover_related: bool = True,
    ) -> RetrievalResult:
        start = normalise_start_url(website, domain)
        if start is None:
            return RetrievalResult(
                start_url=None,
                failures=(RetrievalFailure(url="", code="no_official_website"),),
                diagnostics=(
                    RetrievalDiagnostic(
                        stage="ssrf_validation",
                        status="skipped",
                        code="no_official_website",
                    ),
                ),
            )
        return await self.retrieve_url(
            start,
            timeout_seconds=timeout_seconds,
            execution_profile=execution_profile,
            partial_result_callback=partial_result_callback,
            discover_related=discover_related,
        )

    async def retrieve_url(
        self,
        start_url: str,
        timeout_seconds: float | None = None,
        execution_profile: str = "sync",
        partial_result_callback: Callable[[RetrievalResult], None] | None = None,
        discover_related: bool = True,
    ) -> RetrievalResult:
        # ``discover_related=False`` fetches only the start URL: for
        # callers that already hold verified evidence URLs (e.g.
        # contact discovery reusing research evidence) and must not
        # redo homepage/about/contact discovery.
        # ``partial_result_callback`` (optional) receives an immutable
        # snapshot after every diagnostic event and every retrieved
        # page, so a caller enforcing the same evidence deadline from
        # outside preserves partial pages + diagnostics when that
        # deadline cancels retrieval, instead of losing everything
        # gathered before the budget ran out.  The snapshot is
        # evidence already retrieved inside the budget; emitting it
        # never extends the 12s/45s deadline.
        if execution_profile not in {"sync", "async_research"}:
            raise ValueError("unknown execution_profile")
        # One global deadline for robots + every page/redirect/retry.
        # Sync: a caller budget can only shrink the configured limits
        # (12s total / 4s per request by default).  Async research:
        # the caller may extend evidence retrieval to at most 45s
        # total with at most 12s per request/DNS attempt, so a slow
        # official site is not cut off by the synchronous caps; every
        # attempt still draws on the one global deadline.
        if execution_profile == "async_research":
            total = 45.0 if timeout_seconds is None else min(45.0, timeout_seconds)
            limits = replace(
                self.limits,
                total_timeout_seconds=total,
                request_timeout_seconds=max(
                    self.limits.request_timeout_seconds, min(12.0, total)
                )
                if total > 0
                else self.limits.request_timeout_seconds,
            )
        else:
            total = self.limits.total_timeout_seconds
            if timeout_seconds is not None:
                total = min(total, timeout_seconds)
            limits = replace(self.limits, total_timeout_seconds=total)
        budget = _Budget(
            deadline=self.clock() + total, clock=self.clock, limits=limits
        )
        pages: list[RetrievedPage] = []
        robots_status = "not_fetched"
        snapshot_start_url: str | None = start_url

        def emit_partial() -> None:
            if partial_result_callback is None:
                return
            try:
                partial_result_callback(
                    RetrievalResult(
                        start_url=snapshot_start_url,
                        pages=tuple(pages),
                        failures=tuple(budget.failures),
                        robots_status=robots_status,
                        total_bytes=budget.total_bytes,
                        diagnostics=tuple(budget.diagnostics),
                    )
                )
            except Exception:
                # A snapshot consumer must never break retrieval.
                pass

        budget.on_record = emit_partial
        budget.record(
            "budget",
            "ok" if total > 0 else "timeout",
            "evidence_budget_async_research"
            if execution_profile == "async_research"
            else "evidence_budget_sync",
            count=int(max(0.0, total) * 1000),
        )
        dns_cache: dict[str, list[str]] = {}
        robots_cache: dict[str, _RobotsDecision] = {}
        try:
            parsed_start = parse_public_url(start_url)
        except RetrievalError as error:
            budget.record(
                "ssrf_validation", "rejected", error.code, rejected_count=1
            )
            return RetrievalResult(
                start_url=None,
                failures=(RetrievalFailure(url="", code=error.code),),
                diagnostics=tuple(budget.diagnostics),
            )
        snapshot_start_url = parsed_start.url
        budget.record("ssrf_validation", "ok", "start_url_validated", count=1)
        allowed_hosts = official_host_variants(parsed_start.host)
        # IP-literal official sites have no www counterpart.
        try:
            ipaddress.ip_address(parsed_start.host)
            allowed_hosts = {parsed_start.host}
        except ValueError:
            pass
        if total <= 0:
            budget.record("budget", "timeout", "total_timeout", rejected_count=1)
            return RetrievalResult(
                start_url=parsed_start.url,
                failures=(RetrievalFailure(url=parsed_start.url, code="total_timeout"),),
                diagnostics=tuple(budget.diagnostics),
            )

        start_decision = await self._robots_for_origin(
            parsed_start, allowed_hosts, budget, dns_cache, robots_cache
        )
        robots_status = start_decision.status
        if not start_decision.can_fetch(parsed_start.url):
            budget.failures.append(
                RetrievalFailure(url=parsed_start.url, code="robots_disallowed")
            )
            budget.record(
                "robots", "rejected", "robots_disallowed",
                rejected_count=1, page_kind="homepage",
            )
            return RetrievalResult(
                start_url=parsed_start.url,
                failures=tuple(budget.failures),
                robots_status=robots_status,
                total_bytes=budget.total_bytes,
                diagnostics=tuple(budget.diagnostics),
            )

        attempted: set[str] = set()
        succeeded_kinds: set[str] = set()
        total_text_chars = 0
        # Candidate queue: (url, kind).  Homepage first; about/contact
        # candidates are appended after the homepage is parsed.
        queue: list[tuple[str, str]] = [(parsed_start.url, "homepage")]
        queued: set[str] = {parsed_start.url}

        def enqueue(url: str, kind: str) -> None:
            clean = url.split("#", 1)[0]
            if clean not in queued and clean not in attempted:
                queued.add(clean)
                queue.append((clean, kind))

        async def robots_checker(parsed: ParsedUrl) -> None:
            """Raise before fetching a hop its origin's robots disallows.

            Fetches/caches robots for a previously unseen origin (e.g.
            the ``www`` variant a redirect points at) within the same
            global budget, then checks this exact hop URL.
            """
            decision = await self._robots_for_origin(
                parsed, allowed_hosts, budget, dns_cache, robots_cache
            )
            if budget.remaining() <= 0:
                raise RetrievalError("total_timeout")
            if not decision.can_fetch(parsed.url):
                raise RetrievalError("robots_disallowed")

        while queue and len(attempted) < limits.max_pages:
            if budget.remaining() <= 0:
                budget.failures.append(RetrievalFailure(url="", code="total_timeout"))
                budget.record("budget", "timeout", "total_timeout", rejected_count=1)
                break
            if budget.total_bytes >= limits.max_total_bytes:
                budget.failures.append(RetrievalFailure(url="", code="total_byte_budget_exceeded"))
                budget.record(
                    "budget", "rejected", "total_byte_budget_exceeded",
                    rejected_count=1, count=budget.total_bytes,
                )
                break
            url, kind = queue.pop(0)
            if kind in succeeded_kinds:
                continue
            if url in attempted:
                continue
            # Crawl-delay of the target origin, when already known.
            crawl_delay = 0.0
            try:
                origin = parse_public_url(url, allowed_hosts).origin
            except RetrievalError:
                origin = ""
            decision = robots_cache.get(origin)
            if decision is not None:
                crawl_delay = decision.crawl_delay
            if crawl_delay > 0 and len(attempted) >= 1:
                if budget.remaining() <= crawl_delay:
                    budget.failures.append(
                        RetrievalFailure(url=url, code="robots_crawl_delay_exceeds_budget")
                    )
                    budget.record(
                        "robots", "rejected",
                        "robots_crawl_delay_exceeds_budget",
                        rejected_count=1, page_kind=kind,
                    )
                    break
                await asyncio.sleep(crawl_delay)
                if budget.remaining() <= 0:
                    budget.failures.append(RetrievalFailure(url="", code="total_timeout"))
                    budget.record(
                        "budget", "timeout", "total_timeout",
                        rejected_count=1, page_kind=kind,
                    )
                    break
            attempted.add(url)
            try:
                final_url, response = await self._fetch_with_redirects(
                    url,
                    allowed_hosts,
                    budget,
                    dns_cache,
                    limits.max_bytes_per_page,
                    robots_checker=robots_checker,
                    page_kind=kind,
                )
            except RetrievalError as error:
                budget.failures.append(RetrievalFailure(url=url, code=error.code))
                # The diagnostic for this failure was recorded inside
                # the fetch, before the failure entry existed; refresh
                # the partial snapshot so both survive a deadline
                # cancellation on the next page.
                emit_partial()
                if kind == "homepage" and error.code in {
                    "non_public_address", "blocked_host", "host_not_allowed",
                    "unsupported_scheme", "url_credentials_not_allowed",
                    "non_standard_port_not_allowed", "invalid_host", "invalid_url",
                    "robots_disallowed",
                }:
                    break
                continue
            if response.status != 200:
                budget.failures.append(
                    RetrievalFailure(url=url, code=f"http_{response.status}")
                )
                budget.record(
                    "http", "failed", f"http_{response.status}",
                    rejected_count=1, http_status=response.status,
                    page_kind=kind,
                )
                continue
            content_type = response.headers.get("content-type", "").lower()
            media_type = content_type.split(";", 1)[0].strip()
            if media_type and media_type not in _ALLOWED_CONTENT_TYPES:
                budget.failures.append(
                    RetrievalFailure(url=url, code="unsupported_content_type")
                )
                budget.record(
                    "parsing", "rejected", "unsupported_content_type",
                    rejected_count=1, http_status=response.status,
                    page_kind=kind,
                )
                continue
            extraction_started = self.clock()
            title, text, links, page_contacts = extract_html_with_contacts(
                response.body, content_type, final_url
            )
            budget.record(
                "parsing", "ok", "html_parsed", started=extraction_started,
                count=len(response.body), http_status=response.status,
                page_kind=kind,
            )
            remaining_text = limits.max_total_text_chars - total_text_chars
            if remaining_text <= 0:
                budget.failures.append(RetrievalFailure(url=url, code="total_text_budget_exceeded"))
                budget.record(
                    "budget", "rejected", "total_text_budget_exceeded",
                    rejected_count=1, page_kind=kind,
                )
                break
            # Identity/activity segments survive truncation even when
            # navigation/catalogue content precedes them on the page.
            text = prioritize_identity_activity_text(
                text, min(limits.max_text_chars_per_page, remaining_text)
            )
            # A contact page may publish only a form/mailto with
            # almost no prose; its contact links are still evidence.
            if len(text) < 40 and not page_contacts:
                budget.failures.append(RetrievalFailure(url=url, code="insufficient_page_text"))
                budget.record(
                    "extraction", "rejected", "insufficient_page_text",
                    started=extraction_started, count=len(text),
                    rejected_count=1, page_kind=kind,
                )
                continue
            budget.record(
                "extraction", "ok", "text_extracted",
                started=extraction_started, count=len(text),
                retrieved_count=1, page_kind=kind,
            )
            total_text_chars += len(text)
            page = RetrievedPage(
                url=url,
                final_url=final_url,
                status=response.status,
                title=title,
                text=text,
                links=links,
                content_type=media_type,
                byte_count=len(response.body),
                page_kind=kind,
                contact_links=page_contacts,
            )
            pages.append(page)
            # Snapshot immediately: the extraction diagnostic was
            # recorded before this page existed in the list, and a
            # budget-exhaustion cancellation on a later page must not
            # lose a page already retrieved inside the budget.
            emit_partial()
            if kind in {"about", "contact"}:
                succeeded_kinds.add(kind)

            if kind == "homepage" and discover_related:
                about_links: list[str] = []
                contact_links: list[str] = []
                for link in links:
                    link_kind = classify_link(link.url, link.text)
                    if link_kind == "about" and len(about_links) < 3:
                        about_links.append(link.url)
                    elif link_kind == "contact" and len(contact_links) < 3:
                        contact_links.append(link.url)
                # Linked pages first, then interleaved common paths so both
                # categories get a chance within the page budget.
                if about_links:
                    enqueue(about_links[0], "about")
                if contact_links:
                    enqueue(contact_links[0], "contact")
                origin = parse_public_url(final_url).origin
                interleaved: list[tuple[str, str]] = []
                for index in range(max(len(_COMMON_ABOUT_PATHS), len(_COMMON_CONTACT_PATHS))):
                    if index < len(_COMMON_ABOUT_PATHS):
                        interleaved.append((origin + _COMMON_ABOUT_PATHS[index], "about"))
                    if index < len(_COMMON_CONTACT_PATHS):
                        interleaved.append((origin + _COMMON_CONTACT_PATHS[index], "contact"))
                for candidate_url, candidate_kind in interleaved:
                    enqueue(candidate_url, candidate_kind)
                for extra in about_links[1:]:
                    enqueue(extra, "about")
                for extra in contact_links[1:]:
                    enqueue(extra, "contact")
            if succeeded_kinds >= {"about", "contact"}:
                break

        emit_partial()
        return RetrievalResult(
            start_url=parsed_start.url,
            pages=tuple(pages),
            failures=tuple(budget.failures),
            robots_status=robots_status,
            total_bytes=budget.total_bytes,
            diagnostics=tuple(budget.diagnostics),
        )

    async def _robots_for_origin(
        self,
        parsed: ParsedUrl,
        allowed_hosts: set[str],
        budget: _Budget,
        dns_cache: dict[str, list[str]],
        robots_cache: dict[str, _RobotsDecision],
    ) -> _RobotsDecision:
        """Fetch (once per origin) and classify robots.txt per RFC 9309.

        2xx: parse rules.  4xx except 429 (401/403 included): file
        unavailable, crawling allowed.  429, 5xx, any other status and
        every network/DNS/timeout/redirect failure: unreachable,
        complete disallow.  Robots redirects (at least five) are
        followed only to SSRF-allowed official hosts, inside the same
        global budget; the rules are those of the final response but
        cached for the origin that was asked about.
        """
        origin = parsed.origin
        cached = robots_cache.get(origin)
        if cached is not None:
            budget.record("robots", "skipped", "robots_cache_hit", page_kind="robots")
            return cached
        robots_url = f"{origin}/robots.txt"
        decision: _RobotsDecision
        robots_started = self.clock()
        try:
            _, response = await self._fetch_with_redirects(
                robots_url,
                allowed_hosts,
                budget,
                dns_cache,
                budget.limits.max_robots_bytes,
                max_redirects=budget.limits.max_robots_redirects,
                page_kind="robots",
            )
        except RetrievalError as error:
            budget.failures.append(
                RetrievalFailure(url=robots_url, code=f"robots_{error.code}")
            )
            # Keep the underlying code visible too (e.g.
            # non_public_address, total_timeout) for diagnostics.
            if error.code not in {failure.code for failure in budget.failures}:
                budget.failures.append(
                    RetrievalFailure(url=robots_url, code=error.code)
                )
            decision = _RobotsDecision(status="unreachable")
            robots_cache[origin] = decision
            budget.record(
                "robots",
                "timeout" if "timeout" in error.code else "failed",
                f"robots_{error.code}",
                started=robots_started, rejected_count=1, page_kind="robots",
            )
            return decision
        if 200 <= response.status < 300:
            parser = RobotFileParser()
            parser.set_url(robots_url)
            text = response.body.decode("utf-8", errors="replace")
            parser.parse(text.splitlines())
            try:
                crawl_delay = float(parser.crawl_delay(_ROBOTS_TOKEN) or 0)
            except (TypeError, ValueError):
                crawl_delay = 0.0
            decision = _RobotsDecision(
                status="allowed", parser=parser, crawl_delay=max(0.0, crawl_delay)
            )
            budget.record(
                "robots", "ok", "robots_allowed", started=robots_started,
                count=len(response.body), http_status=response.status,
                page_kind="robots",
            )
        elif 400 <= response.status < 500 and response.status != 429:
            decision = _RobotsDecision(status="unavailable")
            budget.record(
                "robots", "ok", "robots_unavailable", started=robots_started,
                count=len(response.body), http_status=response.status,
                page_kind="robots",
            )
        else:
            # 429 (temporary server failure), 5xx and anything else:
            # assume complete disallow until robots can be retrieved.
            budget.failures.append(
                RetrievalFailure(
                    url=robots_url, code=f"robots_http_{response.status}"
                )
            )
            decision = _RobotsDecision(status="unreachable")
            budget.record(
                "robots", "failed", f"robots_http_{response.status}",
                started=robots_started, rejected_count=1,
                http_status=response.status, page_kind="robots",
            )
        robots_cache[origin] = decision
        return decision

    async def _resolve_validated(
        self,
        parsed: ParsedUrl,
        budget: _Budget,
        dns_cache: dict[str, list[str]],
        page_kind: str | None = None,
    ) -> list[str]:
        if parsed.host in dns_cache:
            budget.record(
                "dns", "skipped", "dns_cache_hit",
                count=len(dns_cache[parsed.host]), page_kind=page_kind,
            )
            return dns_cache[parsed.host]
        dns_started = self.clock()
        try:
            ipaddress.ip_address(parsed.host)
            addresses = [parsed.host]
        except ValueError:
            remaining = budget.remaining()
            if remaining <= 0:
                budget.record(
                    "budget", "timeout", "total_timeout",
                    started=dns_started, rejected_count=1, page_kind=page_kind,
                )
                raise RetrievalError("total_timeout") from None
            try:
                addresses = await asyncio.wait_for(
                    self.resolver.resolve(parsed.host, parsed.port),
                    timeout=min(budget.limits.request_timeout_seconds, remaining),
                )
            except (asyncio.TimeoutError, TimeoutError):
                code = (
                    "total_timeout" if budget.remaining() <= 0 else "dns_timeout"
                )
                budget.record(
                    "dns", "timeout", code, started=dns_started,
                    rejected_count=1, page_kind=page_kind,
                )
                raise RetrievalError(code) from None
            except RetrievalError as error:
                budget.record(
                    "dns", "failed", error.code, started=dns_started,
                    rejected_count=1, page_kind=page_kind,
                )
                raise
            except Exception:
                budget.record(
                    "dns", "failed", "dns_resolution_failed",
                    started=dns_started, rejected_count=1, page_kind=page_kind,
                )
                raise RetrievalError("dns_resolution_failed") from None
            if budget.remaining() <= 0:
                budget.record(
                    "budget", "timeout", "total_timeout",
                    started=dns_started, rejected_count=1, page_kind=page_kind,
                )
                raise RetrievalError("total_timeout")
        unique = list(dict.fromkeys(str(address).strip() for address in addresses if str(address).strip()))
        if not unique:
            budget.record(
                "dns", "failed", "dns_resolution_failed",
                started=dns_started, rejected_count=1, page_kind=page_kind,
            )
            raise RetrievalError("dns_resolution_failed")
        budget.record(
            "dns", "ok", "dns_resolved", started=dns_started,
            count=len(unique), page_kind=page_kind,
        )
        # Any non-public answer poisons the whole result (rebinding/mixed
        # answers must never be partially trusted), including a mixed
        # public-IPv4/private-IPv6 (or vice versa) answer and fake-IP
        # answers from intercepting resolvers.  Only the count is
        # recorded, never an address.
        if any(not is_public_ip(address) for address in unique):
            budget.record(
                "ssrf_validation", "rejected", "non_public_address",
                count=len(unique), rejected_count=1, page_kind=page_kind,
            )
            raise RetrievalError("non_public_address")
        budget.record(
            "ssrf_validation", "ok", "addresses_validated",
            count=len(unique), page_kind=page_kind,
        )
        dns_cache[parsed.host] = unique
        return unique

    async def _fetch_with_redirects(
        self,
        url: str,
        allowed_hosts: set[str],
        budget: _Budget,
        dns_cache: dict[str, list[str]],
        max_bytes: int,
        max_redirects: int | None = None,
        robots_checker: Callable[[ParsedUrl], Awaitable[None]] | None = None,
        page_kind: str | None = None,
    ) -> tuple[str, RawResponse]:
        redirect_limit = (
            budget.limits.max_redirects if max_redirects is None else max_redirects
        )
        current = url
        seen: set[str] = set()
        for hop in range(redirect_limit + 1):
            if budget.remaining() <= 0:
                budget.record(
                    "budget", "timeout", "total_timeout",
                    rejected_count=1, page_kind=page_kind,
                )
                raise RetrievalError("total_timeout")
            try:
                parsed = parse_public_url(current, allowed_hosts)
            except RetrievalError as error:
                budget.record(
                    "ssrf_validation", "rejected", error.code,
                    rejected_count=1, page_kind=page_kind,
                )
                if hop > 0:
                    budget.record(
                        "redirects", "rejected", error.code,
                        rejected_count=1, page_kind=page_kind,
                    )
                raise
            if parsed.url in seen:
                budget.record(
                    "redirects", "rejected", "redirect_loop",
                    rejected_count=1, page_kind=page_kind,
                )
                raise RetrievalError("redirect_loop")
            seen.add(parsed.url)
            # Robots for this hop's origin (fetching it first when the
            # hop changed host/scheme) is checked before any connection
            # to the hop itself is attempted.
            if robots_checker is not None:
                try:
                    await robots_checker(parsed)
                except RetrievalError as error:
                    if error.code == "robots_disallowed":
                        budget.record(
                            "robots", "rejected", error.code,
                            rejected_count=1, page_kind=page_kind,
                        )
                    raise
                if budget.remaining() <= 0:
                    budget.record(
                        "budget", "timeout", "total_timeout",
                        rejected_count=1, page_kind=page_kind,
                    )
                    raise RetrievalError("total_timeout")
            addresses = await self._resolve_validated(
                parsed, budget, dns_cache, page_kind=page_kind
            )
            remaining_total = budget.limits.max_total_bytes - budget.total_bytes
            if remaining_total <= 0:
                budget.record(
                    "budget", "rejected", "total_byte_budget_exceeded",
                    rejected_count=1, count=budget.total_bytes,
                    page_kind=page_kind,
                )
                raise RetrievalError("total_byte_budget_exceeded")
            hop_max = min(max_bytes, remaining_total)
            response: RawResponse | None = None
            last_error: RetrievalError | None = None
            for address in addresses:
                # Recalculate before *every* IP connection attempt: a
                # slow/failed attempt consumes budget, it never grants
                # the next attempt a fresh request timeout.
                remaining_time = budget.remaining()
                if remaining_time <= 0:
                    budget.record(
                        "budget", "timeout", "total_timeout",
                        rejected_count=1, page_kind=page_kind,
                    )
                    raise RetrievalError("total_timeout")
                timeout = min(budget.limits.request_timeout_seconds, remaining_time)
                attempt_started = self.clock()
                try:
                    response = await asyncio.wait_for(
                        self.transport.fetch(parsed.url, address, timeout, hop_max),
                        timeout=timeout,
                    )
                    if parsed.scheme == "https":
                        budget.record(
                            "tls", "ok", "tls_ok", started=attempt_started,
                            count=1, http_status=response.status,
                            page_kind=page_kind,
                        )
                    budget.record(
                        "http", "ok", "http_response",
                        started=attempt_started, count=len(response.body),
                        http_status=response.status, page_kind=page_kind,
                    )
                    break
                except RetrievalError as error:
                    last_error = error
                    stage, status = _diagnostic_stage_for_code(error.code)
                    budget.record(
                        stage, status, error.code, started=attempt_started,
                        rejected_count=1, page_kind=page_kind,
                    )
                    if error.code in {"response_too_large", "invalid_http_response",
                                      "response_headers_too_large", "truncated_response"}:
                        raise
                    if budget.remaining() <= 0:
                        budget.record(
                            "budget", "timeout", "total_timeout",
                            rejected_count=1, page_kind=page_kind,
                        )
                        raise RetrievalError("total_timeout") from None
                    continue
                except (asyncio.TimeoutError, TimeoutError):
                    budget.record(
                        "http", "timeout", "request_timeout",
                        started=attempt_started, rejected_count=1,
                        page_kind=page_kind,
                    )
                    if budget.remaining() <= 0:
                        budget.record(
                            "budget", "timeout", "total_timeout",
                            rejected_count=1, page_kind=page_kind,
                        )
                        raise RetrievalError("total_timeout") from None
                    last_error = RetrievalError("request_timeout")
                    continue
            if response is None:
                raise last_error or RetrievalError("connection_failed")
            if budget.remaining() < 0:
                # A response that only arrived after the global deadline
                # is discarded, not counted as retrieved evidence.
                budget.record(
                    "budget", "timeout", "total_timeout",
                    rejected_count=1, page_kind=page_kind,
                )
                raise RetrievalError("total_timeout")
            if len(response.body) > hop_max:
                budget.record(
                    "parsing", "rejected", "response_too_large",
                    count=len(response.body), rejected_count=1,
                    http_status=response.status, page_kind=page_kind,
                )
                raise RetrievalError("response_too_large")
            content_encoding = response.headers.get("content-encoding", "").strip().lower()
            if content_encoding not in {"", "identity"}:
                budget.record(
                    "parsing", "rejected", "unsupported_content_encoding",
                    rejected_count=1, http_status=response.status,
                    page_kind=page_kind,
                )
                raise RetrievalError("unsupported_content_encoding")
            budget.total_bytes += len(response.body)
            if response.status in _REDIRECT_STATUSES:
                location = response.headers.get("location", "").strip()
                if not location:
                    budget.record(
                        "redirects", "failed", "redirect_without_location",
                        rejected_count=1, http_status=response.status,
                        page_kind=page_kind,
                    )
                    return parsed.url, response
                if hop >= redirect_limit:
                    budget.record(
                        "redirects", "rejected", "too_many_redirects",
                        count=hop + 1, rejected_count=1,
                        http_status=response.status, page_kind=page_kind,
                    )
                    raise RetrievalError("too_many_redirects")
                if budget.remaining() <= 0:
                    budget.record(
                        "budget", "timeout", "total_timeout",
                        rejected_count=1, page_kind=page_kind,
                    )
                    raise RetrievalError("total_timeout")
                budget.record(
                    "redirects", "ok", f"redirect_{response.status}",
                    count=hop + 1, http_status=response.status,
                    page_kind=page_kind,
                )
                current = urljoin(parsed.url, location)
                # Validate the next hop immediately (scheme/host/port);
                # robots + DNS for it are validated at the top of the
                # next loop, before it is fetched.
                try:
                    next_parsed = parse_public_url(current, allowed_hosts)
                except RetrievalError as error:
                    budget.record(
                        "ssrf_validation", "rejected", error.code,
                        rejected_count=1, page_kind=page_kind,
                    )
                    budget.record(
                        "redirects", "rejected", error.code,
                        rejected_count=1, page_kind=page_kind,
                    )
                    raise
                if parsed.scheme == "https" and next_parsed.scheme == "http":
                    budget.record(
                        "redirects", "rejected", "insecure_redirect",
                        rejected_count=1, http_status=response.status,
                        page_kind=page_kind,
                    )
                    raise RetrievalError("insecure_redirect")
                continue
            if hop == 0:
                budget.record(
                    "redirects", "skipped", "no_redirect",
                    http_status=response.status, page_kind=page_kind,
                )
            return parsed.url, response
        budget.record(
            "redirects", "rejected", "too_many_redirects",
            rejected_count=1, page_kind=page_kind,
        )
        raise RetrievalError("too_many_redirects")
