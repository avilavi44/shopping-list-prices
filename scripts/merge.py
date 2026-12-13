"""Join the per-chain branch lists into site/index.json and place every branch on the map."""
import datetime, glob, math, re, json, os, sys, time, urllib.parse, urllib.request

sys.path.insert(0, os.path.dirname(__file__))
from places import all_towns  # noqa: E402

ROOT = os.path.join(os.path.dirname(__file__), "..")
CACHE = os.path.join(ROOT, "geocache.json")
AGENT = "shopping-list-prices/1.0 (+https://github.com/avilavi44/shopping-list-prices)"


def load(path, default):
    try:
        with open(path, encoding="utf-8") as fh:
            return json.load(fh)
    except FileNotFoundError:
        return default


class Geocoder:
    """OpenStreetMap Nominatim, one request a second, every answer cached in the repo."""

    def __init__(self):
        self.cache = load(CACHE, {})
        self.last = 0.0

    def find(self, query):
        if query in self.cache:
            return self.cache[query]
        time.sleep(max(0.0, 1.1 - (time.time() - self.last)))
        url = "https://nominatim.openstreetmap.org/search?" + urllib.parse.urlencode(
            {"q": query, "format": "jsonv2", "limit": 1, "countrycodes": "il"})
        try:
            with urllib.request.urlopen(urllib.request.Request(url, headers={"User-Agent": AGENT}), timeout=20) as r:
                hits = json.load(r)
        except Exception as error:  # a failed lookup is retried on the next run
            print("geocode failed:", query, error)
            self.last = time.time()
            return None
        self.last = time.time()
        point = [round(float(hits[0]["lat"]), 5), round(float(hits[0]["lon"]), 5)] if hits else None
        self.cache[query] = point
        return point

    def save(self):
        with open(CACHE, "w", encoding="utf-8") as fh:
            json.dump(self.cache, fh, ensure_ascii=False, indent=0, sort_keys=True)


MAX_FROM_TOWN_KM = 10


def km(a, b):
    """Rough distance in km between two [lat, lon] points; plenty for telling towns apart."""
    return math.hypot((a[0] - b[0]) * 111.0, (a[1] - b[1]) * 111.0 * math.cos(math.radians(a[0])))


def main():
    site = sys.argv[1]
    chains = load(os.path.join(ROOT, "config", "chains.json"), {})
    geo = Geocoder()
    region = load(os.path.join(ROOT, "config", "region.json"), {}).get("cities", [])
    towns = all_towns(region)
    # The register's point for a town, by any of its spellings; the geocoder only for a town it doesn't know.
    centre = {n: [t["lat"], t["lon"]] for t in towns for n in t["names"]}
    stores, used = [], set()
    for path in sorted(glob.glob(os.path.join(site, "stores", "*.json"))):
        chain = os.path.basename(path)[:-5]
        for s in load(path, []):
            address = re.sub(r"^(רחוב|רח['.]|שד['.]?|שדרות)\s*", "", s["address"].strip())
            address = "" if address.lower() in ("", "unknown") else address
            town = centre.get(s["city"]) or geo.find(s["city"])
            point = (address and geo.find(f"{address}, {s['city']}")) or geo.find(f"{s['name']}, {s['city']}")
            # A street of the same name in another town ("הנשיא 10, חדרה" found in Binyamina) is not the branch.
            if point and town and km(point, town) > MAX_FROM_TOWN_KM:
                point = None
            approx = not point
            point = point or town
            if not point:
                continue
            # "approx": only the town is known; the app looks the address up on the phone.
            stores.append({"chain": chain, **s, "lat": point[0], "lon": point[1], **({"approx": True} if approx else {})})
            used.add(chain)
    geo.save()
    index = {
        "generated": datetime.datetime.now(datetime.timezone.utc).isoformat(timespec="minutes"),
        "note": "מחירי מדף מקבצי שקיפות המחירים, ללא מבצעים ומחירי מועדון",
        "chains": [{"id": c, "name": v["name"], **({"online": v["online"]} if "online" in v else {})}
                   for c, v in chains.items() if c in used],
        "stores": stores,
        # Every town in Israel, so the app can place anyone, including a town with no branch of its own.
        "towns": [{"name": t["name"], "lat": round(t["lat"], 4), "lon": round(t["lon"], 4), "pop": t["pop"]}
                  for t in towns],
    }
    with open(os.path.join(site, "index.json"), "w", encoding="utf-8") as fh:
        json.dump(index, fh, ensure_ascii=False, separators=(",", ":"))
    print(f"index: {len(index['chains'])} chains, {len(stores)} branches, {len(towns)} towns")


if __name__ == "__main__":
    main()
