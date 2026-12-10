@extends('admin.pages.master')
@section('title', 'Catalog Import Preview')
@section('content')
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-xxl-11">
                <div class="card">
                    <div class="card-header align-items-center d-flex flex-wrap gap-2">
                        <div class="flex-grow-1">
                            <h4 class="card-title mb-0">Catalog Import Preview</h4>
                            <small class="text-muted">{{ $fileName }}</small>
                        </div>
                        <span class="badge bg-warning text-dark">Dry run — nothing has been changed yet</span>
                    </div>
                    <div class="card-body">
                        @if (!empty($result['warnings']))
                            <div class="alert alert-warning">
                                <h6 class="alert-heading">Please read these warnings</h6>
                                <ul class="mb-0 ps-3">
                                    @foreach ($result['warnings'] as $warning)
                                        <li>{{ $warning }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        <div class="row g-3 mb-4">
                            <div class="col-md-4">
                                <div class="border rounded p-3 h-100">
                                    <div class="text-muted text-uppercase small mb-2">Categories</div>
                                    <div class="d-flex justify-content-between"><span>Matched</span><strong>{{ $result['categories']['matched'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>Renamed</span><strong>{{ $result['categories']['renamed'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>Created</span><strong>{{ $result['categories']['created'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>Switched off</span><strong>{{ $result['categories']['disabled'] }}</strong></div>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="border rounded p-3 h-100">
                                    <div class="text-muted text-uppercase small mb-2">Products</div>
                                    <div class="d-flex justify-content-between"><span>Matched / updated</span><strong>{{ $result['products']['matched'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>New products</span><strong>{{ $result['products']['added'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>Switched off</span><strong>{{ $result['products']['disabled'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>Needs review</span><strong>{{ $result['products']['ambiguous'] }}</strong></div>
                                    <hr class="my-2">
                                    <div class="d-flex justify-content-between"><span>Price changes</span><strong>{{ $result['products']['price_changes'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>SKU changes</span><strong>{{ $result['products']['sku_changes'] }}</strong></div>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="border rounded p-3 h-100">
                                    <div class="text-muted text-uppercase small mb-2">Options</div>
                                    <div class="d-flex justify-content-between"><span>Groups matched</span><strong>{{ $result['options']['groups_matched'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>Groups created</span><strong>{{ $result['options']['groups_created'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>Groups hidden</span><strong>{{ $result['options']['groups_deactivated'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>Options matched</span><strong>{{ $result['options']['items_matched'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>Options added</span><strong>{{ $result['options']['items_created'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>Options updated</span><strong>{{ $result['options']['items_updated'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>Options hidden</span><strong>{{ $result['options']['items_deactivated'] }}</strong></div>
                                    <div class="d-flex justify-content-between"><span>New option products</span><strong>{{ count($result['options']['source_products_created']) }}</strong></div>
                                </div>
                            </div>
                        </div>

                        <details class="mb-3" open>
                            <summary class="fw-semibold mb-2">Categories ({{ count($result['categories']['items']) }})</summary>
                            <div class="table-responsive" style="max-height: 320px; overflow-y: auto;">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Action</th>
                                            <th>Catalog ref</th>
                                            <th>Name</th>
                                            <th>Old name</th>
                                            <th>Visible</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($result['categories']['items'] as $item)
                                            <tr>
                                                <td>
                                                    @if ($item['action'] === 'created')
                                                        <span class="badge bg-success">Created</span>
                                                    @elseif ($item['action'] === 'disabled')
                                                        <span class="badge bg-secondary">Switched off</span>
                                                    @elseif ($item['action'] === 'renamed')
                                                        <span class="badge bg-info text-dark">Renamed</span>
                                                    @else
                                                        <span class="badge bg-primary">Matched</span>
                                                    @endif
                                                </td>
                                                <td>{{ $item['ref'] ?? '-' }}</td>
                                                <td>{{ $item['name'] }}</td>
                                                <td>{{ $item['old_name'] ?? '-' }}</td>
                                                <td>{{ $item['active'] ? 'Yes' : 'No' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>

                        <details class="mb-3" open>
                            <summary class="fw-semibold mb-2">Products matched / updated ({{ count($result['products']['matched_items']) }})</summary>
                            <div class="table-responsive" style="max-height: 420px; overflow-y: auto;">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Product</th>
                                            <th>Category</th>
                                            <th>Price</th>
                                            <th>SKU ref</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($result['products']['matched_items'] as $item)
                                            <tr>
                                                <td>{{ $item['title'] }}</td>
                                                <td>{{ $item['category'] }}</td>
                                                <td>
                                                    @if (abs($item['old_price'] - $item['new_price']) >= 0.001)
                                                        <span class="text-muted"><s>£{{ number_format($item['old_price'], 2) }}</s></span>
                                                        <strong>£{{ number_format($item['new_price'], 2) }}</strong>
                                                    @else
                                                        £{{ number_format($item['new_price'], 2) }}
                                                    @endif
                                                </td>
                                                <td>
                                                    @if ($item['old_sku'] !== $item['new_sku'])
                                                        <span class="text-muted"><s>{{ $item['old_sku'] ?: '-' }}</s></span>
                                                        <strong>{{ $item['new_sku'] ?: '-' }}</strong>
                                                    @else
                                                        {{ $item['new_sku'] ?: '-' }}
                                                    @endif
                                                </td>
                                                <td>{{ $item['status'] ? 'Active' : 'Off' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>

                        <details class="mb-3" open>
                            <summary class="fw-semibold mb-2">New products ({{ count($result['products']['added_items']) }})</summary>
                            <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Product</th>
                                            <th>Category</th>
                                            <th>Price</th>
                                            <th>SKU ref</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($result['products']['added_items'] as $item)
                                            <tr>
                                                <td>{{ $item['title'] }}</td>
                                                <td>{{ $item['category'] }}</td>
                                                <td>£{{ number_format($item['price'], 2) }}</td>
                                                <td>{{ $item['sku_ref'] ?: '-' }}</td>
                                                <td>{{ $item['status'] ? 'Active' : 'Off' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>

                        <details class="mb-3">
                            <summary class="fw-semibold mb-2">Products that will be switched off ({{ count($result['products']['disabled_items']) }})</summary>
                            <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>ID</th>
                                            <th>Product</th>
                                            <th>Category</th>
                                            <th>Source</th>
                                            <th>SKU ref</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($result['products']['disabled_items'] as $item)
                                            <tr>
                                                <td>{{ $item['id'] }}</td>
                                                <td>{{ $item['title'] }}</td>
                                                <td>{{ $item['category'] }}</td>
                                                <td>{{ ($item['source'] ?? 'manual') === 'hubrise' ? 'Catalog' : 'Created in admin' }}</td>
                                                <td>{{ $item['sku_ref'] ?: '-' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <small class="text-muted">This includes products created by hand in admin — the catalog
                                is the source of truth for the website menu. Nothing is deleted: switched-off
                                products are hidden from the menu but kept in the database, and products used as
                                options keep working inside option lists.</small>
                        </details>

                        @if (count($result['products']['ambiguous_items']))
                            <details class="mb-3" open>
                                <summary class="fw-semibold mb-2 text-warning">Needs manual review ({{ count($result['products']['ambiguous_items']) }})</summary>
                                @foreach ($result['products']['ambiguous_items'] as $item)
                                    <div class="border rounded p-2 mb-2">
                                        <div class="fw-semibold">{{ $item['title'] }}</div>
                                        <div class="small text-muted mb-1">More than one local product matches this
                                            catalog item. It was left unchanged and no duplicate was created.</div>
                                        <ul class="mb-0 ps-3">
                                            @foreach ($item['candidates'] as $candidate)
                                                <li>#{{ $candidate['id'] }} — {{ $candidate['title'] }} (SKU:
                                                    {{ $candidate['sku_ref'] ?: '-' }})</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endforeach
                            </details>
                        @endif

                        @if (count($result['options']['new_groups']))
                            <details class="mb-3">
                                <summary class="fw-semibold mb-2">New option groups ({{ count($result['options']['new_groups']) }})</summary>
                                <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                                    <table class="table table-sm table-bordered align-middle mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Product</th>
                                                <th>Option group</th>
                                                <th>Options</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($result['options']['new_groups'] as $group)
                                                <tr>
                                                    <td>{{ $group['product'] }}</td>
                                                    <td>{{ $group['group'] }}</td>
                                                    <td>{{ $group['items'] }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </details>
                        @endif

                        @if (count($result['options']['source_products_created']))
                            <details class="mb-3">
                                <summary class="fw-semibold mb-2">New hidden option products ({{ count($result['options']['source_products_created']) }})</summary>
                                <div class="table-responsive" style="max-height: 300px; overflow-y: auto;">
                                    <table class="table table-sm table-bordered align-middle mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Option product</th>
                                                <th>Used by</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($result['options']['source_products_created'] as $source)
                                                <tr>
                                                    <td>{{ $source['title'] }}</td>
                                                    <td>{{ $source['for'] }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <small class="text-muted">These products are created hidden (status = 0) and are only
                                    used inside option lists.</small>
                            </details>
                        @endif

                        <div class="alert alert-light border mt-4 mb-3">
                            <strong>Before you apply:</strong> this preview was calculated from the current database.
                            Applying the import recalculates the same rules at that moment. Products, options and
                            order history are never deleted.
                        </div>

                        <div class="d-flex flex-wrap gap-2">
                            <form action="{{ route('admin.catalog.import.apply') }}" method="POST">
                                @csrf
                                <button type="submit" class="btn btn-success">
                                    <i class="ri-check-line align-bottom me-1"></i> Apply Import
                                </button>
                            </form>

                            <form action="{{ route('admin.catalog.import.cancel') }}" method="POST">
                                @csrf
                                <button type="submit" class="btn btn-light">Cancel</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
