<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class LotExpiryNotificationService
{
    public function __construct(private BusinessPolicyService $policies, private BusinessNotificationService $notifications) {}

    public function run(): int
    {
        $count = 0;
        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $policy = $this->policies->forCompany((string) $companyId);
            if (($policy['notifications']['lot_expiring'] ?? []) === []) continue;
            $cutoff = now()->addDays($policy['lot_expiry_notice_days'])->toDateString();
            DB::table('inventory_lots')
                ->join('products', 'products.id', '=', 'inventory_lots.product_id')
                ->where('inventory_lots.company_id', $companyId)
                ->where('inventory_lots.quantity', '>', 0)
                ->whereNotNull('inventory_lots.expires_on')
                ->whereDate('inventory_lots.expires_on', '<=', $cutoff)
                ->orderBy('inventory_lots.id')
                ->select('inventory_lots.*', 'products.name as product_name')
                ->chunk(200, function ($lots) use ($companyId, &$count): void {
                    foreach ($lots as $lot) {
                        $this->notifications->publish((string) $companyId, 'lot_expiring',
                            'Lote próximo a vencer',
                            "{$lot->product_name}, lote {$lot->batch_code}: vence {$lot->expires_on}; quedan {$lot->quantity} unidades.",
                            "lot_expiring:{$lot->id}:{$lot->expires_on}",
                            ['product_id' => $lot->product_id, 'lot_id' => $lot->id]);
                        $count++;
                    }
                });
        }

        return $count;
    }
}
