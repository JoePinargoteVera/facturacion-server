<?php

namespace App\Http\Controllers;

use App\Services\BusinessPolicyService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class BusinessPolicyController extends Controller
{
    public function show(Request $request, BusinessPolicyService $policies)
    {
        return ApiResponse::success('Decisiones empresariales', $policies->forCompany((string) $request->user()->company_id));
    }

    public function update(Request $request, BusinessPolicyService $policies)
    {
        $rules = [
            'allow_credit_sales' => ['required', 'boolean'],
            'price_mode' => ['required', Rule::in(['manual', 'automatic'])],
            'price_markup_percent' => ['nullable', 'numeric', 'between:0,999.99'],
            'consider_purchase_discount' => ['required', 'boolean'],
            'notifications' => ['required', 'array:price_suggestion,price_changed,low_stock,lot_expiring'],
            'lot_expiry_notice_days' => ['required', 'integer', 'between:1,365'],
        ];
        foreach (BusinessPolicyService::EVENTS as $event) {
            $rules["notifications.{$event}"] = ['present', 'array'];
            $rules["notifications.{$event}.*"] = ['distinct', Rule::in(BusinessPolicyService::CHANNELS)];
        }
        $data = $request->validate($rules);
        if (collect($data['notifications'])->flatten()->contains('push')
            && (! config('services.web_push.public_key') || ! config('services.web_push.private_key') || ! config('services.web_push.subject'))) {
            throw ValidationException::withMessages(['notifications' => 'Configura las claves VAPID para activar avisos push.']);
        }
        if (($data['price_mode'] === 'automatic' || count($data['notifications']['price_suggestion']) > 0)
            && ($data['price_markup_percent'] ?? null) === null) {
            throw ValidationException::withMessages([
                'price_markup_percent' => 'Define el porcentaje de recargo para automatizar o sugerir precios.',
            ]);
        }

        return ApiResponse::success('Decisiones empresariales actualizadas',
            $policies->save((string) $request->user()->company_id, $data));
    }
}
