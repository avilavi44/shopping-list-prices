"""Every place in Israel a person can name: config/towns.json (the CBS register, from scripts/towns.py), with the
towns of config/region.json under the names and spellings the price data uses for them."""
import json, os

TOWNS = os.path.join(os.path.dirname(__file__), "..", "config", "towns.json")


def all_towns(region_cities, stores=(), towns_file=TOWNS):
    """[{name, lat, lon, pop, names}], names being every spelling the town is found by.

    A region town takes its CBS entry's place (matched by code) and keeps the CBS name as one more spelling; its
    own lat/lon wins, then the CBS one, then the middle of its branches. A region spelling that is another town's
    own name ("מחניים" is a Haifa neighbourhood and a Galilee kibbutz) is left to that town."""
    with open(towns_file, encoding="utf-8") as fh:
        cbs = {t["code"]: t for t in json.load(fh)}
    region = []
    for city in region_cities:
        base = cbs.pop(city.get("code"), None)
        names = {city["name"], *city.get("aliases", [])}
        if base:
            names |= {base["name"], *base.get("also", [])}
        if city.get("lat") is not None and city.get("lon") is not None:
            lat, lon = float(city["lat"]), float(city["lon"])
        elif base:
            lat, lon = base["lat"], base["lon"]
        else:
            spots = [(s["lat"], s["lon"]) for s in stores if s.get("city") in names and s.get("lat")]
            if not spots:
                continue
            lat, lon = sum(p[0] for p in spots) / len(spots), sum(p[1] for p in spots) / len(spots)
        region.append({"name": city["name"], "lat": lat, "lon": lon, "pop": base["pop"] if base else 0, "names": names})
    others = [{"name": t["name"], "lat": t["lat"], "lon": t["lon"], "pop": t["pop"],
               "names": {t["name"], *t.get("also", [])}} for t in cbs.values()]
    for town in region + others:
        # Both spellings of Kiryat are in use, whichever one the register picked.
        town["names"] |= {n.replace("קריית", "קרית") for n in town["names"]} | {n.replace("קרית", "קריית") for n in town["names"]}
    theirs = set().union(*(t["names"] for t in others))
    for town in region:
        town["names"] = {n for n in town["names"] if n == town["name"] or n not in theirs}
    return sorted(region + others, key=lambda t: t["name"])
