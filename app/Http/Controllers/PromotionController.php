<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Promotion\SavePromotionRequest;
use App\Models\Category;
use App\Models\Festivity;
use App\Models\Product;
use App\Models\Promotion;
use App\Services\PromotionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PromotionController extends Controller
{
    public function index(Request $request, PromotionService $service): JsonResponse
    {
        $companyId = (string) $request->user()->company_id;

        return response()->json(['data' => [
            'enabled' => $service->enabled($companyId),
            'promotions' => Promotion::query()->where('company_id', $companyId)->with('festivity')->orderByDesc('created_at')->get(),
            'festivities' => Festivity::query()->where('company_id', $companyId)->orderBy('starts_on')->get(),
            'categories' => Category::query()->where('company_id', $companyId)->where('active', true)->orderBy('name')->get(['id', 'name']),
            'products' => Product::query()->where('company_id', $companyId)->where('active', true)->where('type', '!=', 'raw_material')->orderBy('name')->get(['id', 'name', 'category_id']),
        ]]);
    }

    public function today(Request $request, PromotionService $service): JsonResponse
    {
        $companyId = (string) $request->user()->company_id;
        $enabled = $service->enabled($companyId);
        if (! $enabled) {
            return response()->json(['enabled' => false, 'data' => []]);
        }
        $now = CarbonImmutable::now();
        $promotions = Promotion::query()->with('festivity')->where('company_id', $companyId)->where('active', true)
            ->whereDate('starts_at', '<=', $now->toDateString())->where('ends_at', '>=', $now)
            ->get()->filter(fn (Promotion $promotion): bool => (! $promotion->festivity_id || ($promotion->festivity?->active
                    && $promotion->festivity->starts_on->toDateString() <= $now->toDateString()
                    && $promotion->festivity->ends_on->toDateString() >= $now->toDateString()))
                && ($promotion->weekdays === null || in_array($now->dayOfWeekIso, $promotion->weekdays, false)));

        return response()->json(['enabled' => true, 'data' => $promotions
            ->map(fn (Promotion $promotion): array => [...$promotion->only([
                'id', 'name', 'description', 'scope', 'product_id', 'category_id', 'kind', 'value',
                'buy_quantity', 'get_quantity', 'starts_at', 'ends_at', 'weekdays', 'time_from', 'time_to',
            ]), 'active_now' => $service->inSchedule($promotion, $now) && $promotion->starts_at <= $now && $promotion->ends_at >= $now])->values()]);
    }

    public function setEnabled(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        DB::table('promotion_settings')->updateOrInsert(
            ['company_id' => $request->user()->company_id],
            ['enabled' => $data['enabled'], 'created_at' => now(), 'updated_at' => now()],
        );

        return response()->json(['data' => ['enabled' => (bool) $data['enabled']]]);
    }

    public function store(SavePromotionRequest $request): JsonResponse
    {
        $data = $request->validated();
        $promotion = Promotion::query()->create([...$data, 'company_id' => $request->user()->company_id]);

        return response()->json(['data' => $promotion], 201);
    }

    public function update(SavePromotionRequest $request, Promotion $promotion): JsonResponse
    {
        $this->assertCompany($request, $promotion->company_id);
        $promotion->update($request->validated());

        return response()->json(['data' => $promotion->fresh()]);
    }

    public function toggle(Request $request, Promotion $promotion): JsonResponse
    {
        $this->assertCompany($request, $promotion->company_id);
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $promotion->update($data);

        return response()->json(['data' => $promotion->fresh()]);
    }

    public function destroy(Request $request, Promotion $promotion): JsonResponse
    {
        $this->assertCompany($request, $promotion->company_id);
        $promotion->delete();

        return response()->json([], 204);
    }

    public function storeFestivity(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:1000'],
            'starts_on' => ['required', 'date'], 'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $festival = Festivity::query()->create([...$data, 'company_id' => $request->user()->company_id]);

        return response()->json(['data' => $festival], 201);
    }

    public function updateFestivity(Request $request, Festivity $festivity): JsonResponse
    {
        $this->assertCompany($request, $festivity->company_id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:1000'],
            'starts_on' => ['required', 'date'], 'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'active' => ['required', 'boolean'],
        ]);
        $festivity->update($data);

        return response()->json(['data' => $festivity->fresh()]);
    }

    private function assertCompany(Request $request, string $companyId): void
    {
        abort_unless($companyId === (string) $request->user()->company_id, 404);
    }
}
