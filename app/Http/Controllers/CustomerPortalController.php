<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Calculation\BillingCalculationException;
use App\Http\Requests\CustomerPortal\CatalogIndexRequest;
use App\Http\Requests\CustomerPortal\DocumentIndexRequest;
use App\Http\Requests\CustomerPortal\QuotePreviewRequest;
use App\Http\Requests\CustomerPortal\UpdateProfileRequest;
use App\Mail\CustomerPortalVerificationMail;
use App\Models\Category;
use App\Models\CustomerPortalAccount;
use App\Models\CustomerPortalSession;
use App\Models\Document;
use App\Models\Partner;
use App\Services\AuthorizedInvoiceArtifacts;
use App\Services\CustomerPortalService as PortalData;
use App\Services\Auth\WebAuthCookies;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class CustomerPortalController extends Controller
{
    public function __construct(private readonly WebAuthCookies $webCookies) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identification' => ['required', 'string', 'min:10', 'max:32'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed'],
        ]);
        $identification = $this->normalizeIdentification($data['identification']);
        $email = Str::lower(trim($data['email']));
        if (CustomerPortalAccount::query()->where('identification', $identification)->orWhere('email', $email)->exists()) {
            return response()->json(['message' => 'Ya existe una cuenta con esa identificación o correo.'], 422);
        }
        $eligible = Partner::withoutGlobalScopes()->where('active', true)
            ->where('identification', $identification)->whereRaw('LOWER(email) = ?', [$email])
            ->where(fn (Builder $query) => $query->where('type', 'customer')
                ->orWhereHas('roles', fn (Builder $roles) => $roles->where('role', 'customer')))
            ->limit(2)->get();
        if ($eligible->count() !== 1) {
            return response()->json(['message' => 'La identificación y el correo no coinciden con un cliente registrado.'], 422);
        }

        $plainToken = Str::random(64);
        $account = CustomerPortalAccount::query()->create([
            'partner_id' => $eligible->first()->id,
            'identification' => $identification, 'email' => $email, 'password' => $data['password'],
            'verification_token_hash' => hash('sha256', $plainToken), 'verification_expires_at' => now()->addMinutes(60),
        ]);
        $this->sendAccountVerification($account, $plainToken);

        return response()->json(['message' => 'Cuenta creada. Revisa tu correo para confirmarla antes de iniciar sesión.'], 201);
    }

    public function verifyEmail(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:64']]);
        $account = CustomerPortalAccount::query()->where('verification_token_hash', hash('sha256', $data['token']))
            ->whereNull('email_verified_at')->where('verification_expires_at', '>', now())->first();
        if (! $account) {
            return response()->json(['message' => 'El enlace no es válido, ya fue usado o expiró.'], 422);
        }
        $account->forceFill(['email_verified_at' => now(), 'verification_token_hash' => null, 'verification_expires_at' => null])->save();

        return response()->json(['message' => 'Correo confirmado. Ya puedes iniciar sesión.']);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $account = CustomerPortalAccount::query()->with('partner')->where('email', Str::lower(trim($data['email'])))->first();
        if (! $account || ! $account->partner?->active || ! Hash::check($data['password'], $account->password)) {
            return response()->json(['message' => 'Las credenciales no son correctas.'], 422);
        }
        if (! $account->email_verified_at) {
            return response()->json(['message' => 'Confirma tu correo antes de iniciar sesión.'], 403);
        }

        $accessToken = Str::random(80);
        $refreshToken = Str::random(80);
        $session = CustomerPortalSession::query()->create([
            'customer_portal_account_id' => $account->id, 'identification' => $account->identification, 'email' => $account->email,
            'verification_token_hash' => hash('sha256', Str::random(64)), 'verification_expires_at' => now(), 'verified_at' => now(),
            'access_token_hash' => hash('sha256', $accessToken),
            'refresh_token_hash' => hash('sha256', $refreshToken),
            'session_expires_at' => now()->addMinutes((int) config('auth.customer_portal_session_minutes', 480)),
            'refresh_expires_at' => now()->addDays((int) config('auth.customer_portal_refresh_days', 30)),
        ]);
        $account->forceFill(['last_login_at' => now()])->save();

        return $this->portalAuthResponse(
            $request,
            $session,
            $this->sessionResponse($session, $accessToken, $refreshToken),
        );
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);
        $account = CustomerPortalAccount::query()->where('email', Str::lower(trim($data['email'])))->whereNull('email_verified_at')->first();
        if ($account) {
            $plainToken = Str::random(64);
            $account->forceFill(['verification_token_hash' => hash('sha256', $plainToken), 'verification_expires_at' => now()->addMinutes(60)])->save();
            $this->sendAccountVerification($account, $plainToken);
        }

        return response()->json(['message' => 'Si existe una cuenta pendiente, enviaremos un nuevo enlace.'], 202);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->attributes->get('customerPortalSession')?->delete();

        if ($this->webCookies->isCookieTransport($request)) {
            return $this->webCookies->clearPortalTokens(response()->json(['message' => 'Sesión cerrada.']));
        }

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    public function refresh(Request $request): JsonResponse
    {
        $webTransport = $this->webCookies->isCookieTransport($request);
        if ($webTransport) {
            $plainRefreshToken = $this->webCookies->portalRefreshToken($request);
            if (! $plainRefreshToken) {
                return $this->webCookies->clearPortalTokens(response()->json(['message' => 'La sesión del portal expiró. Inicia sesión nuevamente.'], 401));
            }
        } else {
            $data = $request->validate(['refresh_token' => ['required', 'string', 'size:80']]);
            $plainRefreshToken = $data['refresh_token'];
        }

        $response = DB::transaction(function () use ($plainRefreshToken): ?array {
            $session = CustomerPortalSession::query()
                ->with('account')
                ->where('refresh_token_hash', hash('sha256', $plainRefreshToken))
                ->where('refresh_expires_at', '>', now())
                ->lockForUpdate()
                ->first();
            if (! $session || ! $session->account?->email_verified_at) {
                return null;
            }

            $accessToken = Str::random(80);
            $refreshToken = Str::random(80);
            $session->forceFill([
                'access_token_hash' => hash('sha256', $accessToken),
                'refresh_token_hash' => hash('sha256', $refreshToken),
                'session_expires_at' => now()->addMinutes((int) config('auth.customer_portal_session_minutes', 480)),
                'refresh_expires_at' => now()->addDays((int) config('auth.customer_portal_refresh_days', 30)),
                'last_used_at' => now(),
            ])->save();

            return [
                'session' => $session,
                'payload' => $this->sessionResponse($session, $accessToken, $refreshToken),
            ];
        }, 3);

        if ($response) {
            return $this->portalAuthResponse($request, $response['session'], $response['payload']);
        }

        if ($webTransport) {
            return $this->webCookies->clearPortalTokens(response()->json(['message' => 'La sesión del portal no puede renovarse.'], 401));
        }

        return $response
            ? response()->json($response)
            : response()->json(['message' => 'La sesión del portal no puede renovarse.'], 401);
    }

    public function me(Request $request): JsonResponse
    {
        $session = $request->attributes->get('customerPortalSession');

        return response()->json(['data' => $this->serializeAccount($session->account)]);
    }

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

    public function dashboard(Request $request, PortalData $portal): JsonResponse
    {
        return response()->json(['data' => $portal->dashboard($this->partner($request))]);
    }

    public function document(Request $request, string $document, PortalData $portal, AuthorizedInvoiceArtifacts $artifacts): JsonResponse
    {
        $invoice = $portal->document($this->partner($request), $document);
        $data = $portal->serializeDocument($invoice, true);
        if ($invoice->type === 'invoice') {
            try {
                $data['ride'] = $artifacts->rideData($invoice);
            } catch (\RuntimeException) {
                $data['ride'] = null;
            }
        }

        return response()->json(['data' => $data]);
    }

    public function documentHistory(DocumentIndexRequest $request, PortalData $portal): JsonResponse
    {
        $documents = $portal->paginateDocuments($this->partner($request), $request->validated());

        return response()->json(['data' => collect($documents->items())->map(fn (Document $document) => $portal->serializeDocument($document))->values(), 'meta' => $this->pagination($documents)]);
    }

    public function payments(Request $request, PortalData $portal): JsonResponse
    {
        $payments = $portal->paginatePayments($this->partner($request), min(max($request->integer('per_page', 20), 1), 50));

        return response()->json(['data' => collect($payments->items())->map(fn ($payment) => ['id' => $payment->id, 'date' => $payment->payment_date?->toIso8601String(), 'amount' => (string) $payment->amount, 'currency' => $payment->currency, 'entry_type' => $payment->entry_type, 'method' => $payment->paymentMethod?->name ?? $payment->method, 'reference' => $payment->reference, 'document' => $payment->document ? ['id' => $payment->document->id, 'number' => $payment->document->number] : null])->values(), 'meta' => $this->pagination($payments)]);
    }

    public function profile(Request $request): JsonResponse
    {
        $partner = $this->partner($request);

        return response()->json(['data' => $this->serializeProfile($request, $partner)]);
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $partner = $this->partner($request);
        $partner->forceFill($request->safe()->only(['email', 'phone', 'address']))->save();

        return response()->json(['message' => 'Datos de contacto actualizados.', 'data' => $this->serializeProfile($request, $partner->refresh())]);
    }

    public function categories(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $categories = Category::withoutGlobalScopes()->where('company_id', $partner->company_id)->where('active', true)
            ->whereHas('products', fn (Builder $q) => $q->withoutGlobalScopes()->where('active', true))->orderBy('name')->get(['id', 'name']);

        return response()->json(['data' => $categories]);
    }

    public function products(CatalogIndexRequest $request, PortalData $portal): JsonResponse
    {
        $filters = $request->validated();
        $partner = $this->partner($request);
        $query = $portal->productsQuery($partner);
        $query->when($filters['search'] ?? null, fn (Builder $q, string $value) => $q->where(fn (Builder $nested) => $nested->where('name', 'ilike', "%{$value}%")->orWhere('sku', 'ilike', "%{$value}%")))
            ->when($filters['category_id'] ?? null, fn (Builder $q, string $value) => $q->where('category_id', $value));
        $products = $query->orderBy('name')->paginate((int) ($filters['per_page'] ?? 24));

        return response()->json(['data' => collect($products->items())->map(fn ($product) => $portal->serializeProduct($product, $partner))->values(), 'meta' => $this->pagination($products)]);
    }

    public function product(Request $request, string $product, PortalData $portal): JsonResponse
    {
        $partner = $this->partner($request);

        return response()->json(['data' => $portal->serializeProduct($portal->catalogProduct($partner, $product), $partner)]);
    }

    public function quotePreview(QuotePreviewRequest $request, PortalData $portal): JsonResponse
    {
        try {
            return response()->json(['data' => $portal->previewQuote($this->partner($request), $request->validated('items'))]);
        } catch (BillingCalculationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function ride(Request $request, string $document, AuthorizedInvoiceArtifacts $artifacts): Response
    {
        $invoice = $this->resolveCustomerDocument($request, $document);

        return response($artifacts->ridePdf($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="RIDE-'.$this->invoiceNumber($invoice).'.pdf"',
        ]);
    }

    public function xml(Request $request, string $document, AuthorizedInvoiceArtifacts $artifacts): Response
    {
        $invoice = $this->resolveCustomerDocument($request, $document);

        return response($artifacts->authorizedXml($invoice), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="XML-'.$this->invoiceNumber($invoice).'.xml"',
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

        return response($artifacts->ridePdf($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="RIDE-'.$this->invoiceNumber($invoice).'.pdf"',
        ]);
    }

    public function finalConsumerXml(Request $request, AuthorizedInvoiceArtifacts $artifacts): Response
    {
        $invoice = $this->finalConsumerInvoice($request);

        return response($artifacts->authorizedXml($invoice), 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    private function partner(Request $request): Partner
    {
        return $request->attributes->get('customerPortalPartner');
    }

    private function pagination($paginator): array
    {
        return ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()];
    }

    private function serializeProfile(Request $request, Partner $partner): array
    {
        return ['name' => $partner->name, 'identification_type' => $partner->identification_type, 'identification' => $partner->identification, 'email' => $partner->email, 'phone' => $partner->phone, 'address' => $partner->address, 'access_email' => $request->attributes->get('customerPortalAccount')->email, 'company' => ['name' => $partner->company?->name]];
    }

    private function resolveCustomerDocument(Request $request, string $documentId): Document
    {
        $partner = $this->partner($request);

        return Document::withoutGlobalScopes()
            ->where('company_id', $partner->company_id)
            ->where('partner_id', $partner->id)
            ->where('type', 'invoice')
            ->where('sri_status', 'authorized')
            ->where('status', 'authorized')
            ->where('is_final_consumer', false)
            ->with(['company', 'partner'])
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

    private function invoiceNumber(Document $document): string
    {
        $number = trim((string) $document->number);
        if (preg_match('/^\d{3}-\d{3}-\d{9}$/', $number) === 1) {
            return $number;
        }

        return sprintf('%03d-%03d-%09d', $document->establishment, $document->emission_point, $number);
    }

    private function sendAccountVerification(CustomerPortalAccount $account, string $plainToken): void
    {
        $url = rtrim((string) config('app.frontend_url'), '/').'/portal/verify?token='.urlencode($plainToken);
        Mail::to($account->email)->send(new CustomerPortalVerificationMail($url));
    }

    private function sessionResponse(CustomerPortalSession $session, string $accessToken, string $refreshToken): array
    {
        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_at' => $session->session_expires_at?->toIso8601String(),
            'customer' => $this->serializeAccount($session->account),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function portalAuthResponse(Request $request, CustomerPortalSession $session, array $payload): JsonResponse
    {
        if (! $this->webCookies->isCookieTransport($request)) {
            return response()->json($payload);
        }

        $accessToken = (string) $payload['access_token'];
        $refreshToken = (string) $payload['refresh_token'];
        unset($payload['access_token'], $payload['refresh_token']);
        $response = response()->json($payload);

        return $this->webCookies->attachPortalTokens(
            $response,
            $accessToken,
            $refreshToken,
            max(1, (int) now()->diffInMinutes($session->session_expires_at)),
            max(1, (int) now()->diffInMinutes($session->refresh_expires_at)),
        );
    }

    private function serializeAccount(CustomerPortalAccount $account): array
    {
        return [
            'id' => $account->id,
            'identification' => $account->identification,
            'email' => $account->email,
            'email_verified_at' => $account->email_verified_at?->toIso8601String(),
        ];
    }
}
