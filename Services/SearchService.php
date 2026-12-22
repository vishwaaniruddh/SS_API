<?php
namespace API\Services;

use API\Models\ProductModel;

/**
 * Dedicated Hybrid Search Engine for Sri Shringarr ("Smart Search").
 * Stage 1: Deterministic Indian bridal query parser (budget, rent/buy, color, occasion, vertical lock)
 * Stage 2: Fast in-memory lexical + synonym + fuzzy scoring over cached catalog snapshot
 * Stage 3: Cached server-side Gemini Flash semantic/Hinglish intent rescue (cached in MySQL)
 * Stage 4: Zero-result relaxation + search telemetry logging
 */
class SearchService
{
    private ProductModel $productModel;
    private $db;
    private static bool $schemaInitialized = false;

    private const SCHEMA_FLAG_FILE = __DIR__ . '/../cache/search_schema_v1.flag';
    private const GEMINI_MODELS = ['gemini-2.5-flash', 'gemini-flash-latest'];

    private const DEFAULT_SYNONYMS = [
        'green stone'       => 'emerald, panna, green, dark green, bottle green, mint green',
        'emerald'           => 'green stone, panna, green, dark green, bottle green',
        'white stone'       => 'american diamond, ad, cz, zircon, diamond, white, silver',
        'american diamond'  => 'ad, cz, zircon, white stone, diamond, silver, rhodium',
        'ad'                => 'american diamond, cz, zircon, white stone',
        'red'               => 'crimson, maroon, ruby, sindoori, bridal red, dark red, wine',
        'maroon'            => 'crimson, wine, dark red, ruby, bridal red',
        'gold neck'         => 'gold necklace, gold choker, rani haar, haar, antique necklace',
        'kamarbandh'        => 'kamar patta, kamarpatta, waist belt, belly chain, vaddanam, tagdi',
        'kamarpatta'        => 'kamarbandh, kamar patta, waist belt, belly chain, vaddanam',
        'waist belt'        => 'kamarbandh, kamarpatta, kamar patta, belly chain, vaddanam',
        'mangtikka'         => 'maang tikka, tikka, mang tika, borla, matha patti',
        'maang tikka'       => 'tikka, mangtikka, mang tika, borla',
        'mathapatti'        => 'damini, matha patti, sheeshphool, sheesh phool, tikka',
        'damini'            => 'mathapatti, matha patti, sheeshphool, hair accessories',
        'hathphool'         => 'haathphool, haath phool, hath phool, panja, hand harness',
        'haath phool'       => 'hathphool, haathphool, hath phool, hand harness',
        'polki'             => 'vilandi, jadau, uncut kundan, kundan',
        'vilandi'           => 'polki, jadau, kundan',
        'jhumka'            => 'jhumki, jhumkas, earring, earrings, chandbali',
        'jhumki'            => 'jhumka, jhumkas, earring, earrings',
        'chandbali'         => 'earring, earrings, jhumka, dangler',
        'choker'            => 'necklace, gala set, collar necklace, choker set',
        'temple'            => 'south indian, kempu, antique gold, temple jewellery, lakshmi',
        'south indian'      => 'temple, kempu, antique gold, haram, vanki',
        'lehenga'           => 'lehnga, lehenga choli, chaniya choli, ghagra, bridal lehenga',
        'lehnga'            => 'lehenga, lehenga choli, chaniya choli, ghagra',
        'saree'             => 'sari, drape, pre draped, indo western, saree gown',
        'gown'              => 'evening gown, trail gown, ball gown, reception gown, party gown',
        'payal'             => 'anklet, anklets, foot harness, pajeb, ghungroo',
        'bangle'            => 'bangles, kada, kadas, chooda, bracelet',
        'kada'              => 'kadas, bangle, bangles, bracelet',
        'nath'              => 'nose ring, nosering, nathni, bridal nath',
        'haldi'             => 'yellow, mustard, lemon, floral, pearl, marigold',
        'mehendi'           => 'mehndi, green, mint, emerald, pistachio, floral, indo western',
        'sangeet'           => 'cocktail, shimmer, sequin, gown, american diamond, indo western',
        'reception'         => 'gown, trail gown, evening gown, diamond, cocktail, wine, navy',
        'dulhan'            => 'bridal, wedding, bride, shaadi, shadi',
        'lal'               => 'red, crimson, maroon, ruby, sindoori',
        'peela'             => 'yellow, haldi, mustard',
        'hara'              => 'green, emerald, mint, mehendi',
        'gulabi'            => 'pink, rose, magenta, peach',
        'shadi'             => 'wedding, bridal, shaadi, dulhan',
        'antique'           => 'matte gold, temple, vintage gold, heritage, oxidised',
    ];

    private const CATEGORY_ROUTES = [
        ['label' => 'Bridal Lehenga Choli',       'path' => '/bridal/lehenga-choli',                   'type' => 'garments',  'terms' => ['lehenga', 'lehnga', 'chaniya', 'ghagra', 'dulhan lehenga']],
        ['label' => 'Evening & Reception Gowns',  'path' => '/bridal/evening-gowns',                   'type' => 'garments',  'terms' => ['gown', 'evening gown', 'cocktail', 'reception gown']],
        ['label' => 'Trail Gowns',                'path' => '/bridal/trail-gowns',                     'type' => 'garments',  'terms' => ['trail gown', 'long tail gown', 'prewedding']],
        ['label' => 'Indo-Western Outfits',       'path' => '/bridal/indo-western-outfits',            'type' => 'garments',  'terms' => ['indo western', 'saree', 'drape', 'cape', 'peplum', 'sharara']],
        ['label' => 'Kundan Necklace Sets',       'path' => '/jewellery/necklace-sets/kundan',         'type' => 'jewellery', 'terms' => ['kundan', 'choker', 'necklace', 'gold neck', 'bridal necklace']],
        ['label' => 'Polki & Vilandi Sets',       'path' => '/jewellery/necklace-sets/vilandi-polki',  'type' => 'jewellery', 'terms' => ['polki', 'vilandi', 'jadau', 'green stone', 'emerald']],
        ['label' => 'American Diamond Jewellery', 'path' => '/jewellery/necklace-sets/american-diamond','type' => 'jewellery','terms' => ['american diamond', 'ad', 'cz', 'zircon', 'white stone', 'silver']],
        ['label' => 'South Indian & Temple Sets', 'path' => '/jewellery/necklace-sets/south-indian-set','type' => 'jewellery','terms' => ['south indian', 'temple', 'kempu', 'haram', 'antique']],
        ['label' => 'Earrings & Jhumkas',         'path' => '/jewellery/earrings',                     'type' => 'jewellery', 'terms' => ['earring', 'jhumka', 'jhumki', 'chandbali', 'stud']],
        ['label' => 'Maang Tikka & Borla',        'path' => '/jewellery/tikka',                        'type' => 'jewellery', 'terms' => ['tikka', 'mangtikka', 'maang tikka', 'borla']],
        ['label' => 'Damini & Mathapatti',        'path' => '/jewellery/damini-mathapatti',            'type' => 'jewellery', 'terms' => ['mathapatti', 'damini', 'sheeshphool']],
        ['label' => 'Bangles & Bridal Kadas',     'path' => '/jewellery/bangles',                      'type' => 'jewellery', 'terms' => ['bangle', 'bangles', 'kada', 'kadas', 'chooda']],
        ['label' => 'Kamar Patta / Waist Belts',  'path' => '/jewellery/kamar-patta',                  'type' => 'jewellery', 'terms' => ['kamarpatta', 'kamarbandh', 'kamar patta', 'waist belt', 'vaddanam']],
        ['label' => 'Haath Phool (Hand Harness)', 'path' => '/jewellery/hath-phool',                   'type' => 'jewellery', 'terms' => ['hathphool', 'haathphool', 'haath phool', 'panja']],
        ['label' => 'Bridal Payal & Anklets',     'path' => '/jewellery/payal-pag-pan',                'type' => 'jewellery', 'terms' => ['payal', 'anklet', 'pajeb']],
        ['label' => 'Bridal Nath (Nose Rings)',   'path' => '/jewellery/nath',                         'type' => 'jewellery', 'terms' => ['nath', 'nose ring']],
    ];

