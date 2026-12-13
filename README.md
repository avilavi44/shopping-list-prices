# shopping-list-prices

Nightly download of Israeli supermarket price-transparency files (חוק המזון), compacted for a family shopping-list app.

## Prices MCP server (`server/`)

A Claude custom connector over the same data: `search_products`, `compare_prices`, `price_basket`, `find_stores`, `get_deals` and `data_status`, all read-only.

- **Data:** the nightly job also writes `prices.sqlite.gz` to Pages (`scripts/build_sqlite.py`): stores, catalogs, shelf prices, deals, every town in Israel, and an FTS5 index on product names folded by `scripts/fold.py`. `server/src/Fold.php` folds queries the same way; both pass `config/fold_cases.json`. Towns come from the Central Bureau of Statistics register (`config/towns.json`, made by `scripts/towns.py`). `scripts/region.py` places each branch in a town from its city code, city field, name or address, with the hand-made spellings of `config/region.json` and the abbreviations of `config/town_aliases.json`; `scripts/test_region.py`, `scripts/test_build_sqlite.py` and `server/tests/towns.php` check them.
- **Server:** plain PHP, no framework. `index.php` serves OAuth discovery, client registration (Claude's callbacks only), a password sign-in page, PKCE codes, rotating refresh tokens, and `POST /mcp` (Streamable HTTP, stateless JSON). The data folder sits outside the web root (`PRICES_DATA`, default `../private_html/data`) and holds `prices.sqlite`, `auth.sqlite` (clients, codes, token hashes) and `config.json`.
- **Setup on the host:** `printf '%s' "$PASSWORD" | php bin/setup.php https://prices.avi-dev.work`, then `php bin/update.php` once and from cron each morning (it swaps the file with a rename, only when it's newer).
- **Test:** `PASSWORD=... php tests/e2e.php <base-url>` walks claude.ai's whole flow (discovery, registration, sign-in, tokens, every tool, refresh, revoke) against a local `php -S` or the live server.
