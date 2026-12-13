"""Write config/towns.json: every town, village and kibbutz in Israel, from the Central Bureau of Statistics
register of localities, so the app and the server can place anyone, not only the towns that have a branch.

Run by hand when the CBS publishes a new year (it needs openpyxl and pyproj, which CI doesn't):

    python3 scripts/towns.py https://www.cbs.gov.il/he/publications/doclib/2019/ishuvim/bycode2025.xlsx

Each entry: code, name, lat, lon, population, and "also": the shorter names people type ("תל אביב" for
תל אביב-יפו, "בן שמן" for בן שמן (מושב)), each given to the largest town it could mean.
"""
import json, os, re, sys, tempfile, urllib.request

import openpyxl
from pyproj import Transformer

OUT = os.path.join(os.path.dirname(__file__), "..", "config", "towns.json")
# Industrial parks, factories and regional schools are localities to the CBS, not places people live.
NOT_A_TOWN = re.compile(r'^(אזור תעשייה|אזור תעסוקה|מפעלי|פארק תעשיות|מרכז אזורי|בי"ס|בית חולים|נמל תעופה)')


def tidy(name):
    """"תל אביב -יפו" -> "תל אביב-יפו", "אל -עזי" -> "אל-עזי"; CBS spacing around hyphens varies."""
    name = re.sub(r"\s*-\s*", "-", name.strip())
    return re.sub(r"\s*\(", " (", re.sub(r"\s+", " ", name))


def short_names(name):
    names = set()
    plain = re.sub(r"\s*\(.*?\)\s*", " ", name).strip()  # "בן שמן (מושב)" -> "בן שמן"
    if plain != name:
        names.add(plain)
    first = plain.split("-")[0].strip()
    # "תל אביב" for תל אביב-יפו, but not "אום אל" for אום אל-פחם or "ג'סר א" for ג'סר א-זרקא.
    if "-" in plain and len(first) >= 4 and len(first.split()[-1]) >= 3:
        names.add(first)
    return names


def main(source):
    if source.startswith("http"):
        path = os.path.join(tempfile.mkdtemp(), "bycode.xlsx")
        urllib.request.urlretrieve(source, path)
    else:
        path = source
    rows = list(openpyxl.load_workbook(path, read_only=True).active.iter_rows(values_only=True))
    head = rows[0]
    col = {key: head.index(label) for key, label in [
        ("name", "שם יישוב"), ("code", "סמל יישוב"), ("grid", "קואורדינטות")]}
    col["pop"] = next(i for i, label in enumerate(head) if str(label).startswith("סך הכל אוכלוסייה"))
    # The register gives the Israeli Transverse Mercator grid as one 12-digit number: easting then northing.
    grid = Transformer.from_crs("EPSG:2039", "EPSG:4326", always_xy=True)
    towns = []
    for r in rows[1:]:
        name, value = r[col["name"]], r[col["grid"]]
        if not name or not value or NOT_A_TOWN.match(name.strip()):
            continue
        value = str(value)
        lon, lat = grid.transform(int(value[:6]), int(value[6:]))
        towns.append({"code": int(r[col["code"]]), "name": tidy(name),
                      "lat": round(lat, 4), "lon": round(lon, 4), "pop": int(r[col["pop"]] or 0)})
    taken = {t["name"] for t in towns}
    claims = {}
    for t in sorted(towns, key=lambda t: -t["pop"]):
        for short in short_names(t["name"]):
            if short not in taken and short not in claims:
                claims[short] = t["name"]
    for t in towns:
        also = sorted(s for s, owner in claims.items() if owner == t["name"])
        if also:
            t["also"] = also
    towns.sort(key=lambda t: t["name"])
    with open(OUT, "w", encoding="utf-8") as fh:
        fh.write("[\n" + ",\n".join(json.dumps(t, ensure_ascii=False) for t in towns) + "\n]\n")
    print(f"{len(towns)} towns -> {OUT}")


if __name__ == "__main__":
    main(sys.argv[1])
