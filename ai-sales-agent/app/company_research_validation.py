"""Deterministic, evidence-based validation for company research.

The LLM proposes; this module disposes.  Every verified field and claim is
checked against the actual evidence text with normalisation (accents,
legal suffixes, multilingual synonyms and country aliases) so unsupported
names, geography, activities and claims are dropped rather than trusted.
"""

from __future__ import annotations

import re
import unicodedata

# (ISO alpha-2, aliases in English/Spanish/local forms, already folded)
_COUNTRIES: tuple[tuple[str, tuple[str, ...]], ...] = (
    ("DO", ("dominican republic", "republica dominicana", "dominicana")),
    ("MX", ("mexico", "estados unidos mexicanos")),
    ("CO", ("colombia",)),
    ("PE", ("peru",)),
    ("CL", ("chile",)),
    ("AR", ("argentina",)),
    ("EC", ("ecuador",)),
    ("GT", ("guatemala",)),
    ("CU", ("cuba",)),
    ("BO", ("bolivia",)),
    ("VE", ("venezuela",)),
    ("HN", ("honduras",)),
    ("PY", ("paraguay",)),
    ("NI", ("nicaragua",)),
    ("SV", ("el salvador",)),
    ("CR", ("costa rica",)),
    ("PA", ("panama",)),
    ("UY", ("uruguay",)),
    ("PR", ("puerto rico",)),
    ("BR", ("brazil", "brasil")),
    ("ES", ("spain", "espana")),
    ("US", ("united states", "estados unidos", "usa", "u s a")),
    ("CA", ("canada",)),
    ("PT", ("portugal",)),
    ("FR", ("france", "francia")),
    ("DE", ("germany", "alemania", "deutschland")),
    ("IT", ("italy", "italia")),
    ("NL", ("netherlands", "paises bajos", "holanda", "nederland")),
    ("GB", ("united kingdom", "reino unido", "great britain", "inglaterra", "england")),
    ("SE", ("sweden", "suecia", "sverige")),
    ("NO", ("norway", "noruega", "norge")),
    ("DK", ("denmark", "dinamarca", "danmark")),
    ("FI", ("finland", "finlandia", "suomi")),
    ("PL", ("poland", "polonia", "polska")),
    ("BE", ("belgium", "belgica", "belgie")),
    ("CH", ("switzerland", "suiza", "schweiz")),
    ("AT", ("austria", "osterreich")),
    ("IE", ("ireland", "irlanda")),
    ("JM", ("jamaica",)),
    ("HT", ("haiti",)),
    ("TT", ("trinidad and tobago", "trinidad y tobago")),
    ("BS", ("bahamas",)),
    ("BZ", ("belize", "belice")),
    ("GY", ("guyana",)),
    ("SR", ("suriname", "surinam")),
    ("GF", ("french guiana", "guayana francesa")),
    ("AW", ("aruba",)),
    ("CW", ("curacao", "curazao")),
    ("GP", ("guadeloupe", "guadalupe")),
    ("MQ", ("martinique", "martinica")),
)

COUNTRY_CODE_BY_ALIAS: dict[str, str] = {}
COUNTRY_ALIASES_BY_CODE: dict[str, tuple[str, ...]] = {}
for _code, _aliases in _COUNTRIES:
    COUNTRY_ALIASES_BY_CODE[_code] = _aliases
    for _alias in _aliases:
        COUNTRY_CODE_BY_ALIAS[_alias] = _code

# Canonical display names (English) used when filling a missing country
# from a verified code.
COUNTRY_NAME_BY_CODE: dict[str, str] = {
    "DO": "Dominican Republic", "MX": "Mexico", "CO": "Colombia",
    "PE": "Peru", "CL": "Chile", "AR": "Argentina", "EC": "Ecuador",
    "GT": "Guatemala", "CU": "Cuba", "BO": "Bolivia", "VE": "Venezuela",
    "HN": "Honduras", "PY": "Paraguay", "NI": "Nicaragua",
    "SV": "El Salvador", "CR": "Costa Rica", "PA": "Panama",
    "UY": "Uruguay", "PR": "Puerto Rico", "BR": "Brazil", "ES": "Spain",
    "US": "United States", "CA": "Canada", "PT": "Portugal",
    "FR": "France", "DE": "Germany", "IT": "Italy", "NL": "Netherlands",
    "GB": "United Kingdom", "SE": "Sweden", "NO": "Norway",
    "DK": "Denmark", "FI": "Finland", "PL": "Poland", "BE": "Belgium",
    "CH": "Switzerland", "AT": "Austria", "IE": "Ireland", "JM": "Jamaica",
    "HT": "Haiti", "TT": "Trinidad and Tobago", "BS": "Bahamas",
    "BZ": "Belize", "GY": "Guyana", "SR": "Suriname",
    "GF": "French Guiana", "AW": "Aruba", "CW": "Curacao",
    "GP": "Guadeloupe", "MQ": "Martinique",
}

