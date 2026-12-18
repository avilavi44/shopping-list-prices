"""The name of a catalog is the same one the iPhone and Android apps work out from it (their tests use these codes).

Run: python3 scripts/test_build_chain.py   (needs what build_chain.py needs)
"""
from build_chain import fingerprint

assert fingerprint(["12", "16", "7290000208022"]) == "4aef1daefd1b0b9d"
assert fingerprint(["16", "12", "7290000208022"]) != "4aef1daefd1b0b9d"
print("ok")