    private const COLOR_MAP = [
        'emerald green' => 'emerald',
        'mint green'    => 'mint',
        'bottle green'  => 'green',
        'green stone'   => 'green',
        'rose gold'     => 'rose gold',
        'antique gold'  => 'antique',
        'navy blue'     => 'navy',
        'royal blue'    => 'blue',
        'pastel pink'   => 'pink',
        'hot pink'      => 'pink',
        'white stone'   => 'white',
        'crimson'       => 'crimson',
        'maroon'        => 'maroon',
        'ruby'          => 'ruby',
        'lal'           => 'red',
        'peela'         => 'yellow',
        'hara'          => 'green',
        'gulabi'        => 'pink',
        'red'           => 'red',
        'green'         => 'green',
        'emerald'       => 'emerald',
        'mint'          => 'mint',
        'pink'          => 'pink',
        'peach'         => 'peach',
        'gold'          => 'gold',
        'silver'        => 'silver',
        'white'         => 'white',
        'ivory'         => 'ivory',
        'beige'         => 'beige',
        'cream'         => 'cream',
        'blue'          => 'blue',
        'navy'          => 'navy',
        'orange'        => 'orange',
        'yellow'        => 'yellow',
        'mustard'       => 'mustard',
        'purple'        => 'purple',
        'lavender'      => 'lavender',
        'wine'          => 'wine',
        'black'         => 'black',
    ];

    private const OCCASION_MAP = [
        'bridal'    => 'bridal',
        'bride'     => 'bridal',
        'dulhan'    => 'bridal',
        'wedding'   => 'bridal',
        'shaadi'    => 'bridal',
        'shadi'     => 'bridal',
        'phera'     => 'bridal',
        'pheras'    => 'bridal',
        'haldi'     => 'haldi',
        'mehendi'   => 'mehendi',
        'mehndi'    => 'mehendi',
        'sangeet'   => 'sangeet',
        'cocktail'  => 'sangeet',
        'reception' => 'reception',
    ];

    private const GARMENT_NOUNS = ['lehenga', 'lehnga', 'chaniya', 'ghagra', 'gown', 'gowns', 'outfit', 'outfits', 'dress', 'dresses', 'apparel', 'indo', 'saree', 'sari', 'drape', 'sharara', 'anarkali'];
    private const JEWEL_NOUNS   = ['necklace', 'necklaces', 'choker', 'chokers', 'haar', 'haram', 'earring', 'earrings', 'jhumka', 'jhumkas', 'jhumki', 'chandbali', 'bangle', 'bangles', 'kada', 'kadas', 'tikka', 'mangtikka', 'mathapatti', 'damini', 'sheeshphool', 'nath', 'kamarpatta', 'kamarbandh', 'payal', 'anklet', 'hathphool', 'haathphool', 'borla', 'jewellery', 'jewelry', 'ring', 'rings', 'baju'];

    private const STOP_WORDS = ['for', 'the', 'and', 'with', 'in', 'on', 'to', 'of', 'a', 'an', 'is', 'wear', 'style', 'look', 'looking', 'want', 'show', 'me', 'best', 'new', 'latest', 'heavy', 'light', 'piece', 'pieces', 'set', 'sets', 'online', 'mumbai', 'india', 'shadi', 'shaadi', 'ke', 'liye', 'ka', 'ki', 'vala', 'wala'];

    public function __construct(?ProductModel $productModel = null)
    {
        $this->productModel = $productModel ?? new ProductModel();
        $this->db = $this->productModel->getDbConnection();
        $this->ensureSchema();
    }

