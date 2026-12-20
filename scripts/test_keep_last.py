"""A bad night doesn't take a chain off the phones: python3 scripts/test_keep_last.py"""
import datetime, http.server, json, os, pathlib, sys, tempfile, threading, urllib.error

sys.path.insert(0, os.path.dirname(__file__))
from keep_last import fetch, keep  # noqa: E402

TODAY = datetime.date(2026, 12, 14)


def publish(root, chain, branches, date):
    (root / "stores").mkdir(parents=True, exist_ok=True)
    (root / "prices" / chain).mkdir(parents=True)
    (root / "stores" / f"{chain}.json").write_text(json.dumps([{"id": str(i), "date": date} for i in range(branches)]))
    (root / "prices" / chain / "catalog.json").write_text(json.dumps([date]))
    for i in range(branches):
        (root / "prices" / chain / f"{i}.json").write_text(json.dumps({"date": date}))


def after(tonight, last, last_date="20261213", lose=None):
    """(branches, catalog's date) of the chain once the night was checked; None for no branches at all."""
    with tempfile.TemporaryDirectory() as folder:
        site, live = pathlib.Path(folder) / "site", pathlib.Path(folder) / "live"
        site.mkdir(); live.mkdir()
        if tonight: publish(site, "A", tonight, "20261214")
        if last: publish(live, "A", last, last_date)
        if lose: (live / "prices" / "A" / lose).unlink()
        import keep_last
        keep_last.fetch = lambda path: pathlib.Path(path).read_bytes() if os.path.exists(path) else None
        keep("A", str(site), f"{live}/", TODAY)
        if not (site / "stores" / "A.json").exists(): return None
        branches = json.loads((site / "stores" / "A.json").read_text())
        assert all((site / "prices" / "A" / f"{b['id']}.json").exists() for b in branches)
        return len(branches), json.loads((site / "prices" / "A" / "catalog.json").read_text())[0]


assert after(tonight=1, last=144) == (144, "20261213"), "one branch of 144 is a bad night"
assert after(tonight=0, last=67) == (67, "20261213"), "a failed build keeps the last prices"
assert after(tonight=140, last=144) == (140, "20261214"), "a few missing branches are a normal night"
assert after(tonight=5, last=0) == (5, "20261214"), "a new chain goes in"
assert after(tonight=0, last=67, last_date="20261207") == (67, "20261207"), "a week without the chain's files is waited out"
assert after(tonight=0, last=67, last_date="20261206") is None, "older prices are let go"
assert after(tonight=1, last=144, lose="7.json") == (1, "20261214"), "half a copy is worse than tonight's"


def fetched(*codes):
    """(what fetch gives, requests it made) from a real server that answers with these codes in turn."""
    left = list(codes)

    class Answer(http.server.BaseHTTPRequestHandler):
        def do_GET(self):
            self.send_response(left.pop(0))
            self.end_headers()
            self.wfile.write(b"prices")

        def log_message(self, *args): pass

    with http.server.HTTPServer(("127.0.0.1", 0), Answer) as server:
        threading.Thread(target=server.serve_forever, daemon=True).start()
        try:
            result = fetch(f"http://127.0.0.1:{server.server_port}/", waits=(0, 0))
        except urllib.error.HTTPError as error:
            result = error.code
        server.shutdown()
    return result, len(codes) - len(left)


assert fetched(503, 200) == (b"prices", 2), "one hiccup of the site doesn't stop the night's publish"
assert fetched(503, 503, 503, 200) == (503, 3), "a site that stays down does stop it, so no chain is lost"
assert fetched(404, 200) == (None, 1), "a file that isn't there is not asked for again"
assert fetched(403, 200) == (403, 1), "a refusal is not asked for again"
print("keep_last: all passed")
