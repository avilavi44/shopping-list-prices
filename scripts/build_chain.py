"""Download one chain's branch list and latest full price files for branches in the region.

Usage: build_chain.py <CHAIN> <out> [published site, a URL ending with /]

Writes:
  <out>/stores/<CHAIN>.json          branches in the region (no coordinates yet)
  <out>/prices/<CHAIN>/<store>.json  one compact price list per branch

A chain that publishes no Stores file (Osher Ad and Rami Levy stopped in December 2026) keeps the branches the published
site lists for it, and gets tonight's prices for those.
"""
import asyncio, datetime, glob, hashlib, json, os, re, shutil, sys, tempfile

from il_supermarket_scarper import ScraperFactory, FileTypesFilters
from il_supermarket_scarper.utils import DiskFileOutput

from xmlnorm import records, promotions
from region import Region
from keep_last import fetch

# Branches that aren't a supermarket you walk into: delivery-only depots, and Shufersal's BE drugstores.
ONLINE_ONLY = re.compile(r"וולט|wolt|אונליין|משלוחים|online|ליקוט|^\s*be\b", re.I)


def download(chain, ftype, dest, **kw):
    scraper = ScraperFactory.get(chain)(file_output=DiskFileOutput(storage_path=dest))

    async def run():
        async for _ in scraper.scrape(files_types=[ftype], **kw):
            pass

    asyncio.run(run())
    return [f for f in glob.glob(os.path.join(dest, "**", "*"), recursive=True)
            if os.path.isfile(f) and f.lower().endswith(".xml")]


def store_key(raw):
    return str(int(raw)) if raw.isdigit() else raw


def published_branches(chain, live):
    """The branches the site lists for the chain now, as branches_in_region gives them; {} when it lists none."""
    body = fetch(f"{live}stores/{chain}.json") if live else None
    return {b["id"]: {k: b[k] for k in ("id", "name", "address", "city")} for b in json.loads(body or "[]")}


def branches_in_region(chain, work, region, live=None):
    files = download(chain, FileTypesFilters.STORE_FILE.name, os.path.join(work, "stores"), limit=1)
    if not files:
        out = published_branches(chain, live)
        if not out:
            raise SystemExit(f"{chain}: no stores file, and the site lists no branches")
        print(f"::warning::{chain}: no stores file, kept the {len(out)} branches the site lists")
        return out
    out = {}
    for r in records(max(files, key=os.path.getsize), "storeid"):
        name, address = r.get("storename", ""), r.get("address", "")
        if r.get("storetype") == "2" or ONLINE_ONLY.search(name):
            continue
        city = region.city_for(name, r.get("city", ""), address)
        if city is None:
            continue
        key = store_key(r["storeid"])
        out[key] = {"id": key, "name": name.strip(), "address": address.strip(),
                    "city": city["name"]}
    return out


def price_file_store(path):
    """Store id from a file name like PriceFull7290027600007-001-336-20261212-010000.xml."""
    parts = os.path.basename(path).split("-")
    return store_key(parts[2]) if len(parts) > 3 else None


def number(text):
    try:
        return round(float(text), 2)
    except (TypeError, ValueError):
        return None


def read_prices(path):
    """{itemcode: (price, catalog entry)} for one branch's full price file."""
    items = {}
    for r in records(path, "itemcode"):
        price = number(r.get("itemprice"))
        name = (r.get("itemname") or r.get("itemnm") or "").strip()
        if not price or not name:
            continue
        items[r["itemcode"]] = (price, [
            r["itemcode"], name,
            number(r.get("quantity")),
            (r.get("unitqty") or r.get("unitofmeasure") or "").strip(),
            1 if r.get("bisweighted") in ("1", "true") else 0,
            (r.get("manufacturername") or r.get("manufacturename") or "").strip(),
        ])
    return items


