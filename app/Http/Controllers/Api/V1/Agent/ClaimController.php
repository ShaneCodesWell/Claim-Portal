<?php

namespace App\Http\Controllers\Api\V1\Agent;

use App\Enums\ClaimSource;
use App\Enums\ClaimStatus;
use App\Exceptions\ClaimRuleException;
use App\Http\Controllers\Api\V1\Concerns\FailsWithApiError;
use App\Http\Controllers\Api\V1\Concerns\ResolvesAgentScope;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\AgentClaimResource;
use App\Http\Resources\Api\V1\AgentPolicyResource;
use App\Models\Agent;
use App\Models\Claim;
use App\Models\ClaimDocument;
use App\Models\Policy;
use App\Services\ClaimNotificationService;
use App\Services\ClaimService;
use App\Support\ApiResponse;
use App\Support\ClaimFormSchema;
use App\Support\PolicyRisks;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

#[Group('Intermediary', weight: 30)]
class ClaimController extends Controller
{
    use FailsWithApiError, ResolvesAgentScope;

    private const LOAD = ['policy', 'customer', 'pendingInfoRequest', 'documents', 'activities'];

    public function __construct(
        private ClaimService $claims,
        private ClaimNotificationService $notifications,
    ) {}

    // ── Policies ──────────────────────────────────────────────────────────