_LEGAL_SUFFIXES = {
    "srl", "s", "r", "l", "sa", "sas", "sac", "sca", "inc", "llc", "ltd",
    "limited", "corp", "corporation", "company", "co", "gmbh", "bv", "nv",
    "ab", "oy", "as", "ag", "plc", "pty", "eirl", "sc", "cv", "de", "del",
    "la", "el", "y", "e", "and", "the",
    # Note: "group"/"holding"/"international" are NOT ignored -- a verified
    # name must not gain invented descriptors absent from the evidence.
}

_STOPWORDS = {
    # English
    "the", "a", "an", "and", "or", "of", "in", "on", "at", "to", "for",
    "with", "by", "from", "is", "are", "was", "were", "be", "been", "it",
    "its", "this", "that", "as", "their", "they", "we", "our", "you",
    "your", "has", "have", "had", "also", "more", "than", "into", "over",
    # Spanish / Portuguese
    "el", "la", "los", "las", "un", "una", "unos", "unas", "y", "o", "de",
    "del", "en", "con", "por", "para", "al", "su", "sus", "es", "son",
    "se", "que", "como", "mas", "tambien", "desde", "hasta", "entre",
    "sobre", "nuestro", "nuestra", "nuestros", "nuestras", "o", "a", "os",
    "as", "um", "uma", "e", "do", "da", "dos", "das", "em", "com", "ao",
    # French / German / Italian / Dutch / Swedish (common)
    "le", "les", "des", "du", "et", "est", "dans", "pour", "sur", "avec",
    "der", "die", "das", "und", "ist", "im", "von", "zu", "mit", "fur",
    "il", "di", "che", "per", "con", "het", "een", "van", "en", "op",
    "och", "i", "att", "det", "som", "pa", "av", "for", "med", "till",
}

# Multilingual synonym groups: any member in the evidence supports any
# other member in a proposed field/claim (translation-tolerant matching).
_SYNONYM_GROUPS: tuple[frozenset[str], ...] = tuple(
    frozenset(group)
    for group in (
        {"parts", "repuestos", "autopartes", "piezas", "pecas", "spare"},
        {"auto", "automotive", "automotriz", "automotrices", "automotivo",
         "vehiculos", "vehicles", "vehicle", "carros", "cars"},
        {"distribution", "distribucion", "distribuidora", "distribuidor",
         "distributor", "distributes", "distribuye", "distribuyen",
         "distribuicao", "wholesale", "mayorista", "mayoreo"},
        {"logistics", "logistica", "logistico"},
        {"courier", "mensajeria", "paqueteria", "shipping", "envios",
         "envio", "cargo", "carga", "freight", "transporte", "transport"},
        {"retail", "minorista", "detalle", "tienda", "tiendas", "store",
         "stores", "shop", "shops", "comercio", "commercial", "comercial"},
        {"manufacturing", "manufactura", "fabricacion", "fabricante",
         "manufacturer", "fabrica", "manufactures", "fabrica"},
        {"import", "imports", "importacion", "importadora", "importador",
         "importaciones"},
        {"export", "exports", "exportacion", "exportadora", "exportaciones"},
        {"lighting", "iluminacion", "luminarias", "lamparas", "lamps",
         "lights", "led"},
        {"electrical", "electrico", "electrica", "electricos", "electricas",
         "electricity", "electricidad"},
        {"products", "productos", "producto", "product", "articulos",
         "goods", "mercancias", "merchandise"},
        {"services", "servicios", "servicio", "service"},
        {"sales", "ventas", "venta", "sells", "vende", "venden", "selling",
         "comercializa", "comercializacion"},
        {"provides", "ofrece", "provee", "ofrecen", "offers", "offering",
         "brinda", "presta"},
        {"operates", "opera", "operaciones", "operations", "operacion"},
        {"company", "empresa", "compania", "business", "negocio"},
        {"city", "ciudad", "municipio"},
        {"republic", "republica"},
        {"dominican", "dominicana", "dominicano", "dominicanos", "dominicanas"},
        {"panamanian", "panameno", "panamena", "panamenos", "panama"},
        {"caribbean", "caribe", "caribeno", "caribena", "caribenos"},
        {"mexican", "mexicano", "mexicana", "mexico"},
        {"colombian", "colombiano", "colombiana", "colombia"},
        {"peruvian", "peruano", "peruana", "peru"},
        {"chilean", "chileno", "chilena", "chile"},
        {"ecuadorian", "ecuatoriano", "ecuatoriana", "ecuador"},
        {"construction", "construccion", "constructora", "building",
         "edificacion"},
        {"food", "alimentos", "comida", "alimentaria", "alimentarios"},
        {"pharmaceutical", "farmaceutica", "farmaceuticos", "pharmacy",
         "farmacia", "farmacias", "medicamentos", "medicines"},
        {"technology", "tecnologia", "software", "sistemas", "systems"},
        {"inventory", "inventario", "stock", "almacen", "warehouse",
         "warehousing", "almacenamiento", "bodega"},
        {"supply", "suministro", "suministros", "abastecimiento", "supplies"},
        {"equipment", "equipos", "equipo", "maquinaria", "machinery"},
        {"materials", "materiales", "material"},
        {"solutions", "soluciones", "solucion"},
        {"customers", "clientes", "cliente", "clients"},
        {"branches", "sucursales", "sucursal", "branch", "locations",
         "ubicaciones"},
        {"based", "ubicada", "ubicado", "located", "situada", "situado",
         "headquartered", "sede"},
        {"founded", "fundada", "fundado", "established", "establecida"},
        {"years", "anos", "ano", "year"},
        {"quality", "calidad"},
        {"home", "hogar", "casa", "household"},
        {"industrial", "industria", "industry", "industriales"},
        {"agricultural", "agricola", "agricultura", "agriculture", "agro"},
        {"beauty", "belleza", "cosmetics", "cosmeticos", "cosmetica"},
        {"clothing", "ropa", "fashion", "moda", "textil", "textile",
         "garments", "prendas"},
        {"furniture", "muebles", "mobiliario"},
        {"hardware", "ferreteria", "herramientas", "tools"},
        {"paint", "pintura", "pinturas", "paints"},
        {"tires", "neumaticos", "gomas", "llantas", "tyres"},
        {"batteries", "baterias", "bateria", "battery"},
        {"motors", "motores", "motor", "engines", "engine"},
        {"accessories", "accesorios", "accesorio", "accessory"},
        {"workshop", "workshops", "taller", "talleres"},
        {"delivery", "entrega", "entregas", "despacho", "despachos",
         "delivers", "entregan"},
        {"order", "orders", "pedido", "pedidos", "orden", "ordenes"},
        {"brand", "brands", "marca", "marcas"},
        {"brakes", "brake", "frenos", "freno"},
        {"filters", "filter", "filtros", "filtro"},
        {"headlights", "headlight", "faros", "faro"},
        {"energy", "energia", "solar"},
        {"specializes", "specialised", "specialized", "especializa",
         "especializada", "especializado", "especialistas"},
        {"leading", "lider", "lideres", "principal", "principales"},
        {"country", "pais"},
        {"name", "nombre"},
        {"verified", "verificado", "verificada"},
        {"located", "ubicada", "ubicado", "situada", "situado", "based",
         "sede", "headquartered"},
        {"car", "carro", "carros", "auto", "autos", "vehiculo",
         "vehiculos", "vehicle", "vehicles", "automovil", "automoviles"},
        {"accessory", "accesorios"},
        {"replacement", "repuesto", "repuestos", "parts", "piezas"},
        {"store", "tienda", "shop", "comercio", "retail", "minorista"},
        {"warehouse", "almacen", "bodega", "inventory", "inventario",
         "stock", "almacenamiento"},
        {"sell", "sells", "selling", "vende", "venden", "venta",
         "ventas", "sales", "comercializa", "comercializacion"},
        {"light", "lights", "lighting", "iluminacion", "luminarias",
         "lamparas", "lamps"},
        {"electric", "electrical", "electrico", "electrica",
         "electricos", "electricas", "electricidad"},
        {"material", "materials", "materiales"},
        {"equipment", "equipos", "equipo", "maquinaria", "machinery"},
        {"home", "hogar", "casa", "household", "residential",
         "residencial"},
        {"business", "negocio", "negocios", "company", "empresa",
         "commercial", "comercial", "comerciales"},
    )
)

