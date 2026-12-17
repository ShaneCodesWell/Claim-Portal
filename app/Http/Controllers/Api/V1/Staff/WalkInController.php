<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Enums\ClaimSource;
use App\Exceptions\ClaimRuleException;
use App\Http\Controllers\Api\V1\Concerns\FailsWithApiError;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PolicyResource;
use App\Http\Resources\Api\V1\StaffClaimResource;
use App\Http\Resources\Api\V1\StaffCustomerResource;
use App\Models\Claim;
use App\Models\Customer;
use App\Models\Policy;
use App\Models\User;
use App\Services\ClaimNotificationService;
use App\Services\ClaimService;
use App\Support\ApiResponse;
use App\Support\ClaimFormSchema;
use App\Support\PolicyRisks;
use App\Support\Sandbox;
use App\Support\StaffAccess;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

#[Group('Staff - Walk-in claims', weight: 24)]
class WalkInController extends Controller
{
    use FailsWithApiError;

    private const DETAIL = [
        'customer',
        'policy',
        'branch',
        'assignedTo',
        'surveyor',
        'committeeDecidedBy',
        'documents',
        'activities.user',
        'activities.customer',
        'activities.agent',
        'infoRequests.requester',
    ];

    public function __construct(
        private ClaimService $claims,
        private ClaimNotificationService $notifications,
    ) {}

