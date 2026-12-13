"""Tests for which town a branch is placed in (scripts/region.py), from what the chains' store files say.

    python3 scripts/test_region.py
"""

import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
from region import Region  # noqa: E402

REGION = Region.load()


def town(name, city="", address=""):
    found = REGION.city_for(name, city, address)
    return found and found["name"]


class Codes(unittest.TestCase):
    def test_a_city_code_places_a_branch_anywhere_in_israel(self):
        self.assertEqual(town("סניף 12", "3000"), "ירושלים")
        self.assertEqual(town("שלי ב\"ש- עומר", "666"), "עומר")

    def test_a_code_beats_a_town_that_is_only_a_street_name(self):
        self.assertEqual(town("נרקיסים ירושלים", "8300", "ירושלים 120"), "ראשון לציון")

    def test_a_northern_name_beats_a_northern_code_the_chain_got_wrong(self):
        self.assertEqual(town("אור עקיבא", "4000", "הכרמל 1"), "אור עקיבא")
        self.assertEqual(town("אקספרס-נשר מרגנית", "4000", "נשר המרגנית 1"), "נשר")

    def test_a_northern_name_does_not_beat_a_code_elsewhere(self):
        self.assertEqual(town("סופר מוצקין", "5000"), "תל אביב-יפו")


class Names(unittest.TestCase):
    def test_spellings_and_abbreviations(self):
        self.assertEqual(town("נהריה", "0", "לוחמי הגטאות 9"), "נהרייה")
        self.assertEqual(town("ראשל\"צ הרצל", "unknown"), "ראשון לציון")
        self.assertEqual(town("פארם פלוס ת״א"), "תל אביב-יפו")
        self.assertEqual(town("אבני נזר 18/קרית ספר , ברכל", "0"), "מודיעין עילית")
        self.assertEqual(town("מישור אדומים", "0"), "מעלה אדומים")

    def test_the_hand_made_spelling_wins_over_the_register(self):
        self.assertEqual(town("59 יקנעם", "יקנעם", "התמר 1"), "יקנעם")

    def test_the_city_field_beats_a_neighbourhood_in_the_name(self):
        self.assertEqual(town("75 טבריה הדר", "טבריה", "יהודה הלוי 113"), "טבריה")
        self.assertEqual(town("51 חיפה - נשר", "נשר", "דרך בר יהודה 147"), "נשר")

    def test_a_village_named_exactly(self):
        self.assertEqual(town("עין המפרץ", "0", "עין המפרץ"), "עין המפרץ")


class NotATown(unittest.TestCase):
    def test_an_abbreviation_without_its_quote_is_a_word(self):
        self.assertIsNone(town("צומת פת", "0", "הרצוג 1"))

    def test_a_town_next_to_a_house_number_is_a_street(self):
        self.assertIsNone(town("x", "0", "ירושלים 120"))
        self.assertIsNone(town("x", "0", "29 ירושלים"))

    def test_everyday_words_that_are_also_towns(self):
        self.assertIsNone(town("BE מידטאון", "0", "שדרות מנחם בגין"))
        self.assertIsNone(town("יש חסד", "0", "אזור התעשייה"))
        self.assertEqual(town("קרפור אשקלון בת הדר", "0"), "אשקלון")

    def test_roads_name_the_towns_they_join(self):
        self.assertIsNone(town("מתחם זך", "0", "כביש חדרה-בית ליד"))

    def test_small_villages_need_more_than_a_word(self):
        self.assertIsNone(town("לח\"י", "0", "לח\"י 4"))
        self.assertIsNone(town("אינטרנט", "", ""))


if __name__ == "__main__":
    unittest.main()
