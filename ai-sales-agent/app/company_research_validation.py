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
        {"dominican", "dominicana", "dominicano"},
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


def token_supported(token: str, evidence_tokens: set[str]) -> bool:
    if token in evidence_tokens:
        return True
    synonyms = _TOKEN_SYNONYMS.get(token)
    if synonyms and synonyms & evidence_tokens:
        return True
    # Light stemming for plurals/verb endings in es/en.
    if len(token) > 4:
        stem = token.rstrip("s")
        if stem in evidence_tokens:
            return True
        for candidate in evidence_tokens:
            if len(candidate) > 4 and (
                candidate.startswith(stem[:5]) and token.startswith(candidate[:5])
                and abs(len(candidate) - len(token)) <= 3
            ):
                return True
    return False


def phrase_supported(phrase: str | None, evidence_text: str) -> bool:
    if not phrase or not phrase.strip():
        return False
    evidence_token_set = set(tokens(evidence_text))
    needed = content_tokens(phrase)
    if not needed:
        return False
    if all(token_supported(token, evidence_token_set) for token in needed):
        return True
    # Concatenated brand forms: "One Lux" <-> "Onelux".
    return compact(phrase) in compact(evidence_text) and len(compact(phrase)) >= 4


def name_supported(name: str | None, evidence_text: str) -> bool:
    if not name or not name.strip():
        return False
    needed = distinctive_name_tokens(name)
    if not needed:
        return False
    evidence_token_set = set(tokens(evidence_text))
    if all(token in evidence_token_set for token in needed):
        return True
    joined = "".join(needed)
    return len(joined) >= 4 and joined in compact(evidence_text)


def name_matches_text(name: str | None, text: str) -> bool:
    """Identity match used to reject unrelated external results."""
    return name_supported(name, text)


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
    if not expected_code:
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