_TOKEN_SYNONYMS: dict[str, frozenset[str]] = {}
for _group in _SYNONYM_GROUPS:
    for _token in _group:
        _TOKEN_SYNONYMS[_token] = _TOKEN_SYNONYMS.get(_token, frozenset()) | _group


def fold_text(value: str | None) -> str:
    decomposed = unicodedata.normalize("NFKD", value or "")
    folded = "".join(char for char in decomposed if not unicodedata.combining(char))
    return folded.lower()


def tokens(value: str | None) -> list[str]:
    return re.findall(r"[a-z0-9]+", fold_text(value))


def compact(value: str | None) -> str:
    return "".join(tokens(value))


def content_tokens(value: str | None) -> list[str]:
    return [
        token for token in tokens(value)
        if token not in _STOPWORDS and len(token) > 1
    ]


def distinctive_name_tokens(name: str | None) -> list[str]:
    return [
        token for token in tokens(name)
        if token not in _LEGAL_SUFFIXES and len(token) > 1
    ]


def singular_token(token: str) -> str:
    """Conservative ES/EN singular form for identity/activity matching.

    Only regular plural morphology is folded (``productos``/``producto``,
    ``motores``/``motor``, ``sucursales``/``sucursal``, ``luces``/``luz``,
    ``companies``/``company``, ``services``/``service``); distinct words
    that merely share a prefix are never equated, so identity matching
    stays strict.  Accents/punctuation are already folded by ``tokens``.
    """
    candidates = singular_candidates(token)
    # Prefer the longest candidate other than the token itself is
    # ambiguous (partes -> parte/part); callers that need exact
    # equivalence use singular_candidates() intersection instead.
    return sorted(candidates, key=lambda value: (-len(value), value))[0]


