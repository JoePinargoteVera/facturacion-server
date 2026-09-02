<?php

namespace App\Http\Controllers;

use App\Mail\CustomerPortalVerificationMail;
use App\Models\CustomerPortalSession;
use App\Models\Document;
use App\Models\Partner;
use App\Services\AuthorizedInvoiceArtifacts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class CustomerPortalController extends Controller
{
    public function requestAccess(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identification' => ['required', 'string', 'min:10', 'max:32'],
            'email' => ['required', 'email', 'max:255'],
        ]);
        $identification = $this->normalizeIdentification($data['identification']);
        $email = Str::lower(trim($data['email']));

        $hasEligibleCustomer = Partner::withoutGlobalScopes()
            ->where('active', true)
            ->where('identification', $identification)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereHas('documents', fn (Builder $query) => $query
                ->withoutGlobalScopes()
                ->where('type', 'invoice')
                ->where('sri_status', 'authorized')
                ->where('status', 'authorized')
                ->where('is_final_consumer', false))
            ->exists();

        if ($hasEligibleCustomer) {
            $plainToken = Str::random(64);
            CustomerPortalSession::query()->create([
                'identification' => $identification,
                'email' => $email,
                'verification_token_hash' => hash('sha256', $plainToken),
                'verification_expires_at' => now()->addMinutes(60),
            ]);

            $url = rtrim((string) config('app.frontend_url'), '/')
                .'/portal/verify?token='.urlencode($plainToken);
            Mail::to($email)->queue(new CustomerPortalVerificationMail($url));
        }

        return response()->json([
            'message' => 'Si los datos coinciden, enviaremos un enlace de acceso válido durante 60 minutos.',
        ], 202);
    }

    public function verifyAccess(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:64']]);
        $session = CustomerPortalSession::query()
            ->where('verification_token_hash', hash('sha256', $data['token']))
            ->whereNull('verified_at')
            ->where('verification_expires_at', '>', now())
            ->first();

        if (! $session) {
            return response()->json(['message' => 'El enlace no es válido, ya fue usado o expiró.'], 422);
        }

        $accessToken = Str::random(80);
        $session->forceFill([
            'verified_at' => now(),
            'access_token_hash' => hash('sha256', $accessToken),
            'session_expires_at' => now()->addMinutes((int) config('auth.customer_portal_session_minutes', 480)),
        ])->save();

        return response()->json([
            'access_token' => $accessToken,
            'expires_at' => $session->session_expires_at?->toIso8601String(),
        ]);
    }

    public function documents(Request $request): JsonResponse
    {
        $session = $request->attributes->get('customerPortalSession');
        $documents = $this->customerDocuments($session->identification, $session->email)
            ->orderByDesc('issue_date')
            ->paginate(min(max((int) $request->integer('per_page', 20), 1), 50));

        return response()->json([
            'data' => collect($documents->items())->map(fn (Document $document) => $this->serializeDocument($document)),
            'meta' => [
                'current_page' => $documents->currentPage(),
                'last_page' => $documents->lastPage(),
                'per_page' => $documents->perPage(),
                'total' => $documents->total(),
            ],
        ]);
    }

    public function ride(Request $request, string $document, AuthorizedInvoiceArtifacts $artifacts): Response
    {
        $invoice = $this->resolveCustomerDocument($request, $document);

        return response($artifacts->ridePdf($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="factura-'.$invoice->number.'-RIDE.pdf"',
        ]);
    }

    public function xml(Request $request, string $document, AuthorizedInvoiceArtifacts $artifacts): Response
    {
        $invoice = $this->resolveCustomerDocument($request, $document);

        return response($artifacts->authorizedXml($invoice), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="factura-'.$invoice->number.'-autorizado.xml"',
        ]);
    }

    public function verifyFinalConsumer(Request $request): JsonResponse
    {
        $invoice = $this->finalConsumerInvoice($request);

        return response()->json(['data' => $this->serializeDocument($invoice)]);
    }

    public function finalConsumerRide(Request $request, AuthorizedInvoiceArtifacts $artifacts): Response
    {
        $invoice = $this->finalConsumerInvoice($request);

        return response($artifacts->ridePdf($invoice), 200, ['Content-Type' => 'application/pdf']);
    }

    public function finalConsumerXml(Request $request, AuthorizedInvoiceArtifacts $artifacts): Response
    {
        $invoice = $this->finalConsumerInvoice($request);

        return response($artifacts->authorizedXml($invoice), 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    private function customerDocuments(string $identification, string $email): Builder
    {
        return Document::withoutGlobalScopes()
            ->where('type', 'invoice')
            ->where('sri_status', 'authorized')
            ->where('status', 'authorized')
            ->where('is_final_consumer', false)
            ->whereHas('partner', fn (Builder $query) => $query
                ->withoutGlobalScopes()
                ->where('identification', $identification)
                ->whereRaw('LOWER(email) = ?', [$email]))
            ->with(['company', 'partner']);
    }

    private function resolveCustomerDocument(Request $request, string $documentId): Document
    {
        $session = $request->attributes->get('customerPortalSession');

        return $this->customerDocuments($session->identification, $session->email)
            ->whereKey($documentId)
            ->firstOrFail();
    }

    private function finalConsumerInvoice(Request $request): Document
    {
        $data = $request->validate(['access_key' => ['required', 'digits:49']]);

        return Document::withoutGlobalScopes()
            ->where('access_key', $data['access_key'])
            ->where('type', 'invoice')
            ->where('is_final_consumer', true)
            ->where('sri_status', 'authorized')
            ->where('status', 'authorized')
            ->with(['company', 'partner'])
            ->firstOrFail();
    }

    private function serializeDocument(Document $document): array
    {
        return [
            'id' => $document->id,
            'number' => $document->number,
            'access_key' => $document->access_key,
            'issue_date' => optional($document->issue_date)->toDateString(),
            'authorization_date' => optional($document->sri_authorization_date)->toIso8601String(),
            'total' => (float) $document->total,
            'currency' => $document->currency,
            'issuer' => [
                'name' => $document->company?->name,
                'ruc' => $document->company?->ruc,
            ],
        ];
    }

    private function normalizeIdentification(string $value): string
    {
        return preg_replace('/[^0-9A-Za-z]/', '', trim($value)) ?: trim($value);
    }
}
