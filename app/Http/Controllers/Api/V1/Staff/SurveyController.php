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

#[Group('Staff - Survey', weight: 21)]
class SurveyController extends Controller
{
    use FailsWithApiError;

    private const DETAIL = [
        'customer', 'policy', 'branch', 'assignedTo', 'surveyor', 'committeeDecidedBy', 'documents',
        'activities.user', 'activities.customer', 'activities.agent', 'infoRequests.requester',
    ];

    public function __construct(private ClaimService $claims) {}

    /** Claims waiting for a surveyor */
    public function index(Request $request)
    {
        $this->surveyor($request);

        $request->validate(['search' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:50']]);

        return StaffClaimResource::collection(
            Claim::with(['customer', 'policy', 'branch', 'assignedTo'])
                ->where('status', ClaimStatus::UNDER_SURVEY)->whereNull('surveyed_by')
                ->search($request->input('search'))
                ->latest('surveyed_at')
                ->paginate($request->integer('per_page', 15))->withQueryString()
        );
    }

    /** Claims assigned to you */
    public function mine(Request $request)
    {
        $user = $this->surveyor($request);

        return StaffClaimResource::collection(
            Claim::with(['customer', 'policy', 'branch', 'assignedTo'])
                ->where('status', ClaimStatus::UNDER_SURVEY)->where('surveyed_by', $user->id)
                ->latest('surveyed_at')
                ->paginate($request->integer('per_page', 15))->withQueryString()
        );
    }

    /** One claim under survey */
    public function show(Request $request, int $claim)
    {
        $user  = $this->surveyor($request);
        $model = Claim::findOrFail($claim);

        $this->mustBeVisible($model, $user);

        return $this->detail($model);
    }

    /**
     * Take a claim
     *
     * Assigns an unassigned claim to you. Calling it again on your own claim does nothing.
     */
    public function take(Request $request, int $claim)
    {
        $user  = $this->surveyor($request);
        $model = null;

        DB::transaction(function () use ($claim, $user, &$model) {
            $model = Claim::whereKey($claim)->lockForUpdate()->firstOrFail();

            if ($model->status !== ClaimStatus::UNDER_SURVEY) {
                $this->fail('not_under_survey', 'This claim is not currently under survey.', 409);
            }

            if ($model->surveyed_by && $model->surveyed_by !== $user->id) {
                $this->fail('already_taken', 'This claim is already assigned to another surveyor.', 409);
            }

            if (! $model->surveyed_by) {
                $this->claims->assignSurveyor($model, $user);
            }
        });

        return $this->detail($model);
    }

    /** Add survey documents to a claim assigned to you */
    public function uploadDocuments(Request $request, int $claim)
    {
        $user  = $this->surveyor($request);
        $model = $this->mine_($claim, $user);
        $docs  = config('claim_forms.documents');

        $request->validate([
            'documents'   => ['required', 'array', 'max:' . $docs['max_files']],
            'documents.*' => ['file', 'max:' . $docs['max_size_kb'], 'mimes:' . implode(',', $docs['accepted'])],
        ]);

        $this->claims->attachDocuments(
            claim: $model,
            files: $request->file('documents'),
            uploadedBy: $user,
            type: 'survey_document',
        );

        $model->touch();

        return $this->detail($model, 201);
    }

    /** Complete the survey. The claim returns to its handler. */
    public function complete(Request $request, int $claim)
    {
        $user  = $this->surveyor($request);
        $model = $this->mine_($claim, $user);

        $data = $request->validate(['survey_notes' => ['required', 'string', 'max:2000']]);

        $this->claims->completeSurvey($model, $user, $data['survey_notes']);

        return $this->detail($model);
    }

    // ── internals ─────────────────────────────────────────────────────────

    private function surveyor(Request $request): User
    {
        $user = $request->user();

        if (! $user->isSurveyor() || ! StaffAccess::isActive($user)) {
            $this->fail('not_surveyor', 'Only surveyors can use these endpoints.', 403);
        }

        return $user;
    }

    private function mustBeVisible(Claim $claim, User $user): void
    {
        if ($claim->status !== ClaimStatus::UNDER_SURVEY) {
            $this->fail('not_under_survey', 'This claim is not currently under survey.', 409);
        }

        if ($claim->surveyed_by && $claim->surveyed_by !== $user->id) {
            $this->fail('already_taken', 'This claim is assigned to another surveyor.', 403);
        }
    }

    /** A claim under survey that is assigned to this surveyor */
    private function mine_(int $id, User $user): Claim
    {
        $claim = Claim::findOrFail($id);

        if ($claim->status !== ClaimStatus::UNDER_SURVEY) {
            $this->fail('not_under_survey', 'This claim is not currently under survey.', 409);
        }

        if ($claim->surveyed_by !== $user->id) {
            $this->fail('not_your_claim', 'This claim is not assigned to you. Take it first.', 403);
        }

        return $claim;
    }

    private function detail(Claim $claim, int $status = 200)
    {
        return (new StaffClaimResource($claim->refresh()->load(self::DETAIL)))->response()->setStatusCode($status);
    }
}