def singular_candidates(token: str) -> set[str]:
    """All regular ES/EN singular forms a token could be the plural of.

    ``partes`` may be plural of ``parte`` (drop -s) while ``motores``
    is plural of ``motor`` (drop -es) and ``services`` of ``service``;
    generating both candidates and intersecting candidate sets keeps
    equivalence strict without guessing which rule applies.
    """
    candidates = {token}
    if len(token) <= 3:
        return candidates
    if token.endswith("ies") and len(token) > 4:
        candidates.add(token[:-3] + "y")
    if token.endswith("ces") and len(token) > 4:
        # luces -> luz, veces -> vez (Spanish -z plurals).  English
        # services/prices also gain a spurious candidate, but it can
        # only match an evidence token literally equal to it.
        candidates.add(token[:-3] + "z")
    if token.endswith(("ches", "shes", "sses", "xes", "zes")):
        candidates.add(token[:-2])
    if token.endswith("es") and len(token) > 4 and token[-3] not in "aeiou":
        # motores -> motor, actividades -> actividad,
        # distribuciones -> distribucion, sucursales -> sucursal.
        candidates.add(token[:-2])
    if token.endswith("s") and not token.endswith(("ss", "us", "is")):
        candidates.add(token[:-1])
    return candidates


def tokens_equivalent(left: str, right: str) -> bool:
    return bool(singular_candidates(left) & singular_candidates(right))


def _singular_set(values) -> set[str]:
    result: set[str] = set()
    for value in values:
        result.update(singular_candidates(value))
    return result


def token_supported(token: str, evidence_tokens: set[str]) -> bool:
    if token in evidence_tokens:
        return True
    singular_evidence = _singular_set(evidence_tokens)
    if singular_candidates(token) & singular_evidence:
        return True
    synonyms: set[str] = set()
    for candidate in singular_candidates(token):
        synonyms.update(_TOKEN_SYNONYMS.get(candidate, frozenset()))
    if synonyms and _singular_set(synonyms) & singular_evidence:
        return True
    # Bounded verb-ending stemming for activity/summary overlap only
    # (never used for identity): a shared stem of at least six chars
    # with a short ending difference, e.g. distribuye/distribuyen.
    # The previous five-char prefix rule equated distinct words such
    # as distribucion/distribuidora; that is no longer accepted here
    # unless a synonym group above explicitly links them.
    if len(token) > 6:
        for candidate in evidence_tokens:
            if len(candidate) > 6 and (
                candidate[:6] == token[:6]
                and abs(len(candidate) - len(token)) <= 2
            ):
                return True
    return False


def _segments(evidence_text: str) -> list[list[str]]:
    """Token sequences per line/sentence/title segment.

    Identity phrases must occur inside one segment: tokens scattered
    across sentences or pages never assemble into a company name.
    Punctuation (commas, periods in ``S.R.L.``, hyphens, ``|`` title
    separators) and accents are folded by ``tokens``/segmentation, so
    ``Pro-American V.D., S.R.L.`` matches ``Pro American VD SRL``.
    """
    segments = []
    for part in re.split(r"[\n\r.!?;|•·]+", evidence_text or ""):
        segment_tokens = tokens(part)
        if segment_tokens:
            segments.append(segment_tokens)
    return segments


def _sequence_supported(
    needed: list[str],
    evidence_text: str,
    *,
    ignore_tokens: set[str],
    allow_synonyms: bool,
) -> bool:
    """Contiguous, in-order token sequence inside one evidence segment.

    Legal-form/stop tokens are ignored on both sides.  A concatenated
    brand form (``One Lux`` <-> ``Onelux``, ``ProAmerican`` <->
    ``Pro American``) is accepted only when whole evidence tokens
    concatenate exactly to the needed form -- a substring inside a
    longer unrelated token (``Rodasi`` inside ``Rodasimple``) is not
    identity evidence.
    """
    needed = [token for token in needed if token not in ignore_tokens]
    if not needed:
        return False
    joined = "".join(needed)
    for segment in _segments(evidence_text):
        visible = [token for token in segment if token not in ignore_tokens]
        for start in range(len(visible)):
            # Exact/singular-plural (and optionally synonym) sequence.
            if start + len(needed) <= len(visible) and all(
                tokens_equivalent(needed[offset], visible[start + offset])
                or (
                    allow_synonyms
                    and token_supported(
                        needed[offset], {visible[start + offset]}
                    )
                )
                for offset in range(len(needed))
            ):
                return True
            # Concatenated form aligned to whole-token boundaries.
            if len(joined) >= 4:
                built = ""
                for token in visible[start:]:
                    built += token
                    if built == joined:
                        return True
                    if len(built) >= len(joined) or not joined.startswith(built):
                        break
                # Reverse concatenation: needed is one token, evidence
                # splits it (Onelux <-> One Lux).
                if len(needed) == 1 and len(needed[0]) >= 4:
                    built = ""
                    for token in visible[start:]:
                        built += token
                        if built == needed[0]:
                            return True
                        if len(built) >= len(needed[0]) or not needed[0].startswith(built):
                            break
    return False


