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


def promotions(path):
    """Stream the promotions of a PromoFull file (some are hundreds of MB): yields one dict per
    promotion with its scalar fields (lowercase tags) and the list of its items' fields."""
    promo, items, item = None, [], None
    for event, el in ET.iterparse(path, events=("start", "end")):
        tag = _key(el.tag)
        if event == "start":
            if tag == "promotion":
                promo, items = {}, []
            elif tag in ("promotionitem", "item") and promo is not None:
                item = {}
            continue
        if tag in ("promotionitem", "item") and item is not None:
            items.append(item)
            item = None
        elif tag == "promotion" and promo is not None:
            promo["items"] = items
            yield promo
            promo = None
            el.clear()
        elif len(el) == 0 and promo is not None:
            text = (el.text or "").strip()
            target = item if item is not None else promo
            target.setdefault(tag, text)
