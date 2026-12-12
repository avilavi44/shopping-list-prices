"""Folds Hebrew product text so a search finds it however it was spelled: no niqqud, no geresh or quotes,
final letters as regular ones, lower case. server/src/Fold.php does the same; both are tested on
config/fold_cases.json."""

import re

FINALS = str.maketrans("ךםןףץ", "כמנפצ")
MARKS = re.compile(r"[֑-ׇ]")  # cantillation and niqqud
QUOTES = re.compile(r"[\"'`׳״’‘”“]")
SPACES = re.compile(r"\s+")


def fold(text: str) -> str:
    text = MARKS.sub("", text)
    text = QUOTES.sub("", text)
    text = text.translate(FINALS).lower()
    return SPACES.sub(" ", text).strip()


if __name__ == "__main__":
    import json
    from pathlib import Path

    cases = json.loads((Path(__file__).parent.parent / "config" / "fold_cases.json").read_text())
    bad = [(c["in"], fold(c["in"]), c["out"]) for c in cases if fold(c["in"]) != c["out"]]
    for given, got, want in bad:
        print(f"fold({given!r}) = {got!r}, want {want!r}")
    print(f"{len(cases) - len(bad)}/{len(cases)} fold cases pass")
    raise SystemExit(1 if bad else 0)