def phrase_supported(
    phrase: str | None, evidence_text: str, *, strict: bool = False
) -> bool:
    if not phrase or not phrase.strip():
        return False
    needed = content_tokens(phrase)
    if not needed:
        return False
    if strict:
        # Identity phrases (e.g. a verified city) must occur as one
        # contiguous phrase in one segment, with singular/plural and
        # explicit synonym tolerance.
        return _sequence_supported(
            needed,
            evidence_text,
            ignore_tokens=_STOPWORDS,
            allow_synonyms=True,
        )
    # Non-identity hints (industry) may be translated with different
    # word order (``auto parts`` / ``repuestos automotrices``), so
    # every token must be supported somewhere, or the whole phrase
    # must appear concatenated at token boundaries.
    evidence_token_set = set(tokens(evidence_text))
    if all(token_supported(token, evidence_token_set) for token in needed):
        return True
    return _sequence_supported(
        needed,
        evidence_text,
        ignore_tokens=_STOPWORDS,
        allow_synonyms=False,
    )


def name_supported(name: str | None, evidence_text: str) -> bool:
    if not name or not name.strip():
        return False
    needed = distinctive_name_tokens(name)
    if not needed:
        return False
    # Strict identity: every distinctive token, in order, contiguous
    # in one segment; only accents, punctuation, legal suffixes and
    # regular singular/plural morphology may differ.  No synonyms, no
    # dropped/added distinctive tokens, no substring matches.
    return _sequence_supported(
        needed,
        evidence_text,
        ignore_tokens=_LEGAL_SUFFIXES,
        allow_synonyms=False,
    )


def name_matches_text(name: str | None, text: str) -> bool:
    """Identity match used to reject unrelated external results."""
    return name_supported(name, text)


# ----------------------------------------------------------------------
# Brand / legal / trading / domain aliases
# ----------------------------------------------------------------------
#
# Source relevance (pre-AI) and identity verification (post-AI) are
# different questions.  A prospect record may carry the full legal
# name ("Pro American VD SRL", "Onelux Car SRL") while the official
# site and directories use the trading brand ("ProAmerican",
# "One Lux"), omit initials, or concatenate/split the brand, and the
# domain may append a descriptor ("oneluxcar.com").  Requiring the
# full legal name contiguously before the AI ever sees safely
# retrieved official content conflates those questions and discards
# relevant evidence.  The helpers below recognise alias forms for
# *relevance*; ``name_supported`` above stays strict, and a proposed
# verified name must still have every non-alias token supported
# (``name_alias_supported``), so invented descriptors are rejected.

# Descriptor tokens describe what a company does / its legal or
# organisational form; they never identify it on their own and may be
# present in the legal name but absent from the brand (or vice versa,
# or translated).  Multilingual on purpose.
_DESCRIPTOR_TOKENS = {
    "auto", "autos", "automotriz", "automotrices", "automotive",
    "car", "cars", "carro", "carros", "vehiculos", "vehicles",
    "motor", "motors", "motores", "parts", "repuestos", "autopartes",
    "piezas", "distribuidora", "distribuidor", "distribucion",
    "distribution", "distributor", "comercial", "commercial",
    "comercio", "industrial", "industria", "industry", "group",
    "grupo", "holding", "holdings", "international", "internacional",
    "global", "services", "servicios", "servicio", "service",
    "solutions", "soluciones", "company", "empresa", "compania",
    "trading", "import", "imports", "importadora", "importacion",
    "export", "exports", "exportadora", "exportacion", "lighting",
    "iluminacion", "electric", "electrical", "electrico", "electrica",
    "electricos", "products", "productos", "producto", "store",
    "tienda", "shop", "center", "centre", "centro", "inversiones",
    "investments", "investment", "inversion", "negocios", "business",
    "enterprises", "enterprise", "corporacion", "corporation",
    "logistics", "logistica", "cargo", "express", "systems",
    "sistemas", "technology", "tecnologia", "online", "web",
    "market", "mercado", "supply", "suministros", "equipment",
    "equipos", "materials", "materiales", "accessories", "accessory",
    "accesorios", "accesorio", "workshop", "taller", "talleres", "retail",
    "wholesale", "mayorista", "ventas", "sales",
}

# Weak tokens stay part of the alias sequence (dropping them would
# over-match) but a name made only of them is ambiguous: it needs
# corroboration (geography, industry, domain, official overlap or a
# second independent source) before it can identify a company.
_WEAK_NAME_TOKENS = {
    "pro", "american", "americana", "americano", "dominican",
    "dominicana", "dominicano", "national", "nacional", "general",
    "central", "united", "quality", "best", "first", "premier",
    "prime", "plus", "max", "super", "mega", "real", "new",
    "nueva", "nuevo", "one", "uno", "una", "san", "santo", "santa",
    "america", "americas", "caribe", "caribbean", "latam", "norte",
    "sur", "este", "oeste", "north", "south", "east", "west",
    "city", "ciudad", "capital", "metro", "direct", "directo",
}

