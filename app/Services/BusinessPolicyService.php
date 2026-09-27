<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BusinessPolicyService
{
    public const EVENTS = ['price_suggestion', 'price_changed', 'low_stock', 'lot_expiring'];

    public const CHANNELS = ['system', 'email', 'push'];

    public function defaults(): array
    {
        return [
            'allow_credit_sales' => false,
            'price_mode' => 'manual',
            'price_markup_percent' => null,
            'consider_purchase_discount' => false,
            'notifications' => [
                'price_suggestion' => [],
                'price_changed' => ['system'],
                'low_stock' => ['system'],
                'lot_expiring' => ['system'],
            ],
            'lot_expiry_notice_days' => 30,
        ];
    }

    public function forCompany(string $companyId): array
    {
        $stored = DB::table('settings')->where('company_id', $companyId)
            ->where('key', 'business_policy')->value('value');
        $decoded = is_string($stored) ? json_decode($stored, true) : null;
        if (! is_array($decoded)) $decoded = [];

        $defaults = $this->defaults();
        $notifications = $defaults['notifications'];
        foreach (self::EVENTS as $event) {
            if (isset($decoded['notifications'][$event]) && is_array($decoded['notifications'][$event])) {
                $notifications[$event] = array_values(array_intersect(self::CHANNELS, $decoded['notifications'][$event]));
            }
        }

        return [
            'allow_credit_sales' => (bool) DB::table('companies')->where('id', $companyId)->value('allow_credit_sales'),
            'price_mode' => in_array($decoded['price_mode'] ?? null, ['manual', 'automatic'], true)
                ? $decoded['price_mode'] : $defaults['price_mode'],
            'price_markup_percent' => $decoded['price_markup_percent'] ?? null,
            'consider_purchase_discount' => (bool) ($decoded['consider_purchase_discount'] ?? false),
            'notifications' => $notifications,
            'lot_expiry_notice_days' => (int) ($decoded['lot_expiry_notice_days'] ?? 30),
        ];
    }

    public function save(string $companyId, array $policy): array
    {
        $normalized = array_replace_recursive($this->forCompany($companyId), $policy);
        // replace_recursive merges numeric channel indexes; replace each selected event instead.
        foreach (self::EVENTS as $event) {
            if (array_key_exists($event, $policy['notifications'] ?? [])) {
                $normalized['notifications'][$event] = array_values($policy['notifications'][$event]);
            }
        }
        DB::transaction(function () use ($companyId, $normalized): void {
            DB::table('companies')->where('id', $companyId)->update([
                'allow_credit_sales' => $normalized['allow_credit_sales'], 'updated_at' => now(),
            ]);
            $stored = $normalized;
            unset($stored['allow_credit_sales']);
            DB::table('settings')->upsert([[
                'id' => (string) Str::uuid(), 'company_id' => $companyId, 'key' => 'business_policy',
                'value' => json_encode($stored, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]], ['company_id', 'key'], ['value', 'updated_at']);
        });

        return $normalized;
    }
}