def read_deals(chain, work, store, known_codes):
    """Current promotions open to everyone at one branch (club-only deals and coupons left out):
    [[itemcode, min quantity, price for that quantity, last day YYYYMMDD, description]]."""
    regex = rf"(?i)promofull\d+-\d+-0*{store}-"
    files = []
    today = datetime.date.today()
    for back in range(3):
        day = today - datetime.timedelta(days=back)
        files = download(chain, FileTypesFilters.PROMO_FULL_FILE.name, os.path.join(work, f"promo{back}"),
                         when_date=datetime.datetime.combine(day, datetime.time()), file_name_regex=regex)
        if files:
            break
    if not files:
        return []
    now = datetime.datetime.now().strftime("%Y-%m-%dT%H:%M")
    deals = {}
    for promo in promotions(sorted(files)[-1]):
        club = promo.get("clubid", "0")
        if not club.startswith("0") or promo.get("additionaliscoupon") == "1":
            continue
        start, end = promo.get("promotionstartdatetime", ""), promo.get("promotionenddatetime", "")
        if (start and start[:16] > now) or (end and end[:16] < now):
            continue
        items = promo["items"]
        if not items or len(items) > 300:  # store-wide promotions say nothing about a product
            continue
        description = promo.get("promotiondescription", "").strip()
        for it in items:
            code = it.get("itemcode")
            price = number(it.get("discountedprice"))
            minimum = number(it.get("minqty")) or 1
            if code not in known_codes or not price or price <= 0:
                continue
            row = [code, minimum, price, end[:10].replace("-", ""), description]
            if code not in deals or price / minimum < deals[code][2] / deals[code][1]:
                deals[code] = row
    return sorted(deals.values())


def fingerprint(codes):
    """Names a catalog by its products in order. A branch file carries its catalog's, because its prices are matched by
    place: a phone that downloaded the two on different nights sees they don't belong together."""
    return hashlib.sha256("\n".join(codes).encode()).hexdigest()[:16]


def write_json(path, value, pretty=False):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf-8") as fh:
        json.dump(value, fh, ensure_ascii=False, indent=0 if pretty else None,
                  separators=None if pretty else (",", ":"))


def main():
    chain, out = sys.argv[1], sys.argv[2]
    live = sys.argv[3] if len(sys.argv) > 3 else None
    region = Region.load()
    work = tempfile.mkdtemp()
    stores = branches_in_region(chain, work, region, live)
    print(f"{chain}: {len(stores)} branches in region")
    if not stores:
        return
    ids = "|".join(sorted({f"0*{s}" if s.isdigit() else re.escape(s) for s in stores}))
    regex = rf"(?i)pricefull\d+-\d+-(?:{ids})-"
    files = []
    today = datetime.date.today()
    for back in range(3):
        day = today - datetime.timedelta(days=back)
        files = download(chain, FileTypesFilters.PRICE_FULL_FILE.name, os.path.join(work, f"prices{back}"),
                         when_date=datetime.datetime.combine(day, datetime.time()), file_name_regex=regex)
        if files:
            break
    latest = {}
    for f in sorted(files):  # names end with a timestamp, so the last one per store wins
        sid = price_file_store(f)
        if sid in stores:
            latest[sid] = f

    # One catalog per chain; each branch file holds only prices, in catalog order.
    branch_prices, catalog = {}, {}
    for sid, f in latest.items():
        items = read_prices(f)
        if len(items) < 50:
            continue
        stamp = os.path.basename(f).split("-")[3][:8]
        stores[sid]["date"] = stamp if stamp.isdigit() else today.strftime("%Y%m%d")
        stores[sid]["items"] = len(items)
        branch_prices[sid] = {code: price for code, (price, _) in items.items()}
        for code, (_, entry) in items.items():
            catalog.setdefault(code, entry)
    codes = sorted(catalog)
    write_json(os.path.join(out, "prices", chain, "catalog.json"), [catalog[c] for c in codes])
    for sid, prices in branch_prices.items():
        write_json(os.path.join(out, "prices", chain, f"{sid}.json"),
                   {"date": stores[sid]["date"], "of": fingerprint(codes), "p": [prices.get(c) for c in codes]})
    if branch_prices:
        deals = read_deals(chain, work, max(branch_prices, key=lambda sid: stores[sid]["items"]), set(codes))
        write_json(os.path.join(out, "prices", chain, "deals.json"), {"date": today.strftime("%Y%m%d"), "d": deals})
        print(f"{chain}: {len(deals)} deals")
    kept = [stores[sid] for sid in branch_prices]
    write_json(os.path.join(out, "stores", f"{chain}.json"), kept, pretty=True)
    print(f"{chain}: wrote {len(kept)} of {len(stores)} branches, catalog {len(codes)} items")
    shutil.rmtree(work, ignore_errors=True)


if __name__ == "__main__":
    main()
