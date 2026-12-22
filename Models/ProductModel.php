<?php
namespace API\Models;

use API\Core\Model;

class ProductModel extends Model {
    
    private const CATALOG_CACHE_FILE = __DIR__ . '/../cache/catalog_all_v1.json';
    private const CATALOG_CACHE_VERSION = 2;
    private const CATALOG_CACHE_TTL = 900; // 15 minutes

    private $discountService;

    public function __construct() {
        parent::__construct();
        $this->discountService = new \API\Services\DiscountService();
    }

    public static function invalidateCatalogCache(): void {
        if (is_file(self::CATALOG_CACHE_FILE)) {
            @unlink(self::CATALOG_CACHE_FILE);
        }
    }

    public function getDbConnection() {
        return $this->db;
    }

    public function getCatalogSnapshotPublic(bool $forceRefresh = false): ?array {
        return $this->getCatalogSnapshot($forceRefresh);
    }

    private function getCatalogSnapshot(bool $forceRefresh = false): ?array {
        $cacheFile = self::CATALOG_CACHE_FILE;
        if (!$forceRefresh && is_file($cacheFile) && (time() - @filemtime($cacheFile)) < self::CATALOG_CACHE_TTL) {
            $raw = @file_get_contents($cacheFile);
            if ($raw !== false) {
                $decoded = json_decode($raw, true);
                if (
                    is_array($decoded)
                    && (int)($decoded['schema_version'] ?? 0) === self::CATALOG_CACHE_VERSION
                    && isset($decoded['items'])
                    && is_array($decoded['items'])
                ) {
                    return $decoded;
                }
            }
        }
        return $this->buildCatalogSnapshot();
    }

