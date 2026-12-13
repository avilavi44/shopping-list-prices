"""Tests for the towns table that build_sqlite.py writes (the places the MCP server's tools accept).

    python3 scripts/test_build_sqlite.py
"""

import gzip
import json
import sqlite3
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
from build_sqlite import build, town_centres  # noqa: E402
from fold import fold  # noqa: E402

REGION = Path(__file__).parent.parent / "config" / "region.json"
# Kibbutz Ein HaShofet, on the Menashe Heights south of Yokneam (Wikipedia: 32°35′45″N 35°6′04″E).
EIN_HASHOFET = (32.5958, 35.1011)
YOKNEAM_STORE = {"chain": "test", "id": "1", "name": "יקנעם מרכז", "city": "יקנעם", "lat": 32.66, "lon": 35.11}


def region() -> dict:
    return json.loads(REGION.read_text(encoding="utf-8"))


class TownCentres(unittest.TestCase):
    def test_ein_hashofet_has_its_own_place_without_stores(self):
        rows = [r for r in town_centres({"stores": []}, region()) if r[0] == "עין השופט"]
        self.assertTrue(rows, "Ein HaShofet is missing from the towns")
        for _, _, lat, lon, _ in rows:
            self.assertEqual((lat, lon), EIN_HASHOFET)
        aliases = {r[1] for r in rows}
        for spelling in ("עין השופט", "עין-השופט", "Ein HaShofet", "ein hashofet"):
            self.assertIn(fold(spelling), aliases, spelling)

    def test_own_place_wins_over_stores(self):
        store = {"city": "עין השופט", "lat": 32.0, "lon": 34.0}
        rows = [r for r in town_centres({"stores": [store]}, region()) if r[0] == "עין השופט"]
        self.assertEqual({(r[2], r[3]) for r in rows}, {EIN_HASHOFET})

    def test_every_town_in_israel_is_a_place(self):
        rows = town_centres({"stores": []}, region())
        places = {r[1]: r for r in rows}
        # Eilat, Kiryat Shmona and Tel Aviv have no branch in the data, but a person can still name them.
        for spelling, name in [("אילת", "אילת"), ("קרית שמונה", "קריית שמונה"), ("קריית שמונה", "קריית שמונה"),
                               ("תל אביב", "תל אביב-יפו"), ("תל אביב-יפו", "תל אביב-יפו")]:
            self.assertIn(fold(spelling), places, spelling)
            self.assertEqual(places[fold(spelling)][0], name, spelling)
        self.assertGreater(len({r[0] for r in rows}), 1200)

    def test_region_towns_keep_their_names_at_the_cbs_place(self):
        stores = [{"city": "יקנעם", "lat": 32.0, "lon": 34.0}]
        rows = [r for r in town_centres({"stores": stores}, region()) if r[0] == "יקנעם"]
        aliases = {r[1] for r in rows}
        self.assertIn(fold("יקנעם עילית"), aliases)
        for _, _, lat, lon, pop in rows:
            self.assertAlmostEqual(lat, 32.65, places=1)
            self.assertAlmostEqual(lon, 35.10, places=1)
            self.assertGreater(pop, 20000)

    def test_a_neighbourhood_spelling_does_not_take_a_towns_name(self):
        rows = [r for r in town_centres({"stores": []}, region()) if r[1] == fold("מחניים")]
        self.assertEqual({r[0] for r in rows}, {"מחניים"})

    def test_no_duplicate_aliases(self):
        rows = town_centres({"stores": []}, region())
        self.assertEqual(len(rows), len(set(rows)))


class Build(unittest.TestCase):
    def test_ein_hashofet_lands_in_prices_sqlite(self):
        with tempfile.TemporaryDirectory() as tmp:
            site = Path(tmp)
            (site / "index.json").write_text(json.dumps({
                "generated": "2026-12-13T03:00:00Z",
                "chains": [{"id": "test", "name": "Test"}],
                "stores": [YOKNEAM_STORE],
            }))
            packed = build(site, REGION)
            db_file = site / "prices.sqlite"
            db_file.write_bytes(gzip.decompress(packed.read_bytes()))
            db = sqlite3.connect(db_file)
            found = db.execute("select name, lat, lon from towns where alias = ?", (fold("Ein HaShofet"),)).fetchone()
            db.close()
            self.assertEqual(found, ("עין השופט", *EIN_HASHOFET))


if __name__ == "__main__":
    unittest.main()
