"""Builds prices.sqlite from the published JSON in site/, for the prices MCP server (server/).

    python3 scripts/build_sqlite.py site            writes site/prices.sqlite.gz

One file, opened read-only by the server: stores, each chain's catalog, every branch's shelf prices and the
chains' public deals, plus a full-text index on product names folded the same way the server folds a query
(fold.py and server/src/Fold.php share config/fold_cases.json as their test cases).
"""

import gzip
import json
import os
import shutil
import sqlite3
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
from fold import fold  # noqa: E402

SCHEMA = """
create table meta (key text primary key, value text not null);
create table chains (id text primary key, name text not null, home text, search text);
create table stores (
  id integer primary key,
  chain text not null references chains(id),
  store_id text not null,
  name text not null,
  address text,
  city text,
  lat real,
  lon real,
  approx integer not null default 0,
  date text,
  items integer,
  unique (chain, store_id)
);
create table towns (name text not null, alias text not null, lat real not null, lon real not null);
create table products (
  id integer primary key,
  chain text not null,
  code text not null,
  name text not null,
  quantity real,
  unit text,
  weighted integer not null,
  manufacturer text,
  folded text not null,
  unique (chain, code)
);
create index products_code on products(code);
create table prices (product integer not null, store integer not null, price real not null,
  primary key (product, store)) without rowid;
create table deals (chain text not null, code text not null, min_qty real not null, price real not null,
  ends text not null, text text not null);
create index deals_code on deals(code);
create virtual table products_fts using fts5(folded, content='products', content_rowid='id',
  tokenize='unicode61 remove_diacritics 2');
"""

UNKNOWN = {"", ",", "---", "לא ידוע", "unknown", "Unknown", "כללי"}


def town_centres(index: dict, region: dict) -> list[tuple]:
    """Each region town and every spelling of it, at the town's own lat/lon when region.json gives one (a kibbutz
    or village with no branch of its own), else at the average place of its stores (a town with neither is left
    out)."""
    rows = []
    for town in region.get("cities", []):
        names = set(town.get("aliases", [])) | {town["name"]}
        if town.get("lat") is not None and town.get("lon") is not None:
            lat, lon = float(town["lat"]), float(town["lon"])
        else:
            spots = [(s["lat"], s["lon"]) for s in index["stores"] if s.get("city") in names and s.get("lat")]
            if not spots:
                continue
            lat = sum(p[0] for p in spots) / len(spots)
            lon = sum(p[1] for p in spots) / len(spots)
        rows += [(town["name"], alias, lat, lon) for alias in sorted({fold(a) for a in names})]
    return rows


def build(site: Path, region_file: Path) -> Path:
    index = json.loads((site / "index.json").read_text())
    region = json.loads(region_file.read_text()) if region_file.exists() else {}
    out = site / "prices.sqlite"
    if out.exists():
        out.unlink()
    db = sqlite3.connect(out)
    db.executescript(SCHEMA)
    db.executemany("insert into meta values (?, ?)", [
        ("generated", index["generated"]),
        ("note", index.get("note", "")),
    ])
    for chain in index["chains"]:
        online = chain.get("online") or {}
        db.execute("insert into chains values (?, ?, ?, ?)",
                   (chain["id"], chain["name"], online.get("home"), online.get("search")))
    db.executemany("insert into towns values (?, ?, ?, ?)", town_centres(index, region))

    for chain in index["chains"]:
        folder = site / "prices" / chain["id"]
        catalog_file = folder / "catalog.json"
        if not catalog_file.exists():
            continue
        catalog = json.loads(catalog_file.read_text())
        ids = []
        for row in catalog:
            code, name, quantity, unit, weighted = row[:5]
            maker = row[5].strip() if len(row) > 5 and isinstance(row[5], str) else ""
            cur = db.execute(
                "insert into products (chain, code, name, quantity, unit, weighted, manufacturer, folded) "
                "values (?, ?, ?, ?, ?, ?, ?, ?)",
                (chain["id"], code, name, quantity, unit, int(weighted),
                 None if maker in UNKNOWN else maker, fold(name)))
            ids.append(cur.lastrowid)

        for store in (s for s in index["stores"] if s["chain"] == chain["id"]):
            cur = db.execute(
                "insert into stores (chain, store_id, name, address, city, lat, lon, approx, date, items) "
                "values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                (chain["id"], store["id"], store["name"], store.get("address"), store.get("city"),
                 store.get("lat"), store.get("lon"), int(bool(store.get("approx"))), store.get("date"),
                 store.get("items")))
            store_row = cur.lastrowid
            prices_file = folder / f"{store['id']}.json"
            if not prices_file.exists():
                continue
            prices = json.loads(prices_file.read_text())["p"]
            db.executemany("insert into prices values (?, ?, ?)",
                           ((ids[i], store_row, p) for i, p in enumerate(prices) if p is not None and i < len(ids)))

        deals_file = folder / "deals.json"
        if deals_file.exists():
            deals = json.loads(deals_file.read_text()).get("d", [])
            db.executemany("insert into deals values (?, ?, ?, ?, ?, ?)",
                           ((chain["id"], *d[:5]) for d in deals))

    db.execute("insert into products_fts(products_fts) values ('rebuild')")
    db.commit()
    db.execute("vacuum")
    db.close()

    packed = site / "prices.sqlite.gz"
    with open(out, "rb") as src, gzip.open(packed, "wb", compresslevel=9) as dst:
        shutil.copyfileobj(src, dst)
    out.unlink()
    return packed


if __name__ == "__main__":
    site = Path(sys.argv[1] if len(sys.argv) > 1 else "site")
    region = Path(os.environ.get("REGION", Path(__file__).parent.parent / "config" / "region.json"))
    packed = build(site, region)
    print(f"{packed}: {packed.stat().st_size / 1e6:.1f} MB")
