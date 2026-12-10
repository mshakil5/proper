<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionItem;
use App\Models\ProductVariant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class CatalogImportService
{
    /**
     * Existing category names that were renamed in the EPOS.
     * Keys and values are normalised names.
     */
    private const CATEGORY_ALIASES = [
        // Catalog name => existing database name (both normalised).
        'smash beef burgers' => 'smash burgers',
        'buttermilk chicken burger' => 'chicken burgers',
        'treats for your furry friends' => 'treats for furry friends',
        'rice bowls' => 'rice bowl',
        'vegan' => 'vegan selections',
        'kebab' => 'kebabs',
    ];

    /**
     * Option names in the catalog that point at an existing product with a
     * different title. Keys and values are normalised names.
     */
    private const OPTION_ALIASES = [
        'bbq' => 'bbq sauce',
        'house spicial peri sauce' => 'house special peri sauce',
        'garlic chilli cheeseburger' => 'green chilli cheeseburger',
        'chilli sauce' => 'hot chilli sauce',
        'sweet chilli' => 'sweet chilli sauce',
        'vanilla' => 'milkshakes vanila',
        'vanilla milkshake' => 'milkshakes vanila',
        'vanilla milkshakes' => 'milkshakes vanila',
        'chocolate' => 'milkshakes chocolate',
        'chocolate milkshake' => 'milkshakes chocolate',
        'chocolate milkshakes' => 'milkshakes chocolate',
        'ferrero rocher' => 'milkshakes ferrero rocher',
        'ferrero rocher milkshake' => 'milkshakes ferrero rocher',
        'ferrero rocher milkshakes' => 'milkshakes ferrero rocher',
        'lotus biscoff' => 'milkshakes lotus biscoff',
        'lotus biscoff milkshake' => 'milkshakes lotus biscoff',
        'lotus biscoff milkshakes' => 'milkshakes lotus biscoff',
        'berry blast' => 'milkshakes berry blast',
        'berry blast milkshake' => 'milkshakes berry blast',
        'berry blast milkshakes' => 'milkshakes berry blast',
    ];

    private array $options = [];

    private array $report = [];

    private array $listMap = [];

    /** @var array<string, Product[]> */
    private array $productsBySku = [];

    /** @var array<string, Product[]> */
    private array $productsByNorm = [];

    /** @var array<string, Product> */
    private array $newSourceProducts = [];

    public function run(string $path, array $options = [], bool $dryRun = true): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('The uploaded catalog file could not be found.');
        }

        $json = json_decode((string) file_get_contents($path), true);

        if (!is_array($json)) {
            throw new RuntimeException('The uploaded file is not valid JSON.');
        }

        $data = $json['data'] ?? $json;

        if (!isset($data['products'], $data['categories'], $data['option_lists'])
            || !is_array($data['products'])
            || !is_array($data['categories'])
            || !is_array($data['option_lists'])) {
            throw new RuntimeException('This JSON does not look like a HubRise catalog export.');
        }

        if (!DB::getSchemaBuilder()->hasTable('product_variants')) {
            throw new RuntimeException('The catalog variant tables are missing. Run php artisan migrate before importing.');
        }

        $this->options = array_merge([
            'activate_products' => true,
            'disable_missing' => true,
            'sync_options' => true,
            'deactivate_options' => true,
            'update_prices' => true,
            'update_skus' => true,
            'update_categories' => true,
        ], $options);

        $this->report = [
            'dry_run' => $dryRun,
            'generated_at' => now()->toDateTimeString(),
            'file' => basename($path),
            'categories' => [
                'matched' => 0,
                'renamed' => 0,
                'created' => 0,
                'disabled' => 0,
                'items' => [],
            ],
            'products' => [
                'matched' => 0,
                'added' => 0,
                'disabled' => 0,
                'ambiguous' => 0,
                'price_changes' => 0,
                'sku_changes' => 0,
                'matched_items' => [],
                'added_items' => [],
                'disabled_items' => [],
                'ambiguous_items' => [],
            ],
            'options' => [
                'groups_matched' => 0,
                'groups_created' => 0,
                'groups_deactivated' => 0,
                'items_matched' => 0,
                'items_created' => 0,
                'items_updated' => 0,
                'items_deactivated' => 0,
                'source_products_created' => [],
                'new_groups' => [],
            ],
            'warnings' => [],
        ];

        $this->listMap = [];
        foreach ($data['option_lists'] as $list) {
            $this->listMap[(string) ($list['ref'] ?? '')] = $list;
        }

        DB::beginTransaction();

        try {
            $this->execute($data);

            if ($dryRun) {
                DB::rollBack();
            } else {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $this->report;
    }

    private function execute(array $data): void
    {
        $categories = $this->importCategories($data['categories'], $data['products']);

        $this->reloadProductMaps();

        $matched = $this->importProducts($data['products'], $categories);

        if ($this->options['sync_options']) {
            $this->reloadProductMaps();

            foreach ($data['products'] as $index => $catalogProduct) {
                if (!isset($matched[$index])) {
                    continue;
                }

                $this->syncProductOptions($catalogProduct, $matched[$index]);
            }
        }
    }

    /**
     * @return array<string, Category>
     */
    private function importCategories(array $catalogCategories, array $catalogProducts): array
    {
        $hasProducts = [];
        foreach ($catalogProducts as $product) {
            $hasProducts[(string) ($product['category_ref'] ?? '')] = true;
        }

        $existing = Category::orderBy('id')->get();
        $byRef = [];
        $byNorm = [];

        foreach ($existing as $category) {
            if ($category->hubrise_ref !== null && $category->hubrise_ref !== '') {
                $byRef[(string) $category->hubrise_ref] = $category;
            }

            $byNorm[$this->norm($category->name)][] = $category;
        }

        $map = [];
        $used = [];
        $sort = (int) Category::max('sl');

        foreach ($catalogCategories as $catalogCategory) {
            $ref = (string) ($catalogCategory['ref'] ?? '');
            $name = $this->displayName($catalogCategory['name'] ?? '');

            if ($name === '' || $ref === '') {
                continue;
            }

            $norm = $this->norm($name);
            $alias = self::CATEGORY_ALIASES[$norm] ?? null;

            $match = $byRef[$ref] ?? null;

            if (!$match && isset($byNorm[$norm]) && count($byNorm[$norm]) === 1) {
                $match = $byNorm[$norm][0];
            }

            if (!$match && $alias && isset($byNorm[$alias]) && count($byNorm[$alias]) === 1) {
                $match = $byNorm[$alias][0];
            }

            if ($match && isset($used[$match->id])) {
                $match = null;
            }

            $active = isset($hasProducts[$ref]);

            if ($match) {
                $oldName = $match->name;
                $match->hubrise_ref = $ref;

                if ($this->options['update_categories']) {
                    $match->name = $name;
                }

                $match->status = $active;
                $match->show_in_menu = $active ? 1 : 0;
                $match->save();

                $used[$match->id] = true;
                $map[$ref] = $match;

                if ($this->norm($oldName) !== $this->norm($match->name)) {
                    $this->report['categories']['renamed']++;
                    $action = 'renamed';
                } else {
                    $this->report['categories']['matched']++;
                    $action = 'matched';
                }

                $this->report['categories']['items'][] = [
                    'action' => $action,
                    'ref' => $ref,
                    'name' => $match->name,
                    'old_name' => $oldName,
                    'active' => (bool) $active,
                ];

                continue;
            }

            $sort++;

            $category = Category::create([
                'hubrise_ref' => $ref,
                'name' => $name,
                'sl' => $sort,
                'status' => $active ? 1 : 0,
                'show_in_menu' => $active ? 1 : 0,
                'description' => $catalogCategory['description'] ?? null,
            ]);

            $used[$category->id] = true;
            $map[$ref] = $category;

            $this->report['categories']['created']++;
            $this->report['categories']['items'][] = [
                'action' => 'created',
                'ref' => $ref,
                'name' => $category->name,
                'old_name' => null,
                'active' => (bool) $active,
            ];
        }

        foreach ($existing as $category) {
            if (isset($used[$category->id])) {
                continue;
            }

            if ((int) $category->status !== 1 && (int) $category->show_in_menu !== 1) {
                continue;
            }

            $category->status = 0;
            $category->show_in_menu = 0;
            $category->save();

            $this->report['categories']['disabled']++;
            $this->report['categories']['items'][] = [
                'action' => 'disabled',
                'ref' => $category->hubrise_ref,
                'name' => $category->name,
                'old_name' => null,
                'active' => false,
            ];
        }

        return $map;
    }

    /**
     * @param  array<string, Category>  $categories
     * @return array<int, Product> catalog index => product
     */
    private function importProducts(array $catalogProducts, array $categories): array
    {
        $existing = Product::whereNull('deleted_at')->orderBy('id')->get();

        $this->productsBySku = [];
        $this->productsByNorm = [];

        foreach ($existing as $product) {
            $this->indexProduct($product);
        }

        $matches = [];
        $ambiguous = [];
        $ambiguousDbIds = [];
        $usedDbIds = [];

        // 1. Exact SKU. A SKU is only trusted when the names are reasonably
        // similar, otherwise a reused SKU would match the wrong product.
        foreach ($catalogProducts as $index => $catalogProduct) {
            $candidates = [];

            foreach ($catalogProduct['skus'] ?? [] as $sku) {
                $ref = trim((string) ($sku['ref'] ?? ''));

                if ($ref === '') {
                    continue;
                }

                foreach ($this->productsBySku[$ref] ?? [] as $product) {
                    if (!isset($usedDbIds[$product->id])) {
                        $candidates[$product->id] = $product;
                    }
                }
            }

            if (empty($candidates)) {
                continue;
            }

            if (count($candidates) > 1) {
                $exact = [];
                foreach ($candidates as $product) {
                    if ($this->norm($product->title) === $this->norm($catalogProduct['name'] ?? '')) {
                        $exact[] = $product;
                    }
                }

                if (count($exact) === 1) {
                    $matches[$index] = $exact[0];
                    $usedDbIds[$exact[0]->id] = true;
                } elseif ($merged = $this->mergeDuplicateSkuRows($catalogProduct, array_values($candidates))) {
                    $matches[$index] = $merged;
                    $usedDbIds[$merged->id] = true;
                } else {
                    $ambiguous[$index] = array_values($candidates);
                    foreach ($candidates as $product) {
                        $ambiguousDbIds[$product->id] = true;
                    }
                }

                continue;
            }

            /** @var Product $product */
            $product = reset($candidates);
            $similarity = $this->similarity($product->title, $catalogProduct['name'] ?? '');

            if ($similarity >= 40) {
                $matches[$index] = $product;
                $usedDbIds[$product->id] = true;
            } else {
                $this->report['warnings'][] = "SKU {$product->sku_ref} is used by '{$product->title}', but the catalog item is '{$catalogProduct['name']}'. It was not matched automatically.";
            }
        }

        // 2. Exact normalised product name.
        foreach ($catalogProducts as $index => $catalogProduct) {
            if (isset($matches[$index]) || isset($ambiguous[$index])) {
                continue;
            }

            $norm = $this->norm($catalogProduct['name'] ?? '');
            $candidates = [];

            foreach ($this->productsByNorm[$norm] ?? [] as $product) {
                if (!isset($usedDbIds[$product->id])) {
                    $candidates[$product->id] = $product;
                }
            }

            if (count($candidates) === 1) {
                /** @var Product $product */
                $product = reset($candidates);
                $matches[$index] = $product;
                $usedDbIds[$product->id] = true;
            } elseif (count($candidates) > 1) {
                $ambiguous[$index] = array_values($candidates);
                foreach ($candidates as $product) {
                    $ambiguousDbIds[$product->id] = true;
                }
            }
        }

        // 3. Variant SKU (e.g. 578s6255) against the same base SKU (578).
        foreach ($catalogProducts as $index => $catalogProduct) {
            if (isset($matches[$index]) || isset($ambiguous[$index])) {
                continue;
            }

            $baseRefs = [];
            foreach ($catalogProduct['skus'] ?? [] as $sku) {
                $ref = trim((string) ($sku['ref'] ?? ''));

                if (preg_match('/^(\d+)s\d+$/', $ref, $m)) {
                    $baseRefs[$m[1]] = true;
                }
            }

            if (empty($baseRefs)) {
                continue;
            }

            $candidates = [];
            foreach (array_keys($baseRefs) as $baseRef) {
                foreach ($this->productsBySku[$baseRef] ?? [] as $product) {
                    if (!isset($usedDbIds[$product->id])) {
                        $candidates[$product->id] = $product;
                    }
                }
            }

            if (empty($candidates)) {
                continue;
            }

            if (count($candidates) === 1) {
                /** @var Product $product */
                $product = reset($candidates);
                $similarity = $this->similarity($product->title, $catalogProduct['name'] ?? '');

                if ($similarity >= 70) {
                    $matches[$index] = $product;
                    $usedDbIds[$product->id] = true;
                }

                continue;
            }

            $scored = [];
            foreach ($candidates as $product) {
                $scored[$product->id] = $this->similarity($product->title, $catalogProduct['name'] ?? '');
            }

            arsort($scored);
            $topIds = array_keys($scored, reset($scored), true);

            if (count($topIds) === 1 && reset($scored) >= 70) {
                /** @var Product $product */
                $product = $candidates[$topIds[0]];
                $matches[$index] = $product;
                $usedDbIds[$product->id] = true;
            } else {
                $ambiguous[$index] = array_values($candidates);
                foreach ($candidates as $product) {
                    $ambiguousDbIds[$product->id] = true;
                }
            }
        }

        $matched = [];

        foreach ($catalogProducts as $index => $catalogProduct) {
            $name = $this->displayName($catalogProduct['name'] ?? '');
            $skus = $catalogProduct['skus'] ?? [];

            if (empty($skus)) {
                $this->report['warnings'][] = "Catalog product '{$name}' has no SKU and was skipped.";
                continue;
            }

            if (isset($ambiguous[$index])) {
                $this->report['products']['ambiguous']++;
                $this->report['products']['ambiguous_items'][] = [
                    'title' => $name,
                    'candidates' => array_map(fn (Product $p) => [
                        'id' => $p->id,
                        'title' => $p->title,
                        'sku_ref' => $p->sku_ref,
                    ], $ambiguous[$index]),
                ];
                continue;
            }

            $category = $categories[(string) ($catalogProduct['category_ref'] ?? '')] ?? null;
            $variant = $this->resolveCatalogVariant($catalogProduct);

            if (isset($matches[$index])) {
                $product = $matches[$index];
                $oldPrice = (float) $product->price;
                $oldSku = (string) $product->sku_ref;

                if ($this->options['update_categories'] && $category) {
                    $product->category_id = $category->id;
                }

                $product->title = $name;
                $product->short_description = $product->short_description ?: $this->description($catalogProduct);
                $product->hubrise_variants = $variant['variants'];
                $product->catalog_synced_at = Carbon::now();

                if ($this->options['update_prices']) {
                    $product->price = $variant['price'];
                }

                if ($this->options['update_skus']) {
                    $product->sku_ref = $variant['base_sku'];
                }

                if ($this->options['activate_products']) {
                    $product->status = 1;
                    $product->show_in_menu = 1;
                }

                $product->save();

                $this->syncProductVariants($catalogProduct, $product);

                $this->report['products']['matched']++;
                $this->report['products']['matched_items'][] = [
                    'id' => $product->id,
                    'title' => $product->title,
                    'category' => $category->name ?? ($product->category->name ?? '-'),
                    'old_price' => $oldPrice,
                    'new_price' => (float) $product->price,
                    'old_sku' => $oldSku,
                    'new_sku' => (string) $product->sku_ref,
                    'status' => (int) $product->status,
                ];

                if ($this->options['update_prices'] && abs($oldPrice - (float) $product->price) >= 0.001) {
                    $this->report['products']['price_changes']++;
                }

                if ($this->options['update_skus'] && $oldSku !== (string) $product->sku_ref) {
                    $this->report['products']['sku_changes']++;
                }

                $matched[$index] = $product;

                continue;
            }

            $product = $this->createCatalogProduct($catalogProduct, $name, $variant, $category);

            $this->syncProductVariants($catalogProduct, $product);

            $this->report['products']['added']++;
            $this->report['products']['added_items'][] = [
                'id' => $product->id,
                'title' => $product->title,
                'category' => $category->name ?? '-',
                'price' => (float) $product->price,
                'sku_ref' => $product->sku_ref,
                'status' => (int) $product->status,
                'image' => $product->image,
            ];

            $matched[$index] = $product;
            $this->indexProduct($product);
        }

        if ($this->options['disable_missing']) {
            foreach ($existing as $product) {
                if (isset($usedDbIds[$product->id]) || isset($ambiguousDbIds[$product->id])) {
                    continue;
                }

                if ((int) $product->status !== 1) {
                    continue;
                }

                // Full-catalog sync: the uploaded catalog is the source of
                // truth for what is visible on the website, so ANY active
                // product that is not in it is switched off — including rows
                // staff created by hand in admin (source = manual, before
                // this importer existed). Skipping manual rows here left
                // removed dishes on the live menu forever, because nothing
                // ever matched or deactivated them. Nothing is deleted:
                // status/show_in_menu are cleared, the row (and its images,
                // history and any ProductOptionItem pointing at it) is kept,
                // so an option item that reuses this product keeps working
                // and re-importing a catalog containing it reactivates it.
                // Hidden rows (status = 0, e.g. source products used only
                // inside options) are untouched by the check above.
                $product->status = 0;
                $product->show_in_menu = 0;
                $product->save();

                $this->report['products']['disabled']++;
                $this->report['products']['disabled_items'][] = [
                    'id' => $product->id,
                    'title' => $product->title,
                    'category' => $product->category->name ?? '-',
                    'source' => $product->source ?? 'manual',
                    'sku_ref' => $product->sku_ref,
                ];
            }
        }

        if (empty($catalogProducts)) {
            $this->report['warnings'][] = 'The catalog contains no products.';
        }

        $catalogHasImages = false;
        foreach ($catalogProducts as $catalogProduct) {
            if (!empty($catalogProduct['image_ids'])) {
                $catalogHasImages = true;
                break;
            }
        }

        if (!$catalogHasImages) {
            $this->report['warnings'][] = 'This catalog contains no product images. Newly created products will use the placeholder image.';
        }

        return $matched;
    }

    /**
     * Merge duplicate rows that share one catalog SKU because they were
     * split by size (e.g. "BBQ Wings (6 Wings)" / "BBQ Wings (12 Wings)"
     * against the single EPOS product "BBQ Wings"). The size becomes an
     * option list on the canonical row; the other rows are archived
     * (status 0, never deleted). Returns the canonical product, or null
     * when the candidates are not this safe duplicate pattern.
     */
    private function mergeDuplicateSkuRows(array $catalogProduct, array $candidates): ?Product
    {
        $skus = array_values($catalogProduct['skus'] ?? []);

        if (count($skus) !== 1 || count($candidates) < 2) {
            return null;
        }

        $ref = trim((string) ($skus[0]['ref'] ?? ''));
        $catalogNorm = $this->norm($catalogProduct['name'] ?? '');

        if ($ref === '' || $catalogNorm === '') {
            return null;
        }

        foreach ($candidates as $candidate) {
            if (trim((string) $candidate->sku_ref) !== $ref) {
                return null;
            }

            if (!str_contains($this->norm($candidate->title), $catalogNorm)) {
                return null;
            }
        }

        usort($candidates, fn (Product $a, Product $b) => $a->id <=> $b->id);

        $canonical = null;
        foreach ($candidates as $candidate) {
            if (preg_match('/\b6\b/', $candidate->title)) {
                $canonical = $candidate;
                break;
            }
        }
        $canonical ??= $candidates[0];

        $name = $this->displayName($catalogProduct['name'] ?? '');

        foreach ($candidates as $row) {
            if ($row->id === $canonical->id) {
                continue;
            }

            $row->status = 0;
            $row->show_in_menu = 0;
            $row->sku_ref = null;
            $row->hubrise_variants = null;
            $row->archived_at = Carbon::now();
            $row->title = Str::limit($row->title.' (old)', 250, '');
            $row->save();
        }

        if ($name !== '') {
            $canonical->title = $name;
        }

        $desiredSlug = Str::slug($canonical->title);

        if ($desiredSlug !== '' && $desiredSlug !== $canonical->slug
            && !Product::where('slug', $desiredSlug)->where('id', '!=', $canonical->id)->exists()) {
            $canonical->slug = $desiredSlug;
        }

        $canonical->status = 1;
        $canonical->show_in_menu = 1;
        $canonical->archived_at = null;
        $canonical->save();

        $this->report['warnings'][] = "Merged duplicate rows for SKU {$ref} into '{$canonical->title}' (other rows archived, not deleted).";

        return $canonical;
    }

    /**
     * @return array{base_sku:?string, price:float, variants:array}
     */
    private function resolveCatalogVariant(array $catalogProduct): array
    {
        $skus = array_values($catalogProduct['skus'] ?? []);
        $variants = [];

        foreach ($skus as $sku) {
            $variants[] = [
                'ref' => (string) ($sku['ref'] ?? ''),
                'name' => $this->displayName($sku['name'] ?? ''),
                'price' => $this->price($sku['price'] ?? 0),
            ];
        }

        $base = $skus[0];
        $meal = null;

        if (count($skus) >= 2) {
            $onItsOwn = null;
            $mealDeal = null;

            foreach ($skus as $sku) {
                $skuName = $this->norm($sku['name'] ?? '');

                if ($skuName === 'on its own') {
                    $onItsOwn = $sku;
                }

                if ($skuName === 'meal deal') {
                    $mealDeal = $sku;
                }
            }

            if ($onItsOwn && $mealDeal) {
                $base = $onItsOwn;
                $meal = $mealDeal;
            }
        }

        $basePrice = $this->price($base['price'] ?? 0);
        $mealPrice = $meal ? $this->price($meal['price'] ?? 0) : 0.0;
        $delta = round($mealPrice - $basePrice, 2);

        if ($meal && $delta > 0) {
            return [
                'base_sku' => (string) ($base['ref'] ?? ''),
                'price' => $basePrice,
                'variants' => $variants,
            ];
        }

        if (count($skus) > 2) {
            $this->report['warnings'][] = "'{$this->displayName($catalogProduct['name'] ?? '')}' has " . count($skus) . ' SKUs. The first SKU is used as the base; the others are stored for reference.';
        }

        return [
            'base_sku' => (string) ($base['ref'] ?? ''),
            'price' => $basePrice,
            'variants' => $variants,
        ];
    }

    /**
     * Create/update one product_variants row per catalog SKU and keep the
     * product sku_ref / price columns pointing at the default variant
     * (used for menu cards/feeds).
     */
    private function syncProductVariants(array $catalogProduct, Product $product): void
    {
        $skus = array_values($catalogProduct['skus'] ?? []);
        $seen = [];
        $mealVariantId = null;
        $defaultVariantId = null;

        foreach ($skus as $position => $sku) {
            $ref = trim((string) ($sku['ref'] ?? ''));

            if ($ref === '') {
                continue;
            }

            $seen[] = $ref;
            $skuName = $this->displayName($sku['name'] ?? '');
            $isMeal = str_contains($this->norm($skuName), 'meal deal');
            $isDefault = !$isMeal && ($position === 0 || $this->norm($skuName) === 'on its own');

            $variant = ProductVariant::updateOrCreate(
                ['sku_ref' => $ref],
                [
                    'product_id' => $product->id,
                    'price' => $this->price($sku['price'] ?? 0),
                    'is_active' => 1,
                    'is_default' => $isDefault,
                    'attribute_type' => count($skus) > 1 ? ($isMeal ? 'meal_deal' : 'other') : null,
                    'attribute_name' => $skuName !== '' ? $skuName : null,
                    'sort_order' => $position,
                ]
            );

            if ($isMeal) {
                $mealVariantId = $variant->id;
            }

            if ($isDefault) {
                $defaultVariantId = $variant->id;
            }
        }

        ProductVariant::where('product_id', $product->id)
            ->whereNotIn('sku_ref', $seen)
            ->where('is_active', 1)
            ->update(['is_active' => 0]);

        $default = $defaultVariantId
            ? ProductVariant::find($defaultVariantId)
            : ProductVariant::where('product_id', $product->id)->orderBy('sort_order')->first();
        $meal = $mealVariantId ? ProductVariant::find($mealVariantId) : null;

        if ($default) {
            $product->sku_ref = $default->sku_ref;
            $product->price = $default->price;
        }

        $product->source = 'hubrise';
        $product->normalized_title = $this->norm($product->title);
        $product->save();
    }
    private function createCatalogProduct(array $catalogProduct, string $name, array $variant, ?Category $category): Product
    {
        return Product::create([
            'title' => $name,
            'slug' => $this->uniqueSlug($name),
            'category_id' => $category?->id,
            'price' => $variant['price'],
            'sku_ref' => $variant['base_sku'],
            'hubrise_variants' => $variant['variants'],
            'catalog_synced_at' => Carbon::now(),
            'short_description' => $this->description($catalogProduct),
            'long_description' => null,
            'image' => '/placeholder.webp',
            'status' => $this->options['activate_products'] ? 1 : 0,
            'show_in_menu' => 1,
            'stock_status' => 'in_stock',
            'created_by' => 'catalog-import',
            'source' => 'hubrise',
        ]);
    }

    private function syncProductOptions(array $catalogProduct, Product $product): void
    {
        $listRefs = [];
        foreach ($catalogProduct['skus'] ?? [] as $sku) {
            foreach ($sku['option_list_refs'] ?? [] as $ref) {
                $listRefs[(string) $ref] = true;
            }
        }

        $groups = [];

        foreach (array_keys($listRefs) as $ref) {
            $list = $this->listMap[$ref] ?? null;

            if (!$list) {
                continue;
            }

            $groupName = $this->displayName($list['name'] ?? '');

            if ($groupName === '') {
                continue;
            }

            $groupNorm = $this->norm($groupName);

            if (!isset($groups[$groupNorm])) {
                $groups[$groupNorm] = [
                    'name' => $groupName,
                    'ref' => $ref,
                    'refs' => [],
                    'min' => (int) ($list['min_selections'] ?? 0),
                    // null max_selections means unlimited in HubRise; keep 0
                    // instead of defaulting to 1.
                    'max' => array_key_exists('max_selections', $list) && $list['max_selections'] !== null
                        ? (int) $list['max_selections']
                        : 0,
                    'options' => [],
                ];
            }

            $groups[$groupNorm]['refs'][$ref] = true;

            foreach ($list['options'] ?? [] as $option) {
                $optionName = $this->displayName($option['name'] ?? '');

                if ($optionName === '') {
                    continue;
                }

                $groups[$groupNorm]['options'][] = [
                    'name' => $optionName,
                    'price' => $this->price($option['price'] ?? 0),
                    'ref' => (string) ($option['ref'] ?? ''),
                ];
            }
        }

        $existingGroups = ProductOption::where('product_id', $product->id)->orderBy('id')->get();
        $byRef = [];
        $byNorm = [];

        foreach ($existingGroups as $group) {
            if ($group->hubrise_ref !== null && $group->hubrise_ref !== '') {
                $byRef[(string) $group->hubrise_ref] = $group;
            }

            $byNorm[$this->norm($group->name)][] = $group;
        }

        // Map each catalog option list ref to the set of variants (SKUs) that
        // use it. A group is only bound to a variant when exactly one variant
        // uses the list; shared lists stay at product level.
        $variantIdsByListRef = [];
        foreach ($catalogProduct['skus'] ?? [] as $sku) {
            $skuRef = trim((string) ($sku['ref'] ?? ''));
            $variantId = $skuRef !== '' ? ProductVariant::where('sku_ref', $skuRef)->value('id') : null;

            foreach ($sku['option_list_refs'] ?? [] as $ref) {
                $ref = (string) $ref;
                $variantIdsByListRef[$ref] = $variantIdsByListRef[$ref] ?? [];

                if ($variantId) {
                    $variantIdsByListRef[$ref][(int) $variantId] = true;
                }
            }
        }

        $activeGroupIds = [];

        foreach ($groups as $groupNorm => $groupData) {
            $resolved = [];
            $seen = [];

            foreach ($groupData['options'] as $option) {
                $sourceProduct = $this->resolveOptionProduct($option['name'], $option['price'], $product);

                // Lists that describe the same group may repeat an option under a
                // different ref (e.g. two "Choose Sauce" lists on one SKU), while
                // two different options can point at the same source product. The
                // option name is the stable key; keep the first ref we see.
                $dedupeKey = $option['name'] !== '' ? 'name:' . $this->norm($option['name']) : 'ref:' . $option['ref'];

                if (isset($seen[$dedupeKey])) {
                    continue;
                }

                $seen[$dedupeKey] = true;
                $resolved[] = [
                    'product' => $sourceProduct,
                    'price' => $option['price'],
                    'ref' => $option['ref'],
                    'name' => $option['name'],
                ];
            }

            if (empty($resolved)) {
                continue;
            }

            $group = $byRef[$groupData['ref']] ?? null;

            if (!$group && isset($byNorm[$groupNorm]) && count($byNorm[$groupNorm]) > 0) {
                foreach ($byNorm[$groupNorm] as $candidate) {
                    if (!isset($activeGroupIds[$candidate->id])) {
                        $group = $candidate;
                        break;
                    }
                }
            }

            if ($group && isset($activeGroupIds[$group->id])) {
                $group = null;
            }

            $isNew = !$group;
            $variantIds = [];

            foreach (array_keys($groupData['refs'] ?? [$groupData['ref'] => true]) as $listRef) {
                foreach (array_keys($variantIdsByListRef[$listRef] ?? []) as $variantId) {
                    $variantIds[$variantId] = true;
                }
            }

            $variantIds = array_keys($variantIds);
            $linkedVariantId = count($variantIds) === 1 ? (int) $variantIds[0] : null;

            if ($isNew) {
                $group = new ProductOption();
                $group->product_id = $product->id;
                $group->variant_id = $linkedVariantId;
                $group->category_id = $resolved[0]['product']->category_id ?? $product->category_id;
                $group->name = $groupData['name'];
                $group->hubrise_ref = $groupData['ref'];
                $group->is_active = 1;
                $group->sort_order = 0;
                $this->report['options']['groups_created']++;
            } else {
                if ($group->hubrise_ref === null || $group->hubrise_ref === '') {
                    $group->hubrise_ref = $groupData['ref'];
                }

                $group->name = $groupData['name'];
                $group->is_active = 1;
                $group->variant_id = $linkedVariantId;
                $this->report['options']['groups_matched']++;
            }

            $maxSelections = $groupData['max'];
            $isMultiple = $maxSelections > 1 || ($maxSelections === 0 && count($resolved) > 1);

            $group->type = $isMultiple ? 'multiple' : 'single';
            $group->max_select = $maxSelections;
            $group->is_required = $groupData['min'] > 0 ? 1 : 0;
            $group->save();

            $activeGroupIds[$group->id] = true;

            if ($isNew) {
                $this->report['options']['new_groups'][] = [
                    'product' => $product->title,
                    'group' => $group->name,
                    'items' => count($resolved),
                ];
            }

            $existingItems = ProductOptionItem::where('product_option_id', $group->id)->orderBy('id')->get();
            $itemsByRef = [];
            $itemsByProduct = [];

            foreach ($existingItems as $item) {
                $ref = (string) $item->hubrise_option_ref;

                if ($ref !== '') {
                    $itemsByRef[$ref][] = $item;
                }

                $itemsByProduct[$item->product_id][] = $item;
            }

            $activeItemIds = [];

            foreach ($resolved as $optionData) {
                $sourceProduct = $optionData['product'];
                $item = $optionData['ref'] !== '' ? ($itemsByRef[$optionData['ref']][0] ?? null) : null;

                if (!$item && $optionData['ref'] === '') {
                    $item = $itemsByProduct[$sourceProduct->id][0] ?? null;
                }

                // Legacy rows (no ref yet) can be adopted when the name matches.
                if (!$item && $optionData['ref'] !== '') {
                    foreach ($existingItems as $candidate) {
                        if ((string) $candidate->hubrise_option_ref === ''
                            && $this->norm($candidate->display_name ?: '') === $this->norm($optionData['name'])) {
                            $item = $candidate;
                            break;
                        }
                    }
                }

                if ($item) {
                    $changed = false;

                    if (abs((float) $item->override_price - $optionData['price']) >= 0.001) {
                        $item->override_price = $optionData['price'];
                        $changed = true;
                    }

                    if ((string) $item->hubrise_option_ref !== $optionData['ref']) {
                        $item->hubrise_option_ref = $optionData['ref'];
                        $changed = true;
                    }

                    if ((int) $item->is_active !== 1) {
                        $item->is_active = 1;
                        $changed = true;
                    }

                    if ((string) $item->display_name !== $optionData['name']) {
                        $item->display_name = $optionData['name'];
                        $changed = true;
                    }

                    $item->save();

                    if ($changed) {
                        $this->report['options']['items_updated']++;
                    } else {
                        $this->report['options']['items_matched']++;
                    }
                } else {
                    $item = ProductOptionItem::create([
                        'product_option_id' => $group->id,
                        'product_id' => $sourceProduct->id,
                        'override_price' => $optionData['price'],
                        'hubrise_option_ref' => $optionData['ref'],
                        'display_name' => $optionData['name'],
                        'is_active' => 1,
                    ]);

                    $this->report['options']['items_created']++;
                }

                $activeItemIds[$item->id] = true;
            }

            if ($this->options['deactivate_options']) {
                foreach ($existingItems as $item) {
                    if (isset($activeItemIds[$item->id])) {
                        continue;
                    }

                    if ((int) $item->is_active === 1) {
                        $item->is_active = 0;
                        $item->save();
                        $this->report['options']['items_deactivated']++;
                    }
                }
            }
        }

        if ($this->options['deactivate_options']) {
            foreach ($existingGroups as $group) {
                if (isset($activeGroupIds[$group->id])) {
                    continue;
                }

                if ((int) $group->is_active === 1) {
                    $group->is_active = 0;
                    $group->save();
                    $this->report['options']['groups_deactivated']++;
                }
            }
        }
    }

    private function resolveOptionProduct(string $name, float $price, Product $defaultProduct): Product
    {
        $name = $this->displayName($name);
        $norm = $this->norm($name);
        $alias = self::OPTION_ALIASES[$norm] ?? null;

        $candidates = [];

        if (isset($this->productsByNorm[$norm])) {
            $candidates = $this->productsByNorm[$norm];
        } elseif ($alias && isset($this->productsByNorm[$alias])) {
            $candidates = $this->productsByNorm[$alias];
        } elseif (preg_match('/^(.*)\s+(can|bottle)$/', $norm, $m) && isset($this->productsByNorm[$m[1]])) {
            $candidates = $this->productsByNorm[$m[1]];
        }

        if (!empty($candidates)) {
            usort($candidates, fn (Product $a, Product $b) => $a->id <=> $b->id);

            return $candidates[0];
        }

        $key = $norm;

        if (isset($this->newSourceProducts[$key])) {
            return $this->newSourceProducts[$key];
        }

        $source = Product::create([
            'title' => $name,
            'slug' => $this->uniqueSlug($name),
            'category_id' => $defaultProduct->category_id,
            'price' => $price,
            'sku_ref' => null,
            'image' => '/placeholder.webp',
            'short_description' => null,
            'long_description' => null,
            'status' => 0,
            'show_in_menu' => 0,
            'stock_status' => 'in_stock',
            'created_by' => 'catalog-import',
        ]);

        $this->newSourceProducts[$key] = $source;
        $this->productsByNorm[$this->norm($source->title)][] = $source;

        $this->report['options']['source_products_created'][] = [
            'id' => $source->id,
            'title' => $source->title,
            'for' => $defaultProduct->title,
        ];

        return $source;
    }

    private function indexProduct(Product $product): void
    {
        $sku = trim((string) $product->sku_ref);

        if ($sku !== '') {
            $this->productsBySku[$sku][] = $product;
        }

        $this->productsByNorm[$this->norm($product->title)][] = $product;
    }

    private function reloadProductMaps(): void
    {
        $this->productsBySku = [];
        $this->productsByNorm = [];

        foreach (Product::whereNull('deleted_at')->orderBy('id')->get() as $product) {
            $this->indexProduct($product);
        }
    }

    private function description(array $catalogProduct): ?string
    {
        $description = trim((string) ($catalogProduct['description'] ?? ''));

        return $description === '' ? null : $description;
    }

    private function price(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return round((float) $value, 2);
        }

        if (preg_match('/-?\d+(?:\.\d+)?/', (string) $value, $m)) {
            return round((float) $m[0], 2);
        }

        return 0.0;
    }

    private function similarity(?string $a, ?string $b): float
    {
        $a = $this->norm($a);
        $b = $this->norm($b);

        if ($a === '' || $b === '') {
            return 0.0;
        }

        if ($a === $b) {
            return 100.0;
        }

        similar_text($a, $b, $percent);

        return round($percent, 2);
    }

    private function displayName(?string $value): string
    {
        $value = trim((string) $value);
        $value = preg_replace('/\s+/', ' ', $value) ?? '';

        return rtrim($value, " .\t\n\r\0\x0B");
    }

    private function norm(?string $value): string
    {
        $value = mb_strtolower(trim((string) $value), 'UTF-8');
        $value = str_replace(['’', '‘', '`'], "'", $value);
        $value = preg_replace('/[^a-z0-9&\s]/', ' ', $value) ?? '';
        $value = preg_replace('/\s+/', ' ', $value) ?? '';

        return trim($value);
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title);

        if ($base === '') {
            $base = 'product-' . Str::lower(Str::random(8));
        }

        $slug = $base;
        $suffix = 2;

        while (Product::where('slug', $slug)->exists()) {
            $slug = $base . '-' . $suffix;
            $suffix++;
        }

        return $slug;
    }
}