# Generic affixes a domain label may append/prepend to the brand
# (oneluxcar -> onelux, rodasisrl -> rodasi, gruporodasi -> rodasi).
_DOMAIN_AFFIXES = (
    "autopartes", "repuestos", "distribuidora", "comercial",
    "industrial", "iluminacion", "lighting", "electric", "group",
    "grupo", "online", "store", "tienda", "shop", "parts", "autos",
    "auto", "cars", "car", "srl", "sas", "inc", "ltd", "corp", "do",
    "rd", "net", "com", "web", "pro",
)


def core_name_tokens(name: str | None) -> list[str]:
    """Brand-core tokens: distinctive minus descriptors and initials.

    ``Pro American VD SRL`` -> ``[pro, american]`` (initials and legal
    form dropped, weak tokens kept so the sequence stays specific);
    ``Onelux Car`` -> ``[onelux]``; ``Rodasi SRL`` -> ``[rodasi]``.
    When nothing but descriptors/initials remains, the distinctive
    tokens are returned so callers can treat the name as ambiguous
    instead of matching everything.
    """
    distinctive = distinctive_name_tokens(name)
    core = [
        token for token in distinctive
        if token not in _DESCRIPTOR_TOKENS and len(token) > 2
    ]
    return core or distinctive


def _strip_domain_affixes(compact_form: str) -> str:
    """Brand core of a concatenated form, generic affixes removed."""
    result = compact_form
    changed = True
    while changed and len(result) > 4:
        changed = False
        for affix in _DOMAIN_AFFIXES:
            if result.endswith(affix) and len(result) - len(affix) >= 4:
                result = result[: -len(affix)]
                changed = True
            elif result.startswith(affix) and len(result) - len(affix) >= 4:
                result = result[len(affix):]
                changed = True
    return result


def domain_core_token(domain_label: str | None) -> str | None:
    """Brand core implied by a domain label, or ``None`` if too weak."""
    label = compact(domain_label)
    if len(label) < 3:
        return None
    core = _strip_domain_affixes(label)
    return core if len(core) >= 3 else None


def _alias_strength(core: list[str]) -> str:
    """``strong`` when the core can identify, else ``ambiguous``."""
    if not core:
        return "ambiguous"
    if all(token in _WEAK_NAME_TOKENS or token in _DESCRIPTOR_TOKENS
           for token in core):
        return "ambiguous"
    if len(core) == 1 and len(core[0]) <= 3:
        # Short acronyms (EPS) match many companies: corroborate.
        return "ambiguous"
    if "".join(core) in _WEAK_NAME_TOKENS:
        return "ambiguous"
    return "strong"


def _compact_alias_in_text(compact_core: str, text: str) -> bool:
    """Concatenated brand at whole-token boundaries, affix-tolerant.

    ``onelux`` matches the token ``oneluxcar`` (generic suffix) and
    the split ``one lux``; it never matches inside an unrelated
    longer token (``rodasi`` inside ``rodasimple``: the remainder
    ``mple`` is not a generic affix or initials).
    """
    if len(compact_core) < 3:
        return False
    stripped = _strip_domain_affixes(compact_core)
    candidates = {compact_core, stripped} - {""}
    for segment in _segments(text):
        visible = [t for t in segment if t not in _LEGAL_SUFFIXES]
        for start in range(len(visible)):
            built = ""
            for token in visible[start:]:
                built += token
                if built in candidates:
                    return True
                # Evidence token carries a generic/initial suffix on
                # the brand core (oneluxcar, proamericanvd).
                for candidate in candidates:
                    if built.startswith(candidate) and len(candidate) >= 4:
                        remainder = built[len(candidate):]
                        if remainder in _DOMAIN_AFFIXES or (
                            len(remainder) <= 3
                            and remainder.isalpha()
                            and built == visible[start]
                        ):
                            return True
                if len(built) > max(len(c) for c in candidates) + 12:
                    break
    return False


def name_alias_match(
    name: str | None,
    text: str,
    domain_label: str | None = None,
) -> str | None:
    """How ``text`` relates to a company name: exact|alias|ambiguous.

    ``exact``: the full distinctive name occurs contiguously.
    ``alias``: the brand core (legal form, initials and descriptors
    dropped, concatenation/splitting and domain affixes tolerated)
    occurs, and the core is distinctive enough to identify.
    ``ambiguous``: a match exists but the name is made of weak/generic
    tokens or a short acronym, so corroboration is required.
    ``None``: no relation -- an unrelated result.
    """
    if not name or not text:
        return None
    core = core_name_tokens(name)
    strength = _alias_strength(core)
    if name_supported(name, text):
        return "exact" if strength == "strong" else "ambiguous"
    matched = bool(core) and (
        _sequence_supported(
            core, text, ignore_tokens=_LEGAL_SUFFIXES,
            allow_synonyms=False,
        )
        or _compact_alias_in_text("".join(core), text)
    )
    if not matched and domain_label:
        domain_core = domain_core_token(domain_label)
        if domain_core and (
            _compact_alias_in_text(domain_core, text)
            or name_supported(domain_core, text)
        ):
            # The domain the prospect record itself supplied implies
            # this brand core; a text carrying it is related even
            # when the legal name's core is spelled differently.
            matched = True
            if _alias_strength([domain_core]) == "strong":
                strength = "strong"
    if not matched:
        return None
    return "alias" if strength == "strong" else "ambiguous"


