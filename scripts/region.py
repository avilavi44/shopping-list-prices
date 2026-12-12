"""Which city of the region (if any) a branch belongs to."""
import json, os

CONFIG = os.path.join(os.path.dirname(__file__), "..", "config", "region.json")


class Region:
    def __init__(self, cities):
        self.cities = cities
        self.by_code = {str(c["code"]): c for c in cities}
        self.aliases = sorted(((a, c) for c in cities for a in c["aliases"]), key=lambda x: -len(x[0]))

    @classmethod
    def load(cls):
        with open(CONFIG, encoding="utf-8") as fh:
            return cls(json.load(fh)["cities"])

    def _alias(self, text):
        for alias, city in self.aliases:
            if alias in text:
                return city
        return None

    def city_for(self, name, city_field, address):
        """The store name is the most reliable, then the city field, then the address.
        A city field naming a place outside the region rules the branch out."""
        field = city_field.strip()
        # A city code from outside the region wins over a name that only sounds local
        # ("כנפי נשרים" is a Jerusalem street, not Nesher).
        if field.isdigit() and int(field) != 0 and str(int(field)) not in self.by_code:
            return None
        if (city := self._alias(name)):
            return city
        if field and field != "0" and field.lower() != "unknown":
            if field.isdigit():
                return self.by_code.get(str(int(field)))
            return self._alias(field)
        return self._alias(address)
