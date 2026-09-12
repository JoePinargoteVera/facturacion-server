<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductImage;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class ProductImageController extends Controller
{
    public function store(Request $request, string $product): JsonResponse
    {
        $data = $request->validate(['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'], 'alt_text' => ['nullable', 'string', 'max:160'], 'is_primary' => ['nullable', 'boolean']]);
        $image = DB::transaction(function () use ($product, $data, $request): ProductImage {
            $catalogProduct = Product::query()->whereKey($product)->lockForUpdate()->firstOrFail();
            if ($catalogProduct->images()->count() >= 5) {
                throw ValidationException::withMessages(['image' => 'Cada producto puede tener un máximo de cinco imágenes.']);
            }
            $primary = (bool) ($data['is_primary'] ?? false) || ! $catalogProduct->images()->exists();
            if ($primary) {
                $catalogProduct->images()->update(['is_primary' => false]);
            }
            $path = $request->file('image')->store("products/{$catalogProduct->id}", 'public');

            return $catalogProduct->images()->create(['company_id' => $catalogProduct->company_id, 'path' => $path, 'alt_text' => $data['alt_text'] ?? $catalogProduct->name, 'is_primary' => $primary, 'sort_order' => $catalogProduct->images()->max('sort_order') + 1]);
        }, 3);

        return ApiResponse::success('Imagen agregada.', $this->serialize($image), 201);
    }

    public function destroy(string $product, ProductImage $image): JsonResponse
    {
        $catalogProduct = Product::query()->whereKey($product)->firstOrFail();
        abort_unless($image->product_id === $catalogProduct->id && $image->company_id === $catalogProduct->company_id, 404);
        $wasPrimary = $image->is_primary;
        Storage::disk('public')->delete($image->path);
        $image->delete();
        if ($wasPrimary) {
            $catalogProduct->images()->first()?->update(['is_primary' => true]);
        }

        return ApiResponse::success('Imagen eliminada.');
    }

    private function serialize(ProductImage $image): array
    {
        return ['id' => $image->id, 'url' => $image->url, 'alt_text' => $image->alt_text, 'is_primary' => $image->is_primary, 'sort_order' => $image->sort_order];
    }
}
