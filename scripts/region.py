"""Which town in Israel a branch is in.

config/towns.json is the Central Bureau of Statistics register of towns (scripts/towns.py), with codes and
populations. config/region.json keeps hand-made spellings and neighbourhoods for the northern towns the chains
write many ways ("קרית חיים" is Haifa, "ק.אתא" is Kiryat Ata) and the names the data has always used for them.
config/town_aliases.json has the abbreviations chains use anywhere ("ת\"א", "ראשל\"צ", "ב\"ש").
"""
import json, os, re

CONFIG = os.path.join(os.path.dirname(__file__), "..", "config")
HEBREW = "֐-׿"
# A town found only in free text (a store name or an address) must be at least this big: a village's name is too
# often a street or a word ("לח\"י", "גבעות", "אזור התעשייה").
FREE_TEXT_MIN_POP = 3000
# Town names that are also everyday words in store names and addresses ("שדרות" is a boulevard, "אזור התעשייה"
# an industrial zone); they count only as a city code or a city field.
COMMON_WORDS = {"שדרות", "אזור", "עומר", "חשמונאים", "עלי", "מתן", "ברכה", "שמיר", "אורנים", "רמות", "אלונים",
                "אילת", "סביון", "קדימה", "מסעדה"}
ROAD = re.compile(r"(כביש|מחלף)[^,]*")


def norm(text):
    """One spelling for comparing town names: קריית/קרית, hyphens, dots and quotes, runs of spaces."""
    text = re.sub(r"[\"'׳״`]", "", text).replace("קריית", "קרית")
    text = re.sub(r"יי+", "י", re.sub(r"וו+", "ו", text))  # נהרייה/נהריה, תקווה/תקוה
    return re.sub(r"[\s\-־–.]+", " ", text).strip()


def whole(name, street=False):
    """A name as whole words. In an address, a name next to a house number is a street ("ירושלים 120", "29 ירושלים")."""
    before = rf"(?<![{HEBREW}A-Za-z])" + (r"(?<!\d )" if street else "")
    after = rf"(?![{HEBREW}])" + (r"(?!\s*\d)" if street else "")
    return re.compile(before + re.escape(name) + after)


def quoted(alias):
    """An abbreviation with its quote mark, written any of the usual ways: פ"ת, פ״ת, פ'ת. Without the mark it is
    often a word of its own ("צומת פת" is in Jerusalem)."""
    parts = [re.escape(p) for p in re.split(r"[\"'׳״]", alias)]
    return re.compile(rf"(?<![{HEBREW}])" + r"[\"'׳״]".join(parts) + rf"(?![{HEBREW}])")


class Region:
    def __init__(self, cities, towns, abbreviations):
        self.cities = cities
        cbs = {t["code"]: t for t in towns}
        # A region town keeps its own name and entry; any other town is named as the register names it.
        own = {cbs[c["code"]]["name"]: c for c in cities if c.get("code") in cbs}
        self.by_code = {str(code): own.get(t["name"], {"name": t["name"]}) for code, t in cbs.items()}
        self.by_code.update({str(c["code"]): c for c in cities})
        # Whole words only: "נשר" is a town but also inside "כנפי נשרים".
        curated = sorted(((a, c) for c in cities for a in c["aliases"]), key=lambda x: -len(norm(x[0])))
        self.curated = [(whole(norm(a)), c) for a, c in curated]
        short = sorted(abbreviations.items(), key=lambda kv: -len(kv[0]))
        self.quoted = [(quoted(a), own.get(n, {"name": n})) for a, n in short if re.search(r"[\"'׳״]", a)]
        self.curated += [(whole(norm(a)), own.get(n, {"name": n})) for a, n in short if not re.search(r"[\"'׳״]", a)]
        names, big = {}, {}
        for t in sorted(towns, key=lambda t: t["pop"]):  # the larger town keeps a name two share
            town = own.get(t["name"], {"name": t["name"]})
            for n in {t["name"], *t.get("also", [])}:
                names[norm(n)] = town
                if t["pop"] >= FREE_TEXT_MIN_POP and len(norm(n)) >= 3 and norm(n) not in COMMON_WORDS:
                    big[norm(n)] = town
        for c in cities:  # the hand-made spellings win: "יקנעם" is Yokneam Illit, not the moshava
            names.update({norm(n): c for n in [c["name"], *c["aliases"]]})
        self.by_name = names
        # Longest first, so "מודיעין עילית" is found before "מודיעין".
        ordered = sorted(big.items(), key=lambda kv: -len(kv[0]))
        self.in_name = [(whole(n), town) for n, town in ordered]
        self.in_address = [(whole(n, street=True), town) for n, town in ordered]

    @classmethod
    def load(cls):
        def read(name):
            with open(os.path.join(CONFIG, name), encoding="utf-8") as fh:
                return json.load(fh)
        return cls(read("region.json")["cities"], read("towns.json"), read("town_aliases.json"))

    def _alias(self, text):
        return self._find(self.curated, text) or self._find(self.quoted, text, raw=True)

    @staticmethod
    def _find(patterns, text, raw=False):
        text = text if raw else norm(text)
        return next((town for pattern, town in patterns if pattern.search(text)), None)

    def city_for(self, name, city_field, address):
        """Which town a branch is in, or None when it can't be told (the branch is then left out)."""
        field = city_field.strip()
        code = self.by_code.get(str(int(field))) if field.isdigit() and int(field) else None
        named = field if field and field != "0" and field.lower() != "unknown" and not field.isdigit() else ""
        # A city field that is a town's own name beats a neighbourhood in the store name ("75 טבריה הדר").
        if named and (city := self.by_name.get(norm(named))):
            return city
        # A northern town's own spelling in the store name wins over a code naming another northern town: the
        # chains get those codes wrong more often than the name ("אור עקיבא" filed under Haifa's code).
        if (city := self._find(self.curated, name)) and (code is None or "aliases" in code):
            return city
        if code:
            return code
        if (city := self._alias(name)):
            return city
        if named and (city := self._alias(named) or self._find(self.in_name, named)):
            return city
        # Roads name the towns they join ("כביש חדרה-בית ליד"), not where the store is.
        address = ROAD.sub("", address)
        # A store named or addressed just by its village ("עין המפרץ") is there, however small.
        return (self._alias(address) or self.by_name.get(norm(name)) or self._find(self.in_name, name)
                or self.by_name.get(norm(address)) or self._find(self.in_address, address))
