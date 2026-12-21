"""Controlled localized terminology shared by discovery query/fallback."""

ES_INDUSTRY = {
    "automotive parts wholesale and distribution": "repuestos automotrices mayorista distribución",
    "automotive parts": "repuestos automotrices",
    "logistics": "logística",
    "hardware": "ferretería",
    "construction materials": "materiales de construcción",
}

ES_COUNTRY = {
    "dominican republic": "República Dominicana",
    "mexico": "México",
}

# Word-level evidence aliases (normalized, accent-free). These only widen
# which language can prove the same criterion; relevance is unchanged.
INDUSTRY_ALIASES = {
    "automotive": ("automotrices", "automotriz", "automotor"),
    "parts": ("repuestos", "refacciones", "autopartes", "piezas"),
    "wholesale": ("mayorista", "mayoreo", "distribuidora"),
    "distribution": ("distribucion", "distribuidora", "distribuidor"),
    "logistics": ("logistica", "logistico"),
    "hardware": ("ferreteria", "ferreterias"),
    "construction": ("construccion",),
    "materials": ("materiales",),
    "retail": ("comercio", "tienda", "tiendas"),
    "furniture": ("muebles", "muebleria"),
    "clothing": ("ropa", "vestimenta"),
    "footwear": ("calzado", "zapatos"),
    "pharmacy": ("farmacia", "farmacias"),
    "pet": ("mascotas",),
    "pets": ("mascotas",),
}

COUNTRY_ALIASES = {
    "dominican republic": ("republica dominicana",),
    "mexico": ("mexico",),
    "spain": ("espana",),
    "united states": ("estados unidos",),
}
