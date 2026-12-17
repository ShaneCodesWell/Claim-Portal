<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Enums\ClaimStatus;
use App\Http\Controllers\Api\V1\Concerns\FailsWithApiError;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\StaffClaimResource;
use App\Models\Claim;
use App\Models\User;
use App\Services\ClaimService;
use App\Support\StaffAccess;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

#[Group('Staff - Committee', weight: 23)]
class CommitteeController extends Controller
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

    public function __construct(private ClaimService $claims) {}

    /** Claims waiting for a committee decision */
    public function index(Request $request)
    {
        $this->member($request);

        return StaffClaimResource::collection(
            Claim::with(['customer', 'policy', 'branch', 'assignedTo'])
                ->where('status', ClaimStatus::COMMITTEE_REVIEW)
                ->latest('committee_review_at')
                ->paginate($request->integer('per_page', 15))->withQueryString()
        );
    }

    /** One claim in committee review */
    public function show(Request $request, int $claim)
    {
        $this->member($request);

        return $this->detail($this->inCommittee($claim));
    }

    /** Add documents to a claim in committee review */
    public function uploadDocuments(Request $request, int $claim)
    {
        $user  = $this->member($request);
        $model = $this->inCommittee($claim);
        $docs  = config('claim_forms.documents');

        $request->validate([
            'documents'   => ['required', 'array', 'max:' . $docs['max_files']],
            'documents.*' => ['file', 'max:' . $docs['max_size_kb'], 'mimes:' . implode(',', $docs['accepted'])],
        ]);

        $this->claims->attachDocuments(claim: $model, files: $request->file('documents'), uploadedBy: $user, type: 'survey_document');
        $model->touch();

        return $this->detail($model, 201);
    }

    /**
     * Approve or reject a claim
     *
     * `approved_amount` is optional, and allowed only when approving. You cannot decide a claim you were
     * assigned, surveyed or opened.
     */
    public function decide(Request $request, int $claim)
    {
        $user = $this->member($request);

        $data = $request->validate([
            'decision'        => ['required', 'in:' . ClaimStatus::APPROVED . ',' . ClaimStatus::REJECTED],
            'notes'           => ['nullable', 'string', 'max:2000'],
            'approved_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'prohibited_if:decision,' . ClaimStatus::REJECTED],
        ]);

        $model = null;

        DB::transaction(function () use ($claim, $user, $data, &$model) {
            $model = Claim::whereKey($claim)->lockForUpdate()->firstOrFail();

            if ($model->status !== ClaimStatus::COMMITTEE_REVIEW) {
                $this->fail('not_in_committee', 'This claim is not currently with the Claims Committee.', 409);
            }

            if (in_array($user->id, array_filter([$model->assigned_to, $model->surveyed_by, $model->initiated_by]), true)) {
                $this->fail('conflict_of_interest', 'You cannot decide a claim you were assigned, surveyed or opened.', 403);
            }

            $this->claims->makeCommitteeDecision(
                $model,
                $data['decision'],
                $user,
                $data['notes'] ?? null,
                isset($data['approved_amount']) ? (float) $data['approved_amount'] : null,
            );
        });

        return $this->detail($model);
    }

    // ── internals ─────────────────────────────────────────────────────────

    private function member(Request $request): User
    {
        $user = $request->user();

        if (! $user->isCommitteeMember() || ! StaffAccess::isActive($user)) {
            $this->fail('not_committee_member', 'Only committee members can use these endpoints.', 403);
        }

        return $user;
    }

    private function inCommittee(int $id): Claim
    {
        $claim = Claim::findOrFail($id);

        if ($claim->status !== ClaimStatus::COMMITTEE_REVIEW) {
            $this->fail('not_in_committee', 'This claim is not currently with the Claims Committee.', 409);
        }

        return $claim;
    }

    private function detail(Claim $claim, int $status = 200)
    {
        return (new StaffClaimResource($claim->refresh()->load(self::DETAIL)))->response()->setStatusCode($status);
    }
}