    /**
     * Find policies in your portfolio
     *
     * Send at least one of `policy_number`, `customer`, `phone` or `vehicle`.
     * Expired policies are included: a claim is allowed for an incident inside the policy period.
     */
    public function policies(Request $request)
    {
        $agent = $this->agent($request);

        $f = $request->validate([
            'policy_number' => ['nullable', 'string', 'min:2', 'max:100'],
            'customer'      => ['nullable', 'string', 'min:2', 'max:100'],
            'phone'         => ['nullable', 'string', 'min:5', 'max:20'],
            'vehicle'       => ['nullable', 'string', 'min:2', 'max:20'],
            'per_page'      => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        if (! array_filter(array_diff_key($f, ['per_page' => 1]))) {
            $this->fail('search_term_required', 'Send at least one of policy_number, customer, phone or vehicle.');
        }

        $like = fn(string $v) => '%' . addcslashes($v, '\%_') . '%';

        $policies = Policy::where('agent_id', $agent->portfolioAgentId())
            ->with('customer')
            ->when(! empty($f['policy_number']), fn($q) => $q->where('policy_number', 'ilike', $like($f['policy_number'])))
            ->when(! empty($f['customer']), fn($q) => $q->whereHas('customer', fn($c) => $c->where('name', 'ilike', $like($f['customer']))))
            ->when(! empty($f['phone']), fn($q) => $q->whereHas('customer', fn($c) => $c->where('phone', 'like', $like(preg_replace('/\D/', '', $f['phone'])))))
            ->when(! empty($f['vehicle']), fn($q) => $q->vehicleNumber($f['vehicle']))
            ->orderByRaw('end_date DESC NULLS LAST')->orderByDesc('id')
            ->paginate($request->integer('per_page', 15))->withQueryString();

        return AgentPolicyResource::collection($policies);
    }

    /** One policy in your portfolio */
    public function policy(Request $request, int $policy)
    {
        return new AgentPolicyResource($this->policyFor($request, $policy)->load('customer'));
    }

    // ── Claims: read ──────────────────────────────────────────────────────

    /** List claims of your company's portfolio */
    public function index(Request $request)
    {
        $agent = $this->agent($request);

        $request->validate([
            'status'        => ['nullable', Rule::in(ClaimStatus::all())],
            'policy_id'     => ['nullable', 'integer'],
            'search'        => ['nullable', 'string', 'max:100'],
            'updated_since' => ['nullable', 'date'],
            'per_page'      => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $claims = $this->scopeClaims(Claim::query(), $agent)
            ->with(['policy', 'customer', 'pendingInfoRequest'])
            ->when(
                $request->filled('status'),
                fn($q) => $q->where('status', $request->status),
                fn($q) => $q->where('status', '!=', ClaimStatus::CANCELLED)
            )
            ->when($request->filled('policy_id'), fn($q) => $q->where('policy_id', $request->policy_id))
            ->search($request->input('search'))
            ->when($request->filled('updated_since'), fn($q) => $q->where('updated_at', '>=', Carbon::parse($request->updated_since)))
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 15))->withQueryString();

        return AgentClaimResource::collection($claims);
    }

    /** One claim */
    public function show(Request $request, int $claim)
    {
        return new AgentClaimResource($this->claimFor($request, $claim)->load(self::LOAD));
    }

    // ── Claims: write ─────────────────────────────────────────────────────

    /**
     * File a claim on a customer's behalf
     *
     * Same fields and rules as the customer `POST /claims`, for a policy in your portfolio.
     * Send an `Idempotency-Key` header to make retries safe.
     *
     * @status 201
     * @response \App\Http\Resources\Api\V1\AgentClaimResource
     */
    public function store(Request $request)
    {
        $agent = $this->agent($request);
        $docs  = config('claim_forms.documents');

        $data = $request->validate([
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

        $cacheKey = $idem ? 'api-idem:agent:' . $agent->id . ':' . hash('sha256', $idem) : null;

        try {
            if (! $cacheKey) {
                return $this->created($this->submit($request, $agent, $data));
            }

            return Cache::lock($cacheKey . ':lock', 30)->block(10, function () use ($request, $agent, $data, $cacheKey) {
                if ($id = Cache::get($cacheKey)) {
                    $existing = $this->scopeClaims(Claim::query(), $agent)->find($id);

                    if ($existing) {
                        return $this->created($existing->load(self::LOAD), 200)->header('Idempotent-Replay', 'true');
                    }
                }

                $claim = $this->submit($request, $agent, $data);
                Cache::put($cacheKey, $claim->id, now()->addDay());

                return $this->created($claim);
            });
        } catch (LockTimeoutException) {
            return ApiResponse::error('request_in_progress', 'A request with this Idempotency-Key is still running.', 409);
        }
    }

    /**
     * Edit a claim
     *
     * Send only the fields to change. Allowed while the claim is Submitted or waiting for information.
     * Send `null` to clear an optional field.
     */
    public function update(Request $request, int $claim)
    {
        $agent = $this->agent($request);
        $claim = $this->claimFor($request, $claim)->load('policy');

        if (! ClaimStatus::isCustomerEditable($claim->status)) {
            $this->fail('claim_not_editable', 'A claim can only be edited while it is Submitted or waiting for information.', 409);
        }

        $type = $claim->claim_type;

        if (! ClaimFormSchema::has($type)) {
            $this->fail('no_form', 'This claim type cannot be edited through the API.', 409);
        }

        $data = $request->validate([
            /** @var array<string, mixed> */
            'form_data' => ['required', 'array', 'min:1'],
            'note'      => ['nullable', 'string', 'max:500'],
        ]);

        if ($unknown = ClaimFormSchema::unknownFields($type, $data['form_data'])) {
            $this->fail('unknown_fields', 'form_data contains fields this form does not define: ' . implode(', ', $unknown) . '.');
        }

        Validator::make(['form_data' => $data['form_data']], ClaimFormSchema::rules($type, partial: true))->validate();

        $merged = ClaimFormSchema::applyChanges($type, $claim->form_data ?? [], $data['form_data']);

        try {
            $this->claims->assertIncidentOnEdit($claim, $merged, applyWindow: false);
        } catch (ClaimRuleException $e) {
            $this->fail($e->errorCode, $e->getMessage());
        }

        $claim->update(['form_data' => $merged]);

        $this->claims->logActivityPublic(
            claim: $claim,
            user: null,
            action: 'form_updated',
            note: $data['note'] ?? "Form data updated by intermediary {$agent->name}.",
            meta: ['updated_by_agent_id' => $agent->id],
            agent: $agent,
        );

        return new AgentClaimResource($claim->refresh()->load(self::LOAD));
    }

    /** Add documents to a claim */
    public function uploadDocuments(Request $request, int $claim)
    {
        $agent = $this->agent($request);
        $claim = $this->claimFor($request, $claim);
        $docs  = config('claim_forms.documents');

        if (in_array($claim->status, array_merge(ClaimStatus::terminal(), ClaimStatus::notActive()), true)) {
            $this->fail('claim_closed', 'Documents can no longer be added to this claim.', 409);
        }

        $request->validate([
            'documents'   => ['required', 'array', 'max:' . $docs['max_files']],
            'documents.*' => ['file', 'max:' . $docs['max_size_kb'], 'mimes:' . implode(',', $docs['accepted'])],
        ]);

        $this->claims->attachDocuments(
            claim: $claim,
            files: $request->file('documents'),
            uploadedBy: null,
            type: 'supporting',
            uploadedByAgent: $agent,
        );

        $claim->touch();

        return $this->created($claim->load(self::LOAD));
    }

    /** Remove a document uploaded by your company, while the claim is editable */
    public function destroyDocument(Request $request, int $claim, int $document)
    {
        $agent = $this->agent($request);
        $claim = $this->claimFor($request, $claim);

        if (! ClaimStatus::isCustomerEditable($claim->status)) {
            $this->fail('claim_not_editable', 'Documents can no longer be removed from this claim.', 409);
        }

        $doc = ClaimDocument::where('claim_id', $claim->id)->findOrFail($document);

        if (! in_array($doc->uploaded_by_agent_id, $this->companyIds($agent), true)) {
            $this->fail('not_your_document', 'You can only remove documents uploaded by your company.', 403);
        }

        Storage::disk('local')->delete($doc->file_path);
        $name = $doc->original_name;
        $doc->delete();
        $claim->touch();

        $this->claims->logActivityPublic(
            claim: $claim,
            user: null,
            action: 'document_removed',
            note: "Document removed: {$name}",
            agent: $agent,
        );

        return new AgentClaimResource($claim->refresh()->load(self::LOAD));
    }

    /** Reply to an information request on a customer's behalf */
    public function respondInfo(Request $request, int $claim)
    {
        $agent = $this->agent($request);
        $claim = $this->claimFor($request, $claim);

        $data = $request->validate(['response_note' => ['nullable', 'string', 'max:1000']]);

        try {
            $this->claims->respondToInfoRequest($claim, $agent, $data['response_note'] ?? null);
        } catch (\DomainException $e) {
            $this->fail('no_open_request', $e->getMessage(), 409);
        }

        return new AgentClaimResource($claim->refresh()->load(self::LOAD));
    }

    /** Cancel a claim. Allowed only while it is Submitted. */
    public function cancel(Request $request, int $claim)
    {
        $agent = $this->agent($request);
        $claim = $this->claimFor($request, $claim);

        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        if (! in_array($claim->status, ClaimStatus::customerCancellable(), true)) {
            $this->fail('not_cancellable', 'A claim can only be cancelled while it is Submitted.', 409);
        }

        $this->claims->cancel($claim, $agent, $data['note'] ?? null);

        return new AgentClaimResource($claim->refresh()->load(self::LOAD));
    }

    /** Download or preview a document of a claim in your portfolio */
    public function document(Request $request, int $document)
    {
        $agent = $this->agent($request);
        $doc   = ClaimDocument::whereHas('claim', fn($q) => $this->scopeClaims($q, $agent))->findOrFail($document);
        $disk  = Storage::disk('local');

        if (! $disk->exists($doc->file_path)) {
            return ApiResponse::error('not_found', 'Document file not found.', 404);
        }

        return $disk->response(
            $doc->file_path,
            $doc->original_name,
            ['X-Content-Type-Options' => 'nosniff', 'Content-Type' => $doc->mime_type],
            $request->boolean('download') ? 'attachment' : 'inline'
        );
    }

    // ── internals ─────────────────────────────────────────────────────────

    private function submit(Request $request, Agent $agent, array $data): Claim
    {
        $policy   = $this->policyFor($request, (int) $data['policy_id'])->load('customer');
        $customer = $policy->customer;
        $type     = $data['claim_type'];

        if (! $customer) {
            $this->fail('customer_not_found', 'This policy has no customer on record.');
        }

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
                source: ClaimSource::AGENT_PORTAL,
                riskId: $riskKey,
            );
        } catch (ClaimRuleException $e) {
            $this->fail($e->errorCode, $e->getMessage());
        }

        $claim->update(['initiated_by_agent' => true, 'initiated_by_agent_id' => $agent->id]);

        $note = trim($data['note'] ?? '');

        $this->claims->logActivityPublic(
            claim: $claim,
            user: null,
            action: 'agent_initiated',
            note: "Claim initiated by intermediary {$agent->name} on behalf of {$customer->name}."
                . ($note ? " Agent note: {$note}" : ''),
            meta: ['on_behalf_of_customer_id' => $customer->id, 'initiated_by_agent_id' => $agent->id, 'channel' => 'api'],
            agent: $agent,
        );

        if ($request->hasFile('documents')) {
            $this->claims->attachDocuments(
                claim: $claim,
                files: $request->file('documents'),
                uploadedBy: null,
                type: 'supporting',
                uploadedByAgent: $agent,
            );
        }

        $this->notifications->notifyAgentInitiated($claim, $agent);

        return $claim->load(self::LOAD);
    }

    private function created(Claim $claim, int $status = 201)
    {
        return (new AgentClaimResource($claim))->response()->setStatusCode($status);
    }
}
