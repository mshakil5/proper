<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\CatalogImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogImportServiceTest extends TestCase
{
    use RefreshDatabase;

    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function makeCategory(string $name, ?string $ref = null): Category
    {
        return Category::create([
            'name' => $name,
            'sl' => 1,
            'status' => 1,
            'show_in_menu' => 1,
            'description' => '',
            'hubrise_ref' => $ref,
        ]);
    }

    private function makeProduct(array $overrides): Product
    {
        return Product::create(array_merge([
            'title' => 'Untitled',
            'slug' => 'untitled-' . uniqid(),
            'price' => 9.90,
            'image' => '/placeholder.webp',
            'status' => 1,
            'show_in_menu' => 1,
            'stock_status' => 'in_stock',
            'source' => 'manual',
            'sku_ref' => null,
            'catalog_synced_at' => null,
            'created_by' => null,
        ], $overrides));
    }

    private function catalogFile(): string
    {
        $data = [
            'data' => [
                'categories' => [
                    ['ref' => '69', 'name' => 'Smash Beef Burgers', 'description' => ''],
                ],
                'option_lists' => [],
                'products' => [
                    [
                        'name' => 'House Cheeseburger',
                        'category_ref' => '69',
                        'description' => '',
                        'skus' => [
                            ['ref' => '578', 'name' => '', 'price' => '10.90 GBP', 'option_list_refs' => []],
                        ],
                    ],
                ],
            ],
        ];

        $path = tempnam(sys_get_temp_dir(), 'catalog-test-') . '.json';
        file_put_contents($path, json_encode($data));
        $this->tempFiles[] = $path;

        return $path;
    }

    private function seedMenu(): array
    {
        $smash = $this->makeCategory('Smash Beef Burgers');
        $wraps = $this->makeCategory('Wraps');

        // Still in the catalog (matched by SKU + name). Created by hand.
        $matched = $this->makeProduct([
            'title' => 'House Cheeseburger',
            'slug' => 'house-cheeseburger',
            'category_id' => $smash->id,
            'sku_ref' => '578',
            'source' => 'manual',
        ]);

        // Removed from the catalog, created by hand in admin before the
        // importer existed: this is the row that used to survive forever.
        $staleManual = $this->makeProduct([
            'title' => 'Bao Deal 1',
            'slug' => 'bao-deal-1',
            'category_id' => $wraps->id,
            'sku_ref' => '592',
            'source' => 'manual',
        ]);

        // Removed from the catalog, previously imported from a catalog.
        $staleHubrise = $this->makeProduct([
            'title' => 'Old Hubrise Burger',
            'slug' => 'old-hubrise-burger',
            'category_id' => $smash->id,
            'sku_ref' => '111',
            'source' => 'hubrise',
            'catalog_synced_at' => now(),
            'created_by' => 'catalog-import',
        ]);

        // Hidden row used only as an option source product. Never visible,
        // so a catalog sync must leave it alone (and not count it).
        $hiddenSource = $this->makeProduct([
            'title' => 'Option Coke',
            'slug' => 'option-coke',
            'category_id' => $smash->id,
            'status' => 0,
            'show_in_menu' => 0,
            'source' => 'manual',
            'created_by' => 'catalog-import',
        ]);

        return compact('smash', 'wraps', 'matched', 'staleManual', 'staleHubrise', 'hiddenSource');
    }

    public function test_missing_products_are_switched_off_including_manual_ones(): void
    {
        ['matched' => $matched, 'staleManual' => $staleManual, 'staleHubrise' => $staleHubrise, 'hiddenSource' => $hiddenSource] = $this->seedMenu();

        $report = (new CatalogImportService())->run($this->catalogFile(), [
            'sync_options' => false,
            'disable_missing' => true,
        ], false);

        $this->assertSame(1, $report['products']['matched']);
        $this->assertSame(2, $report['products']['disabled']);
        $this->assertSame(
            ['Bao Deal 1', 'Old Hubrise Burger'],
            collect($report['products']['disabled_items'])->pluck('title')->sort()->values()->all()
        );

        $this->assertSame(1, (int) $matched->fresh()->status);
        $this->assertSame('hubrise', $matched->fresh()->source);

        foreach ([$staleManual, $staleHubrise] as $stale) {
            $this->assertSame(0, (int) $stale->fresh()->status, $stale->title . ' should be switched off');
            $this->assertSame(0, (int) $stale->fresh()->show_in_menu, $stale->title . ' should be hidden from the menu');
        }

        $this->assertSame(0, (int) $hiddenSource->fresh()->status);
        $this->assertSame(0, (int) $hiddenSource->fresh()->show_in_menu);
    }

    public function test_preview_lists_manual_products_that_will_be_switched_off_without_changing_them(): void
    {
        ['staleManual' => $staleManual] = $this->seedMenu();

        $report = (new CatalogImportService())->run($this->catalogFile(), [
            'sync_options' => false,
            'disable_missing' => true,
        ], true);

        $this->assertSame(2, $report['products']['disabled']);
        $this->assertContains(
            'Bao Deal 1',
            collect($report['products']['disabled_items'])->pluck('title')->all()
        );

        // Dry run: nothing persisted.
        $this->assertSame(1, (int) $staleManual->fresh()->status);
        $this->assertSame(1, (int) $staleManual->fresh()->show_in_menu);
    }

    public function test_missing_products_are_kept_when_disable_missing_is_off(): void
    {
        ['staleManual' => $staleManual, 'staleHubrise' => $staleHubrise] = $this->seedMenu();

        $report = (new CatalogImportService())->run($this->catalogFile(), [
            'sync_options' => false,
            'disable_missing' => false,
        ], false);

        $this->assertSame(0, $report['products']['disabled']);
        $this->assertSame(1, (int) $staleManual->fresh()->status);
        $this->assertSame(1, (int) $staleManual->fresh()->show_in_menu);
        $this->assertSame(1, (int) $staleHubrise->fresh()->status);
    }

    public function test_category_products_endpoint_only_returns_active_products(): void
    {
        $treats = $this->makeCategory('Treats for your furry friends');

        $this->makeProduct([
            'title' => 'Dog Biscuits',
            'slug' => 'dog-biscuits',
            'category_id' => $treats->id,
            'sku_ref' => '901',
        ]);
        $this->makeProduct([
            'title' => 'Removed Cat Treats',
            'slug' => 'removed-cat-treats',
            'category_id' => $treats->id,
            'sku_ref' => '902',
            'status' => 0,
            'show_in_menu' => 0,
        ]);

        $response = $this->getJson('/get-category-products?category_name=' . urlencode('Treats for your furry friends'));

        $response->assertOk();
        $titles = collect($response->json('products'))->pluck('title')->all();
        $this->assertSame(['Dog Biscuits'], $titles);
    }
}
