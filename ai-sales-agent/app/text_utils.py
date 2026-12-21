import html
import re


_SCRIPT_STYLE = re.compile(
    r"<\s*(script|style)\b[^>]*>.*?(?:<\s*/\s*\1\s*>|$)",
    re.IGNORECASE | re.DOTALL,
)
_COMMENT = re.compile(r"<!--.*?(?:-->|$)", re.DOTALL)
_TAG = re.compile(r"<\s*/?\s*[a-zA-Z][^>]*>")
_MALFORMED_TAG = re.compile(r"<\s*/?\s*[a-zA-Z][^>]*$")


def clean_plain_text(value: str | None) -> str:
    """Return safe plain text from provider HTML/entities.

    Entities are decoded before tag removal (repeatedly, for double-encoded
    markup) so encoded tags cannot survive as literal HTML. Script/style
    bodies and comments are discarded; malformed trailing tags are removed.
    """
    text = value or ""
    for _ in range(3):
        decoded = html.unescape(text)
        cleaned = _COMMENT.sub(" ", decoded)
        cleaned = _SCRIPT_STYLE.sub(" ", cleaned)
        cleaned = _TAG.sub(" ", cleaned)
        cleaned = _MALFORMED_TAG.sub(" ", cleaned)
        cleaned = " ".join(cleaned.split())
        if cleaned == " ".join(text.split()):
            text = cleaned
            break
        text = cleaned
    # A final decode handles entities that were themselves encoded, then
    # strip again if that revealed markup.
    decoded = html.unescape(text)
    if decoded != text:
        decoded = _TAG.sub(" ", _SCRIPT_STYLE.sub(" ", decoded))
        text = " ".join(decoded.split())
    return text
