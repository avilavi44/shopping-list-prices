#!/usr/bin/env bash
# Builds the chains that block servers abroad (israelOnly in config/chains.json) on a computer in
# Israel, uploads them to the "israel-chains" release and starts the GitHub job that publishes everything.
# Runs each morning on Avi's Raspberry Pi (works-pi) from cron. Not earlier: Victory publishes its branch list at 06:01,
# and at 04:15 most chains have only a few branches of the new day. (GitHub's own schedule, hours late on some days,
# stays as the backup.)
#   30 7 * * * /mnt/ssd/projects/shopping-list-prices/scripts/build_israel.sh >> ~/.cache/build_israel.log 2>&1  (Israel time)
set -euo pipefail
cd "$(dirname "$0")/.."
git pull -q --ff-only
[ -d .venv ] || "${PYTHON:-$(command -v python3.12 || command -v python3)}" -m venv .venv
.venv/bin/pip install -q il-supermarket-scraper==1.1.5
out=$(mktemp -d)
for chain in $(.venv/bin/python -c 'import json; print(" ".join(k for k,v in json.load(open("config/chains.json")).items() if v.get("israelOnly")))'); do
  PYTHONPATH=scripts .venv/bin/python scripts/build_chain.py "$chain" "$out" || echo "$chain failed"
done
tar -czf "$out/site.tar.gz" -C "$out" stores prices
gh release view israel-chains >/dev/null 2>&1 || gh release create israel-chains --title "Chains built in Israel" --notes "Updated nightly by scripts/build_israel.sh"
gh release upload israel-chains "$out/site.tar.gz" --clobber
gh workflow run prices.yml
rm -rf "$out"
