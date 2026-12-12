"""Download one Stores file and one PriceFull file for a chain and check they hold data."""
import asyncio, os, sys, time, glob
import xml.etree.ElementTree as ET
from il_supermarket_scarper import ScraperFactory, FileTypesFilters
from il_supermarket_scarper.utils import DiskFileOutput

chain, out = sys.argv[1], sys.argv[2]

async def fetch(ftype):
    dest = os.path.join(out, ftype)
    os.makedirs(dest, exist_ok=True)
    scraper = ScraperFactory.get(chain)(file_output=DiskFileOutput(storage_path=dest))
    async for _ in scraper.scrape(limit=1, files_types=[ftype]):
        pass
    files = [f for f in glob.glob(os.path.join(dest, "**", "*"), recursive=True)
             if os.path.isfile(f) and f.lower().endswith(".xml")]
    if not files:
        raise SystemExit(f"{chain} {ftype}: no XML file downloaded")
    f = max(files, key=os.path.getsize)
    root = ET.parse(f).getroot()
    count = sum(1 for _ in root.iter())
    print(f"{chain} {ftype}: {os.path.basename(f)} {os.path.getsize(f)} bytes, {count} elements")
    if count < 10:
        raise SystemExit(f"{chain} {ftype}: file is nearly empty")

start = time.time()
asyncio.run(fetch(FileTypesFilters.STORE_FILE.name))
asyncio.run(fetch(FileTypesFilters.PRICE_FULL_FILE.name))
print(f"{chain}: ok in {time.time() - start:.0f}s")
