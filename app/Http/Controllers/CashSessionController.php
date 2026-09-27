<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Cash\CashMovementType;
use App\Domain\Cash\CashSessionStatus;
use App\Http\Requests\Cash\CloseCashSessionRequest;
use App\Http\Requests\Cash\OpenCashSessionRequest;
use App\Http\Requests\Cash\StoreCashMovementRequest;
use App\Http\Resources\CashMovementResource;
use App\Http\Resources\CashSessionResource;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Services\CashSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class CashSessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $sessions = CashSession::query()
            ->with(['register.warehouse', 'cashier:id,name', 'opener:id,name', 'closingRequester:id,name', 'closer:id,name', 'approver:id,name'])
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->query('status')))
            ->when($request->filled('cash_register_id'), fn ($query) => $query->where('cash_register_id', $request->query('cash_register_id')))
            ->latest('opened_at')->limit(200)->get();

        return response()->json(['data' => CashSessionResource::collection($sessions)->resolve()]);
    }

    public function current(Request $request, CashSessionService $service): JsonResponse
    {
        $session = $service->current($request->user(), $request->query('cash_register_id'));

        return response()->json(['data' => $session ? (new CashSessionResource($session))->resolve() : null]);
    }

    public function dashboard(Request $request, CashSessionService $service): JsonResponse
    {
        $filters = $request->validate([
            'cash_register_id' => ['nullable', 'uuid'],
            'user_id' => ['nullable', 'uuid'],
            'status' => ['nullable', 'in:open,closing,closed,cancelled'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $dashboard = $service->dashboard($request->user(), $filters);
        $dashboard['rows'] = collect($dashboard['rows'])->map(function (array $row): array {
            $row['session'] = (new CashSessionResource($row['session']))->resolve();

            return $row;
        })->values()->all();

        return response()->json(['data' => $dashboard]);
    }

    public function open(OpenCashSessionRequest $request, CashSessionService $service): JsonResponse
    {
        try {
            $register = CashRegister::query()->findOrFail($request->validated('cash_register_id'));
            $session = $service->open($register, $request->user(), $request->validated('opening_amount'), $request->validated('notes'));

            return response()->json(['message' => 'Caja abierta.', 'data' => (new CashSessionResource($session))->resolve()], 201);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function movement(StoreCashMovementRequest $request, CashSession $cashSession, CashSessionService $service): JsonResponse
    {
        $this->ensureAccessible($cashSession, $request);
        $type = CashMovementType::from($request->validated('type'));
        $permission = match ($type) {
            CashMovementType::CashIn, CashMovementType::Adjustment => 'cash.cash_in',
            CashMovementType::Withdrawal, CashMovementType::Deposit => 'cash.withdraw',
            default => 'cash.cash_out',
        };
        abort_unless($request->user()?->hasPermission($permission), 403);

        try {
            $movement = $service->addManualMovement(
                $cashSession,
                $type,
                $request->validated('amount'),
                $request->user(),
                $request->validated('reason'),
                $request->validated('reference'),
                $request->header('Idempotency-Key'),
            )->load('creator:id,name');

            return response()->json(['message' => 'Movimiento registrado.', 'data' => (new CashMovementResource($movement))->resolve()], 201);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function close(CloseCashSessionRequest $request, CashSession $cashSession, CashSessionService $service): JsonResponse
    {
        $this->ensureAccessible($cashSession, $request);
        try {
            $closed = $service->close(
                $cashSession,
                $request->validated('counted_cash'),
                $request->user(),
                $request->validated('notes'),
                $request->validated('count_breakdown', []),
                $request->validated('difference_reason'),
            );

            return response()->json([
                'message' => $closed->status === CashSessionStatus::Closing
                    ? 'Arqueo registrado. La diferencia requiere aprobación de un supervisor.'
                    : 'Turno cerrado.',
                'data' => (new CashSessionResource($closed))->resolve(),
            ], $closed->status === CashSessionStatus::Closing ? 202 : 200);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function approveClose(Request $request, CashSession $cashSession, CashSessionService $service): JsonResponse
    {
        $this->ensureAccessible($cashSession, $request, allowSupervisor: true);
        try {
            $closed = $service->approveClose($cashSession, $request->user());

            return response()->json(['message' => 'Diferencia aprobada y turno cerrado.', 'data' => (new CashSessionResource($closed))->resolve()]);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function report(Request $request, CashSession $cashSession, CashSessionService $service): JsonResponse
    {
        $this->ensureAccessible($cashSession, $request, allowSupervisor: true);
        $report = $service->report($cashSession);
        $report['session'] = (new CashSessionResource($report['session']))->resolve();

        return response()->json(['data' => $report]);
    }

    private function ensureAccessible(CashSession $session, Request $request, bool $allowSupervisor = false): void
    {
        abort_unless((string) $session->company_id === (string) $request->user()?->company_id, 404);
        $allowed = (string) $session->user_id === (string) $request->user()?->id
            || $request->user()?->isAdmin()
            || ($allowSupervisor && $request->user()?->hasPermission('cash.sessions.read'));
        abort_unless($allowed, 404);
    }
}
