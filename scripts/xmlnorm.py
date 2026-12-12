"""Tolerant readers for the price-transparency XML files: every chain spells tags differently."""
import xml.etree.ElementTree as ET


def _key(tag):
    return tag.split("}")[-1].lower()


def records(path, id_field):
    """Yield each element that has a child named id_field (any case) as a {lowertag: text} dict."""
    root = ET.parse(path).getroot()
    for el in root.iter():
        kids = list(el)
        if not kids:
            continue
        row = {_key(k.tag): (k.text or "").strip() for k in kids if len(k) == 0}
        if id_field in row:
            yield row


def chain_header(path):
    root = ET.parse(path).getroot()
    out = {}
    for el in root.iter():
        if len(el) == 0 and _key(el.tag) in ("chainid", "chainname", "subchainname", "subchainid"):
            out.setdefault(_key(el.tag), (el.text or "").strip())
    return out
