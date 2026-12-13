<?php

/**
 * The price tools, over prices.sqlite (read-only): search products, find stores, compare one product's price
 * across nearby stores, price a basket, list deals, and say how fresh the data is. A thrown DomainException is
 * an answer for the caller ("no town by that name"), not a server fault.
 */
final class Prices
{
    public const CAVEAT = 'Shelf prices from the chains\' price-transparency files; club prices and coupons are not included. A deal is the chain\'s public deal as published by its main branch, so check it in the store.';

    public const REGION = 'Haifa to Hadera, the Jezreel Valley and Pardes Hanna';

    public function __construct(private PDO $db) {}

    public static function open(string $file): self
    {
        if (! is_file($file)) {
            throw new RuntimeException('The price database is not there yet.');
        }
        $db = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('pragma query_only = 1');

        return new self($db);
    }

    public function generated(): string
    {
        return (string) $this->db->query("select value from meta where key = 'generated'")->fetchColumn();
    }

    // MARK: Tools

    public function search(array $args): array
    {
        $query = self::text($args, 'query', true);
        $chain = isset($args['chain']) ? $this->chain(self::text($args, 'chain')) : null;
        $limit = self::int($args, 'limit', 15, 1, 50);
        $products = $this->products($query, $chain, $limit);

        return [
            'query' => $query,
            'chain' => $chain,
            'count' => count($products),
            'products' => $products,
            'pricesFrom' => $this->generated(),
            'note' => 'Prices are the lowest and highest shelf price over all stores that sell it. Pass a barcode to compare_prices for the stores near a place.',
        ];
    }

    public function stores(array $args): array
    {
        $place = $this->place($args);
        $radius = self::number($args, 'radius_km', 10, 1, 60);
        $chain = isset($args['chain']) ? $this->chain(self::text($args, 'chain')) : null;
        $stores = array_values(array_filter($this->nearby($place, $radius), fn ($s) => $chain === null || $s['chainId'] === $chain));

        return [
            'place' => $place,
            'radiusKm' => $radius,
            'count' => count($stores),
            'stores' => array_map(fn ($s) => self::storeOut($s), $stores),
            ...($stores === [] ? ['note' => $this->noStores($place, $radius)] : []),
        ];
    }

