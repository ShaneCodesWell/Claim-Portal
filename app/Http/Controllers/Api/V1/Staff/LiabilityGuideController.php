<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Enums\ClaimStatus;
use App\Enums\LiabilityGuideStatus;
use App\Http\Controllers\Api\V1\Concerns\FailsWithApiError;
use App\Http\Controllers\Controller;
use App\Models\Claim;
use App\Models\LiabilityGuide;
use App\Models\LiabilityGuideActivity;
use App\Support\LiabilityGuideRules;
use App\Support\StaffAccess;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

#[Group('Staff - Liability guide', weight: 22)]
class LiabilityGuideController extends Controller
{
    use FailsWithApiError;

    /** Read the liability guide of a claim */
    public function show(Request $request, int $claim)
    {
        $claim = Claim::findOrFail($claim);

        if (! StaffAccess::canHandle($request->user())) {
            $this->fail('forbidden_role', 'Your role cannot view liability guides.', 403);
        }

        return $this->present($claim, $claim->liabilityGuide()->first());
    }

    /**
     * Save or complete the liability guide
     *
     * Send only the fields to change. Add `"complete": true` to complete the guide.
     * `manager_decision` and `manager_signature` are saved only for an admin or claim head, and ignored otherwise.
     */
    public function update(Request $request, int $claim)
    {
        $user  = $request->user();
        $claim = Claim::findOrFail($claim);

        if (! StaffAccess::canActOn($user, $claim)) {
            $this->fail('not_handler', 'Only the assigned handler, a claim head or an admin can do this.', 403);
        }

        if (! ClaimStatus::canEditLiabilityGuide($claim->status)) {
            $this->fail('guide_not_available', 'The liability guide is available after the survey is completed.', 409);
        }

        $guide = LiabilityGuide::firstOrNew(['claim_id' => $claim->id]);

        if ($guide->exists && ! $guide->isEditable()) {
            $this->fail('guide_locked', 'This guide is completed. An admin must reopen it first.', 409);
        }

        $payload  = Validator::make($request->all(), LiabilityGuideRules::rules() + ['complete' => ['sometimes', 'boolean']])->validate();
        $complete = (bool) ($payload['complete'] ?? false);
        unset($payload['complete']);

        $privileged = $user->isAdmin() || $user->isClaimHead();
        $ignored    = [];

        if (! $privileged) {
            foreach (['manager_decision', 'manager_signature'] as $field) {
                if (array_key_exists($field, $payload)) {
                    $ignored[] = $field;
                    unset($payload[$field]);
                }
            }
        }

        $previousDecision = $guide->data['manager_decision'] ?? null;
        $wasReopened      = $guide->exists && $guide->status === LiabilityGuideStatus::REOPENED;

        $guide->claim_id = $claim->id;
        $guide->data     = array_merge($guide->data ?? [], $payload);

        if (! $guide->exists) {
            $guide->status = LiabilityGuideStatus::DRAFT;
        }

        $guide->save();

        if ($privileged && ! empty($payload['manager_decision']) && $payload['manager_decision'] !== $previousDecision) {
            $guide->recordManagerDecision($user, $payload['manager_decision']);
        }

        if ($complete) {
            $guide->complete($user, $wasReopened ? 'Resubmitted after reopen' : null);
        } else {
            $guide->activities()->create([
                'staff_id'             => $user->id,
                'action'               => LiabilityGuideActivity::ACTION_UPDATED,
                'note'                 => 'Draft saved',
                'claim_status_at_time' => $claim->status,
            ]);
        }

        return $this->present($claim, $guide->fresh(), $ignored);
    }

    /** Reopen a completed guide (admin only) */
    public function reopen(Request $request, int $claim)
    {
        $user  = $request->user();
        $claim = Claim::findOrFail($claim);

        if (! $user->isAdmin()) {
            $this->fail('forbidden_role', 'Only an admin can reopen a liability guide.', 403);
        }

        $guide = $claim->liabilityGuide()->first();

        if (! $guide || ! $guide->isCompleted()) {
            $this->fail('guide_not_completed', 'Only a completed guide can be reopened.', 409);
        }

        if (! ClaimStatus::canEditLiabilityGuide($claim->status)) {
            $this->fail('guide_not_available', 'The guide can no longer be reopened at this claim status.', 409);
        }

        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        $guide->reopen($user, $data['note'] ?? null);

        return $this->present($claim, $guide->fresh());
    }

    private function present(Claim $claim, ?LiabilityGuide $guide, array $ignored = [])
    {
        $guide?->load(['activities.staff', 'completedBy']);

        return response()->json([
            'data' => [
                'claim_id'     => $claim->id,
                'exists'       => (bool) $guide,
                'status'       => $guide?->status,
                'editable'     => ClaimStatus::canEditLiabilityGuide($claim->status) && (! $guide || $guide->isEditable()),
                'data'         => $guide?->data ?? (object) [],
                'completed_by' => $guide?->completedBy?->name,
                'completed_at' => $guide?->completed_at?->toIso8601String(),
                'activities'   => $guide ? $guide->activities->map(fn($a) => [
                    'action' => $a->action,
                    'note'   => $a->note,
                    'by'     => $a->staff?->name,
                    'at'     => $a->created_at?->toIso8601String(),
                ])->values() : [],
            ],
            'meta' => ['ignored_fields' => $ignored],
        ]);
    }
}