def _extra_name_components_supported(
    name: str, core: list[str], text: str
) -> bool:
    """Every non-core component of a proposed verified name is in evidence.

    Legal suffixes, initials and descriptors are identity claims, not
    free decorations: brand-only evidence verifies the trading name
    (``Pro American``, ``Onelux``), never an expanded legal name
    (``Pro American VD SRL``) whose initials/legal form the evidence
    never shows.  Alias matching may establish source *relevance*;
    verification needs each extra component actually present (legal
    forms also as dotted initials, ``S.R.L.`` == ``SRL``; initials
    also concatenated onto the brand, ``ProAmericanVD``).
    """
    evidence_tokens = tokens(text)
    evidence_set = set(evidence_tokens)
    compact_core = "".join(core)
    # Dotted legal forms in evidence ("S.R.L.") tokenise to single
    # letters; join consecutive single letters back into one form.
    joined_forms: set[str] = set()
    run = ""
    for token in evidence_tokens + [""]:
        if len(token) == 1:
            run += token
        else:
            if len(run) >= 2:
                joined_forms.add(run)
            run = ""
    proposed = tokens(name)
    index = 0
    while index < len(proposed):
        token = proposed[index]
        if len(token) == 1:
            # Dotted initials/legal form in the proposed name.
            end = index
            while end < len(proposed) and len(proposed[end]) == 1:
                end += 1
            form = "".join(proposed[index:end])
            if form not in evidence_set and form not in joined_forms:
                return False
            index = end
            continue
        index += 1
        if token in core:
            continue
        if token in evidence_set or token in joined_forms:
            continue
        if token in _DESCRIPTOR_TOKENS and token_supported(
            token, evidence_set
        ):
            continue
        # Initials concatenated onto the brand core in one evidence
        # token (proamericanvd carries VD; rodasisrl carries SRL).
        if len(token) <= 3 and any(
            evidence_token == compact_core + token
            or evidence_token.endswith(token)
            and evidence_token[: -len(token)] == compact_core
            for evidence_token in evidence_set
        ):
            continue
        return False
    return True


def name_alias_supported(name: str | None, text: str) -> bool:
    """Post-AI verified-name check, alias-tolerant but not inventive.

    The brand core must occur in the evidence (exact, split or
    concatenated) *and* every additional proposed component --
    legal suffix, initials, descriptor -- must itself be supported
    by the evidence.  ``Onelux`` verifies from brand evidence and
    ``Onelux Lighting`` from ``Onelux Iluminación``, while
    ``Pro American VD SRL`` and ``Rodasi SRL`` do not verify from
    brand-only evidence: the shorter trading name is the verified
    name, the expanded legal name stays unverified.
    """
    if not name or not text:
        return False
    core = core_name_tokens(name)
    if not core:
        return False
    if not _extra_name_components_supported(name, core, text):
        return False
    if name_supported(name, text):
        return True
    if _alias_strength(core) != "strong":
        # Weak/acronym names need exact support; alias loosening on
        # generic tokens would verify the wrong company.
        return False
    return bool(
        _sequence_supported(
            core, text, ignore_tokens=_LEGAL_SUFFIXES,
            allow_synonyms=False,
        )
        or _compact_alias_in_text("".join(core), text)
    )


def names_alias_related(
    left: str | None,
    right: str | None,
    domain_label: str | None = None,
) -> bool:
    """True when two name forms plausibly denote the same company.

    Both identities must support the relationship through their own
    brand cores.  The domain label is deliberately not used here:
    one side matching the domain core never relates it to an
    unrelated name on the other side (``Rodasi`` vs ``Motores del
    Caribe`` on rodasi.net), however the domain was supplied.
    """
    if not left or not right:
        return False
    if name_alias_match(left, right) in {"exact", "alias"}:
        return True
    if name_alias_match(right, left) in {"exact", "alias"}:
        return True
    def related_core(name: str) -> str:
        compact_core = "".join(core_name_tokens(name))
        stripped = _strip_domain_affixes(compact_core)
        # Affix stripping must leave a distinctive core: collapsing
        # proamerican/americanpro to the weak token american would
        # relate two different weak brands.
        if stripped in _WEAK_NAME_TOKENS or stripped in _DESCRIPTOR_TOKENS:
            return compact_core
        return stripped

    left_core = related_core(left)
    right_core = related_core(right)
    return bool(
        left_core
        and left_core == right_core
        and len(left_core) >= 4
    )


def overlap_ratio(text: str | None, evidence_text: str) -> float:
    needed = content_tokens(text)
    if not needed:
        return 0.0
    evidence_token_set = set(tokens(evidence_text))
    supported = sum(1 for token in needed if token_supported(token, evidence_token_set))
    return supported / len(needed)