    private function toLowerUtf8(string $value): string {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    private function containsUtf8(string $haystack, string $needle): bool {
        if ($needle === '') {
            return true;
        }
        return function_exists('mb_stripos')
            ? mb_stripos($haystack, $needle, 0, 'UTF-8') !== false
            : stripos($haystack, $needle) !== false;
    }

    private function buildCatalogSnapshot(): ?array {
        if (!$this->db) {
            return null;
        }

        // Ensure multilingual SEO keywords (e.g. Hindi/Marathi/Gujarati in seo_meta) read cleanly as UTF-8
        @mysqli_set_charset($this->db, 'utf8mb4');

        // 1. Load subcat1 mapping (tiny lookup table)
        $subcatToMain = [];
        $mainToSubcats = [];
        $subRes = @mysqli_query($this->db, "SELECT subcat_id, maincat_id FROM subcat1");
        if ($subRes) {
            while ($sr = mysqli_fetch_assoc($subRes)) {
                $sid = (int)$sr['subcat_id'];
                $mid = (int)$sr['maincat_id'];
                $subcatToMain[$sid] = $mid;
                $mainToSubcats[$mid][$sid] = true;
            }
        }

        // 2. Load product_categories mapping
        $pcMap = [];
        $pcRes = @mysqli_query($this->db, "SELECT product_id, product_type, legacy_category_id, legacy_subcategory_id FROM product_categories");
        if ($pcRes) {
            while ($pr = mysqli_fetch_assoc($pcRes)) {
                $key = $pr['product_type'] . ':' . (int)$pr['product_id'];
                if (!empty($pr['legacy_category_id'])) {
                    $pcMap[$key]['cats'][(int)$pr['legacy_category_id']] = true;
                }
                if (!empty($pr['legacy_subcategory_id'])) {
                    $pcMap[$key]['subcats'][(int)$pr['legacy_subcategory_id']] = true;
                }
            }
        }

        // 3. Fetch base active products from both tables
        $query = "
            (SELECT p.product_id as id, p.product_name as name, p.product_code as code, 'jewellery' as type, p.sales_price as original_sales_price, p.rent_price as db_rent_price, p.deposit as db_deposit, p.price_source, p.availability, p.brand_name, p.size_avail, p.brand_color, p.product_image as main_image, p.product_desc as raw_desc, COALESCE(p.meta_keywords, '') as meta_keywords, COALESCE(p.ss_seo_keywords, '') as ss_seo_keywords, p.categories_id, p.subcat_id, 0 as garment_id, 0 as product_for, p.featured FROM product p WHERE TRIM(IFNULL(p.product_name, '')) <> '' AND EXISTS (SELECT 1 FROM product_images_new pin WHERE pin.pro_code = p.product_code AND pin.product_id = p.product_id))
            UNION ALL
            (SELECT gp.gproduct_id as id, gp.gproduct_name as name, gp.gproduct_code as code, 'garments' as type, gp.sales_price as original_sales_price, gp.rent_price as db_rent_price, gp.deposit as db_deposit, gp.price_source, gp.availability, gp.brand_name, gp.size_avail, gp.brand_color, gp.gproduct_image as main_image, gp.gproduct_desc as raw_desc, COALESCE(gp.meta_keywords, '') as meta_keywords, COALESCE(gp.ss_seo_keywords, '') as ss_seo_keywords, 0 as categories_id, 0 as subcat_id, gp.garment_id, gp.product_for, gp.featured FROM garment_product gp WHERE TRIM(IFNULL(gp.gproduct_name, '')) <> '' AND EXISTS (SELECT 1 FROM product_images_new pin WHERE pin.pro_code = gp.gproduct_code AND pin.gproduct_id = gp.gproduct_id))
            ORDER BY CAST(REGEXP_REPLACE(code, '[^0-9]', '') AS UNSIGNED) DESC";

        $result = $this->query($this->db, $query);
        if (!$result) {
            return null;
        }
        $allProducts = $this->fetchAll($result);

        // 3b. Batch-load seo_meta keywords & focus_keyword (covers multilingual UTF-8 keywords)
        $seoMetaKeywords = [];
        $smRes = @mysqli_query($this->db, "SELECT page_type, entity_id, meta_keywords, focus_keyword FROM seo_meta WHERE page_type IN ('product', 'garment') AND entity_id IS NOT NULL");
        if ($smRes) {
            while ($sm = mysqli_fetch_assoc($smRes)) {
                $smType = ($sm['page_type'] === 'garment') ? 'garments' : 'jewellery';
                $smId = (int)$sm['entity_id'];
                $kwParts = array_filter([
                    trim((string)($sm['focus_keyword'] ?? '')),
                    trim((string)($sm['meta_keywords'] ?? '')),
                ]);
                if (!empty($kwParts)) {
                    $seoMetaKeywords[$smType . ':' . $smId] = implode(' ', $kwParts);
                }
            }
        }

        // 4. Chunked batch POS & commission lookups (chunks of 450 SKUs)
        $posItems = [];
        $commissions = [];
        $skus = array_values(array_unique(array_filter(array_column($allProducts, 'code'))));
        if ($this->db3 && !empty($skus)) {
            foreach (array_chunk($skus, 450) as $skuChunk) {
                $skuString = "'" . implode("','", array_map(function($s) { return mysqli_real_escape_string($this->db3, $s); }, $skuChunk)) . "'";
                $pos_query = "SELECT name as sku, category, category_type, unit_price, quantity, cost_price FROM phppos_items WHERE name IN ($skuString)";
                $pos_result = $this->query($this->db3, $pos_query);
                if ($pos_result) {
                    while ($row = $this->fetchOne($pos_result)) {
                        $posItems[strtolower($row['sku'])] = $row;
                    }
                }
                $comm_query = "SELECT item_id as sku, SUM(CAST(REPLACE(commission_amt, ',', '') AS DECIMAL(10,2))) as total_comm
                               FROM order_detail
                               WHERE item_id IN ($skuString)
                               AND bill_id IN (SELECT bill_id FROM phppos_rent WHERE booking_status != 'Booked')
                               GROUP BY item_id";
                $comm_result = $this->query($this->db3, $comm_query);
                if ($comm_result) {
                    while ($row = $this->fetchOne($comm_result)) {
                        $commissions[strtolower($row['sku'])] = (float)$row['total_comm'];
                    }
                }
            }
        }

        // 5. Chunked batch image lookups (chunks of 350 items)
        $productImages = [];
        $productAllImages = [];
        $productMainImages = [];
        foreach ($allProducts as $p) {
            $productMainImages[strtolower($p['code'])] = trim($p['main_image'] ?? '', '/');
        }

        $rawImagesBySku = [];
        foreach (array_chunk($allProducts, 350) as $pChunk) {
            $clauses = [];
            foreach ($pChunk as $p) {
                $sku = mysqli_real_escape_string($this->db, $p['code']);
                $id = (int)$p['id'];
                $img_field = ($p['type'] === 'jewellery') ? 'product_id' : 'gproduct_id';
                $clauses[] = "(pro_code = '$sku' AND $img_field = $id)";
            }
            if (!empty($clauses)) {
                $img_query = "SELECT pro_code, img_name, rank, id FROM product_images_new WHERE " . implode(' OR ', $clauses) . " ORDER BY rank ASC, id ASC";
                $res = $this->query($this->db, $img_query);
                if ($res) {
                    while ($row = $this->fetchOne($res)) {
                        $lowerSku = strtolower($row['pro_code']);
                        $rawImagesBySku[$lowerSku][] = $row;
                    }
                }
            }
        }

        foreach ($rawImagesBySku as $lowerSku => $rows) {
            $targetMain = $productMainImages[$lowerSku] ?? '';
            usort($rows, function($a, $b) use ($targetMain) {
                $aClean = trim($a['img_name'] ?? '', '/');
                $bClean = trim($b['img_name'] ?? '', '/');
                $aIsMain = (!empty($targetMain) && $aClean === $targetMain) ? 1 : 0;
                $bIsMain = (!empty($targetMain) && $bClean === $targetMain) ? 1 : 0;
                if ($aIsMain !== $bIsMain) return $bIsMain <=> $aIsMain;
                $rA = (int)($a['rank'] ?? 0);
                $rB = (int)($b['rank'] ?? 0);
                if ($rA !== $rB) return $rA <=> $rB;
                return ((int)($a['id'] ?? 0)) <=> ((int)($b['id'] ?? 0));
            });

            $productAllImages[$lowerSku] = [];
            foreach ($rows as $r) {
                $fullImg = "https://srishringarr.com/yn/uploads/" . ltrim($r['img_name'], '/');
                if (!isset($productImages[$lowerSku])) {
                    $productImages[$lowerSku] = $r['img_name'];
                }
                if (!in_array($fullImg, $productAllImages[$lowerSku])) {
                    $productAllImages[$lowerSku][] = $fullImg;
                }
            }

            if (!empty($targetMain)) {
                $mainUrl = "https://srishringarr.com/yn/uploads/" . $targetMain;
                $idx = array_search($mainUrl, $productAllImages[$lowerSku]);
                if ($idx !== false) {
                    if ($idx > 0) {
                        array_splice($productAllImages[$lowerSku], $idx, 1);
                        array_unshift($productAllImages[$lowerSku], $mainUrl);
                        $productImages[$lowerSku] = '/' . $targetMain;
                    }
                } else {
                    array_unshift($productAllImages[$lowerSku], $mainUrl);
                    $productImages[$lowerSku] = '/' . $targetMain;
                }
            }
        }

        // 6. Compute final in-stock product records
        $items = [];
        foreach ($allProducts as $product) {
            $sku = $product['code'];
            $lowerSku = strtolower($sku);
            $pos_item = $posItems[$lowerSku] ?? null;
            $quantity = (int)($pos_item['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }

            $comm_amt = $commissions[$lowerSku] ?? 0;
            $img_name = $productImages[$lowerSku] ?? null;

            $product['images'] = $productAllImages[$lowerSku] ?? [];
            if (empty($product['images']) && $img_name) {
                $product['images'][] = "https://srishringarr.com/yn/uploads/" . ltrim($img_name, '/');
            }
            if (empty($product['images'])) {
                $product['images'][] = 'https://srishringarr.com/static/images/default.jpg';
            }

            $product['colors'] = $this->parseColors($product['brand_color'] ?? '');
            $product['details'] = $this->calculateDetailsWithBatchData($product, $pos_item, $comm_amt, $img_name);
            $this->discountService->applyDiscounts($product);

            $pcKey = $product['type'] . ':' . (int)$product['id'];
            $descPlain = trim((string)preg_replace('/\s+/', ' ', strip_tags((string)($product['raw_desc'] ?? ''))));
            $keywordsRaw = trim(implode(' ', array_filter([
                (string)($product['meta_keywords'] ?? ''),
                (string)($product['ss_seo_keywords'] ?? ''),
                (string)($seoMetaKeywords[$pcKey] ?? ''),
            ])));
            $keywordsPlain = trim((string)preg_replace('/[\s,;|]+/u', ' ', $keywordsRaw));
            $keywordsLower = $this->toLowerUtf8($keywordsPlain);
            $searchText = $this->toLowerUtf8(trim($product['name'] . ' ' . $sku . ' ' . ($product['brand_color'] ?? '') . ' ' . substr($descPlain, 0, 500) . ' ' . $keywordsPlain));

            $product['_meta'] = [
                'featured' => (int)($product['featured'] ?? 0),
                'sku_num' => (int)preg_replace('/[^0-9]/', '', (string)$sku),
                'categories_id' => (int)($product['categories_id'] ?? 0),
                'subcat_id' => (int)($product['subcat_id'] ?? 0),
                'garment_id' => (int)($product['garment_id'] ?? 0),
                'product_for' => (int)($product['product_for'] ?? 0),
                'pc_cats' => array_keys($pcMap[$pcKey]['cats'] ?? []),
                'pc_subcats' => array_keys($pcMap[$pcKey]['subcats'] ?? []),
                'keywords_text' => $keywordsLower,
                'search_text' => $searchText,
                'size_clean' => strtolower(trim((string)($product['size_avail'] ?? ''))),
            ];

            unset($product['categories_id'], $product['subcat_id'], $product['garment_id'], $product['product_for'], $product['featured'], $product['raw_desc'], $product['meta_keywords'], $product['ss_seo_keywords']);
            $items[] = $product;
        }

        $snapshot = [
            'schema_version' => self::CATALOG_CACHE_VERSION,
            'generated_at' => time(),
            'subcat_to_main' => $subcatToMain,
            'main_to_subcats' => $mainToSubcats,
            'items' => $items,
        ];

        $cacheDir = dirname(self::CATALOG_CACHE_FILE);
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }
        if (is_dir($cacheDir) && is_writable($cacheDir)) {
            $tmpFile = self::CATALOG_CACHE_FILE . '.' . uniqid('tmp_', true);
            $encoded = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded !== false && @file_put_contents($tmpFile, $encoded) !== false) {
                @rename($tmpFile, self::CATALOG_CACHE_FILE);
            } else {
                @unlink($tmpFile);
            }
        }

        return $snapshot;
    }

    public function getProducts($params = []) {
        $records_per_page = max(1, (int)($params['limit'] ?? 20));
        $page = max(1, (int)($params['page'] ?? 1));
        $offset = ($page - 1) * $records_per_page;
        $search = trim((string)($params['search'] ?? ''));
        $category_param = trim((string)($params['category'] ?? ''));
        $minPrice = (float)($params['min_price'] ?? 0);
        $maxPrice = (float)($params['max_price'] ?? 1000000);
        $type_filter = trim((string)($params['type'] ?? ''));
        $featured = !empty($params['featured']);
        $color_param = trim((string)($params['color'] ?? $params['colors'] ?? ''));
        $mode_param = strtolower(trim((string)($params['mode'] ?? ''))); // '' | 'rent' | 'buy'
        $occasion_param = strtolower(trim((string)($params['occasion'] ?? ''))); // '' | 'bridal' | 'haldi' | 'mehendi' | 'sangeet' | 'reception'
        $size_param = strtolower(trim((string)($params['size'] ?? '')));
        $sort = trim((string)($params['sort'] ?? 'sku_desc'));
        $forceRefresh = !empty($params['refresh']);

        $occasionPatterns = [
            'bridal' => '/\b(bridal|wedding|lehenga|kundan|polki|vilandi|mathapatti|tikka|hath\s*phool|dulhan|red|maroon|crimson|ruby)\b/i',
            'haldi' => '/\b(haldi|yellow|mustard|lemon|floral|pearl|gold|antique\s*gold|pastel)\b/i',
            'mehendi' => '/\b(mehendi|mehndi|green|mint|emerald|pistachio|rama|indo[\s-]*western|peplum)\b/i',
            'sangeet' => '/\b(sangeet|cocktail|party|sequin|shimmer|american\s*diamond|diamond|rose\s*gold|silver|gown|indo[\s-]*western)\b/i',
            'reception' => '/\b(reception|evening\s*gown|trail\s*gown|gown|party|cocktail|american\s*diamond|emerald|navy|ruby|wine)\b/i',
        ];

        $snapshot = $this->getCatalogSnapshot($forceRefresh);
        if (!$snapshot) {
            $this->lastFilteredCount = 0;
            return [];
        }

        $catType = '';
        $catId = 0;
        if ($category_param !== '' && strpos($category_param, ':') !== false) {
            list($catType, $rawId) = explode(':', $category_param, 2);
            $catId = (int)$rawId;
        }
        $subcatToMain = $snapshot['subcat_to_main'] ?? [];
        $mainToSubcats = $snapshot['main_to_subcats'] ?? [];
        $mainChildren = ($catType === 'jewel_main' || $catType === 'jewel_parent')
            ? ($mainToSubcats[$catId] ?? [])
            : [];

        $searchRawLower = $this->toLowerUtf8($search);
        $searchNormalized = trim((string)preg_replace('/[\s,;|]+/u', ' ', $searchRawLower));
        $searchTokens = $searchNormalized !== ''
            ? array_values(array_unique(array_filter(explode(' ', $searchNormalized), static fn($t) => $t !== '')))
            : [];

        $filteredProducts = [];
        foreach ($snapshot['items'] as $product) {
            $meta = $product['_meta'] ?? [];
            $pType = $product['type'] ?? '';

            if ($type_filter === 'jewellery' && $pType !== 'jewellery') continue;
            if ($type_filter === 'garments' && $pType !== 'garments') continue;
            if ($featured && empty($meta['featured'])) continue;

            if ($searchRawLower !== '') {
                $pName = (string)($product['name'] ?? '');
                $pCode = (string)($product['code'] ?? '');
                $pColor = (string)($product['brand_color'] ?? '');
                $pKeywords = (string)($meta['keywords_text'] ?? '');

                $exactCodeHit = strcasecmp(trim($pCode), $search) === 0;
                $codeHit = $exactCodeHit || $this->containsUtf8($pCode, $searchRawLower);
                $nameHit = $this->containsUtf8($pName, $searchRawLower);
                $keywordHit = $pKeywords !== '' && $this->containsUtf8($pKeywords, $searchNormalized);

                $searchScore = 0;
                if ($exactCodeHit) {
                    $searchScore = 100;
                } elseif ($codeHit) {
                    $searchScore = 80;
                } elseif ($nameHit) {
                    $searchScore = 60;
                } elseif ($keywordHit) {
                    $searchScore = 30;
                } elseif (count($searchTokens) > 1) {
                    // Multi-word queries match when all terms appear across name, SKU, color, or SEO keywords
                    $combinedHaystack = $this->toLowerUtf8($pName . ' ' . $pCode . ' ' . $pColor) . ' ' . $pKeywords;
                    $allTokensHit = true;
                    foreach ($searchTokens as $tok) {
                        if (!$this->containsUtf8($combinedHaystack, $tok)) {
                            $allTokensHit = false;
                            break;
                        }
                    }
                    if ($allTokensHit) {
                        $searchScore = 20;
                    }
                }

                if ($searchScore === 0) {
                    continue;
                }
                $product['_meta']['_search_score'] = $searchScore;
            }

            if ($catType !== '' && $catId > 0) {
                $pcCats = $meta['pc_cats'] ?? [];
                $pcSubcats = $meta['pc_subcats'] ?? [];

                if ($catType === 'garment') {
                    if ($pType !== 'garments') continue;
                    $match = ((int)($meta['garment_id'] ?? 0) === $catId)
                        || ((int)($meta['product_for'] ?? 0) === $catId)
                        || in_array($catId, $pcCats, true)
                        || in_array($catId, $pcSubcats, true);
                    if (!$match) continue;
                } elseif ($catType === 'jewel_main' || $catType === 'jewel_parent') {
                    if ($pType !== 'jewellery') continue;
                    $pCat = (int)($meta['categories_id'] ?? 0);
                    $pSub = (int)($meta['subcat_id'] ?? 0);
                    $match = ($pCat === $catId)
                        || ($pSub === $catId)
                        || isset($mainChildren[$pSub])
                        || (isset($subcatToMain[$catId]) && (int)$subcatToMain[$catId] === $pCat)
                        || in_array($catId, $pcCats, true)
                        || in_array($catId, $pcSubcats, true);
                    if (!$match) {
                        foreach ($pcSubcats as $ps) {
                            if (isset($mainChildren[$ps])) { $match = true; break; }
                        }
                    }
                    if (!$match && isset($subcatToMain[$catId])) {
                        $parentOfCat = (int)$subcatToMain[$catId];
                        if (in_array($parentOfCat, $pcCats, true)) $match = true;
                    }
                    if (!$match) continue;
                } elseif ($catType === 'jewel_sub' || $catType === 'jewel_child') {
                    if ($pType !== 'jewellery') continue;
                    $pCat = (int)($meta['categories_id'] ?? 0);
                    $pSub = (int)($meta['subcat_id'] ?? 0);
                    $match = ($pSub === $catId)
                        || ($pCat === $catId)
                        || in_array($catId, $pcSubcats, true)
                        || in_array($catId, $pcCats, true);
                    if (!$match) continue;
                }
            }

            if ($color_param !== '' && stripos((string)($product['brand_color'] ?? ''), $color_param) === false) {
                continue;
            }

            // Mode filter: Rent vs Buy
            $availMode = strtolower((string)($product['details']['availability'] ?? $product['availability'] ?? 'both'));
            if ($mode_param === 'rent') {
                if ($availMode === 'sell' || (float)($product['details']['rent_price'] ?? 0) <= 0) continue;
            } elseif ($mode_param === 'buy') {
                if ($availMode === 'rent' || (float)($product['details']['sale_price'] ?? 0) <= 0) continue;
            }

            // Occasion filter (matches curated wedding function keywords, colors & silhouettes)
            if ($occasion_param !== '' && isset($occasionPatterns[$occasion_param])) {
                $haystack = $meta['search_text'] ?? strtolower((string)$product['name'] . ' ' . ($product['brand_color'] ?? ''));
                if (!preg_match($occasionPatterns[$occasion_param], $haystack)) {
                    continue;
                }
            }

            // Size filter (supports exact match or numeric range like "34 to 38")
            if ($size_param !== '') {
                $sClean = $meta['size_clean'] ?? strtolower(trim((string)($product['size_avail'] ?? '')));
                if ($sClean === '' || $sClean === 'na') continue;
                if (is_numeric($size_param) && preg_match('/^(\d+)\s*(?:to|-)\s*(\d+)$/', $sClean, $sm)) {
                    $szNum = (int)$size_param;
                    if ($szNum < (int)$sm[1] || $szNum > (int)$sm[2]) continue;
                } elseif (strpos($sClean, $size_param) === false) {
                    continue;
                }
            }

            $priceField = ($mode_param === 'buy') ? 'sale_price' : 'rent_price';
            $price = (float)($product['details'][$priceField] ?? 0);
            if ($price < $minPrice || $price > $maxPrice) {
                continue;
            }

            $filteredProducts[] = $product;
        }

        if ($sort === 'sku_desc' && $searchRawLower !== '' && count($filteredProducts) > 5) {
            // Suppress cross-vertical SEO keyword noise (e.g. bangles tagged "match with bridal lehenga")
            // when strong title/SKU hits already exist predominantly in one vertical.
            $strongTypes = ['garments' => 0, 'jewellery' => 0];
            foreach ($filteredProducts as $fp) {
                if (($fp['_meta']['_search_score'] ?? 0) >= 60) {
                    $ft = $fp['type'] ?? '';
                    if (isset($strongTypes[$ft])) {
                        $strongTypes[$ft]++;
                    }
                }
            }
            $dominantType = '';
            if ($strongTypes['garments'] >= 5 && $strongTypes['jewellery'] === 0) {
                $dominantType = 'garments';
            } elseif ($strongTypes['jewellery'] >= 5 && $strongTypes['garments'] === 0) {
                $dominantType = 'jewellery';
            }
            if ($dominantType !== '') {
                $filteredProducts = array_values(array_filter(
                    $filteredProducts,
                    static fn($fp) => (($fp['_meta']['_search_score'] ?? 0) >= 60) || (($fp['type'] ?? '') === $dominantType)
                ));
            }
        }

        $sortPriceField = ($mode_param === 'buy') ? 'sale_price' : 'rent_price';
        if ($sort === 'sku_asc') {
            usort($filteredProducts, fn($a, $b) => ($a['_meta']['sku_num'] ?? 0) <=> ($b['_meta']['sku_num'] ?? 0));
        } elseif ($sort === 'price_low' || $sort === 'price_asc') {
            usort($filteredProducts, fn($a, $b) => ($a['details'][$sortPriceField] ?? 0) <=> ($b['details'][$sortPriceField] ?? 0));
        } elseif ($sort === 'price_high' || $sort === 'price_desc') {
            usort($filteredProducts, fn($a, $b) => ($b['details'][$sortPriceField] ?? 0) <=> ($a['details'][$sortPriceField] ?? 0));
        } elseif ($sort === 'name_asc') {
            usort($filteredProducts, fn($a, $b) => strcasecmp((string)$a['name'], (string)$b['name']));
        } elseif ($sort === 'name_desc') {
            usort($filteredProducts, fn($a, $b) => strcasecmp((string)$b['name'], (string)$a['name']));
        } elseif ($searchRawLower !== '') {
            // Prioritize exact SKU / product name matches ahead of SEO-keyword-only matches
            usort($filteredProducts, function ($a, $b) {
                $scoreCmp = ($b['_meta']['_search_score'] ?? 0) <=> ($a['_meta']['_search_score'] ?? 0);
                if ($scoreCmp !== 0) {
                    return $scoreCmp;
                }
                return ($b['_meta']['sku_num'] ?? 0) <=> ($a['_meta']['sku_num'] ?? 0);
            });
        }

        $this->lastFilteredCount = count($filteredProducts);
        $slice = array_slice($filteredProducts, $offset, $records_per_page);
        foreach ($slice as &$item) {
            unset($item['_meta']);
        }
        return $slice;
    }

    private function calculateDetailsWithBatchData($product, $pos_item, $commissionAmount, $imageName = null) {
        $sku = $product['code'];
        $type = $product['type'];
        $priceSource = $product['price_source'] ?? 'pos';
        
        $mrp = $pos_item['unit_price'] ?? 0;
        $product_type_id = ($type == 'jewellery') ? 1 : 2;
        if ($pos_item) {
            $product_type_id = $pos_item['category_type'] ?? $product_type_id;
        }

        $image_path = !empty($imageName) ? "https://srishringarr.com/yn/uploads/" . ltrim($imageName, '/') : 'https://srishringarr.com/static/images/default.jpg';

        // --- Manual price source: use DB values directly ---
        if ($priceSource === 'manual') {
            return [
                'sale_price' => (float)($product['original_sales_price'] ?? 0),
                'rent_price' => (float)($product['db_rent_price'] ?? 0),
                'deposit' => (float)($product['db_deposit'] ?? 0),
                'image_path' => $image_path,
                'mrp' => $mrp,
                'inventory' => (int)($pos_item['quantity'] ?? 0),
                'price_source' => 'manual',
                'availability' => $product['availability'] ?? 'both'
            ];
        }

        // --- POS price source: existing formula logic ---
        $currentsp = $mrp - $commissionAmount;
        $lastSellingPrice = 0;
        $addedRentPrice = 0;
        $deposit = 0;

        if ($product_type_id == 1) { // Jewellery
            $courier = ($mrp <= 2000) ? 100 : (($mrp <= 5000) ? 250 : (($mrp <= 10000) ? 500 : 1000));
            $sellingCalc = ($mrp - $commissionAmount) * 0.6;
            $lastSellingPrice = ($mrp >= 10000) ? max(5000, $sellingCalc) : ($mrp * 0.5);

            if ($currentsp > 0) {
                if ($mrp <= 10000) {
                    $addedRentPrice = $courier + ($mrp * 0.20);
                    $deposit = $mrp * 0.35;
                } else {
                    $rentprice = ($currentsp <= 40000) ? ($currentsp * 0.20) : (($currentsp <= 60000) ? ($currentsp * 0.17) : ($currentsp * 0.15));
                    $addedRentPrice = max(3000, $courier + $rentprice);
                    $deposit = max(3000, $currentsp * 0.35);
                }
            } else {
                $addedRentPrice = ($mrp <= 10000) ? ($courier + $mrp * 0.20) : 3000;
                $deposit = ($mrp <= 10000) ? ($mrp * 0.35) : 3000;
            }
        } else { // Garments
            $sellingCalc = ($mrp - $commissionAmount) * 0.6;
            $lastSellingPrice = ($mrp >= 10000) ? max(5000, $sellingCalc) : ($mrp * 0.5);

            if ($currentsp > 0) {
                $courier = ($mrp <= 10000) ? 1000 : 2000;
                if ($mrp <= 10000) {
                    $addedRentPrice = $courier + ($mrp * 0.20);
                    $deposit = $mrp * 0.35;
                } else {
                    $rentprice = ($currentsp <= 40000) ? ($currentsp * 0.20) : (($currentsp <= 60000) ? ($currentsp * 0.17) : ($currentsp * 0.15));
                    $addedRentPrice = max(3000, $courier + $rentprice);
                    $deposit = max(3000, $currentsp * 0.35);
                }
            } else {
                $addedRentPrice = ($mrp <= 10000) ? (1000 + $mrp * 0.20) : 3000;
                $deposit = ($mrp <= 10000) ? ($mrp * 0.35) : 3000;
            }
        }

        if (isset($product['original_sales_price']) && $product['original_sales_price'] > 0) {
            $lastSellingPrice = $product['original_sales_price'];
        }

        return [
            'sale_price' => $lastSellingPrice,
            'rent_price' => ceil($addedRentPrice / 100) * 100,
            'deposit' => ceil($deposit / 100) * 100,
            'image_path' => $image_path,
            'mrp' => $mrp,
            'inventory' => (int)($pos_item['quantity'] ?? 0),
            'price_source' => 'pos',
            'availability' => $product['availability'] ?? 'both'
        ];
    }

    private $lastFilteredCount = 0;

    public function getTotalCount($params = []) {
        // If getProducts was called, use the saved count
        if ($this->lastFilteredCount > 0) return $this->lastFilteredCount;
        
        // Otherwise, fetch enough to count (this is a fallback)
        $this->getProducts($params);
        return $this->lastFilteredCount;
    }

    private function getProductDetails($product) {
        $sku = $product['code'];
        $type = $product['type'];
        $priceSource = $product['price_source'] ?? 'pos';
        
        // POS Data
        $pos_query = "SELECT category, category_type, unit_price, quantity, cost_price FROM phppos_items WHERE name LIKE '$sku'";
        $pos_result = $this->query($this->db3, $pos_query);
        $pos_item = $this->fetchOne($pos_result);

        $mrp = $pos_item['unit_price'] ?? 0;
        $cost_price = $pos_item['cost_price'] ?? 0;
        $product_type_id = ($type == 'jewellery') ? 1 : 2;

        if ($pos_item) {
            $product_type_id = $pos_item['category_type'] ?? $product_type_id;
        }

        // Image
        $img_field = ($type === 'jewellery') ? 'product_id' : 'gproduct_id';
        $pid = (int)$product['id'];
        $mainImage = trim($product['main_image'] ?? '', '/');
        $escMain = mysqli_real_escape_string($this->db, $mainImage);
        $orderClause = !empty($escMain) ? "CASE WHEN TRIM(LEADING '/' FROM img_name) = '$escMain' THEN 0 ELSE 1 END, rank ASC, id ASC" : "rank ASC, id ASC";
        $img_query = "SELECT img_name FROM product_images_new WHERE pro_code = '$sku' AND $img_field = $pid ORDER BY $orderClause LIMIT 1";
        $img_result = $this->query($this->db, $img_query);
        $img_row = $this->fetchOne($img_result);
        $img_to_use = !empty($img_row['img_name']) ? $img_row['img_name'] : (!empty($mainImage) ? '/' . $mainImage : null);
        $image_path = !empty($img_to_use) ? "https://srishringarr.com/yn/uploads/" . ltrim($img_to_use, '/') : 'https://srishringarr.com/static/images/default.jpg';

        // --- Manual price source: use DB values directly ---
        if ($priceSource === 'manual') {
            return [
                'sale_price' => (float)($product['original_sales_price'] ?? 0),
                'rent_price' => (float)($product['db_rent_price'] ?? $product['original_rent_price'] ?? 0),
                'deposit' => (float)($product['db_deposit'] ?? $product['original_deposit'] ?? 0),
                'image_path' => $image_path,
                'mrp' => $mrp,
                'inventory' => (int)($pos_item['quantity'] ?? 0),
                'price_source' => 'manual',
                'availability' => $product['availability'] ?? 'both'
            ];
        }

        // --- POS price source: existing formula logic ---
        // Commission
        $comm_query = "SELECT SUM(CAST(REPLACE(commission_amt, ',', '') AS DECIMAL(10,2))) 
                       FROM order_detail 
                       WHERE item_id='$sku' 
                       AND bill_id IN (SELECT bill_id FROM phppos_rent WHERE booking_status != 'Booked')";
        $comm_result = $this->query($this->db3, $comm_query);
        $comm_row = mysqli_fetch_row($comm_result);
        $commissionAmount = (float)($comm_row[0] ?? 0);

        $currentsp = $mrp - $commissionAmount;

        // Price Calculations
        $lastSellingPrice = 0;
        $addedRentPrice = 0;
        $deposit = 0;

        if ($product_type_id == 1) { // Jewellery
            $courier = ($mrp <= 2000) ? 100 : (($mrp <= 5000) ? 250 : (($mrp <= 10000) ? 500 : 1000));
            
            $sellingCalc = $mrp - $commissionAmount;
            $sellingCalc = $sellingCalc - ($sellingCalc * 0.4);

            if ($mrp >= 10000) {
                $lastSellingPrice = ($sellingCalc < 5000) ? 5000 : $sellingCalc;
            } else {
                $lastSellingPrice = $mrp - ($mrp * 0.5);
            }

            if ($currentsp > 0) {
                if ($mrp <= 10000) {
                    $rentprice = $mrp * 0.20;
                    $addedRentPrice = $courier + $rentprice;
                    $deposit = $mrp * 0.35;
                } else {
                    $rentprice = ($currentsp <= 40000) ? ($currentsp * 0.20) : (($currentsp <= 60000) ? ($currentsp * 0.17) : ($currentsp * 0.15));
                    $addedRentPrice = max(3000, $courier + $rentprice);
                    $deposit = max(3000, $currentsp * 0.35);
                }
            } else {
                if ($mrp <= 10000) {
                    $addedRentPrice = $courier + ($mrp * 0.20);
                    $deposit = $mrp * 0.35;
                } else {
                    $deposit = 3000;
                    $addedRentPrice = 3000;
                }
            }
        } else { // Garments
            $sellingCalc = $mrp - $commissionAmount;
            $sellingCalc = $sellingCalc - ($sellingCalc * 0.4);

            if ($mrp >= 10000) {
                $lastSellingPrice = ($sellingCalc < 5000) ? 5000 : $sellingCalc;
            } else {
                $lastSellingPrice = $mrp - ($mrp * 0.5);
            }

            if ($currentsp > 0) {
                if ($mrp <= 10000) {
                    $courier = 1000;
                    $addedRentPrice = $courier + ($mrp * 0.20);
                    $deposit = $mrp * 0.35;
                } else {
                    $courier = 2000;
                    $rentprice = ($currentsp <= 40000) ? ($currentsp * 0.20) : (($currentsp <= 60000) ? ($currentsp * 0.17) : ($currentsp * 0.15));
                    $addedRentPrice = max(3000, $courier + $rentprice);
                    $deposit = max(3000, $currentsp * 0.35);
                }
            } else {
                if ($mrp <= 10000) {
                    $courier = 1000;
                    $addedRentPrice = $courier + ($mrp * 0.20);
                    $deposit = $mrp * 0.35;
                } else {
                    $deposit = 3000;
                    $addedRentPrice = 3000;
                }
            }
        }

        if (isset($product['original_sales_price']) && $product['original_sales_price'] > 0) {
            $lastSellingPrice = $product['original_sales_price'];
        }

        return [
            'sale_price' => $lastSellingPrice,
            'rent_price' => ceil($addedRentPrice / 100) * 100,
            'deposit' => ceil($deposit / 100) * 100,
            'image_path' => $image_path,
            'mrp' => $mrp,
            'inventory' => (int)($pos_item['quantity'] ?? 0),
            'price_source' => 'pos',
            'availability' => $product['availability'] ?? 'both'
        ];
    }
    private function cleanSeoField(?string $value): string {
        $text = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Repair latin1 currency corruption such as "?300" -> "₹300"
        $text = (string)preg_replace('/(?<=\s|^|[at|for|@]\s)\?(?=\d)/u', '₹', $text);
        $text = (string)preg_replace('/\?(?=\d{2,})/u', '₹', $text);
        return trim($text);
    }

    public function getProductById($id, $type) {
        if ($this->db) {
            @mysqli_set_charset($this->db, 'utf8mb4');
        }
        $id = (int)$id;
        $table = ($type === 'jewellery') ? 'product' : 'garment_product';
        $id_field = ($type === 'jewellery') ? 'product_id' : 'gproduct_id';
        $name_field = ($type === 'jewellery') ? 'product_name' : 'gproduct_name';
        $code_field = ($type === 'jewellery') ? 'product_code' : 'gproduct_code';
        $product_desc = ($type === 'jewellery') ? 'product_desc' : 'gproduct_desc';
        
        $cat_field = ($type === 'jewellery') ? 'subcat_id as cat_id' : 'product_for as cat_id';
        $img_field_col = ($type === 'jewellery') ? 'product_image' : 'gproduct_image';

        $query = "SELECT $id_field as id, $product_desc as product_desc, short_desc, meta_title, meta_description, meta_keywords, ss_seo_keywords, $name_field as name, $code_field as code, sales_price as original_sales_price, rent_price as db_rent_price, deposit as db_deposit, price_source, availability, brand_name, size_avail, brand_color, $cat_field, $img_field_col as main_image 
                  FROM $table WHERE $id_field = $id";
        $result = $this->query($this->db, $query);
        $product = $this->fetchOne($result);

        if ($product) {
            // Decode & repair legacy latin1 product SEO fields first
            $product['meta_title'] = $this->cleanSeoField($product['meta_title'] ?? '');
            $product['meta_description'] = $this->cleanSeoField($product['meta_description'] ?? '');
            $product['meta_keywords'] = $this->cleanSeoField($product['meta_keywords'] ?? '');

            // Prefer canonical UTF-8 `seo_meta` over `product` (which is latin1_swedish_ci and corrupts ₹ -> ?)
            $seoPageType = ($type === 'jewellery') ? 'product' : 'garment';
            $seoRes = @mysqli_query($this->db, "SELECT meta_title, meta_description, meta_keywords, focus_keyword FROM seo_meta WHERE page_type = '$seoPageType' AND entity_id = $id LIMIT 1");
            if ($seoRes && ($seoRow = mysqli_fetch_assoc($seoRes))) {
                $smTitle = $this->cleanSeoField($seoRow['meta_title'] ?? '');
                $smDesc  = $this->cleanSeoField($seoRow['meta_description'] ?? '');
                $smKw    = $this->cleanSeoField($seoRow['meta_keywords'] ?? '');
                if ($smTitle !== '') {
                    $product['meta_title'] = $smTitle;
                }
                if ($smDesc !== '') {
                    $product['meta_description'] = $smDesc;
                }
                if ($smKw !== '') {
                    $product['meta_keywords'] = $smKw;
                }
                $product['focus_keyword'] = trim((string)($seoRow['focus_keyword'] ?? ''));
            }
            if ($product['meta_keywords'] === '' && !empty($product['ss_seo_keywords'])) {
                $product['meta_keywords'] = $this->cleanSeoField($product['ss_seo_keywords']);
            }
            $product['type'] = $type;
            $product['colors'] = $this->parseColors($product['brand_color'] ?? '');
            $product['details'] = $this->getProductDetails($product);
            
            // Get all images
            $sku = $product['code'];
            $mainImage = trim($product['main_image'] ?? '', '/');
            $escMain = mysqli_real_escape_string($this->db, $mainImage);
            $orderClause = !empty($escMain) ? "CASE WHEN TRIM(LEADING '/' FROM img_name) = '$escMain' THEN 0 ELSE 1 END, rank ASC, id ASC" : "rank ASC, id ASC";
            $img_query = "SELECT img_name FROM product_images_new WHERE pro_code = '" . mysqli_real_escape_string($this->db, $sku) . "' AND $id_field = $id ORDER BY $orderClause";
            $img_result = $this->query($this->db, $img_query);
            $product['images'] = [];
            while ($img_row = $this->fetchOne($img_result)) {
                $fullImg = "https://srishringarr.com/yn/uploads/" . ltrim($img_row['img_name'], '/');
                if (!in_array($fullImg, $product['images'])) {
                    $product['images'][] = $fullImg;
                }
            }
            if (!empty($mainImage)) {
                $mainUrl = "https://srishringarr.com/yn/uploads/" . $mainImage;
                $idx = array_search($mainUrl, $product['images']);
                if ($idx !== false) {
                    if ($idx > 0) {
                        array_splice($product['images'], $idx, 1);
                        array_unshift($product['images'], $mainUrl);
                    }
                } else {
                    array_unshift($product['images'], $mainUrl);
                }
            }
            if (empty($product['images'])) {
                $product['images'][] = 'https://srishringarr.com/static/images/default.jpg';
            }

            // Apply Discounts
            $this->discountService->applyDiscounts($product);

            // Live booked rental date ranges from POS (phppos_rent) and Web Storefront (order_items)
            $product['booked_ranges'] = $this->getBookedRanges($id, (string)$sku, $type);
        }

        return $product;
    }

    private function getBookedRanges(int $productId, string $sku, string $type): array {
        $ranges = [];
        $today = date('Y-m-d');
        $escSku = mysqli_real_escape_string($this->db3 ?: $this->db, $sku);

        if ($this->db3 && $sku !== '') {
            $posQ = "SELECT
                        COALESCE(NULLIF(CAST(od.pickup_date AS CHAR), '0000-00-00'), NULLIF(CAST(pr.pick_date AS CHAR), '0000-00-00')) AS start_d,
                        COALESCE(NULLIF(CAST(od.return_date AS CHAR), '0000-00-00'), NULLIF(CAST(pr.delivery_date AS CHAR), '0000-00-00')) AS end_d
                     FROM order_detail od
                     INNER JOIN phppos_rent pr ON pr.bill_id = od.bill_id
                     WHERE LOWER(TRIM(od.item_id)) = LOWER(TRIM('$escSku'))
                       AND pr.booking_status = 'Booked'
                     ORDER BY start_d ASC";
            $posRes = @mysqli_query($this->db3, $posQ);
            if ($posRes) {
                while ($r = mysqli_fetch_assoc($posRes)) {
                    $s = trim((string)($r['start_d'] ?? ''));
                    $e = trim((string)($r['end_d'] ?? ''));
                    if ($s !== '' && $e !== '' && $e >= $today && $s <= $e) {
                        $ranges[] = ['start' => $s, 'end' => $e];
                    }
                }
            }
        }

        if ($this->db) {
            $escSkuDb = mysqli_real_escape_string($this->db, $sku);
            $escType = mysqli_real_escape_string($this->db, $type);
            $skuCond = $sku !== '' ? "(LOWER(TRIM(oi.sku)) = LOWER(TRIM('$escSkuDb')) OR (oi.product_id = $productId AND oi.product_type = '$escType'))" : "(oi.product_id = $productId AND oi.product_type = '$escType')";
            $webQ = "SELECT CAST(oi.start_date AS CHAR) AS start_d, CAST(oi.end_date AS CHAR) AS end_d
                     FROM order_items oi
                     INNER JOIN Order_ent oe ON oe.id = oi.order_id
                     WHERE $skuCond
                       AND oi.booking_type = 'rent'
                       AND oi.start_date IS NOT NULL
                       AND oi.end_date IS NOT NULL
                       AND oi.end_date >= '$today'
                       AND LOWER(IFNULL(oe.status, '')) NOT IN ('cancelled', 'failed', 'refunded')";
            $webRes = @mysqli_query($this->db, $webQ);
            if ($webRes) {
                while ($r = mysqli_fetch_assoc($webRes)) {
                    $s = trim((string)($r['start_d'] ?? ''));
                    $e = trim((string)($r['end_d'] ?? ''));
                    if ($s !== '' && $e !== '' && $s !== '0000-00-00' && $e !== '0000-00-00' && $s <= $e) {
                        $ranges[] = ['start' => $s, 'end' => $e];
                    }
                }
            }
        }

        return $ranges;
    }

    public function getProductBySku($sku) {
        $escapedSku = mysqli_real_escape_string($this->db, $sku);
        
        // Check jewellery
        $jQ = "SELECT product_id FROM product WHERE product_code = '$escapedSku' LIMIT 1";
        $jRes = $this->query($this->db, $jQ);
        $jRow = $this->fetchOne($jRes);
        if ($jRow) {
            return $this->getProductById((int)$jRow['product_id'], 'jewellery');
        }

        // Check garments
        $gQ = "SELECT gproduct_id FROM garment_product WHERE gproduct_code = '$escapedSku' LIMIT 1";
        $gRes = $this->query($this->db, $gQ);
        $gRow = $this->fetchOne($gRes);
        if ($gRow) {
            return $this->getProductById((int)$gRow['gproduct_id'], 'garments');
        }

        return null;
    }

    public function parseColors($rawColor) {
        $colors = [];
        if (!empty($rawColor)) {
            $rawColor = trim($rawColor);
            $decoded = json_decode($rawColor, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $colors = $decoded;
            } else if (str_starts_with($rawColor, '[') && str_ends_with($rawColor, ']')) {
                $decoded = json_decode(stripslashes($rawColor), true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $colors = $decoded;
                }
            } else {
                $colors = array_filter(array_map('trim', explode(',', $rawColor)));
            }
        }
        return array_values(array_unique(array_filter(array_map(function($c) {
            return trim(strip_tags((string)$c));
        }, $colors))));
    }
}
