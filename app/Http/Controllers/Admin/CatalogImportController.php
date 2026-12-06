<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Catalog\CatalogImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Throwable;

class CatalogImportController extends Controller
{
    public function index()
    {
        return view('admin.catalog.import');
    }

    public function preview(Request $request, CatalogImportService $service)
    {
        $request->validate([
            'catalog_file' => 'required|file|max:20480',
        ]);

        $file = $request->file('catalog_file');

        if (!$file || strtolower((string) $file->getClientOriginalExtension()) !== 'json') {
            return back()->with('error', 'Please upload a .json file.');
        }

        $path = $file->store('catalog-imports', 'local');
        $absolutePath = Storage::disk('local')->path($path);
        $options = $this->optionsFromRequest($request);

        try {
            $result = $service->run($absolutePath, $options, true);
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);

            return back()->with('error', 'Import preview failed: ' . $e->getMessage());
        }

        session([
            'catalog_import' => [
                'path' => $path,
                'file_name' => $file->getClientOriginalName(),
                'options' => $options,
            ],
        ]);

        return view('admin.catalog.preview', [
            'result' => $result,
            'options' => $options,
            'fileName' => $file->getClientOriginalName(),
        ]);
    }

    public function apply(CatalogImportService $service)
    {
        $data = session('catalog_import');

        if (!$data || empty($data['path']) || !Storage::disk('local')->exists($data['path'])) {
            return redirect()
                ->route('admin.catalog.import')
                ->with('error', 'The preview has expired. Please upload the JSON file again.');
        }

        $absolutePath = Storage::disk('local')->path($data['path']);

        try {
            $result = $service->run($absolutePath, $data['options'] ?? [], false);
        } catch (Throwable $e) {
            return redirect()
                ->route('admin.catalog.import')
                ->with('error', 'Import failed: ' . $e->getMessage());
        }

        Storage::disk('local')->delete($data['path']);
        session()->forget('catalog_import');

        $message = sprintf(
            'Catalog imported. %d products matched, %d added, %d switched off; %d option groups and %d options added.',
            $result['products']['matched'],
            $result['products']['added'],
            $result['products']['disabled'],
            $result['options']['groups_created'],
            $result['options']['items_created']
        );

        return redirect()->route('allproducts')->with('success', $message);
    }

    public function cancel()
    {
        $data = session('catalog_import');

        if ($data && !empty($data['path'])) {
            Storage::disk('local')->delete($data['path']);
        }

        session()->forget('catalog_import');

        return redirect()->route('allproducts')->with('success', 'Catalog import cancelled.');
    }

    private function optionsFromRequest(Request $request): array
    {
        return [
            'activate_products' => $request->boolean('activate_products'),
            'disable_missing' => $request->boolean('disable_missing'),
            'sync_options' => $request->boolean('sync_options'),
            'deactivate_options' => $request->boolean('deactivate_options'),
            'update_prices' => $request->boolean('update_prices'),
            'update_skus' => $request->boolean('update_skus'),
            'update_categories' => $request->boolean('update_categories'),
        ];
    }
}