def unsupported_proper_nouns_or_numbers(
    text: str | None,
    evidence_text: str,
    allowed_texts: list[str] | None = None,
) -> list[str]:
    """Capitalised names / numbers in ``text`` absent from the evidence."""
    if not text:
        return []
    evidence_folded = fold_text(evidence_text)
    evidence_compact = compact(evidence_text)
    allowed = set()
    for allowed_text in allowed_texts or []:
        allowed.update(tokens(allowed_text))
    unsupported: list[str] = []
    for number in re.findall(r"\d[\d.,]*", text):
        digits = re.sub(r"\D", "", number)
        if digits and digits not in re.sub(r"\D", "", evidence_text):
            unsupported.append(number)
    sentences = re.split(r"(?<=[.!?])\s+", text)
    for sentence in sentences:
        words = re.findall(r"[A-Za-zÀ-ÿ][\wÀ-ÿ'-]*", sentence)
        for position, word in enumerate(words):
            if position == 0:
                continue  # sentence-initial capital is not a proper noun
            if not word[:1].isupper() or len(word) < 3:
                continue
            folded = fold_text(word)
            if folded in _STOPWORDS or folded in allowed:
                continue
            if folded in _LEGAL_SUFFIXES:
                continue  # SRL/Inc/Ltd forms are not factual claims
            if folded in evidence_folded or folded in evidence_compact:
                continue
            # Country adjectives etc. via synonyms (Dominican/Dominicana).
            if token_supported(folded, set(tokens(evidence_text))):
                continue
            unsupported.append(word)
    return unsupported


def country_code_for(country: str | None) -> str | None:
    if not country:
        return None
    return COUNTRY_CODE_BY_ALIAS.get(fold_text(country).strip())


def country_supported(country: str | None, evidence_text: str) -> bool:
    if not country:
        return False
    code = country_code_for(country)
    folded_evidence = f" {fold_text(evidence_text)} "
    if code:
        return any(
            f" {alias} " in folded_evidence
            or f" {alias}," in folded_evidence
            or f" {alias}." in folded_evidence
            or f", {alias}" in folded_evidence
            for alias in COUNTRY_ALIASES_BY_CODE[code]
        )
    return phrase_supported(country, evidence_text)


def detect_country(evidence_text: str) -> tuple[str, str] | None:
    """Longest country alias present in the text -> (name, code)."""
    folded = f" {fold_text(evidence_text)} "
    best: tuple[int, str, str] | None = None
    for code, aliases in COUNTRY_ALIASES_BY_CODE.items():
        for alias in aliases:
            if len(alias) < 4:
                continue
            if f" {alias} " in folded or f" {alias}," in folded or f", {alias}" in folded:
                candidate = (len(alias), COUNTRY_NAME_BY_CODE[code], code)
                if best is None or candidate[0] > best[0]:
                    best = candidate
    if best is None:
        return None
    return best[1], best[2]


def mentions_other_country(evidence_text: str, expected_code: str | None) -> bool:
    """True only when another country is mentioned *instead of* the
    expected one.  Importing from, shipping to or comparing with
    another country while the expected country is also present is
    normal company text, not evidence of a different company."""
    if not expected_code:
        return False
    expected_name = COUNTRY_NAME_BY_CODE.get(expected_code)
    if expected_name and country_supported(expected_name, evidence_text):
        return False
    detected = detect_country(evidence_text)
    return detected is not None and detected[1] != expected_code


_LANGUAGE_STOPWORDS: dict[str, set[str]] = {
    "es": {"el", "la", "los", "las", "de", "en", "con", "para", "por",
           "una", "nuestro", "nuestra", "empresa", "servicios", "productos"},
    "en": {"the", "and", "of", "to", "in", "for", "with", "our", "your",
           "company", "services", "products", "we", "are"},
    "pt": {"o", "a", "os", "as", "de", "em", "com", "para", "uma", "nosso",
           "nossa", "empresa", "servicos", "produtos"},
    "fr": {"le", "la", "les", "des", "de", "dans", "pour", "avec", "notre",
           "entreprise", "services", "produits"},
    "de": {"der", "die", "das", "und", "ist", "im", "von", "mit", "fur",
           "unternehmen", "produkte", "dienstleistungen"},
    "it": {"il", "di", "che", "per", "con", "nostra", "azienda", "servizi",
           "prodotti", "della", "delle"},
    "nl": {"het", "een", "van", "en", "op", "voor", "met", "ons", "bedrijf",
           "producten", "diensten"},
    "sv": {"och", "i", "att", "det", "som", "pa", "av", "for", "med",
           "foretag", "produkter", "tjanster", "vara"},
}


def detect_language(evidence_text: str) -> str | None:
    token_list = tokens(evidence_text)
    if len(token_list) < 20:
        return None
    scores = {
        language: sum(1 for token in token_list if token in stopwords)
        for language, stopwords in _LANGUAGE_STOPWORDS.items()
    }
    best_language, best_score = max(scores.items(), key=lambda item: item[1])
    if best_score < 4:
        return None
    others = [score for language, score in scores.items() if language != best_language]
    if others and best_score <= max(others):
        return None
    return best_language
