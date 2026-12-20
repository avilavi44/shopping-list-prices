"""Keeps a chain's last good prices when tonight's build of it failed or came back nearly empty.

Chains publish a new day bit by bit and some delete the day before at once, so a build at a bad moment finds one branch
of 144. Compares each chain with what the site publishes now, and copies that over when tonight has under half of its
branches. Prices older than MAX_DAYS are let go, so a chain that stopped publishing does disappear.

Usage: keep_last.py <site folder> <published site, a URL ending with />
"""
import concurrent.futures, datetime, http.client, json, os, shutil, sys, time, urllib.error, urllib.request

ROOT = os.path.join(os.path.dirname(__file__), "..")
MAX_DAYS = 7  # raised from 3 on 2026-12-20, when the server nine chains publish on went down


def fetch(url, waits=(2, 10, 30)):
    """The file's bytes, or None when the site doesn't have it. Asks again, after each of the waits (seconds), when the
    site or the connection has a hiccup; trouble that lasts stops the run."""
    for wait in (*waits, None):
        try:
            with urllib.request.urlopen(url, timeout=60) as answer:
                return answer.read()
        except urllib.error.HTTPError as error:
            if error.code == 404:
                return None
            if wait is None or (error.code < 500 and error.code != 429):
                raise
        except (OSError, http.client.IncompleteRead):
            if wait is None:
                raise
        time.sleep(wait)


def recent(branches, today):
    oldest = f"{today - datetime.timedelta(days=MAX_DAYS):%Y%m%d}"
    return [b for b in branches if b["date"] >= oldest]


def keep(chain, site, live, today):
    """True when the published prices took the place of tonight's."""
    published = fetch(f"{live}stores/{chain}.json")
    last = recent(json.loads(published), today) if published else []
    stores = os.path.join(site, "stores", f"{chain}.json")
    tonight = json.load(open(stores, encoding="utf-8")) if os.path.exists(stores) else []
    if len(tonight) * 2 >= len(last):
        return False
    names = ["catalog.json", "deals.json"] + [f"{b['id']}.json" for b in last]
    with concurrent.futures.ThreadPoolExecutor(8) as pool:
        files = dict(zip(names, pool.map(lambda name: fetch(f"{live}prices/{chain}/{name}"), names)))
    if any(body is None for name, body in files.items() if name != "deals.json"):
        print(f"{chain}: the published prices are incomplete, tonight's stay")
        return False
    folder = os.path.join(site, "prices", chain)
    shutil.rmtree(folder, ignore_errors=True)  # a branch file only fits the catalog it was built with
    os.makedirs(folder)
    os.makedirs(os.path.dirname(stores), exist_ok=True)
    for name, body in files.items():
        if body is not None:
            with open(os.path.join(folder, name), "wb") as fh:
                fh.write(body)
    with open(stores, "w", encoding="utf-8") as fh:
        json.dump(last, fh, ensure_ascii=False)
    print(f"::warning::{chain}: tonight has {len(tonight)} branches, kept the last {len(last)}")
    return True


if __name__ == "__main__":
    with open(os.path.join(ROOT, "config", "chains.json"), encoding="utf-8") as fh:
        for chain in json.load(fh):
            keep(chain, sys.argv[1], sys.argv[2], datetime.date.today())
