"""The name of a catalog is the same one the iPhone and Android apps work out from it (their tests use these codes), and a
chain that publishes no Stores file keeps the branches the site lists.

Run: python3 scripts/test_build_chain.py   (needs what build_chain.py needs)
"""
import json

import build_chain
from build_chain import branches_in_region, fingerprint

assert fingerprint(["12", "16", "7290000208022"]) == "4aef1daefd1b0b9d"
assert fingerprint(["16", "12", "7290000208022"]) != "4aef1daefd1b0b9d"

LIVE = "https://site.example/"
PUBLISHED = {f"{LIVE}stores/OSHER_AD.json": json.dumps([
    {"id": "1", "name": "מגדל העמק", "address": "האיצטדיון 11", "city": "מגדל העמק", "date": "20261219", "items": 6020},
]).encode()}
build_chain.download = lambda *args, **kw: []  # tonight the chain has no Stores file
build_chain.fetch = PUBLISHED.get

assert branches_in_region("OSHER_AD", "/nowhere", None, LIVE) == {
    "1": {"id": "1", "name": "מגדל העמק", "address": "האיצטדיון 11", "city": "מגדל העמק"}
}, "a chain without a Stores file keeps the branches the site lists"
for live in (LIVE, None):
    try:
        branches_in_region("RAMI_LEVY", "/nowhere", None, live)
        raise AssertionError("a chain with no Stores file and no published branches must fail")
    except SystemExit as stop:
        assert "no stores file" in str(stop)
print("ok")
