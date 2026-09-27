<?php

namespace App\Services;

use App\Mail\BusinessEventMail;
use App\Jobs\SendBusinessWebPush;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

final class BusinessNotificationService
{
    private const EVENT_PERMISSIONS = [
        'price_suggestion' => 'products.update_price',
        'price_changed' => 'products.read',
        'low_stock' => 'inventory.read',
        'lot_expiring' => 'inventory.read',
    ];

    public function __construct(private BusinessPolicyService $policies) {}

    /** @return list<string> */
    public function allowedEvents(User $user): array
    {
        $user->loadMissing('roles.permissions');
        $roles = $user->roles->filter(fn ($role) => $role->active);
        if ($roles->contains(fn ($role) => strcasecmp($role->name, 'admin') === 0)) {
            return array_keys(self::EVENT_PERMISSIONS);
        }

        $permissions = $roles->flatMap(fn ($role) => $role->permissions)
            ->filter(fn ($permission) => $permission->active)
            ->pluck('name')->all();

        return array_keys(array_filter(self::EVENT_PERMISSIONS,
            fn (string $permission) => in_array($permission, $permissions, true)));
    }

    public function publish(string $companyId, string $event, string $title, string $body, string $dedupeKey, array $context = []): void
    {
        $channels = $this->policies->forCompany($companyId)['notifications'][$event] ?? [];
        if ($channels === []) return;

        $users = User::query()->where('company_id', $companyId)->where('active', true)
            ->with('roles.permissions')->get();
        foreach ($users as $user) {
            if (! in_array($event, $this->allowedEvents($user), true)) continue;
            $notificationId = (string) Str::uuid();
            $inserted = DB::table('business_notifications')->insertOrIgnore([
                'id' => $notificationId, 'company_id' => $companyId, 'user_id' => $user->id,
                'event' => $event, 'title' => $title, 'body' => $body,
                'context' => json_encode($context, JSON_THROW_ON_ERROR), 'dedupe_key' => $dedupeKey,
                'show_in_system' => in_array('system', $channels, true),
                'browser_push' => in_array('push', $channels, true),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted && in_array('email', $channels, true) && $user->email) {
                DB::afterCommit(fn () => Mail::to($user->email)->queue(new BusinessEventMail($title, $body)));
            }
            if ($inserted && in_array('push', $channels, true)) {
                DB::afterCommit(fn () => SendBusinessWebPush::dispatch($notificationId));
            }
        }
    }
}
