<?php

namespace App\Http\Controllers;

use App\Support\ApiResponse;
use App\Services\BusinessNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class BusinessNotificationController extends Controller
{
    public function __construct(private readonly BusinessNotificationService $notifications) {}

    public function index(Request $request)
    {
        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $perPage = (int) ($data['per_page'] ?? 20);
        $allowedEvents = $this->notifications->allowedEvents($request->user());
        $query = DB::table('business_notifications')
            ->where('company_id', $request->user()->company_id)
            ->where('user_id', $request->user()->id)
            ->whereIn('event', $allowedEvents)
            ->where(fn ($builder) => $builder->where('show_in_system', true)->orWhere('browser_push', true));
        $unreadCount = (clone $query)->whereNull('read_at')->count();
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', (int) ($data['page'] ?? 1));

        return ApiResponse::success('Notificaciones', [
            'items' => $rows->items(),
            'unread_count' => $unreadCount,
            'total' => $rows->total(),
            'current_page' => $rows->currentPage(),
            'last_page' => $rows->lastPage(),
        ]);
    }

    public function read(Request $request, string $id)
    {
        DB::table('business_notifications')->where('id', $id)
            ->where('company_id', $request->user()->company_id)
            ->where('user_id', $request->user()->id)
            ->whereIn('event', $this->notifications->allowedEvents($request->user()))
            ->where(fn ($query) => $query->where('show_in_system', true)->orWhere('browser_push', true))
            ->update(['read_at' => now(), 'updated_at' => now()]);

        return ApiResponse::success('Notificación leída');
    }
}
