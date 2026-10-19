<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\ObjectStorage;
use App\Models\Product;
use App\Models\ProductImage;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ProductImageController extends Controller
{
    public function __construct(private readonly ObjectStorage $storage) {}

    public function store(Request $request, string $product): JsonResponse
    {
        $data = $request->validate(['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'], 'alt_text' => ['nullable', 'string', 'max:160'], 'is_primary' => ['nullable', 'boolean']]);
        $path = null;

        try {
            $image = DB::transaction(function () use ($product, $data, $request, &$path): ProductImage {
                $catalogProduct = Product::query()->whereKey($product)->lockForUpdate()->firstOrFail();
                if ($catalogProduct->images()->count() >= 5) {
                    throw ValidationException::withMessages(['image' => 'Cada producto puede tener un máximo de cinco imágenes.']);
                }
                $primary = (bool) ($data['is_primary'] ?? false) || ! $catalogProduct->images()->exists();
                if ($primary) {
                    $catalogProduct->images()->update(['is_primary' => false]);
                }
                $file = $request->file('image');
                $extension = strtolower((string) ($file->guessExtension() ?: $file->getClientOriginalExtension()));
                $candidatePath = "products/{$catalogProduct->company_id}/{$catalogProduct->id}/".(string) Str::uuid().($extension !== '' ? '.'.$extension : '');
                $path = $this->storage->put('public_images', $candidatePath, (string) file_get_contents($file->getRealPath()), $file->getMimeType() ?: 'application/octet-stream');

                return $catalogProduct->images()->create(['company_id' => $catalogProduct->company_id, 'path' => $path, 'alt_text' => $data['alt_text'] ?? $catalogProduct->name, 'is_primary' => $primary, 'sort_order' => $catalogProduct->images()->max('sort_order') + 1]);
            }, 3);
        } catch (\Throwable $exception) {
            if ($path !== null) {
                $this->storage->delete('public_images', $path);
            }

            throw $exception;
        }

        return ApiResponse::success('Imagen agregada.', $this->serialize($image), 201);
    }

    public function destroy(string $product, ProductImage $image): JsonResponse
    {
        $catalogProduct = Product::query()->whereKey($product)->firstOrFail();
        abort_unless($image->product_id === $catalogProduct->id && $image->company_id === $catalogProduct->company_id, 404);
        $wasPrimary = $image->is_primary;
        DB::transaction(function () use ($image, $wasPrimary, $catalogProduct): void {
            $image->delete();
            if ($wasPrimary) {
                $catalogProduct->images()->first()?->update(['is_primary' => true]);
            }
        });
        $this->storage->delete('public_images', $image->path);

        return ApiResponse::success('Imagen eliminada.');
    }

    private function serialize(ProductImage $image): array
    {
        return ['id' => $image->id, 'url' => $image->url, 'alt_text' => $image->alt_text, 'is_primary' => $image->is_primary, 'sort_order' => $image->sort_order];
    }
}
