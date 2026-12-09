<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Intervention\Image\Facades\Image;

class ImageController extends Controller
{
    private $allowedWidths = [480, 800, 1000, 1200];

    private $allowedExtensions = ['webp', 'jpg', 'jpeg', 'png'];

    private $publicFiles = ['burger.jpg', 'placeholder.webp', 'payment-icon.webp'];

    /**
     * Serve a resized (WebP) copy of an uploaded image.
     *
     * Resized copies are generated once and cached under uploads/resized/,
     * then served with a one-year immutable Cache-Control so repeat visits
     * (and the CDN) never hit PHP again.
     */
    public function resize(Request $request, $path)
    {
        $path = ltrim((string) $path, '/');
        $width = (int) $request->query('w', 800);

        if (! in_array($width, $this->allowedWidths, true)) {
            $width = 800;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $isPublicFile = in_array($path, $this->publicFiles, true);
        $inUploads = strpos($path, 'uploads/') === 0;

        if (! in_array($extension, $this->allowedExtensions, true)
            || (! $inUploads && ! $isPublicFile)
            || strpos($path, '..') !== false) {
            return redirect()->to(asset('placeholder.webp'));
        }

        $source = public_path($path);

        if (! is_file($source)) {
            return redirect()->to(asset('placeholder.webp'));
        }

        $realSource = realpath($source);
        $publicReal = realpath(public_path());

        if ($realSource === false || $publicReal === false
            || strpos($realSource, $publicReal) !== 0) {
            return redirect()->to(asset('placeholder.webp'));
        }

        $normalized = str_replace('\\', '/', $path);
        $cacheRelative = 'uploads/resized/' . $width . '/'
            . preg_replace('/\.[^.]+$/', '.webp', $normalized);
        $cacheFile = public_path($cacheRelative);

        if (! is_file($cacheFile)) {
            try {
                File::ensureDirectoryExists(dirname($cacheFile));

                $encoded = Image::make($realSource)
                    ->resize($width, null, function ($constraint) {
                        $constraint->aspectRatio();
                        $constraint->upsize();
                    })
                    ->encode('webp', 75);

                file_put_contents($cacheFile, (string) $encoded, LOCK_EX);
            } catch (\Throwable $e) {
                return redirect()->to(asset($path));
            }
        }

        return response()->file($cacheFile, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