    private function ensureSchema(): void
    {
        if (self::$schemaInitialized || !$this->db) {
            return;
        }
        if (is_file(self::SCHEMA_FLAG_FILE)) {
            self::$schemaInitialized = true;
            return;
        }

        @mysqli_set_charset($this->db, 'utf8mb4');
        @mysqli_query($this->db, "CREATE TABLE IF NOT EXISTS search_synonyms (
            id INT AUTO_INCREMENT PRIMARY KEY,
            term VARCHAR(120) NOT NULL UNIQUE,
            synonyms TEXT NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        @mysqli_query($this->db, "CREATE TABLE IF NOT EXISTS search_query_cache (
            query_hash CHAR(32) PRIMARY KEY,
            query_text VARCHAR(255) NOT NULL,
            intent_json MEDIUMTEXT NOT NULL,
            model_used VARCHAR(80) NOT NULL DEFAULT '',
            hits_count INT NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        @mysqli_query($this->db, "CREATE TABLE IF NOT EXISTS search_engine_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            query_raw VARCHAR(255) NOT NULL,
            query_normalized VARCHAR(255) NOT NULL,
            results_count INT NOT NULL DEFAULT 0,
            source VARCHAR(40) NOT NULL DEFAULT 'local',
            intent_json TEXT NULL,
            clicked_product_id INT NOT NULL DEFAULT 0,
            clicked_sku VARCHAR(64) NOT NULL DEFAULT '',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_qnorm (query_normalized(100)),
            INDEX idx_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Seed default synonyms only if empty
        $cntRes = @mysqli_query($this->db, "SELECT COUNT(*) AS c FROM search_synonyms");
        $cntRow = $cntRes ? mysqli_fetch_assoc($cntRes) : null;
        if ((int)($cntRow['c'] ?? 0) === 0) {
            foreach (self::DEFAULT_SYNONYMS as $term => $syns) {
                $tEsc = mysqli_real_escape_string($this->db, $term);
                $sEsc = mysqli_real_escape_string($this->db, $syns);
                @mysqli_query($this->db, "INSERT IGNORE INTO search_synonyms (term, synonyms, is_active) VALUES ('$tEsc', '$sEsc', 1)");
            }
        }

        $cacheDir = dirname(self::SCHEMA_FLAG_FILE);
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }
        @file_put_contents(self::SCHEMA_FLAG_FILE, (string)time());
        self::$schemaInitialized = true;
    }

    public static function toLower(string $v): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($v, 'UTF-8') : strtolower($v);
    }

    public static function containsText(string $haystack, string $needle): bool
    {
        if ($needle === '') return true;
        return function_exists('mb_stripos')
            ? mb_stripos($haystack, $needle, 0, 'UTF-8') !== false
            : stripos($haystack, $needle) !== false;
    }

    /**
     * Load active synonym table from DB (falls back to built-in constants).
     */
    private function loadSynonyms(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $map = [];
        if ($this->db) {
            $res = @mysqli_query($this->db, "SELECT term, synonyms FROM search_synonyms WHERE is_active = 1");
            if ($res) {
                while ($row = mysqli_fetch_assoc($res)) {
                    $k = self::toLower(trim((string)$row['term']));
                    $parts = array_values(array_filter(array_map(
                        static fn($s) => self::toLower(trim($s)),
                        explode(',', (string)$row['synonyms'])
                    )));
                    if ($k !== '' && !empty($parts)) {
                        $map[$k] = $parts;
                    }
                }
            }
        }
        if (empty($map)) {
            foreach (self::DEFAULT_SYNONYMS as $k => $v) {
                $map[$k] = array_values(array_filter(array_map('trim', explode(',', $v))));
            }
        }
        $cached = $map;
        return $map;
    }

    private function getGeminiApiKey(): string
    {
        if ($this->db) {
            $r = @mysqli_query($this->db, "SELECT setting_value FROM site_settings WHERE setting_key = 'gemini_api_key' LIMIT 1");
            if ($r && $row = mysqli_fetch_assoc($r)) {
                $val = trim((string)($row['setting_value'] ?? ''));
                if ($val !== '') return $val;
            }
        }
        $secretsPath = __DIR__ . '/../../new_admin/Config/secrets.php';
        if (is_file($secretsPath)) {
            $secrets = @include $secretsPath;
            if (is_array($secrets) && !empty($secrets['GEMINI_API_KEY'])) {
                return trim((string)$secrets['GEMINI_API_KEY']);
            }
        }
        return trim((string)getenv('GEMINI_API_KEY'));
    }

    /**
     * Stage 1: Parse deterministic user intent (budget, rent/buy, color, occasion, vertical, synonyms, typos).
     */
    private function parseQueryIntent(string $rawQuery, array $synonymsMap): array
    {
        $clean = trim((string)preg_replace('/[\s,;|]+/u', ' ', self::toLower($rawQuery)));
        $residual = $clean;

        $intent = [
            'raw'             => trim($rawQuery),
            'normalized'      => $clean,
            'min_price'       => null,
            'max_price'       => null,
            'mode'            => '',
            'occasion'        => '',
            'color'           => '',
            'inferred_type'   => '',
            'residual'        => '',
            'tokens'          => [],
            'expanded_terms'  => [],
            'did_you_mean'    => '',
        ];

        if ($clean === '') {
            return $intent;
        }

        // 1. Price bounds: "between 3k and 8k", "under 10000", "below 5k", "above 4000"
        if (preg_match('/\b(?:between|from)\s+(\d+(?:\.\d+)?)\s*(k)?\s*(?:and|to|-)\s*(\d+(?:\.\d+)?)\s*(k)?\b/i', $residual, $m)) {
            $minV = (float)$m[1] * (!empty($m[2]) ? 1000 : 1);
            $maxV = (float)$m[3] * (!empty($m[4]) ? 1000 : 1);
            $intent['min_price'] = min($minV, $maxV);
            $intent['max_price'] = max($minV, $maxV);
            $residual = trim(str_replace($m[0], ' ', $residual));
        } else {
            if (preg_match('/\b(?:under|below|less\s+than|upto|up\s+to|within|max)\s*(?:rs\.?|inr|₹)?\s*(\d+(?:\.\d+)?)\s*(k)?\b/i', $residual, $m)) {
                $intent['max_price'] = (float)$m[1] * (!empty($m[2]) ? 1000 : 1);
                $residual = trim(str_replace($m[0], ' ', $residual));
            }
            if (preg_match('/\b(?:above|over|more\s+than|starting|min)\s*(?:rs\.?|inr|₹)?\s*(\d+(?:\.\d+)?)\s*(k)?\b/i', $residual, $m)) {
                $intent['min_price'] = (float)$m[1] * (!empty($m[2]) ? 1000 : 1);
                $residual = trim(str_replace($m[0], ' ', $residual));
            }
        }

        // 2. Rent vs Buy mode
        if (preg_match('/\b(?:on\s+rent|for\s+rent|rent|rental|kiraye|bhade)\b/i', $residual, $m)) {
            $intent['mode'] = 'rent';
            $residual = trim(str_replace($m[0], ' ', $residual));
        } elseif (preg_match('/\b(?:to\s+buy|for\s+buy|buy|purchase|kharidna|kharide)\b/i', $residual, $m)) {
            $intent['mode'] = 'buy';
            $residual = trim(str_replace($m[0], ' ', $residual));
        }

        // 3. Occasion detection (keep word for lexical relevance, also capture filter chip)
        foreach (self::OCCASION_MAP as $word => $occ) {
            if (preg_match('/\b' . preg_quote($word, '/') . '\b/i', $residual)) {
                $intent['occasion'] = $occ;
                break;
            }
        }

        // 4. Color detection (multi-word phrases checked before single words)
        foreach (self::COLOR_MAP as $phrase => $normColor) {
            if (preg_match('/\b' . preg_quote($phrase, '/') . '\b/i', $clean)) {
                $intent['color'] = $normColor;
                break;
            }
        }

        $residual = trim((string)preg_replace('/\s+/u', ' ', $residual));
        $intent['residual'] = $residual;

        $rawTokens = $residual !== '' ? preg_split('/\s+/u', $residual) : [];
        $tokens = [];
        foreach ($rawTokens as $tok) {
            if ($tok === '' || in_array($tok, self::STOP_WORDS, true)) continue;
            $tokens[] = $tok;
        }
        if (empty($tokens) && $residual !== '') {
            $tokens = $rawTokens;
        }
        $intent['tokens'] = array_values(array_unique($tokens));

        // 5. Vertical type inference ("garments" vs "jewellery") ONLY when unambiguous
        $hasGarmentNoun = false;
        $hasJewelNoun = false;
        foreach ($intent['tokens'] as $tok) {
            if (in_array($tok, self::GARMENT_NOUNS, true)) $hasGarmentNoun = true;
            if (in_array($tok, self::JEWEL_NOUNS, true)) $hasJewelNoun = true;
        }
        if ($hasGarmentNoun && !$hasJewelNoun) {
            $intent['inferred_type'] = 'garments';
        } elseif ($hasJewelNoun && !$hasGarmentNoun) {
            $intent['inferred_type'] = 'jewellery';
        }

        // 6. Synonym expansion + typo suggestion ("did you mean")
        $expanded = [];
        if (isset($synonymsMap[$clean])) {
            $expanded = array_merge($expanded, $synonymsMap[$clean]);
        }
        if ($residual !== '' && isset($synonymsMap[$residual])) {
            $expanded = array_merge($expanded, $synonymsMap[$residual]);
        }
        foreach ($intent['tokens'] as $tok) {
            if (isset($synonymsMap[$tok])) {
                $expanded = array_merge($expanded, $synonymsMap[$tok]);
            }
        }
        $intent['expanded_terms'] = array_values(array_unique(array_filter($expanded)));

        // Typo check on single/two-word ASCII tokens
        $vocab = array_values(array_unique(array_merge(
            array_keys($synonymsMap),
            self::GARMENT_NOUNS,
            self::JEWEL_NOUNS,
            ['kundan', 'polki', 'vilandi', 'meenakari', 'zardozi', 'sequin', 'velvet', 'bridal', 'reception', 'diamond', 'antique', 'temple', 'emerald', 'maroon', 'crimson']
        )));
        $correctedParts = [];
        $changedAny = false;
        foreach ($intent['tokens'] as $tok) {
            if (strlen($tok) < 4 || !preg_match('/^[a-z]+$/', $tok) || in_array($tok, $vocab, true)) {
                $correctedParts[] = $tok;
                continue;
            }
            $bestWord = $tok;
            $bestDist = (strlen($tok) >= 6) ? 2 : 1;
            foreach ($vocab as $cand) {
                if (strpos($cand, ' ') !== false || abs(strlen($cand) - strlen($tok)) > 2) continue;
                $d = levenshtein($tok, $cand);
                if ($d > 0 && $d <= $bestDist) {
                    $bestDist = $d;
                    $bestWord = $cand;
                }
            }
            if ($bestWord !== $tok) {
                $changedAny = true;
            }
            $correctedParts[] = $bestWord;
        }
        if ($changedAny) {
            $intent['did_you_mean'] = implode(' ', $correctedParts);
        }

        return $intent;
    }

    /**
     * Stage 2: Score catalog items with strict anti-pollution ranking.
     */
    private function scoreCatalog(array $items, array $intent, array $explicitFilters, array $snapshotMeta): array
    {
        $minPrice = $explicitFilters['min_price'] ?? ($intent['min_price'] ?? 0);
        $maxPrice = $explicitFilters['max_price'] ?? ($intent['max_price'] ?? 1000000);
        if ($minPrice === null) $minPrice = 0;
        if ($maxPrice === null) $maxPrice = 1000000;

        $modeFilter = $explicitFilters['mode'] ?: ($intent['mode'] ?? '');
        $occasionFilter = $explicitFilters['occasion'] ?: '';
        $colorFilter = $explicitFilters['color'] ?: ($intent['color'] ?? '');
        $sizeFilter = $explicitFilters['size'] ?: '';
        $typeFilter = $explicitFilters['type'] ?: ($intent['inferred_type'] ?? '');
        $categoryParam = $explicitFilters['category'] ?: '';

        // Parse category filter if explicitly supplied
        $catType = '';
        $catId = 0;
        if ($categoryParam !== '' && strpos($categoryParam, ':') !== false) {
            list($catType, $rawId) = explode(':', $categoryParam, 2);
            $catId = (int)$rawId;
        }
        $subcatToMain = $snapshotMeta['subcat_to_main'] ?? [];
        $mainToSubcats = $snapshotMeta['main_to_subcats'] ?? [];
        $mainChildren = ($catType === 'jewel_main' || $catType === 'jewel_parent') ? ($mainToSubcats[$catId] ?? []) : [];

        $occasionPatterns = [
            'bridal'    => '/\b(bridal|wedding|lehenga|kundan|polki|vilandi|mathapatti|tikka|hath\s*phool|dulhan|red|maroon|crimson|ruby)\b/i',
            'haldi'     => '/\b(haldi|yellow|mustard|lemon|floral|pearl|gold|antique\s*gold|pastel)\b/i',
            'mehendi'   => '/\b(mehendi|mehndi|green|mint|emerald|pistachio|rama|indo[\s-]*western|peplum)\b/i',
            'sangeet'   => '/\b(sangeet|cocktail|party|sequin|shimmer|american\s*diamond|diamond|rose\s*gold|silver|gown|indo[\s-]*western)\b/i',
            'reception' => '/\b(reception|evening\s*gown|trail\s*gown|gown|party|cocktail|american\s*diamond|emerald|navy|ruby|wine)\b/i',
        ];

        $rawQ = $intent['raw'] ?? '';
        $phrase = $intent['residual'] ?: ($intent['normalized'] ?? '');
        $tokens = $intent['tokens'] ?? [];
        $synonyms = $intent['expanded_terms'] ?? [];
        $fuzzyQuery = $intent['did_you_mean'] ?? '';
        $fuzzyTokens = $fuzzyQuery !== '' ? preg_split('/\s+/u', $fuzzyQuery) : [];

        $scored = [];
        $usedSynonymOrFuzzy = false;

        foreach ($items as $product) {
            $meta = $product['_meta'] ?? [];
            $pType = $product['type'] ?? '';

            if ($typeFilter === 'jewellery' && $pType !== 'jewellery') continue;
            if ($typeFilter === 'garments' && $pType !== 'garments') continue;

            if ($catType !== '' && $catId > 0) {
                $pcCats = $meta['pc_cats'] ?? [];
                $pcSubcats = $meta['pc_subcats'] ?? [];
                if ($catType === 'garment') {
                    if ($pType !== 'garments') continue;
                    $m = ((int)($meta['garment_id'] ?? 0) === $catId) || ((int)($meta['product_for'] ?? 0) === $catId) || in_array($catId, $pcCats, true) || in_array($catId, $pcSubcats, true);
                    if (!$m) continue;
                } elseif ($catType === 'jewel_main' || $catType === 'jewel_parent') {
                    if ($pType !== 'jewellery') continue;
                    $pCat = (int)($meta['categories_id'] ?? 0);
                    $pSub = (int)($meta['subcat_id'] ?? 0);
                    $m = ($pCat === $catId) || ($pSub === $catId) || isset($mainChildren[$pSub]) || in_array($catId, $pcCats, true) || in_array($catId, $pcSubcats, true);
                    if (!$m) continue;
                } elseif ($catType === 'jewel_sub' || $catType === 'jewel_child') {
                    if ($pType !== 'jewellery') continue;
                    $pCat = (int)($meta['categories_id'] ?? 0);
                    $pSub = (int)($meta['subcat_id'] ?? 0);
                    if ($pSub !== $catId && $pCat !== $catId && !in_array($catId, $pcSubcats, true) && !in_array($catId, $pcCats, true)) continue;
                }
            }

            if ($colorFilter !== '') {
                $colorHay = (string)($product['brand_color'] ?? '') . ' ' . (string)($product['name'] ?? '');
                if (!preg_match('/\b' . preg_quote($colorFilter, '/') . '\b/i', $colorHay)) {
                    continue;
                }
            }

            $availMode = strtolower((string)($product['details']['availability'] ?? $product['availability'] ?? 'both'));
            if ($modeFilter === 'rent' && ($availMode === 'sell' || (float)($product['details']['rent_price'] ?? 0) <= 0)) continue;
            if ($modeFilter === 'buy' && ($availMode === 'rent' || (float)($product['details']['sale_price'] ?? 0) <= 0)) continue;

            if ($occasionFilter !== '' && isset($occasionPatterns[$occasionFilter])) {
                $haystack = $meta['search_text'] ?? strtolower((string)$product['name'] . ' ' . ($product['brand_color'] ?? ''));
                if (!preg_match($occasionPatterns[$occasionFilter], $haystack)) continue;
            }

            if ($sizeFilter !== '') {
                $sClean = $meta['size_clean'] ?? strtolower(trim((string)($product['size_avail'] ?? '')));
                if ($sClean === '' || $sClean === 'na') continue;
                if (is_numeric($sizeFilter) && preg_match('/^(\d+)\s*(?:to|-)\s*(\d+)$/', $sClean, $sm)) {
                    $sz = (int)$sizeFilter;
                    if ($sz < (int)$sm[1] || $sz > (int)$sm[2]) continue;
                } elseif (strpos($sClean, strtolower($sizeFilter)) === false) {
                    continue;
                }
            }

            $priceField = ($modeFilter === 'buy') ? 'sale_price' : 'rent_price';
            $price = (float)($product['details'][$priceField] ?? 0);
            if ($price <= 0 && $modeFilter === '') {
                $price = (float)($product['details']['sale_price'] ?? 0);
            }
            if ($price < $minPrice || $price > $maxPrice) continue;

            // If query had ONLY constraints ("under 5000 rent red" -> residual empty/tokens empty), match via filters cleanly!
            $score = 0;
            $matchKind = 'filter';
            if (!empty($tokens)) {
                $pName = (string)($product['name'] ?? '');
                $pNameLower = self::toLower($pName);
                $pCode = (string)($product['code'] ?? '');
                $pColor = self::toLower((string)($product['brand_color'] ?? ''));
                $pKeywords = (string)($meta['keywords_text'] ?? '');
                $titlePlusColor = $pNameLower . ' ' . $pColor;

                if ($rawQ !== '' && strcasecmp(trim($pCode), $rawQ) === 0) {
                    $score = 150;
                    $matchKind = 'sku_exact';
                } elseif ($phrase !== '' && self::containsText($pCode, $phrase)) {
                    $score = 115;
                    $matchKind = 'sku_partial';
                } elseif ($phrase !== '' && self::containsText($pNameLower, $phrase)) {
                    $score = 95;
                    $matchKind = 'title_phrase';
                } else {
                    // Check all residual tokens in title+color (word/prefix match)
                    $allInTitle = true;
                    foreach ($tokens as $tok) {
                        if (!self::containsText($titlePlusColor, $tok)) {
                            $allInTitle = false;
                            break;
                        }
                    }
                    if ($allInTitle) {
                        $score = 80;
                        $matchKind = 'title_tokens';
                    } else {
                        // Synonym match against product title/color
                        $synTitleHit = false;
                        $matchedSynText = '';
                        foreach ($synonyms as $syn) {
                            if ($syn !== '' && self::containsText($titlePlusColor, $syn)) {
                                $synTitleHit = true;
                                $matchedSynText = $syn;
                                break;
                            }
                        }
                        if ($synTitleHit) {
                            $score = 62;
                            // Prefer pieces where the searched item is the primary subject (near start of title)
                            $pos = function_exists('mb_stripos') ? mb_stripos($pNameLower, $matchedSynText, 0, 'UTF-8') : stripos($pNameLower, $matchedSynText);
                            if ($pos !== false && $pos <= 32) {
                                $score += 10;
                            }
                            $matchKind = 'synonym';
                            $usedSynonymOrFuzzy = true;
                        } elseif (!empty($fuzzyTokens)) {
                            $allFuzzy = true;
                            foreach ($fuzzyTokens as $ft) {
                                if (!self::containsText($titlePlusColor, $ft)) {
                                    $allFuzzy = false;
                                    break;
                                }
                            }
                            if ($allFuzzy) {
                                $score = 55;
                                $matchKind = 'fuzzy';
                                $usedSynonymOrFuzzy = true;
                            }
                        }

                        // Combined tokens across title + color + keywords
                        if ($score === 0 && $pKeywords !== '') {
                            $combined = $titlePlusColor . ' ' . $pKeywords;
                            if ($phrase !== '' && self::containsText($pKeywords, $phrase)) {
                                $score = 28;
                                $matchKind = 'keyword';
                            } else {
                                $allCombined = true;
                                foreach ($tokens as $tok) {
                                    if (!self::containsText($combined, $tok)) {
                                        $allCombined = false;
                                        break;
                                    }
                                }
                                if ($allCombined) {
                                    $score = 22;
                                    $matchKind = 'keyword';
                                } else {
                                    foreach ($synonyms as $syn) {
                                        if ($syn !== '' && self::containsText($combined, $syn)) {
                                            $score = 18;
                                            $matchKind = 'synonym_kw';
                                            $usedSynonymOrFuzzy = true;
                                            break;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                if ($score === 0) {
                    continue;
                }
            } else {
                $score = 50;
            }

            // Merchandising quality boosts (featured + newer SKU shoots + rich gallery)
            $skuNum = (int)($meta['sku_num'] ?? 0);
            if (!empty($meta['featured'])) $score += 8;
            if (($pType === 'garments' && $skuNum >= 2600) || ($pType === 'jewellery' && $skuNum >= 12000)) {
                $score += 5;
            }
            if (count($product['images'] ?? []) > 1) $score += 3;

            $product['_meta']['_search_score'] = $score;
            $product['_meta']['_match_kind'] = $matchKind;
            $scored[] = $product;
        }

        // Anti-pollution: if >= 5 strong title/SKU hits exist in one vertical and no explicit type filter,
        // drop weak keyword-only (`< 40`) cross-vertical hits (stops bangles showing up for "lehenga")
        if ($typeFilter === '' && count($scored) > 5) {
            $strongByType = ['garments' => 0, 'jewellery' => 0];
            foreach ($scored as $sp) {
                if (($sp['_meta']['_search_score'] ?? 0) >= 60) {
                    $st = $sp['type'] ?? '';
                    if (isset($strongByType[$st])) $strongByType[$st]++;
                }
            }
            $dom = '';
            if ($strongByType['garments'] >= 5 && $strongByType['jewellery'] === 0) $dom = 'garments';
            elseif ($strongByType['jewellery'] >= 5 && $strongByType['garments'] === 0) $dom = 'jewellery';
            if ($dom !== '') {
                $scored = array_values(array_filter(
                    $scored,
                    static fn($sp) => (($sp['_meta']['_search_score'] ?? 0) >= 60) || (($sp['type'] ?? '') === $dom)
                ));
            }
        }

        return [
            'items' => $scored,
            'used_synonym_or_fuzzy' => $usedSynonymOrFuzzy,
        ];
    }

    /**
     * Stage 3: Cached Gemini 2.5 Flash intent resolution for conversational or zero-hit queries.
     */
    private function resolveWithGemini(string $query, bool $allowLiveCall = true): ?array
    {
        $norm = self::toLower(trim($query));
        if ($norm === '') return null;
        $hash = md5($norm);

        // 1. Check persistent MySQL cache first
        if ($this->db) {
            $hEsc = mysqli_real_escape_string($this->db, $hash);
            $r = @mysqli_query($this->db, "SELECT intent_json, model_used FROM search_query_cache WHERE query_hash = '$hEsc' LIMIT 1");
            if ($r && $row = mysqli_fetch_assoc($r)) {
                @mysqli_query($this->db, "UPDATE search_query_cache SET hits_count = hits_count + 1 WHERE query_hash = '$hEsc'");
                $decoded = json_decode((string)$row['intent_json'], true);
                if (is_array($decoded)) {
                    $decoded['_cached'] = true;
                    $decoded['_model'] = $row['model_used'];
                    return $decoded;
                }
            }
        }

        if (!$allowLiveCall) {
            return null;
        }

        $apiKey = $this->getGeminiApiKey();
        if ($apiKey === '') {
            return null;
        }

        $prompt = "You are the Search Query Understanding AI for Sri Shringarr (Mumbai luxury Indian Bridal Wear & Artificial/Imitation Jewellery store — Rent & Buy).\n"
            . "Catalog inventory:\n"
            . "- garments: Bridal Lehenga Choli, Evening & Reception Gowns, Trail Gowns, Indo-Western Outfits.\n"
            . "- jewellery: Kundan, Polki/Vilandi, American Diamond (AD/CZ), South Indian/Temple, Antique Necklace Sets, Chokers, Rani Haar, Earrings/Jhumkas/Chandbalis, Maang Tikka/Borla, Damini/Mathapatti, Bangles/Kadas, Kamarpatta/Waist Belt, Haathphool, Payal, Nath.\n\n"
            . "Parse this customer search query into structured JSON search filters:\n"
            . "Query: " . json_encode($query, JSON_UNESCAPED_UNICODE) . "\n\n"
            . "Return ONLY valid JSON with these exact keys:\n"
            . "{\n"
            . "  \"type\": \"garments\" | \"jewellery\" | \"\",\n"
            . "  \"mode\": \"rent\" | \"buy\" | \"\",\n"
            . "  \"occasion\": \"bridal\" | \"haldi\" | \"mehendi\" | \"sangeet\" | \"reception\" | \"\",\n"
            . "  \"color\": \"single color or empty string (e.g. red, maroon, green, emerald, pink, gold, silver, white, blue, yellow, peach)\",\n"
            . "  \"max_price\": integer or null,\n"
            . "  \"min_price\": integer or null,\n"
            . "  \"expanded_keywords\": [\"3 to 8 crisp English/Indian catalog keywords matching titles like kundan, lehenga, green, floral, choker, gown\"],\n"
            . "  \"helper_note\": \"short friendly 6-12 word label like 'Showing floral & yellow Haldi outfits under ₹8,000'\"\n"
            . "}";

        $body = [
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => [
                'temperature'      => 0.2,
                'maxOutputTokens'  => 512,
                'responseMimeType' => 'application/json',
            ],
        ];

        $parsed = null;
        $modelUsed = '';
        foreach (self::GEMINI_MODELS as $model) {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode($apiKey);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS     => json_encode($body),
                CURLOPT_TIMEOUT        => 6,
                CURLOPT_CONNECTTIMEOUT => 3,
            ]);
            $resp = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);

            if ($resp && $code >= 200 && $code < 300) {
                $json = json_decode($resp, true);
                $text = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
                $candidate = json_decode(trim((string)$text), true);
                if (is_array($candidate)) {
                    $parsed = $candidate;
                    $modelUsed = $model;
                    break;
                }
            }
        }

        if (!$parsed) {
            return null;
        }

        // Persist in cache for <5ms future lookups
        if ($this->db) {
            $hEsc = mysqli_real_escape_string($this->db, $hash);
            $qEsc = mysqli_real_escape_string($this->db, substr($query, 0, 250));
            $jEsc = mysqli_real_escape_string($this->db, json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $mEsc = mysqli_real_escape_string($this->db, $modelUsed);
            @mysqli_query($this->db, "INSERT INTO search_query_cache (query_hash, query_text, intent_json, model_used, hits_count)
                VALUES ('$hEsc', '$qEsc', '$jEsc', '$mEsc', 1)
                ON DUPLICATE KEY UPDATE intent_json = '$jEsc', model_used = '$mEsc', hits_count = hits_count + 1");
        }

        $parsed['_cached'] = false;
        $parsed['_model'] = $modelUsed;
        return $parsed;
    }

    private function findMatchingCategories(array $intent, array $geminiIntent = null): array
    {
        $hay = trim(($intent['normalized'] ?? '') . ' ' . implode(' ', $intent['expanded_terms'] ?? []) . ' ' . ($intent['did_you_mean'] ?? ''));
        if ($geminiIntent && !empty($geminiIntent['expanded_keywords'])) {
            $hay .= ' ' . implode(' ', (array)$geminiIntent['expanded_keywords']);
        }
        if ($hay === '') return [];

        $matches = [];
        foreach (self::CATEGORY_ROUTES as $cat) {
            foreach ($cat['terms'] as $t) {
                if (self::containsText($hay, $t)) {
                    $matches[] = ['label' => $cat['label'], 'path' => $cat['path'], 'type' => $cat['type']];
                    break;
                }
            }
            if (count($matches) >= 4) break;
        }
        return $matches;
    }

    private function getPopularSearches(int $limit = 10): array
    {
        $defaults = ['Bridal Lehenga', 'Kundan Necklace', 'Evening Gown', 'Green Stone', 'Choker', 'Jhumka', 'Polki', 'Kamarpatta', 'Maang Tikka', 'Bangles'];
        if (!$this->db) return array_slice($defaults, 0, $limit);

        $list = [];
        $res = @mysqli_query($this->db, "SELECT TRIM(query) AS q, COUNT(*) AS cnt, MAX(results_count) AS mr
            FROM analytics_searches
            WHERE LENGTH(TRIM(IFNULL(query,''))) >= 3
            GROUP BY LOWER(TRIM(query))
            HAVING mr > 0
            ORDER BY cnt DESC LIMIT 12");
        if ($res) {
            while ($r = mysqli_fetch_assoc($res)) {
                $q = ucwords(strtolower(trim((string)$r['q'])));
                if (strlen($q) >= 3 && !in_array($q, $list, true)) {
                    $list[] = $q;
                }
            }
        }
        foreach ($defaults as $d) {
            if (count($list) >= $limit) break;
            if (!in_array($d, $list, true)) $list[] = $d;
        }
        return array_slice($list, 0, $limit);
    }

    private function logSearch(string $queryRaw, string $queryNorm, int $resultsCount, string $source, array $intent): void
    {
        if (!$this->db || strlen($queryNorm) < 2) return;
        $qRawEsc = mysqli_real_escape_string($this->db, substr($queryRaw, 0, 250));
        $qNormEsc = mysqli_real_escape_string($this->db, substr($queryNorm, 0, 250));
        $srcEsc = mysqli_real_escape_string($this->db, $source);
        $iEsc = mysqli_real_escape_string($this->db, json_encode([
            'type' => $intent['inferred_type'] ?? '',
            'mode' => $intent['mode'] ?? '',
            'color' => $intent['color'] ?? '',
            'occasion' => $intent['occasion'] ?? '',
            'max_price' => $intent['max_price'] ?? null,
        ], JSON_UNESCAPED_UNICODE));

        @mysqli_query($this->db, "INSERT INTO search_engine_logs (query_raw, query_normalized, results_count, source, intent_json)
            VALUES ('$qRawEsc', '$qNormEsc', $resultsCount, '$srcEsc', '$iEsc')");
    }

    public function trackClick(string $query, int $productId, string $sku = ''): bool
    {
        if (!$this->db || trim($query) === '' || $productId <= 0) return false;
        $qNormEsc = mysqli_real_escape_string($this->db, self::toLower(trim($query)));
        $sEsc = mysqli_real_escape_string($this->db, trim($sku));
        return (bool)@mysqli_query($this->db, "INSERT INTO search_engine_logs (query_raw, query_normalized, results_count, source, clicked_product_id, clicked_sku)
            VALUES ('$qNormEsc', '$qNormEsc', 1, 'click', $productId, '$sEsc')");
    }

    /**
     * Execute full hybrid search.
     */
    public function search(array $params = []): array
    {
        $t0 = microtime(true);
        $rawQuery = trim((string)($params['q'] ?? $params['search'] ?? ''));
        $searchMode = strtolower(trim((string)($params['mode'] ?? 'results'))); // 'suggest' | 'results'
        $limit = max(1, min(60, (int)($params['limit'] ?? ($searchMode === 'suggest' ? 8 : 20))));
        $page = max(1, (int)($params['page'] ?? 1));
        $sort = trim((string)($params['sort'] ?? 'relevance'));
        $allowAi = isset($params['ai']) ? (bool)$params['ai'] : ($searchMode !== 'suggest');

        $explicitFilters = [
            'category'  => trim((string)($params['category'] ?? '')),
            'type'      => trim((string)($params['type'] ?? '')),
            'mode'      => strtolower(trim((string)($params['filter_mode'] ?? $params['rent_buy'] ?? ''))),
            'occasion'  => strtolower(trim((string)($params['occasion'] ?? ''))),
            'color'     => trim((string)($params['color'] ?? $params['colors'] ?? '')),
            'size'      => strtolower(trim((string)($params['size'] ?? ''))),
            'min_price' => isset($params['min_price']) && $params['min_price'] !== '' ? (float)$params['min_price'] : null,
            'max_price' => isset($params['max_price']) && $params['max_price'] !== '' ? (float)$params['max_price'] : null,
        ];

        $popularSearches = $this->getPopularSearches(10);
        if ($rawQuery === '' && $explicitFilters['category'] === '' && $explicitFilters['color'] === '' && $explicitFilters['occasion'] === '' && $explicitFilters['mode'] === '') {
            return [
                'products' => [],
                'pagination' => ['total' => 0, 'page' => 1, 'limit' => $limit, 'total_pages' => 0],
                'meta' => [
                    'engine'             => 'ss-hybrid-v1',
                    'source'             => 'empty',
                    'popular_searches'   => $popularSearches,
                    'matched_categories' => [],
                    'filter_chips'       => [],
                    'did_you_mean'       => '',
                    'helper_note'        => '',
                    'latency_ms'         => (int)round((microtime(true) - $t0) * 1000),
                ],
            ];
        }

        $snapshot = $this->productModel->getCatalogSnapshotPublic(false);
        $items = $snapshot['items'] ?? [];
        $synonymsMap = $this->loadSynonyms();
        $intent = $this->parseQueryIntent($rawQuery, $synonymsMap);

        // Stage 2: Fast deterministic + synonym + typo scoring
        $stage2 = $this->scoreCatalog($items, $intent, $explicitFilters, $snapshot ?? []);
        $matched = $stage2['items'];
        $source = $stage2['used_synonym_or_fuzzy'] ? 'synonym' : 'local';

        // Stage 3: Gemini Intent Rescue (always check DB cache, call live Gemini when allowed on <3 hits or conversational queries)
        $geminiIntent = null;
        $helperNote = '';
        $wordCount = count(preg_split('/\s+/u', trim($intent['normalized']), -1, PREG_SPLIT_NO_EMPTY));
        $residualWordCount = count($intent['tokens'] ?? []);
        $looksConversational = $residualWordCount >= 4 || (bool)preg_match('/\b(with|matching|saree|sister|lightweight|outfit|dulhan|shadi|shaadi|wear|bride|ka|ke|ki)\b/i', $rawQuery);
        $shouldTryGemini = ($rawQuery !== '') && (count($matched) < 3 || ($looksConversational && count($matched) < 12));

        if ($shouldTryGemini) {
            $geminiIntent = $this->resolveWithGemini($rawQuery, $allowAi);
            if (is_array($geminiIntent)) {
                $aiIntent = $intent;
                if (!empty($geminiIntent['type'])) $aiIntent['inferred_type'] = $geminiIntent['type'];
                if (!empty($geminiIntent['mode'])) $aiIntent['mode'] = $geminiIntent['mode'];
                if (!empty($geminiIntent['occasion'])) $aiIntent['occasion'] = $geminiIntent['occasion'];
                if (!empty($geminiIntent['color'])) $aiIntent['color'] = $geminiIntent['color'];
                if (!empty($geminiIntent['max_price']) && $aiIntent['max_price'] === null) $aiIntent['max_price'] = (float)$geminiIntent['max_price'];
                if (!empty($geminiIntent['min_price']) && $aiIntent['min_price'] === null) $aiIntent['min_price'] = (float)$geminiIntent['min_price'];
                $aiKeywords = array_values(array_filter(array_map(
                    static fn($s) => self::toLower(trim((string)$s)),
                    (array)($geminiIntent['expanded_keywords'] ?? [])
                )));
                $aiIntent['expanded_terms'] = array_values(array_unique(array_merge($intent['expanded_terms'], $aiKeywords)));
                if (count($matched) < 3 && !empty($aiKeywords)) {
                    // Broaden residual phrase match to any Gemini keyword when lexical hits were scarce
                    $aiIntent['tokens'] = [$aiKeywords[0]];
                    $aiIntent['residual'] = $aiKeywords[0];
                }

                $aiRun = $this->scoreCatalog($items, $aiIntent, $explicitFilters, $snapshot ?? []);
                if (!empty($aiRun['items']) && (count($matched) < 3 || count($aiRun['items']) > count($matched))) {
                    $matched = $aiRun['items'];
                    $intent = $aiIntent;
                    $source = !empty($geminiIntent['_cached']) ? 'gemini_cache' : 'gemini';
                    $helperNote = trim((string)($geminiIntent['helper_note'] ?? ''));
                }
            }
        }

        // Stage 4: Sequential zero-result graceful relaxation (drop price first, then color if still empty)
        if (empty($matched) && $rawQuery !== '') {
            $relaxedIntent = $intent;
            $relaxedParts = [];
            if ($relaxedIntent['max_price'] !== null || $relaxedIntent['min_price'] !== null) {
                if ($relaxedIntent['max_price'] !== null) {
                    $relaxedParts[] = 'price limit ₹' . number_format((int)$relaxedIntent['max_price']);
                } else {
                    $relaxedParts[] = 'minimum price filter';
                }
                $relaxedIntent['max_price'] = null;
                $relaxedIntent['min_price'] = null;
                $relaxedRun = $this->scoreCatalog($items, $relaxedIntent, $explicitFilters, $snapshot ?? []);
                if (!empty($relaxedRun['items'])) {
                    $matched = $relaxedRun['items'];
                    $source = 'relaxed';
                    $helperNote = 'No exact matches found — relaxed ' . implode(' & ', $relaxedParts) . ' to show closest styles.';
                }
            }
            if (empty($matched) && $relaxedIntent['color'] !== '') {
                $relaxedParts[] = $relaxedIntent['color'] . ' filter';
                $relaxedIntent['color'] = '';
                $relaxedRun = $this->scoreCatalog($items, $relaxedIntent, $explicitFilters, $snapshot ?? []);
                if (!empty($relaxedRun['items'])) {
                    $matched = $relaxedRun['items'];
                    $source = 'relaxed';
                    $helperNote = 'No exact matches found — relaxed ' . implode(' & ', $relaxedParts) . ' to show closest styles.';
                }
            }
        }

        // Sort results
        $sortPriceField = (($explicitFilters['mode'] ?: $intent['mode']) === 'buy') ? 'sale_price' : 'rent_price';
        if ($sort === 'sku_asc') {
            usort($matched, fn($a, $b) => ($a['_meta']['sku_num'] ?? 0) <=> ($b['_meta']['sku_num'] ?? 0));
        } elseif ($sort === 'price_low' || $sort === 'price_asc') {
            usort($matched, fn($a, $b) => ($a['details'][$sortPriceField] ?? 0) <=> ($b['details'][$sortPriceField] ?? 0));
        } elseif ($sort === 'price_high' || $sort === 'price_desc') {
            usort($matched, fn($a, $b) => ($b['details'][$sortPriceField] ?? 0) <=> ($a['details'][$sortPriceField] ?? 0));
        } elseif ($sort === 'name_asc') {
            usort($matched, fn($a, $b) => strcasecmp((string)$a['name'], (string)$b['name']));
        } elseif ($sort === 'name_desc') {
            usort($matched, fn($a, $b) => strcasecmp((string)$b['name'], (string)$a['name']));
        } else {
            // Relevance + merchandising priority (used by default on search!)
            usort($matched, function ($a, $b) {
                $sc = ($b['_meta']['_search_score'] ?? 0) <=> ($a['_meta']['_search_score'] ?? 0);
                if ($sc !== 0) return $sc;
                return ($b['_meta']['sku_num'] ?? 0) <=> ($a['_meta']['sku_num'] ?? 0);
            });
        }

        $total = count($matched);
        $offset = ($page - 1) * $limit;
        $slice = array_slice($matched, $offset, $limit);
        foreach ($slice as &$it) {
            unset($it['_meta']);
        }

        // Log full results queries cleanly
        if ($searchMode === 'results' && $page === 1 && $rawQuery !== '') {
            $this->logSearch($rawQuery, $intent['normalized'], $total, $source, $intent);
        }

        // Build readable filter chips for frontend UI
        $chips = [];
        if ($intent['inferred_type'] !== '') $chips[] = ['key' => 'type', 'label' => $intent['inferred_type'] === 'garments' ? 'Bridal Wear' : 'Jewellery', 'value' => $intent['inferred_type']];
        if ($intent['mode'] !== '') $chips[] = ['key' => 'mode', 'label' => $intent['mode'] === 'rent' ? 'Rent Only' : 'Buy Only', 'value' => $intent['mode']];
        if ($intent['occasion'] !== '') $chips[] = ['key' => 'occasion', 'label' => ucfirst($intent['occasion']), 'value' => $intent['occasion']];
        if ($intent['color'] !== '') $chips[] = ['key' => 'color', 'label' => 'Color: ' . ucwords($intent['color']), 'value' => $intent['color']];
        if ($intent['max_price'] !== null) $chips[] = ['key' => 'max_price', 'label' => 'Under ₹' . number_format((int)$intent['max_price']), 'value' => (int)$intent['max_price']];
        if ($intent['min_price'] !== null) $chips[] = ['key' => 'min_price', 'label' => 'Above ₹' . number_format((int)$intent['min_price']), 'value' => (int)$intent['min_price']];

        return [
            'products' => $slice,
            'pagination' => [
                'total'       => $total,
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => $limit > 0 ? (int)ceil($total / $limit) : 1,
            ],
            'meta' => [
                'engine'             => 'ss-hybrid-v1',
                'source'             => $source,
                'did_you_mean'       => $intent['did_you_mean'],
                'detected_intent'    => [
                    'type'      => $intent['inferred_type'],
                    'mode'      => $intent['mode'],
                    'occasion'  => $intent['occasion'],
                    'color'     => $intent['color'],
                    'min_price' => $intent['min_price'],
                    'max_price' => $intent['max_price'],
                ],
                'filter_chips'       => $chips,
                'helper_note'        => $helperNote,
                'matched_categories' => $this->findMatchingCategories($intent, $geminiIntent),
                'popular_searches'   => $popularSearches,
                'gemini_configured'  => $this->getGeminiApiKey() !== '',
                'latency_ms'         => (int)round((microtime(true) - $t0) * 1000),
            ],
        ];
    }
}
