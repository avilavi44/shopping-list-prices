#!/usr/bin/env bash
# Builds the chains that block servers abroad (israelOnly in config/chains.json) on a computer in
# Israel and uploads them to the "israel-chains" release, where the nightly GitHub job picks them up.
# Run nightly before 05:30 UTC, e.g. cron: 0 3 * * * /path/to/shopping-list-prices/scripts/build_israel.sh
set -euo pipefail
cd "$(dirname "$0")/.."
git pull -q --ff-only
[ -d .venv ] || "${PYTHON:-python3.12}" -m venv .venv
.venv/bin/pip install -q il-supermarket-scraper==1.1.5
out=$(mktemp -d)
for chain in $(.venv/bin/python -c 'import json; print(" ".join(k for k,v in json.load(open("config/chains.json")).items() if v.get("israelOnly")))'); do
  PYTHONPATH=scripts .venv/bin/python scripts/build_chain.py "$chain" "$out" || echo "$chain failed"
done
tar -czf "$out/site.tar.gz" -C "$out" stores prices
gh release view israel-chains >/dev/null 2>&1 || gh release create israel-chains --title "Chains built in Israel" --notes "Updated nightly by scripts/build_israel.sh"
gh release upload israel-chains "$out/site.tar.gz" --clobber
rm -rf "$out"
