@php
    $categories = App\Models\Category::with([
        'products' => function ($q) {
            $q->where('stock_status', 'in_stock')
            ->where('status', 1)
            ->withCount('options')
            ->orderBy('sl', 'asc')
            ->orderBy('price', 'asc');
        },
    ])
    ->where('status', 1)
    ->orderBy('sl', 'asc')
    ->get();
    $firstCategory = $categories->first();
    $firstCategoryName = $firstCategory ? strtolower($firstCategory->name) : 'all';

    $menu = App\Models\Master::firstOrCreate(['name' => 'Menu']);
@endphp
<section id="product" class="section bg-light">
    <div class="container-fluid">
        <section class="section-head">
            <h{{ request()->routeIs('home') ? '2' : '1' }} class="big-title">Popular <span class="accent">Picks</span></h{{ request()->routeIs('home') ? '2' : '1' }}>
            <p class="subtxt">Discover our most-loved dishes, crafted with the finest ingredients and bursting with
                flavour</p>
        </section>
        <div class="search-wrapper">
            <div class="search-container">
                <div class="search-box">
                    <i class="fas fa-search search-icon"></i>
                    <input
                        type="text"
                        id="productSearch"
                        class="search-input"
                        placeholder="Search products, categories..."
                        aria-label="Search products and categories"
                    >
                    <button type="button" id="clearSearch" class="search-clear-btn" aria-label="Clear search">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
                <div id="searchResults"></div>
            </div>
        </div>
        <div class="category-pills" id="categoryPills">
            <button type="button" class="pill" data-filter="all">All</button>
            @foreach ($categories as $key => $category)
                <button type="button" class="pill {{ $key === 0 ? 'active' : '' }}" data-filter="{{ strtolower($category->name) }}">
                    {{ $category->name }}
                </button>
            @endforeach
        </div>
        <div class="cards-grid container" id="cardsGrid">
            @foreach ($categories as $category)
                @foreach ($category->products as $product)
                    <div class="food-card rounded-xl" data-cat="{{ strtolower($category->name) }}"
                        style="display: {{ strtolower($category->name) === $firstCategoryName ? 'block' : 'none' }};">
                        <div class="img-wrap">
                            <img src="{{ \App\Support\ResizedImage::url($product->image, 800) }}"
                                srcset="{{ \App\Support\ResizedImage::srcset($product->image) }}"
                                sizes="(max-width: 576px) 94vw, (max-width: 900px) 44vw, (max-width: 1200px) 29vw, 340px"
                                loading="lazy" decoding="async" alt="{{ $product->title }}">
                        </div>
                        <div class="card-body">
                            <h{{ request()->routeIs('home') ? '3' : '2' }} class="card-title">{{ $product->title }}</h{{ request()->routeIs('home') ? '3' : '2' }}>
                            <div class="card-desc">{!! $product->short_description !!}</div>
                            <div class="card-foot">
                                <div class="tag">{{ $category->name }}</div>
                                <div style="display:flex;align-items:center;gap:18px;">
                                    <div class="price">£{{ number_format($product->price, 2) }}</div>
                                    @if($product->stock_status === 'in_stock')
                                    <a href="{{ route('product.details', $product->slug) }}"
                                        aria-label="Add to Order: {{ $product->title }}"
                                        class="btn btn-order open-product addToOrderBtn"
                                        data-id="{{ $product->id }}"
                                        data-price="{{ $product->price }}"
                                        data-title="{{ $product->title }}"
                                        data-image="{{ $product->image }}"
                                        data-sku-ref="{{ $product->sku_ref }}"
                                        data-category="{{ $category->name }}"
                                        data-has-options="{{ $product->activeOptions()->exists() ? 1 : 0 }}"
                                        >Add to Order</a>
                                    @else
                                    <span class="btn btn-outline-dark fw-bold btn-rounded" aria-disabled="true">Out of Stock</span>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                @endforeach
            @endforeach
        </div>
        @if (Route::is('home'))
            <div class="text-center mb-5">
                <a href="{{ route('menu') }}" class="btn btn-outline-dark rounded-pill px-4 py-2">View Full Menu</a>
            </div>
        @endif
    </div>
</section>