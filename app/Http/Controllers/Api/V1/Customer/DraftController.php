<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Api\V1\Concerns\ResolvesOwnedResources;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\ClaimDraftResource;
use App\Models\ClaimDraft;
use App\Models\ClaimDraftDocument;
use App\Support\ApiResponse;
use App\Support\ClaimFormSchema;
use App\Support\PolicyRisks;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Customer - Drafts', weight: 14)]
class DraftController extends Controller
{
    use ResolvesOwnedResources;

    private const MAX_DRAFTS = 50;

    /** List saved drafts */
    public function index(Request $request)
    {
        $request->validate([
            'policy_id' => ['nullable', 'integer'],
            'per_page'  => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $drafts = ClaimDraft::whereIn('customer_id', $this->ownedIds($request))
            ->whereNull('agent_id')->whereNull('staff_id')
            ->when($request->filled('policy_id'), fn($q) => $q->where('policy_id', $request->policy_id))
            ->with(['policy', 'documents'])
            ->orderByDesc('last_saved_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 15))
            ->withQueryString();

        return ClaimDraftResource::collection($drafts);
    }

    /** Get one draft */
    public function show(Request $request, int $draft)
    {
        return new ClaimDraftResource($this->draftFor($request, $draft)->load(['policy', 'documents']));
    }

    /**
     * Save a draft
     *
     * Creates the draft for this policy, claim type and vehicle, or updates it if it exists.
     * Send only the fields to save. Send `null` to clear a field. Returns 201 when created, 200 when updated.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'policy_id'  => ['required', 'integer'],
            'claim_type' => ['required', Rule::in(ClaimFormSchema::types())],
            'risk_id'    => ['nullable', 'string', 'max:50'],
            'form_data'  => ['nullable', 'array'],
        ]);

        $policy = $this->policyFor($request, (int) $data['policy_id']);
        $type   = $data['claim_type'];
        $form   = $data['form_data'] ?? [];

        if (ClaimFormSchema::fromClass($policy->business_class_name) !== $type) {
            $this->fail('claim_type_mismatch', 'claim_type does not match the policy class.');
        }

        if ($unknown = ClaimFormSchema::unknownFields($type, $form)) {
            $this->fail('unknown_fields', 'form_data contains fields this form does not define: ' . implode(', ', $unknown) . '.');
        }

        Validator::make(['form_data' => $form], ClaimFormSchema::draftRules($type))->validate();

        $riskKey = null;

        if (! empty($data['risk_id'])) {
            $riskKey = PolicyRisks::index($policy)[PolicyRisks::norm($data['risk_id'])] ?? null;

            if ($riskKey === null) {
                $this->fail('invalid_risk', 'risk_id does not match a vehicle on this policy.');
            }
        }

        $owned = ClaimDraft::whereIn('customer_id', $this->ownedIds($request))->whereNull('agent_id')->whereNull('staff_id');

        $draft = (clone $owned)
            ->where('policy_id', $policy->id)->where('claim_type', $type)
            ->when($riskKey === null, fn($q) => $q->whereNull('risk_id'), fn($q) => $q->where('risk_id', $riskKey))
            ->first();

        $created = ! $draft;

        if ($created && (clone $owned)->count() >= self::MAX_DRAFTS) {
            $this->fail('too_many_drafts', 'You have reached the limit of ' . self::MAX_DRAFTS . ' drafts. Delete some first.', 409);
        }

        $merged = ClaimFormSchema::applyChanges($type, $draft?->form_data ?? [], $form, clearRequired: true);

        if ($draft) {
            $draft->update(['form_data' => $merged, 'last_saved_at' => now()]);
        } else {
            $draft = ClaimDraft::create([
                'customer_id'   => $request->user()->id,
                'policy_id'     => $policy->id,
                'claim_type'    => $type,
                'risk_id'       => $riskKey,
                'form_data'     => $merged,
                'last_saved_at' => now(),
            ]);
        }

        return (new ClaimDraftResource($draft->load(['policy', 'documents'])))
            ->response()->setStatusCode($created ? 201 : 200);
    }

    /** Delete a draft and its documents */
    public function destroy(Request $request, int $draft)
    {
        $draft = $this->draftFor($request, $draft)->load('documents');

        foreach ($draft->documents as $doc) {
            Storage::disk('local')->delete($doc->file_path);
        }

        $draft->documents()->delete();
        $draft->delete();

        return response()->noContent();
    }

    /** Add documents to a draft */
    public function uploadDocuments(Request $request, int $draft)
    {
        $draft = $this->draftFor($request, $draft);
        $docs  = config('claim_forms.documents');

        $request->validate([
            'documents'   => ['required', 'array', 'max:' . $docs['max_files']],
            'documents.*' => ['file', 'max:' . $docs['max_size_kb'], 'mimes:' . implode(',', $docs['accepted'])],
        ]);

        $files = $request->file('documents');

        if ($draft->documents()->count() + count($files) > $docs['max_files']) {
            $this->fail('too_many_documents', "A draft can hold at most {$docs['max_files']} documents.");
        }

        foreach ($files as $file) {
            $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $file->getClientOriginalName());
            $path = $file->storeAs("claim-drafts/{$draft->id}", Str::uuid() . '-' . $safe, 'local');

            $draft->documents()->create([
                'original_name' => $file->getClientOriginalName(),
                'file_path'     => $path,
                'mime_type'     => $file->getMimeType(),
                'file_size'     => $file->getSize(),
                'type'          => 'supporting',
            ]);
        }

        $draft->update(['last_saved_at' => now()]);

        return (new ClaimDraftResource($draft->load(['policy', 'documents'])))->response()->setStatusCode(201);
    }

    /** Remove a document from a draft */
    public function destroyDocument(Request $request, int $draft, int $document)
    {
        $draft = $this->draftFor($request, $draft);
        $doc   = ClaimDraftDocument::where('claim_draft_id', $draft->id)->findOrFail($document);

        Storage::disk('local')->delete($doc->file_path);
        $doc->delete();
        $draft->update(['last_saved_at' => now()]);

        return new ClaimDraftResource($draft->load(['policy', 'documents']));
    }

    /** Download or preview a draft document */
    public function showDocument(Request $request, int $draft, int $document)
    {
        $draft = $this->draftFor($request, $draft);
        $doc   = ClaimDraftDocument::where('claim_draft_id', $draft->id)->findOrFail($document);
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

    private function fail(string $code, string $message, int $status = 422): never
    {
        throw new HttpResponseException(ApiResponse::error($code, $message, $status));
    }
}
