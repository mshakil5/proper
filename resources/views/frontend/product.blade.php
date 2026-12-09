<form id="productForm">
    <input type="hidden" id="productId" value="{{ $product->id ?? '' }}">
    @php
        $variants = $product->activeVariants ?? collect();
        $defaultVariant = $variants->firstWhere('is_default', true) ?: $variants->first();
        $defaultVariantPrice = $defaultVariant ? (float) $defaultVariant->price : (float) ($product->price ?? 0);
    @endphp
    <input type="hidden" id="productSkuRef" value="{{ $defaultVariant->sku_ref ?? $product->sku_ref ?? '' }}">
    <input type="hidden" id="productVariantId" value="{{ $defaultVariant->id ?? '' }}">
    <div class="product-modal-wrapper">
        <div class="product-modal-header">
            <img src="{{ asset($product->image ?? '/placeholder.webp') }}" id="productImage" class="product-image"
                alt="Product Image">
            @if ($product->tag)
                <span class="product-badge">{{ $product->tag->name ?? '' }}</span>
            @endif
            <button type="button" data-bs-dismiss="modal" class="product-modal-close" aria-label="Close product options">&times;</button>
        </div>

        <div class="product-modal-body">
            <h2 class="product-title" id="productTitle">{{ $product->title ?? '' }}</h2>
            <span class="product-category" id="productCategory">{{ $product->category->name ?? '' }}</span>
            <p class="product-description" id="productDescription">
                {{ $product->short_description ?? ($product->long_description ?? '') }}</p>

            @if ($variants->count() > 1)
                <div class="product-section" data-variant-selector="1">
                    <div class="product-section-title">
                        <i class="fas fa-ruler"></i>
                        Please select:
                    </div>

                    <div class="option-group">
                        @foreach ($variants as $variant)
                            @php $variantDiff = round((float) $variant->price - $defaultVariantPrice, 2); @endphp
                            <div class="option-item">
                                <input type="radio" name="variant_select" value="{{ $variant->id }}"
                                    class="option-input variant-input"
                                    data-sku="{{ $variant->sku_ref }}"
                                    data-price="{{ number_format((float) $variant->price, 2, '.', '') }}"
                                    data-name="{{ $variant->attribute_name ?: '' }}"
                                    id="variant_{{ $variant->id }}"
                                    {{ $defaultVariant && (int) $variant->id === (int) $defaultVariant->id ? 'checked' : '' }}>
                                <label for="variant_{{ $variant->id }}" class="option-label">
                                    {{ $variant->attribute_name ?: 'Standard' }}
                                    @if ($variantDiff > 0)
                                        <span class="option-price">+£{{ number_format($variantDiff, 2) }}</span>
                                    @elseif ($variantDiff < 0)
                                        <span class="option-price">-£{{ number_format(abs($variantDiff), 2) }}</span>
                                    @endif
                                </label>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            <div id="optionsContainer">
                @forelse($product->activeOptions as $option)
                    <div class="product-section" data-option-id="{{ $option->id }}"
                        data-option-name="{{ $option->name }}"
                        data-variant-id="{{ $option->variant_id ?: '' }}"
                        data-required="{{ $option->is_required ? 1 : 0 }}"
                        data-max="{{ $option->type === 'single' ? 1 : $option->max_select }}"
                        style="{{ $option->variant_id && (!$defaultVariant || (int) $option->variant_id !== (int) $defaultVariant->id) ? 'display:none;' : '' }}">
                        <div class="product-section-title">
                            <i class="fas fa-layer-group"></i>
                            {{ $option->name }}
                            @if ($option->is_required)
                                <span class="required">*</span>
                            @endif
                        </div>
                        @if ($option->type === 'multiple' && $option->max_select > 0)
                            <small class="text-muted d-block mb-2">
                                Max selections: <strong>{{ $option->max_select }}</strong>
                            </small>
                        @endif

                        <div class="option-group">
                            @foreach ($option->activeItems->sortBy('override_price') as $item)
                                @php $optionTitle = $item->display_name ?: ($item->product->title ?? ''); @endphp
                                <div class="option-item"
                                    data-is-sauce="{{ strtolower($option->name) === 'sauce options' ? '1' : '0' }}">
                                    @if (strtolower($option->name) === 'sauce options')
                                        <div style="display: flex; align-items: center; gap: 10px; width: 100%;">
                                            <div style="flex: 1;">
                                                <label class="option-label" style="margin: 0;">
                                                    {{ $optionTitle }}
                                                </label>
                                                @if ($item->override_price > 0)
                                                    <span
                                                        class="option-price">+£{{ number_format($item->override_price, 2) }}</span>
                                                @endif
                                            </div>
                                            <div class="cart-qty-control"
                                                style="display: flex; align-items: center; gap: 8px;">
                                                <button type="button" class="cart-qty-btn sauce-qty-minus"
                                                    data-item-id="{{ $item->product_id }}" aria-label="Remove one {{ $optionTitle }}">−</button>
                                                <span class="cart-qty-display sauce-qty-input" value="0"
                                                    min="0" max="3"
                                                    data-item-id="{{ $item->product_id }}"
                                                    data-price="{{ $item->override_price }}"
                                                    data-title="{{ $optionTitle }}"
                                                    data-hubrise-option-ref="{{ $item->hubrise_option_ref ?? '' }}">0</span>
                                                <button type="button" class="cart-qty-btn sauce-qty-plus"
                                                    data-item-id="{{ $item->product_id }}" aria-label="Add one {{ $optionTitle }}">+</button>
                                            </div>
                                        </div>
                                    @else
                                        <input type="checkbox"
                                            name="option_{{ $option->id }}{{ $option->type === 'multi' ? '[]' : '' }}"
                                            value="{{ $item->product_id }}"
                                            data-price="{{ $item->override_price }}"
                                            data-title="{{ $optionTitle }}"
                                            data-product-id="{{ $item->product_id }}"
                                            data-hubrise-option-ref="{{ $item->hubrise_option_ref ?? '' }}"
                                            class="option-input"
                                            id="option_{{ $option->id }}_{{ $item->product_id }}">
                                        <label for="option_{{ $option->id }}_{{ $item->product_id }}"
                                            class="option-label">
                                            {{ $optionTitle }}
                                        </label>
                                        @if ($item->override_price > 0)
                                            <span
                                                class="option-price">+£{{ number_format($item->override_price, 2) }}</span>
                                        @endif
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @empty
                @endforelse
            </div>

        </div>

        <div class="product-modal-footer">
            <div class="quantity-control">
                <button type="button" class="qty-btn qty-minus" aria-label="Decrease quantity">−</button>
                <input type="number" id="quantity" value="1" min="1" class="qty-input" aria-label="Quantity">
                <button type="button" class="qty-btn qty-plus" aria-label="Increase quantity">+</button>
            </div>
            <div class="price-section">
                <span class="price-label">Total Price</span>
                <span id="totalPrice" class="price-value"
                    data-base-price="{{ number_format($defaultVariantPrice, 2, '.', '') }}">£{{ number_format($defaultVariantPrice, 2) }}</span>
            </div>
            <button type="submit" class="btn-add-order addToOrderBtn">Add to Order</button>
        </div>
    </div>
</form>
