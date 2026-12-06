<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionItem;
use App\Models\ProductVariant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PopulateProductVariants extends Command
{
    protected $signature = 'catalog:upgrade
        {--json= : Path to the HubRise catalog JSON (defaults to the file in the project root)}
        {--apply : Persist the changes (without it the command runs in a dry run and rolls back)}
        {--skip-wings : Do not merge the duplicate wing rows}';

    protected $description = 'One-off upgrade to the variant layer: merges duplicate wing rows, creates product_variants from the catalog SKUs, links option groups to their variant and backfills refs/display names.';

    private array $listMap = [];

    private array $categoryRefs = [];

    private array $stats = [
        'wings_merged' => 0,
        'variants_created' => 0,
        'variants_updated' => 0,
        'variants_deactivated' => 0,
        'groups_linked' => 0,
        'groups_refilled' => 0,
        'items_renamed' => 0,
        'items_deactivated' => 0,
        'products_marked' => 0,
    ];

    public function handle(): int
    {
        $path = $this->option('json') ?: base_path('catalog_w3k22_request_20261202_161225.json');

        if (!is_file($path)) {
            $this->error("Catalog JSON not found at {$path}");
            return self::FAILURE;
        }

        /** @var array<string, \Illuminate\Database\Eloquent\Model> $data */
        $json = json_decode((string) file_get_contents($path), true);
        $data = $json['data'] ?? $json;

        if (!is_array($data['products'] ?? null) || !is_array($data['option_lists'] ?? null)) {
            $this->error('That file does not look like a HubRise catalog.');
            return self::FAILURE;
        }

        foreach ($data['option_lists'] as $list) {
            $this->listMap[(string) ($list['ref'] ?? '')] = $list;
        }

        foreach ($data['categories'] ?? [] as $category) {
            $this->categoryRefs[(string) ($category['ref'] ?? '')] = $this->displayName($category['name'] ?? '');
        }

        $apply = (bool) $this->option('apply');

        if (!ProductVariant::query()->getConnection()->getSchemaBuilder()->hasTable('product_variants')) {
            $this->error('The product_variants table is missing. Run php artisan migrate first.');
            return self::FAILURE;
        }

        $this->line($apply ? 'Applying changes...' : 'Dry run. Nothing will be written (use --apply).');

        DB::beginTransaction();

        try {
            $matches = $this->matchProducts($data['products']);

            if (!$this->option('skip-wings')) {
                $this->mergeWingRows($data['products'], $matches);
                // Rebuild the map: merged rows changed their SKU refs.
                $matches = $this->matchProducts($data['products']);
            }

            $this->syncVariants($data['products'], $matches);
            $this->linkOptionGroups($data['products'], $matches);
            $this->nameOptionItems($data['products'], $matches);
            $this->stampProducts($data['products'], $matches);

            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        foreach ($this->stats as $label => $value) {
            $this->line(str_pad(str_replace('_', ' ', $label), 24) . $value);
        }

        $this->info($apply ? 'Catalog upgrade applied.' : 'Dry run only. Re-run with --apply to persist.');

        return self::SUCCESS;
    }

    /**
     * Match each catalog product to a database product by any of its SKU refs
     * (products.sku_ref or the refs already stored in hubrise_variants).
     *
     * @return array<int, Product>
     */
    private function matchProducts(array $catalogProducts): array
    {
        $products = Product::whereNull('deleted_at')->orderBy('id')->get();
        $bySku = [];
        $byTitle = [];

        foreach ($products as $product) {
            if (!empty($product->sku_ref)) {
                $bySku[(string) $product->sku_ref][] = $product;
            }

            foreach ((array) ($product->hubrise_variants ?? []) as $variant) {
                $ref = trim((string) ($variant['ref'] ?? ''));
                if ($ref !== '') {
                    $bySku[$ref][] = $product;
                }
            }

            $byTitle[$this->norm($product->title)][] = $product;
        }

        $matches = [];
        $used = [];

        foreach ($catalogProducts as $index => $catalogProduct) {
            $hits = [];

            foreach ($catalogProduct['skus'] ?? [] as $sku) {
                $ref = trim((string) ($sku['ref'] ?? ''));
                if ($ref === '') {
                    continue;
                }

                foreach ($bySku[$ref] ?? [] as $product) {
                    if (!isset($used[$product->id])) {
                        $hits[$product->id] = ($hits[$product->id] ?? 0) + 1;
                    }
                }
            }

            $best = null;
            $bestScore = 0;

            foreach ($hits as $productId => $score) {
                if ($score > $bestScore) {
                    $best = $productId;
                    $bestScore = $score;
                }
            }

            if ($best === null) {
                $name = $this->norm($catalogProduct['name'] ?? '');
                foreach ($byTitle[$name] ?? [] as $candidate) {
                    if (!isset($used[$candidate->id])) {
                        $best = $candidate->id;
                        break;
                    }
                }
            }

            if ($best !== null) {
                $matches[$index] = $products->firstWhere('id', $best);
                $used[$best] = true;
            }
        }

        return $matches;
    }

    /**
     * Merge the two database rows that share wing SKUs (6 and 12 wings) into
     * one product per flavour, using the single catalog SKU and the Size list.
     */
    private function mergeWingRows(array $catalogProducts, array $matches): void
    {
        foreach ($catalogProducts as $index => $catalogProduct) {
            $skus = array_values($catalogProduct['skus'] ?? []);

            if (count($skus) !== 1) {
                continue;
            }

            $ref = trim((string) ($skus[0]['ref'] ?? ''));
            if ($ref === '') {
                continue;
            }

            $rows = Product::whereNull('deleted_at')->where('sku_ref', $ref)->orderBy('id')->get();

            if ($rows->count() < 2) {
                continue;
            }

            $canonical = $this->pickWingCanonical($rows, $matches[$index]->id ?? null);
            $name = $this->displayName($catalogProduct['name'] ?? '');

            $canonical->title = $name !== '' ? $name : $canonical->title;
            $canonical->slug = $this->uniqueSlug($name !== '' ? $name : $canonical->title, $canonical->id);
            $canonical->price = $this->price($skus[0]['price'] ?? 0);
            $canonical->status = 1;
            $canonical->show_in_menu = 1;
            $canonical->sku_ref = $ref;
            $canonical->archived_at = null;

            if (!empty($catalogProduct['category_ref']) && isset($this->categoryRefs[$catalogProduct['category_ref']])) {
                $category = Category::where('hubrise_ref', (string) $catalogProduct['category_ref'])->first();
                if ($category) {
                    $canonical->category_id = $category->id;
                }
            }

            $canonical->save();

            foreach ($rows as $row) {
                if ($row->id === $canonical->id) {
                    continue;
                }

                $oldTitle = $row->title;
                $row->status = 0;
                $row->show_in_menu = 0;
                $row->sku_ref = null;
                $row->hubrise_variants = null;
                $row->attribute_sku_ref = null;
                $row->has_attribute = 0;
                $row->archived_at = now();
                $row->title = Str::limit($oldTitle . ' (old)', 250, '');
                $row->save();
            }

            $this->stats['wings_merged']++;
            $this->line("  merged wing rows for SKU {$ref} into \"{$canonical->title}\"");
        }
    }

    private function pickWingCanonical($rows, ?int $matchedId): Product
    {
        // Prefer the row that already matched, then the 6-wing row (the catalog
        // price is the 6-wing price), then the lowest id.
        foreach ($rows as $row) {
            if ($matchedId !== null && $row->id === $matchedId) {
                return $row;
            }
        }

        foreach ($rows as $row) {
            if (preg_match('/\b6\b/', $row->title)) {
                return $row;
            }
        }

        return $rows->first();
    }

    /**
     * Create/update one product_variants row per catalog SKU.
     */
    private function syncVariants(array $catalogProducts, array $matches): void
    {
        foreach ($matches as $index => $product) {
            $skus = array_values($catalogProducts[$index]['skus'] ?? []);
            $seen = [];
            $mealId = null;
            $defaultId = null;

            foreach ($skus as $position => $sku) {
                $ref = trim((string) ($sku['ref'] ?? ''));
                if ($ref === '') {
                    continue;
                }

                $seen[] = $ref;
                $skuName = $this->displayName($sku['name'] ?? '');
                $isMeal = str_contains($this->norm($skuName), 'meal deal');
                $isDefault = !$isMeal && ($position === 0 || $this->norm($skuName) === 'on its own');

                $attributes = [
                    'product_id' => $product->id,
                    'price' => $this->price($sku['price'] ?? 0),
                    'is_active' => 1,
                    'is_default' => $isDefault,
                    'attribute_type' => count($skus) > 1 ? ($isMeal ? 'meal_deal' : 'other') : null,
                    'attribute_name' => $skuName !== '' ? $skuName : null,
                    'sort_order' => $position,
                ];

                $variant = ProductVariant::where('sku_ref', $ref)->first();

                if ($variant) {
                    $variant->fill($attributes);

                    if ($variant->isDirty()) {
                        $variant->save();
                        $this->stats['variants_updated']++;
                    }
                } else {
                    $variant = ProductVariant::create(['sku_ref' => $ref] + $attributes);
                    $this->stats['variants_created']++;
                }

                if ($isMeal) {
                    $mealId = $variant->id;
                }

                if ($isDefault) {
                    $defaultId = $variant->id;
                }
            }

            $this->stats['variants_deactivated'] += ProductVariant::where('product_id', $product->id)
                ->whereNotIn('sku_ref', $seen)
                ->where('is_active', 1)
                ->update(['is_active' => 0]);

            $default = $defaultId ? ProductVariant::find($defaultId) : ProductVariant::where('product_id', $product->id)->orderBy('sort_order')->first();
            $meal = $mealId ? ProductVariant::find($mealId) : null;

            $product->hubrise_variants = array_map(fn ($sku) => [
                'ref' => (string) ($sku['ref'] ?? ''),
                'name' => $this->displayName($sku['name'] ?? ''),
                'price' => $this->price($sku['price'] ?? 0),
            ], $skus);

            if ($default) {
                $product->sku_ref = $default->sku_ref;
                $product->price = $default->price;
            }

            $product->has_attribute = $meal ? 1 : 0;
            $product->attribute_name = $meal?->attribute_name;
            $product->attribute_price = $meal && $default ? round((float) $meal->price - (float) $default->price, 2) : 0;
            $product->attribute_sku_ref = $meal?->sku_ref;
            $product->source = 'hubrise';
            $product->save();

            $this->stats['products_marked']++;
        }
    }

    /**
     * Attach each option group to the variant that actually references its
     * list. Groups used by more than one variant stay shared (variant_id null).
     */
    private function linkOptionGroups(array $catalogProducts, array $matches): void
    {
        foreach ($matches as $index => $product) {
            $refVariants = [];
            $nameToRefs = [];

            foreach ($catalogProducts[$index]['skus'] ?? [] as $sku) {
                $skuRef = trim((string) ($sku['ref'] ?? ''));
                $variantId = $skuRef !== '' ? ProductVariant::where('sku_ref', $skuRef)->value('id') : null;

                foreach ($sku['option_list_refs'] ?? [] as $listRef) {
                    $listRef = (string) $listRef;

                    if ($variantId) {
                        $refVariants[$listRef][$variantId] = true;
                    }

                    $listName = $this->displayName($this->listMap[$listRef]['name'] ?? '');
                    if ($listName !== '') {
                        $nameToRefs[$this->norm($listName)][] = $listRef;
                    }
                }
            }

            foreach (ProductOption::where('product_id', $product->id)->get() as $group) {
                $refs = [];

                if ($group->hubrise_ref !== null && $group->hubrise_ref !== '') {
                    $refs[] = (string) $group->hubrise_ref;
                }

                // The importer merges lists that share a name into one group; use
                // every ref behind that name so both sides agree on the variant.
                foreach ($nameToRefs[$this->norm($group->name)] ?? [] as $listRef) {
                    $refs[] = $listRef;
                }

                $refs = array_values(array_unique($refs));

                if ((string) $group->hubrise_ref === '' && !empty($refs)) {
                    $group->hubrise_ref = $refs[0];
                    $this->stats['groups_refilled']++;
                }

                $ids = [];
                foreach ($refs as $ref) {
                    foreach (array_keys($refVariants[$ref] ?? []) as $variantId) {
                        $ids[$variantId] = true;
                    }
                }

                $ids = array_keys($ids);
                $variantId = count($ids) === 1 ? (int) $ids[0] : null;

                if ((int) $group->variant_id !== (int) $variantId) {
                    $group->variant_id = $variantId;
                    $this->stats['groups_linked']++;
                }

                if ($group->isDirty()) {
                    $group->save();
                }
            }
        }
    }

    /**
     * Set the real option name on each item (instead of the source product
     * alias) and deactivate duplicate rows that share an option ref.
     */
    private function nameOptionItems(array $catalogProducts, array $matches): void
    {
        foreach ($matches as $index => $product) {
            $optionNames = [];

            foreach ($catalogProducts[$index]['skus'] ?? [] as $sku) {
                foreach ($sku['option_list_refs'] ?? [] as $listRef) {
                    foreach ($this->listMap[(string) $listRef]['options'] ?? [] as $option) {
                        $ref = (string) ($option['ref'] ?? '');
                        if ($ref !== '') {
                            $optionNames[$ref] = $this->displayName($option['name'] ?? '');
                        }
                    }
                }
            }

            foreach (ProductOption::where('product_id', $product->id)->get() as $group) {
                $seen = [];

                foreach (ProductOptionItem::where('product_option_id', $group->id)->orderBy('id')->get() as $item) {
                    $ref = (string) $item->hubrise_option_ref;

                    if ($ref !== '' && isset($seen[$ref])) {
                        if ((int) $item->is_active === 1) {
                            $item->is_active = 0;
                            $item->save();
                            $this->stats['items_deactivated']++;
                        }
                        continue;
                    }

                    if ($ref !== '') {
                        $seen[$ref] = true;
                    }

                    $display = $optionNames[$ref] ?? null;

                    if ($display === null || $display === '') {
                        continue;
                    }

                    if ((string) $item->display_name !== $display) {
                        $item->display_name = $display;
                        $this->stats['items_renamed']++;
                    }

                    if ((int) $item->is_active !== 1) {
                        $item->is_active = 1;
                    }

                    if ($item->isDirty()) {
                        $item->save();
                    }
                }
            }
        }
    }

    private function stampProducts(array $catalogProducts, array $matches): void
    {
        $matchedIds = [];
        foreach ($matches as $product) {
            $matchedIds[$product->id] = true;
        }

        Product::whereNull('deleted_at')->orderBy('id')->chunkById(200, function ($products) use ($matchedIds) {
            foreach ($products as $product) {
                $product->normalized_title = $this->norm($product->title);

                if (isset($matchedIds[$product->id])) {
                    $product->source = 'hubrise';
                } elseif ($product->source === null || $product->source === '') {
                    $product->source = 'manual';
                }

                if ($product->isDirty()) {
                    $product->save();
                }
            }
        });

        $menu = Category::where('name', 'Menu')->first();

        if ($menu && (int) $menu->status === 1 && Product::where('category_id', $menu->id)->whereNull('deleted_at')->count() === 0) {
            $menu->status = 0;
            $menu->show_in_menu = 0;
            $menu->save();
            $this->line('  deactivated empty category "Menu"');
        }
    }

    private function price(mixed $value): float
    {
        if (is_numeric($value)) {
            return round((float) $value, 2);
        }

        if (preg_match('/-?\d+(\.\d+)?/', (string) $value, $m)) {
            return round((float) $m[0], 2);
        }

        return 0.0;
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
        $value = str_replace(["’", "‘", '`'], "'", $value);
        $value = preg_replace('/[^a-z0-9&\s]/', ' ', $value) ?? '';
        $value = preg_replace('/\s+/', ' ', $value) ?? '';

        return trim($value);
    }

    private function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'product';
        $slug = $base;
        $i = 1;

        while (Product::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base . '-' . ++$i;
        }

        return $slug;
    }
}