<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillHubRiseRefs extends Command
{
    protected $signature = 'catalog:backfill-hubrise-refs {--json-path= : Path to the catalog JSON file}';

    protected $description = 'Populate hubrise_ref and is_active flags for categories, options, and items based on the catalog JSON.';

    public function handle()
    {
        $jsonPath = $this->option('json-path') ?: 'D:/Development/Laravel/nova/proper/catalog_w3k22_request_20261202_161225.json';

        if (!is_file($jsonPath)) {
            $this->error("Catalog JSON not found at {$jsonPath}");
            return 1;
        }

        $json = json_decode(file_get_contents($jsonPath), true);
        $data = $json['data'] ?? $json;

        // 1. Categories
        $this->info('Populating categories.hubrise_ref...');
        foreach ($data['categories'] as $cat) {
            $ref = (string)($cat['ref'] ?? '');
            $name = trim((string)($cat['name'] ?? ''));
            if ($name === '' || $ref === '') continue;

            $category = Category::where('id', (int)$ref)->first()
                ?: Category::where('name', $name)->first();

            if ($category) {
                $category->hubrise_ref = $ref;
                $category->save();
            }
        }
        $this->info('  Categories done: ' . Category::whereNotNull('hubrise_ref')->count() . ' / ' . Category::count());

        // 2. Product options
        $this->info('Populating product_options.hubrise_ref...');
        $lists = $data['option_lists'] ?? [];
        foreach ($lists as $ol) {
            $ref = (string)($ol['ref'] ?? '');
            $name = trim((string)($ol['name'] ?? ''));
            if ($name === '' || $ref === '') continue;

            $option = ProductOption::where('name', $name)->first();
            if ($option && empty($option->hubrise_ref)) {
                $option->hubrise_ref = $ref;
                $option->is_active = 1;
                $option->save();
            }
        }
        $this->info('  Product options done: ' . ProductOption::whereNotNull('hubrise_ref')->count() . ' / ' . ProductOption::count());

        // 3. Product option items
        $this->info('Populating product_option_items.hubrise_option_ref...');
        foreach ($lists as $ol) {
            $listRef = (string)($ol['ref'] ?? '');
            foreach ($ol['options'] as $opt) {
                $optRef = (string)($opt['ref'] ?? '');
                $optName = trim((string)($opt['name'] ?? ''));
                if ($optName === '' || $optRef === '') continue;

                $item = ProductOptionItem::where('hubrise_option_ref', $optRef)->first()
                    ?: ProductOptionItem::where('override_price', $opt['price'] ?? null)->first();

                if ($item && empty($item->hubrise_option_ref)) {
                    $item->hubrise_option_ref = $optRef;
                    $item->is_active = 1;
                    $item->save();
                }
            }
        }
        $this->info('  Product option items done: ' . ProductOptionItem::whereNotNull('hubrise_option_ref')->count() . ' / ' . ProductOptionItem::count());

        // 4. Normalized titles for all products
        $this->info('Populating products.normalized_title...');
        Product::whereNull('deleted_at')->chunk(500, function ($products) {
            foreach ($products as $product) {
                if (!$product->normalized_title) {
                    $product->normalized_title = $this->normalize($product->title);
                    $product->save();
                }
            }
        });
        $this->info('  Normalized titles done: ' . Product::whereNotNull('normalized_title')->count() . ' / ' . Product::count());

        $this->info('Backfill complete.');
        return 0;
    }

    private function normalize(?string $value): string
    {
        $value = mb_strtolower(trim((string)$value), 'UTF-8');
        $value = str_replace(['’', '‘', '`'], "'", $value);
        $value = preg_replace('/[^a-z0-9&\s]/', ' ', $value) ?? '';
        $value = preg_replace('/\s+/', ' ', $value) ?? '';
        return trim($value);
    }
}