@extends('admin.pages.master')
@section('title', 'Import Catalog JSON')
@section('content')
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-xl-9">
                <div class="card">
                    <div class="card-header align-items-center d-flex">
                        <h4 class="card-title mb-0 flex-grow-1">Import Product Catalog</h4>
                        <a href="{{ route('allproducts') }}" class="btn btn-sm btn-light">Back to Products</a>
                    </div>
                    <div class="card-body">
                        <div class="alert alert-info">
                            Upload a HubRise catalog JSON file. Nothing is changed until you review the preview
                            and click <strong>Apply Import</strong>.
                        </div>

                        <form action="{{ route('admin.catalog.import.preview') }}" method="POST"
                            enctype="multipart/form-data">
                            @csrf

                            <div class="mb-4">
                                <label class="form-label fw-semibold">Catalog JSON file <span
                                        class="text-danger">*</span></label>
                                <input type="file" name="catalog_file" class="form-control" accept=".json,application/json"
                                    required>
                                <small class="text-muted">Maximum size: 20 MB.</small>
                            </div>

                            <h5 class="mb-3">Import rules</h5>

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="activate_products"
                                            id="activate_products" value="1" checked>
                                        <label class="form-check-label" for="activate_products">
                                            Activate products that are in the JSON
                                        </label>
                                    </div>
                                    <small class="text-muted d-block ms-4">Matched and new products get status = 1.</small>
                                </div>

                                <div class="col-md-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="disable_missing"
                                            id="disable_missing" value="1" checked>
                                        <label class="form-check-label" for="disable_missing">
                                            Switch off products that are not in the JSON
                                        </label>
                                    </div>
                                    <small class="text-muted d-block ms-4">The catalog is the source of truth for
                                        the website menu: any active product not in the JSON — including products
                                        created by hand in admin — is hidden from the menu. Nothing is deleted, and
                                        products used inside options keep working. The preview lists every product
                                        that will be switched off before you apply.</small>
                                </div>

                                <div class="col-md-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="sync_options"
                                            id="sync_options" value="1" checked>
                                        <label class="form-check-label" for="sync_options">
                                            Import option groups and options
                                        </label>
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="deactivate_options"
                                            id="deactivate_options" value="1" checked>
                                        <label class="form-check-label" for="deactivate_options">
                                            Hide old options that are not in the JSON
                                        </label>
                                    </div>
                                    <small class="text-muted d-block ms-4">Old options are kept in the database, only
                                        hidden on the website.</small>
                                </div>

                                <div class="col-md-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="update_prices"
                                            id="update_prices" value="1" checked>
                                        <label class="form-check-label" for="update_prices">
                                            Update prices of matched products
                                        </label>
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="update_skus"
                                            id="update_skus" value="1" checked>
                                        <label class="form-check-label" for="update_skus">
                                            Update SKU references of matched products
                                        </label>
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="update_categories"
                                            id="update_categories" value="1" checked>
                                        <label class="form-check-label" for="update_categories">
                                            Update product and category names from the JSON
                                        </label>
                                    </div>
                                </div>
                            </div>

                            <div class="d-flex gap-2 mt-4">
                                <button type="submit" class="btn btn-primary">
                                    <i class="ri-eye-line align-bottom me-1"></i> Preview Import
                                </button>
                                <a href="{{ route('allproducts') }}" class="btn btn-light">Cancel</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
