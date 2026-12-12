"""Download a chain's Stores file and print its branches as JSON lines."""
import asyncio, glob, json, os, sys
from il_supermarket_scarper import ScraperFactory, FileTypesFilters
from il_supermarket_scarper.utils import DiskFileOutput
from xmlnorm import records, chain_header

chain, out = sys.argv[1], sys.argv[2]
os.makedirs(out, exist_ok=True)

async def run():
    s = ScraperFactory.get(chain)(file_output=DiskFileOutput(storage_path=out))
    async for _ in s.scrape(limit=1, files_types=[FileTypesFilters.STORE_FILE.name]):
        pass

asyncio.run(run())
files = [f for f in glob.glob(os.path.join(out, "**", "*.xml"), recursive=True)]
f = max(files, key=os.path.getsize)
head = chain_header(f)
for r in records(f, "storeid"):
    print(json.dumps({"chain": chain, "chainname": head.get("chainname", ""), **r}, ensure_ascii=False))