    /**
     * Find a customer
     *
     * Searches name, phone, customer code and policy number (at least 3 characters).
     */
    public function customers(Request $request)
    {
        $staff = $this->handler($request);

        $data = $request->validate([
            'search'   => ['required', 'string', 'min:3', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $term   = trim($data['search']);
        $like   = '%' . addcslashes($term, '\%_') . '%';
        $digits = preg_replace('/\D/', '', $term);

        Log::info('Staff API customer search', ['staff_id' => $staff->id, 'length' => strlen($term)]);

        $customers = $this->customerQuery()
            ->where(function ($q) use ($like, $digits) {
                $q->where('name', 'ilike', $like)
                    ->orWhere('genova_customer_code', 'ilike', $like)
                    ->orWhere('glims_customer_code', 'ilike', $like)
                    ->orWhereHas('policies', fn($p) => $p->where('policy_number', 'ilike', $like));

                if (strlen($digits) >= 5) {
                    $q->orWhere('phone', 'like', '%' . $digits . '%');
                }
            })
            ->withCount('policies')
            ->orderBy('name')
            ->paginate($request->integer('per_page', 15))->withQueryString();

        return StaffCustomerResource::collection($customers);
    }

    /** Policies of a customer, including expired ones */
    public function policies(Request $request, int $customer)
    {
        $this->handler($request);

        $customer = $this->customerQuery()->findOrFail($customer);

        return PolicyResource::collection(
            Policy::where('customer_id', $customer->id)
                ->orderByRaw('end_date DESC NULLS LAST')->orderByDesc('id')
                ->paginate($request->integer('per_page', 15))->withQueryString()
        );
    }

    /**
     * File a claim for a walk-in customer
     *
     * Same fields and rules as the customer `POST /claims`, for a policy that belongs to the customer you name.
     * Send an `Idempotency-Key` header to make retries safe.
     *
     * @status 201
     * @response \App\Http\Resources\Api\V1\StaffClaimResource
     */
    public function store(Request $request)
    {
        $staff = $this->handler($request);
        $docs  = config('claim_forms.documents');

        $data = $request->validate([
            'customer_id' => ['required', 'integer'],
            'policy_id'   => ['required', 'integer'],
            'risk_id'     => ['nullable', 'string', 'max:50'],
            'claim_type'  => ['required', Rule::in(ClaimFormSchema::types())],
            /**
             * The claim fields. See "Claim forms" in the overview.
             *
             * @var array<string, mixed>
             */
            'form_data'   => ['required', 'array'],
            'note'        => ['nullable', 'string', 'max:1000'],
            'documents'   => ['nullable', 'array', 'max:' . $docs['max_files']],
            'documents.*' => ['file', 'max:' . $docs['max_size_kb'], 'mimes:' . implode(',', $docs['accepted'])],
        ]);

        $idem = $request->header('Idempotency-Key');

        if ($idem !== null && (strlen($idem) < 8 || strlen($idem) > 100)) {
            $this->fail('invalid_idempotency_key', 'Idempotency-Key must be 8 to 100 characters.');
        }

        $cacheKey = $idem ? 'api-idem:staff:' . $staff->id . ':' . hash('sha256', $idem) : null;

        try {
            if (! $cacheKey) {
                return $this->created($this->submit($request, $staff, $data));
            }

            return Cache::lock($cacheKey . ':lock', 30)->block(10, function () use ($request, $staff, $data, $cacheKey) {
                if ($id = Cache::get($cacheKey)) {
                    $existing = Claim::where('initiated_by', $staff->id)->find($id);

                    if ($existing) {
                        return $this->created($existing->load(self::DETAIL), 200)->header('Idempotent-Replay', 'true');
                    }
                }

                $claim = $this->submit($request, $staff, $data);
                Cache::put($cacheKey, $claim->id, now()->addDay());

                return $this->created($claim);
            });
        } catch (LockTimeoutException) {
            return ApiResponse::error('request_in_progress', 'A request with this Idempotency-Key is still running.', 409);
        }
    }

    // ── internals ─────────────────────────────────────────────────────────

    private function handler(Request $request): User
    {
        $user = $request->user();

        if (! StaffAccess::canHandle($user)) {
            $this->fail('forbidden_role', 'Your role cannot file or search for claims.', 403);
        }

        return $user;
    }

    /** In the sandbox, only the seeded test customers are visible */
    private function customerQuery()
    {
        return Customer::query()
            ->when(Sandbox::active(), fn($q) => $q->where('genova_customer_code', 'like', 'ECLTEST%'));
    }

    private function submit(Request $request, User $staff, array $data): Claim
    {
        $customer = $this->customerQuery()->findOrFail($data['customer_id']);
        $policy   = Policy::where('customer_id', $customer->id)->findOrFail($data['policy_id']);
        $type     = $data['claim_type'];

        if (ClaimFormSchema::fromClass($policy->business_class_name) !== $type) {
            $this->fail('claim_type_mismatch', 'claim_type does not match the policy class.');
        }

        if ($unknown = ClaimFormSchema::unknownFields($type, $data['form_data'])) {
            $this->fail('unknown_fields', 'form_data contains fields this form does not define: ' . implode(', ', $unknown) . '.');
        }

        Validator::make(['form_data' => $data['form_data']], ClaimFormSchema::rules($type))->validate();

        $formData = ClaimFormSchema::normalise($type, ClaimFormSchema::clean($type, $data['form_data']));

        $index   = PolicyRisks::index($policy);
        $riskRef = $data['risk_id'] ?? null;

        if ($type === 'motor' && count($index) > 1 && $riskRef === null) {
            $this->fail('risk_required', 'This is a fleet policy. Send the registration number of the vehicle as risk_id.');
        }

        if ($riskRef !== null) {
            $riskKey = $index[PolicyRisks::norm($riskRef)] ?? null;

            if ($riskKey === null) {
                $this->fail('invalid_risk', 'risk_id does not match a vehicle on this policy.');
            }
        } else {
            $riskKey = count($index) === 1 ? reset($index) : null;
        }

        $formData['declaration_date'] ??= today()->toDateString();

        $formData = array_merge(
            ['fullname' => $customer->name, 'email' => $customer->email, 'phone' => $customer->phone],
            $formData,
            ClaimFormSchema::serverFields($type, $policy, $riskKey),
        );

        if ($type === 'motor' && ($formData['driver_type'] ?? null) === 'self') {
            $formData['driver_fullname'] ??= $customer->name;
        }

        if ($riskKey !== null) {
            $formData['_risk_id'] = $riskKey;
        }

        try {
            $claim = $this->claims->register(
                customer: $customer,
                policy: $policy,
                claimType: $type,
                formData: $formData,
                source: ClaimSource::STAFF_PORTAL,
                riskId: $riskKey,
            );
        } catch (ClaimRuleException $e) {
            $this->fail($e->errorCode, $e->getMessage());
        }

        $claim->update(['initiated_by_staff' => true, 'initiated_by' => $staff->id]);

        $note = trim($data['note'] ?? '');

        $this->claims->logActivityPublic(
            claim: $claim,
            user: $staff,
            action: 'staff_initiated',
            note: "Claim initiated by {$staff->name} on behalf of {$customer->name}." . ($note ? " Staff note: {$note}" : ''),
            meta: ['on_behalf_of_customer_id' => $customer->id, 'initiated_by_staff_id' => $staff->id, 'channel' => 'api'],
        );

        if ($request->hasFile('documents')) {
            $this->claims->attachDocuments(
                claim: $claim,
                files: $request->file('documents'),
                uploadedBy: $staff,
                type: 'supporting',
            );
        }

        $this->notifications->notifyStaffInitiated($claim, $staff);

        return $claim->load(self::DETAIL);
    }

    private function created(Claim $claim, int $status = 201)
    {
        return (new StaffClaimResource($claim))->response()->setStatusCode($status);
    }
}