    public function compare(array $args): array
    {
        $place = $this->place($args);
        $radius = self::number($args, 'radius_km', 10, 1, 60);
        [$code, $chosen, $others] = $this->pick(self::text($args, 'product', true));
        $stores = $this->nearby($place, $radius);
        if ($stores === []) {
            throw new DomainException($this->noStores($place, $radius));
        }
        $ids = array_column($stores, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->prepare("select pr.store, pr.price, p.name from products p join prices pr on pr.product = p.id
            where p.code = ? and pr.store in ($marks)");
        $rows->execute([$code, ...$ids]);
        $byStore = array_column($stores, null, 'id');
        $deals = $this->dealsFor($code);
        $offers = [];
        foreach ($rows->fetchAll() as $row) {
            $store = $byStore[$row['store']];
            $offers[] = [
                ...self::storeOut($store),
                'price' => (float) $row['price'],
                'nameAtChain' => $row['name'],
                'deal' => $deals[$store['chainId']] ?? null,
            ];
        }
        usort($offers, fn ($a, $b) => [$a['price'], $a['distanceKm']] <=> [$b['price'], $b['distanceKm']]);
        $notSold = array_values(array_diff(array_unique(array_column($stores, 'chain')), array_column($offers, 'chain')));

        return [
            'product' => $chosen,
            'otherMatches' => $others,
            'place' => $place,
            'radiusKm' => $radius,
            'count' => count($offers),
            'cheapest' => $offers[0] ?? null,
            'stores' => $offers,
            'chainsNearbyWithoutIt' => $notSold,
            'pricesFrom' => $this->generated(),
            'note' => self::CAVEAT,
        ];
    }

    public function basket(array $args): array
    {
        $items = $args['items'] ?? null;
        if (! is_array($items) || $items === [] || ! array_is_list($items) || count($items) > 40) {
            throw new DomainException('items must be a list of 1-40 items, each {"name": "חלב 3%", "quantity": 2} or {"barcode": "7290..."}.');
        }
        $place = $this->place($args);
        $radius = self::number($args, 'radius_km', 10, 1, 60);
        $stores = $this->nearby($place, $radius);
        if ($stores === []) {
            throw new DomainException($this->noStores($place, $radius));
        }
        // The nearest branch of each chain, as the app compares.
        $nearest = [];
        foreach ($stores as $store) {
            $nearest[$store['chainId']] ??= $store;
        }
        $storeIds = array_column($nearest, 'id');

        $wanted = [];
        foreach ($items as $i => $item) {
            $wanted[] = $this->basketItem(is_array($item) ? $item : ['name' => $item], $i, $storeIds);
        }

        $quotes = [];
        foreach ($nearest as $store) {
            $lines = [];
            $total = 0.0;
            $missing = [];
            foreach ($wanted as $w) {
                $hit = $w['prices'][$store['id']] ?? null;
                if ($hit === null) {
                    $missing[] = $w['item'];
                    continue;
                }
                $cost = round($hit['price'] * $w['quantity'], 2);
                $total += $cost;
                $lines[] = ['item' => $w['item'], 'product' => $hit['name'], 'barcode' => str_starts_with($hit['code'], 'kg:') ? null : $hit['code'], 'price' => $hit['price'], 'quantity' => $w['quantity'], 'cost' => $cost, 'sameProduct' => $hit['code'] === $w['key'] && ! ($hit['scaled'] ?? false)];
            }
            $quotes[] = [...self::storeOut($store), 'found' => count($lines), 'of' => count($wanted), 'total' => round($total, 2), 'missing' => $missing, 'lines' => $lines];
        }
        // A store that lacks items isn't cheaper for it: missing items count at their average price elsewhere.
        foreach ($quotes as &$quote) {
            $estimate = $quote['total'];
            foreach ($wanted as $w) {
                if (in_array($w['item'], $quote['missing'], true) && $w['prices'] !== []) {
                    $estimate += array_sum(array_column($w['prices'], 'price')) / count($w['prices']) * $w['quantity'];
                }
            }
            $quote['estimatedTotal'] = round($estimate, 2);
        }
        unset($quote);
        $quotes = array_values(array_filter($quotes, fn ($q) => $q['found'] * 2 >= $q['of'] && $q['found'] > 0));
        usort($quotes, fn ($a, $b) => $a['estimatedTotal'] <=> $b['estimatedTotal']);

        return [
            'place' => $place,
            'radiusKm' => $radius,
            'items' => array_map(fn ($w) => ['item' => $w['item'], 'quantity' => $w['quantity'], 'product' => $w['product'], 'soldAtStores' => count($w['prices'])], $wanted),
            'cheapest' => $quotes[0] ?? null,
            'stores' => $quotes,
            'pricesFrom' => $this->generated(),
            'note' => 'Each item is priced as one product (the one most nearby stores sell); a store without it is priced with its cheapest product of the same kind and size, or else by unit price from another pack size, marked "מחושב לפי" (sameProduct false). estimatedTotal counts a missing item at its average price elsewhere. '.self::CAVEAT,
        ];
    }

    public function deals(array $args): array
    {
        $chain = isset($args['chain']) ? $this->chain(self::text($args, 'chain')) : null;
        $query = isset($args['query']) ? self::text($args, 'query') : null;
        $limit = self::int($args, 'limit', 30, 1, 100);
        $sql = 'select d.chain, c.name chain_name, d.code, p.name, p.manufacturer, d.min_qty, d.price, d.ends, d.text
            from deals d join chains c on c.id = d.chain left join products p on p.chain = d.chain and p.code = d.code
            where d.ends >= ?';
        $params = [date('Ymd')];
        if ($chain) {
            $sql .= ' and d.chain = ?';
            $params[] = $chain;
        }
        if ($query !== null) {
            $match = Fold::match($query);
            if ($match === null) {
                throw new DomainException('query has no words to search for.');
            }
            $sql .= ' and (p.id in (select rowid from products_fts where products_fts match ?) or d.text like ?)';
            array_push($params, $match, '%'.trim($query).'%');
        }
        $sql .= ' order by d.ends, d.chain limit '.($limit * 4);
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        // One row per deal text and chain: a deal on 30 flavours is one deal.
        $seen = [];
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $key = $row['chain'].'|'.$row['text'];
            if (isset($seen[$key])) {
                $seen[$key]['products']++;
                continue;
            }
            $deal = [
                'chain' => $row['chain_name'],
                'chainId' => $row['chain'],
                'deal' => $row['text'],
                'buy' => (float) $row['min_qty'],
                'forPrice' => (float) $row['price'],
                'until' => self::day($row['ends']),
                'example' => ['barcode' => $row['code'], 'name' => $row['name'], 'manufacturer' => $row['manufacturer']],
                'products' => 1,
            ];
            $out[] = &$deal;
            $seen[$key] = &$deal;
            unset($deal);
            if (count($out) >= $limit) {
                break;
            }
        }

        return ['chain' => $chain, 'query' => $query, 'count' => count($out), 'deals' => $out, 'pricesFrom' => $this->generated(), 'note' => 'Public deals only (no club or coupon deals), as the chain\'s main branch publishes them; most branches carry them.'];
    }

    public function status(): array
    {
        $generated = $this->generated();
        $chains = $this->db->query('select c.id, c.name, count(s.id) stores, min(s.date) oldest, max(s.date) newest, sum(s.items) items
            from chains c left join stores s on s.chain = c.id group by c.id order by c.name')->fetchAll();
        $day = str_replace('-', '', substr($generated, 0, 10));
        $yesterday = date('Ymd', strtotime($day.' -1 day'));
        $out = array_map(fn ($c) => [
            'chain' => $c['name'],
            'chainId' => $c['id'],
            'stores' => (int) $c['stores'],
            'items' => (int) $c['items'],
            'oldestFile' => $c['oldest'] ? self::day($c['oldest']) : null,
            'newestFile' => $c['newest'] ? self::day($c['newest']) : null,
            'stale' => $c['stores'] == 0 || $c['oldest'] < $yesterday,
        ], $chains);

        return [
            'generated' => $generated,
            'region' => self::REGION,
            'chains' => count($out),
            'stores' => array_sum(array_column($out, 'stores')),
            'staleChains' => array_values(array_column(array_filter($out, fn ($c) => $c['stale']), 'chain')),
            'perChain' => $out,
            // Any town in Israel names a place; these are the ones with branches in the data.
            'townsWithStores' => $this->db->query("select distinct city from stores where city is not null and city != '' order by city")->fetchAll(PDO::FETCH_COLUMN),
            'placesKnown' => (int) $this->db->query('select count(distinct name) from towns')->fetchColumn(),
        ];
    }

    // MARK: Products

    /** Products matching a text or barcode, one row per barcode over all chains, the most widely sold first. */
    private function products(string $query, ?string $chain, int $limit): array
    {
        if (preg_match('/^\d{6,14}$/', trim($query))) {
            $sql = 'select p.id, p.chain, p.code, p.name, p.quantity, p.unit, p.weighted, p.manufacturer from products p where p.code = ?';
            $params = [trim($query)];
        } else {
            $match = Fold::match($query);
            if ($match === null) {
                throw new DomainException('query has no words to search for.');
            }
            $sql = 'select p.id, p.chain, p.code, p.name, p.quantity, p.unit, p.weighted, p.manufacturer
                from products_fts f join products p on p.id = f.rowid where products_fts match ?';
            $params = [$match];
        }
        if ($chain) {
            $sql .= ' and p.chain = ?';
            $params[] = $chain;
        }
        $stmt = $this->db->prepare($sql.' limit 4000');
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        if ($rows === []) {
            return [];
        }
        $ids = array_column($rows, 'id');
        $stats = [];
        foreach (array_chunk($ids, 900) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $q = $this->db->prepare("select product, count(*) n, min(price) lo, max(price) hi from prices where product in ($marks) group by product");
            $q->execute($chunk);
            foreach ($q->fetchAll() as $s) {
                $stats[$s['product']] = $s;
            }
        }
        $first = mb_substr(Fold::text($query), 0, 40);
        $byCode = [];
        foreach ($rows as $row) {
            $s = $stats[$row['id']] ?? null;
            $code = $row['code'];
            $entry = $byCode[$code] ?? ['barcode' => $code, 'names' => [], 'makers' => [], 'chains' => [], 'stores' => 0, 'lo' => null, 'hi' => null, 'size' => null, 'weighted' => (bool) $row['weighted']];
            $entry['names'][] = $row['name'];
            if ($row['manufacturer']) {
                $entry['makers'][] = $row['manufacturer'];
            }
            $entry['chains'][] = $row['chain'];
            if ($s) {
                $entry['stores'] += (int) $s['n'];
                $entry['lo'] = $entry['lo'] === null ? (float) $s['lo'] : min($entry['lo'], (float) $s['lo']);
                $entry['hi'] = $entry['hi'] === null ? (float) $s['hi'] : max($entry['hi'], (float) $s['hi']);
            }
            $entry['size'] ??= $row['quantity'] !== null && $row['unit'] && $row['unit'] !== 'לא ידוע' ? rtrim(rtrim(number_format((float) $row['quantity'], 3, '.', ''), '0'), '.').' '.$row['unit'] : null;
            $byCode[$code] = $entry;
        }
        $out = array_values(array_filter($byCode, fn ($e) => $e['stores'] > 0));
        // Names that begin with the query come first ("חלב" before "שוקולד חלב"), then the most widely sold.
        usort($out, function ($a, $b) use ($first) {
            $sa = (int) str_starts_with(Fold::text($a['names'][0]), $first);
            $sb = (int) str_starts_with(Fold::text($b['names'][0]), $first);

            return [$sb, $b['stores'], $a['lo']] <=> [$sa, $a['stores'], $b['lo']];
        });

        return array_map(fn ($e) => [
            'barcode' => $e['barcode'],
            'name' => self::bestName($e['names'], $e['makers']),
            'manufacturer' => self::mostCommon($e['makers']),
            'size' => $e['size'],
            'soldByKilo' => $e['weighted'],
            'chains' => count(array_unique($e['chains'])),
            'stores' => $e['stores'],
            'lowestPrice' => $e['lo'],
            'highestPrice' => $e['hi'],
        ], array_slice($out, 0, $limit));
    }

    /** A barcode, or the best match for a text, plus a few other matches to offer instead. */
    private function pick(string $product): array
    {
        $matches = $this->products($product, null, 6);
        if ($matches === []) {
            throw new DomainException("No product matches \"$product\". Try fewer or other words, or a barcode from search_products.");
        }

        return [$matches[0]['barcode'], $matches[0], array_slice($matches, 1)];
    }

    /**
     * One basket item: the product most of these stores sell among the matches, and its price at each store;
     * a store without it gets its cheapest match of the same kind (first word) and size.
     */
    private function basketItem(array $item, int $position, array $storeIds): array
    {
        $quantity = isset($item['quantity']) && is_numeric($item['quantity']) ? max(0.01, min(100, (float) $item['quantity'])) : 1.0;
        $text = trim((string) ($item['barcode'] ?? $item['name'] ?? ''));
        if ($text === '') {
            throw new DomainException("Item ".($position + 1)." has no name or barcode.");
        }
        $label = (string) ($item['name'] ?? $item['barcode']);
        $marks = implode(',', array_fill(0, count($storeIds), '?'));
        if (preg_match('/^\d{6,14}$/', $text)) {
            $stmt = $this->db->prepare("select p.code, p.name, p.folded, p.quantity, p.unit, p.weighted, pr.store, pr.price from products p join prices pr on pr.product = p.id
                where p.code = ? and pr.store in ($marks)");
            $stmt->execute([$text, ...$storeIds]);
        } else {
            $match = Fold::match($text);
            if ($match === null) {
                throw new DomainException("Item \"$label\" has no words to search for.");
            }
            $stmt = $this->db->prepare("select p.code, p.name, p.folded, p.quantity, p.unit, p.weighted, pr.store, pr.price
                from products_fts f join products p on p.id = f.rowid join prices pr on pr.product = p.id
                where products_fts match ? and pr.store in ($marks) limit 20000");
            $stmt->execute([$match, ...$storeIds]);
        }
        $rows = $stmt->fetchAll();
        $want = self::core($text);
        if (! preg_match('/^\d/', $text)) {
            // The kind is the item's first word: "חלב" is milk, not milk chocolate.
            $first = explode(' ', $want)[0] ?? '';
            $kind = array_filter($rows, fn ($r) => explode(' ', self::core($r['name']))[0] === $first);
            $rows = $kind !== [] ? array_values($kind) : $rows;
        }
        // Packaged goods share a barcode across chains; produce has each chain's own code, so it groups by name.
        $groups = [];
        foreach ($rows as $r) {
            $groups[$r['weighted'] ? 'kg:'.self::core($r['name']) : $r['code']][] = $r;
        }
        if ($groups === []) {
            return ['item' => $label, 'quantity' => $quantity, 'product' => null, 'key' => null, 'prices' => []];
        }
        // The plain product when there is one ("עגבניות" by the kilo, not crushed; "במבה 80 גרם", not nougat),
        // and of those the one most of the stores sell; ties go to the cheaper one.
        $plain = array_filter($groups, fn ($g) => array_filter($g, fn ($r) => self::core($r['name']) === $want) !== []);
        $choice = $plain !== [] ? $plain : $groups;
        uksort($choice, function ($a, $b) use ($choice) {
            $na = count(array_unique(array_column($choice[$a], 'store')));
            $nb = count(array_unique(array_column($choice[$b], 'store')));
            $pa = min(array_column($choice[$a], 'price'));
            $pb = min(array_column($choice[$b], 'price'));

            return [$nb, $pa, (string) $a] <=> [$na, $pb, (string) $b];
        });
        $code = (string) array_key_first($choice);
        $main = $choice[$code];
        $weighted = (bool) $main[0]['weighted'];
        // The size most of its listings give: one chain's "1 unit" for a carton of 12 shouldn't decide.
        $size = self::mostCommon(array_values(array_filter(array_map(self::size(...), $main))));
        $prices = [];
        foreach ($main as $r) {
            if (! isset($prices[$r['store']]) || $r['price'] < $prices[$r['store']]['price']) {
                $prices[$r['store']] = ['code' => $code, 'name' => $r['name'], 'price' => (float) $r['price']];
            }
        }
        // A store without it: its cheapest of the same kind, by the kilo for produce, else the same size.
        foreach ($rows as $r) {
            $store = $r['store'];
            if (isset($prices[$store]) && $prices[$store]['code'] === $code) {
                continue;
            }
            $same = $weighted
                ? $r['weighted'] && self::core($r['name']) === $want
                : ! $r['weighted'] && $size !== null && self::size($r) === $size;
            if ($same && (! isset($prices[$store]) || $r['price'] < $prices[$store]['price'])) {
                $prices[$store] = ['code' => $r['code'], 'name' => $r['name'], 'price' => (float) $r['price']];
            }
        }
        // Another pack size of the same kind, at its price per unit (12 eggs from a carton of 18), when the store
        // lacks the product: Osher Ad's cartons of 18 beat its organic dozen.
        $wantSize = $weighted ? null : self::measure($main[0], $size);
        if ($wantSize !== null) {
            foreach ($rows as $r) {
                $store = $r['store'];
                $own = $r['weighted'] ? null : self::measure($r);
                // The product itself stays; another product of the same size gives way to a cheaper price per unit.
                if ((isset($prices[$store]) && $prices[$store]['code'] === $code) || $own === null || $own[1] !== $wantSize[1]) {
                    continue;
                }
                $ratio = $wantSize[0] / $own[0];
                if ($ratio < 1 / 3 || $ratio > 3) {
                    continue;
                }
                $price = round((float) $r['price'] * $ratio, 2);
                if (! isset($prices[$store]) || $price < $prices[$store]['price']) {
                    $prices[$store] = ['code' => $r['code'], 'name' => $r['name'].' (מחושב לפי '.self::sizeText($wantSize).')', 'price' => $price, 'scaled' => true];
                }
            }
        }

        return [
            'item' => $label,
            'quantity' => $quantity,
            'key' => $code,
            'product' => ['barcode' => $weighted ? null : $code, 'name' => $main[0]['name'], 'soldByKilo' => $weighted],
            'prices' => $prices,
        ];
    }

    /** This chain's current deal on a barcode, per chain. */
    private function dealsFor(string $code): array
    {
        $stmt = $this->db->prepare('select chain, min_qty, price, ends, text from deals where code = ? and ends >= ?');
        $stmt->execute([$code, date('Ymd')]);
        $out = [];
        foreach ($stmt->fetchAll() as $d) {
            $out[$d['chain']] = ['deal' => $d['text'], 'buy' => (float) $d['min_qty'], 'forPrice' => (float) $d['price'], 'until' => self::day($d['ends']), 'seenAt' => 'the chain\'s main branch'];
        }

        return $out;
    }

    // MARK: Places

    /** Any town in Israel (by any spelling it is known by; a short name is the largest town it could mean) or a lat/lon. */
    private function place(array $args): array
    {
        if (isset($args['lat'], $args['lon']) && is_numeric($args['lat']) && is_numeric($args['lon'])) {
            return ['name' => 'the given location', 'lat' => (float) $args['lat'], 'lon' => (float) $args['lon']];
        }
        $town = isset($args['town']) ? self::text($args, 'town') : null;
        if ($town === null) {
            throw new DomainException('Give a town (e.g. "יקנעם") or lat and lon.');
        }
        $folded = Fold::text($town);
        $stmt = $this->db->prepare('select name, lat, lon from towns where alias = ? or alias like ? order by alias = ? desc, pop desc limit 1');
        $stmt->execute([$folded, $folded.'%', $folded]);
        $row = $stmt->fetch();
        if (! $row) {
            $like = $this->db->prepare("select name from towns where alias like ? group by name order by max(pop) desc limit 5");
            $like->execute(['%'.$folded.'%']);
            $guesses = $like->fetchAll(PDO::FETCH_COLUMN);
            $hint = $guesses ? ' Did you mean: '.implode(', ', $guesses).'?' : '';
            throw new DomainException("\"$town\" is not a town in Israel that the data knows.$hint Or pass lat and lon.");
        }

        return ['name' => $row['name'], 'lat' => (float) $row['lat'], 'lon' => (float) $row['lon']];
    }

    /** Why a place has no stores: too small a radius, or a town beyond the region the prices cover. */
    private function noStores(array $place, float $radiusKm): string
    {
        $nearest = null;
        foreach ($this->db->query('select city, lat, lon from stores where lat is not null') as $s) {
            $km = self::km($place['lat'], $place['lon'], (float) $s['lat'], (float) $s['lon']);
            if ($nearest === null || $km < $nearest[0]) {
                $nearest = [$km, $s['city']];
            }
        }
        $text = "No stores within {$radiusKm} km of {$place['name']}.";
        if ($nearest === null) {
            return $text;
        }
        $far = round($nearest[0]);
        if ($nearest[0] > 60) {
            return "$text The prices cover ".self::REGION." for now; the nearest branch in the data is {$far} km away, in {$nearest[1]}.";
        }

        return "$text The nearest branch is {$far} km away, in {$nearest[1]}: try radius_km ".min(60, (int) ceil($nearest[0])).'.';
    }

    /** Stores within the radius, nearest first. */
    private function nearby(array $place, float $radiusKm): array
    {
        $rows = $this->db->query('select s.id, s.chain chain_id, c.name chain, s.name, s.address, s.city, s.lat, s.lon, s.approx, s.date, s.items
            from stores s join chains c on c.id = s.chain where s.lat is not null')->fetchAll();
        $out = [];
        foreach ($rows as $s) {
            $km = self::km($place['lat'], $place['lon'], (float) $s['lat'], (float) $s['lon']);
            if ($km <= $radiusKm) {
                $out[] = ['id' => (int) $s['id'], 'chainId' => $s['chain_id'], 'chain' => $s['chain'], 'branch' => $s['name'], 'address' => $s['address'], 'city' => $s['city'], 'km' => $km, 'approx' => (bool) $s['approx'], 'date' => $s['date'], 'items' => (int) $s['items']];
            }
        }
        usort($out, fn ($a, $b) => $a['km'] <=> $b['km']);

        return $out;
    }

    private static function storeOut(array $s): array
    {
        return [
            'chain' => $s['chain'],
            'branch' => $s['branch'],
            'address' => trim(($s['address'] ?? '').', '.($s['city'] ?? ''), ', '),
            'distanceKm' => round($s['km'], 1),
            'placeIsApproximate' => $s['approx'],
            'pricesDate' => $s['date'] ? self::day($s['date']) : null,
        ];
    }

    private function chain(string $name): string
    {
        $stmt = $this->db->prepare('select id, name from chains');
        $stmt->execute();
        $folded = Fold::text($name);
        foreach ($stmt->fetchAll() as $c) {
            if (strcasecmp($c['id'], $name) === 0 || Fold::text($c['name']) === $folded || str_contains(Fold::text($c['name']), $folded)) {
                return $c['id'];
            }
        }
        throw new DomainException("No chain called \"$name\". data_status lists the chains.");
    }

    // MARK: Helpers

    private static function km(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /**
     * A name without sizes, numbers and units, each word without its plural or feminine ending: "עגבניות" and
     * "עגבניה 1 קג" are both "עגבני", "במבה 80 גרם" and "במבה 80ג" both "במב".
     */
    private static function core(string $name): string
    {
        $words = preg_split('/[^\p{L}]+/u', Fold::text(preg_replace('/\d+(?:[.,]\d+)?/u', ' ', $name)), -1, PREG_SPLIT_NO_EMPTY);
        $skip = ['גרמ', 'גר', 'ג', 'קג', 'קילו', 'ליטר', 'ל', 'מל', 'יח', 'יחידות', 'שומנ', 'ארוז', 'ארוזה', 'ארוזות', 'במשקל', 'לקג', 'מהדרינ', 'טרי', 'טריות', 'טריה'];
        // Egg and clothing sizes (S, M, L, XL) don't make a different product.
        $words = array_filter($words, fn ($w) => ! in_array($w, $skip, true) && ! preg_match('/^(x*s|m|x*l)$/', $w));

        return implode(' ', array_map(Fold::stem(...), $words));
    }

    /** The package size in kilograms, litres or units ("1 l"), or null when the chain doesn't say. */
    private static function size(array $row): ?string
    {
        $m = self::measure($row);

        return $m === null ? null : round($m[0], 3).' '.$m[1];
    }

    /**
     * [amount, "kg" | "l" | "u"]: from the chain's quantity and unit, or a size string from size(). Counts come
     * from the name when the chain says one unit for a pack ("ביצים 12 יח", "12 ביצים L").
     */
    private static function measure(array $row, ?string $size = null): ?array
    {
        if ($size !== null) {
            [$amount, $kind] = explode(' ', $size);

            return [(float) $amount, $kind];
        }
        $unit = str_replace(['"', "'"], '', trim((string) $row['unit']));
        $isCount = in_array($unit, ['יחידה', 'יחידות', 'יח', 'פריט', ''], true);
        if ($isCount && (! is_numeric($row['quantity']) || (float) $row['quantity'] <= 1)
            && preg_match('/(?<![\d.,])(\d{1,3})\s*(?:יח|ביצי)|^(\d{1,3})\s+\p{L}/u', (string) $row['name'], $m)
            && (int) (($m[1] ?? '') ?: ($m[2] ?? '')) >= 2) {
            return [(float) (($m[1] ?? '') ?: ($m[2] ?? '')), 'u'];
        }
        $factor = match ($unit) {
            'גרם', 'גרמים', 'גר', 'ג', 'מיליליטר', 'מיליליטרים', 'מל' => 0.001,
            'קילוגרם', 'קילוגרמים', 'קג', 'קילו', 'ליטר', 'ליטרים', 'ל', 'יחידה', 'יחידות', 'יח', 'פריט' => 1.0,
            default => null,
        };
        if ($factor === null || ! is_numeric($row['quantity']) || $row['quantity'] <= 0) {
            return null;
        }
        $kind = $isCount ? 'u' : (in_array($unit, ['גרם', 'גרמים', 'גר', 'ג', 'קילוגרם', 'קילוגרמים', 'קג', 'קילו'], true) ? 'kg' : 'l');

        return [round($row['quantity'] * $factor, 3), $kind];
    }

    private static function sizeText(array $m): string
    {
        return match ($m[1]) {
            'u' => (int) $m[0].' יח׳',
            'kg' => $m[0] < 1 ? (int) round($m[0] * 1000).' גרם' : $m[0].' ק״ג',
            default => $m[0] < 1 ? (int) round($m[0] * 1000).' מ״ל' : $m[0].' ליטר',
        };
    }

    private static function mostCommon(array $values): ?string
    {
        if ($values === []) {
            return null;
        }
        $counts = array_count_values($values);
        arsort($counts);

        return (string) array_key_first($counts);
    }

    /** The name that mentions the company, else the longest (chains cut names short). */
    private static function bestName(array $names, array $makers): string
    {
        $names = array_map(fn ($n) => trim($n, "* \t"), $names);
        $maker = self::mostCommon($makers);
        if ($maker) {
            foreach ($names as $n) {
                if (str_contains($n, $maker)) {
                    return $n;
                }
            }
        }
        usort($names, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return $names[0];
    }

    private static function day(string $yyyymmdd): string
    {
        return substr($yyyymmdd, 0, 4).'-'.substr($yyyymmdd, 4, 2).'-'.substr($yyyymmdd, 6, 2);
    }

    public static function text(array $args, string $key, bool $required = false): ?string
    {
        $value = $args[$key] ?? null;
        if ($value === null || (is_string($value) && trim($value) === '')) {
            if ($required) {
                throw new DomainException("$key is required.");
            }

            return null;
        }
        if (! is_string($value) && ! is_numeric($value)) {
            throw new DomainException("$key must be text.");
        }

        return mb_substr(trim((string) $value), 0, 200);
    }

    public static function int(array $args, string $key, int $default, int $min, int $max): int
    {
        $value = $args[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (! is_numeric($value)) {
            throw new DomainException("$key must be a whole number.");
        }

        return max($min, min($max, (int) $value));
    }

    public static function number(array $args, string $key, float $default, float $min, float $max): float
    {
        $value = $args[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (! is_numeric($value)) {
            throw new DomainException("$key must be a number.");
        }

        return max($min, min($max, (float) $value));
    }
}
