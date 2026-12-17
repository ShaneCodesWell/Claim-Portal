<?php

namespace App\Services;

use App\Enums\ClaimSource;
use App\Enums\ClaimStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Claim;
use App\Models\ClaimActivity;
use App\Models\ClaimDocument;
use App\Models\Customer;
use App\Models\Policy;
use App\Models\User;
use App\Models\Agent;
use App\Jobs\SendInfoRequestSms;
use App\Models\ClaimInfoRequest;
use App\Exceptions\ClaimRuleException;
use App\Support\ClaimFormSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ClaimService
{

    // Add to ClaimService constructor
    public function __construct(private ClaimNotificationService $notifications) {}

    // Register a new claim
    public function register(
        Customer $customer,
        Policy $policy,
        string $claimType,
        array $formData,
        string $source = ClaimSource::CUSTOMER_PORTAL,
        ?int $riskId = null,
    ): Claim {
        $this->assertIncidentCovered($claimType, $formData, $policy, $source === ClaimSource::CUSTOMER_PORTAL);

        return DB::transaction(function () use ($customer, $policy, $claimType, $formData, $source, $riskId) {

            $claim = Claim::create([
                'claim_number' => Claim::generateClaimNumber(),
                'customer_id'  => $customer->id,
                'policy_id'    => $policy->id,
                'branch_id'    => $policy->branch_id ?? $this->resolveBranch($policy),
                'claim_type'   => $claimType,
                'source'       => $source,
                'status'       => ClaimStatus::SUBMITTED,
                'amount'       => $this->extractSumInsured($policy, $riskId),
                'form_data'    => $formData,
                'submitted_at' => now(),
            ]);

            // Log submission activity
            $this->logActivity(
                claim: $claim,
                user: null,
                action: 'submitted',
                note: 'Claim submitted via ' . ClaimSource::labels()[$source],
                customer: $customer,
            );

            // Auto-assign based on branch
            $this->autoAssign($claim);

            // SMS — only for customer self-submissions.
            // Staff-initiated claims get notifyStaffInitiated() instead (called in staff ClaimController::store()).
            if ($source === ClaimSource::CUSTOMER_PORTAL) {
                $this->notifications->notifySubmitted($claim);
            }

            // Email — claims team, fires on BOTH customer and staff-initiated submissions
            // $this->notifications->notifyClaimsTeam($claim);

            return $claim;
        });
    }

    // ── Private helper ────────────────────────────────────────────────────────────
    private function extractSumInsured(Policy $policy, ?int $riskId = null): float
    {
        $raw   = $policy->raw_payload ?? [];
        $risks = $raw['risks'] ?? [];

        // Old payload format — flat structure with no risks key
        if (empty($risks)) {
            $entry = is_array($raw[0] ?? null) ? $raw[0] : $raw;
            return (float) ($entry['sum_insured'] ?? 0);
        }

        // Fleet claim for a specific risk — use that risk's sum insured
        if ($riskId && isset($risks[$riskId])) {
            return (float) ($risks[$riskId]['sum_insured'] ?? 0);
        }

        // Single risk policy — use the only one
        if (count($risks) === 1) {
            return (float) (reset($risks)['sum_insured'] ?? 0);
        }

        // Fleet with no specific risk targeted — sum all risks
        return (float) collect($risks)->sum(fn($r) => (float) ($r['sum_insured'] ?? 0));
    }

    // Auto-assign to staff member with lowest open claim count in the branch
    public function autoAssign(Claim $claim): void
    {
        $staff = User::where('branch_id', $claim->branch_id)
            ->where('is_active', true)
            ->whereIn('role', [UserRole::STAFF, UserRole::CLAIM_HEAD])
            ->withCount(['assignedClaims as open_claims_count' => function ($query) {
                $query->whereNotIn('status', ClaimStatus::terminal());
            }])
            ->orderBy('open_claims_count', 'asc')
            ->first();

        if (! $staff) {
            return;
        }

        $claim->update([
            'assigned_to' => $staff->id,
            'assigned_by' => null, // system assigned
            'assigned_at' => now(),
            'status'      => ClaimStatus::UNDER_REVIEW,
        ]);

        $this->notifications->notifyUnderReview($claim);

        $this->logActivity(
            $claim,
            null,
            'assigned',
            "Auto-assigned to {$staff->name} based on branch workload.",
            ['assigned_to' => $staff->id, 'method' => 'auto']
        );
    }

    // Manual assign or reassign by a staff member
    public function assign(Claim $claim, User $assignee, User $assignedBy, ?string $note = null): void
    {
        $previousAssignee = $claim->assigned_to;

        $claim->update([
            'assigned_to' => $assignee->id,
            'assigned_by' => $assignedBy->id,
            'assigned_at' => now(),
            'status'      => ClaimStatus::UNDER_REVIEW,
        ]);

        $this->notifications->notifyUnderReview($claim);

        $action = $previousAssignee ? 'reassigned' : 'assigned';

        $this->logActivity(
            $claim,
            $assignedBy,
            $action,
            $note ?? "Claim {$action} to {$assignee->name} by {$assignedBy->name}.",
            [
                'assigned_to'   => $assignee->id,
                'assigned_from' => $previousAssignee,
                'method'        => 'manual',
            ]
        );
    }

    // Update claim status
    public function updateStatus(Claim $claim, string $newStatus, User $updatedBy, ?string $note = null): void
    {
        $oldStatus = $claim->status;

        $claim->update(['status' => $newStatus]);

        $this->logActivity(
            $claim,
            $updatedBy,
            'status_changed',
            $note ?? "Status changed from " . ClaimStatus::labels()[$oldStatus] . " to " . ClaimStatus::labels()[$newStatus],
            ['old_status' => $oldStatus, 'new_status' => $newStatus]
        );
    }

    // Request additional information from customer
    public function requestInfo(Claim $claim, User $requestedBy, string $note): ClaimInfoRequest
    {
        $infoRequest = DB::transaction(function () use ($claim, $requestedBy, $note) {
            // Lock the claim row so two quick clicks can't create two requests.
            $claim = Claim::whereKey($claim->id)->lockForUpdate()->firstOrFail();

            if ($claim->infoRequests()->pending()->exists()) {
                throw new \DomainException('An information request is already open for this claim.');
            }

            $infoRequest = $claim->infoRequests()->create([
                'requested_by'    => $requestedBy->id,
                'note'            => $note,
                'previous_status' => $claim->status,
                'status'          => ClaimInfoRequest::PENDING,
                'sms_status'      => ClaimInfoRequest::SMS_QUEUED,
            ]);

            $claim->update(['status' => ClaimStatus::PENDING_INFO]);

            $this->logActivity(
                $claim,
                $requestedBy,
                'info_requested',
                $note,
                ['requested_by' => $requestedBy->id, 'info_request_id' => $infoRequest->id]
            );

            return $infoRequest;
        });

        // Runs only after the transaction commits, so the row is guaranteed to exist.
        SendInfoRequestSms::dispatch($infoRequest)->onQueue('high')->afterCommit();

        return $infoRequest;
    }

    public function respondToInfoRequest(Claim $claim, Customer|Agent $actor, ?string $note = null): void
    {
        DB::transaction(function () use ($claim, $actor, $note) {
            $claim = Claim::whereKey($claim->id)->lockForUpdate()->firstOrFail();

            $infoRequest = $claim->infoRequests()->pending()->first();

            if (! $infoRequest) {
                throw new \DomainException('There is no open information request on this claim.');
            }

            $infoRequest->update([
                'status'        => ClaimInfoRequest::RESPONDED,
                'response_note' => $note,
                'responded_at'  => now(),
            ]);

            // Only restore if staff haven't moved the claim on in the meantime.
            if ($claim->status === ClaimStatus::PENDING_INFO) {
                $claim->update([
                    'status' => $infoRequest->previous_status ?: ClaimStatus::UNDER_REVIEW,
                ]);
            }

            $this->logActivity(
                $claim,
                null,
                'info_provided',
                $note ?: ($actor instanceof Agent
                    ? 'Intermediary marked the requested information as provided.'
                    : 'Customer marked the requested information as provided.'),
                ['info_request_id' => $infoRequest->id],
                $actor instanceof Customer ? $actor : null,
                $actor instanceof Agent ? $actor : null,
            );
        });
    }

    // Update form data (staff completing missing fields)
    public function updateFormData(Claim $claim, array $newData, User $updatedBy, ?string $note = null): void
    {
        $claim->update([
            'form_data' => array_merge($claim->form_data ?? [], $newData),
            'status'    => ClaimStatus::IN_PROGRESS,
        ]);

        $this->logActivity(
            $claim,
            $updatedBy,
            'form_updated',
            $note ?? 'Claim details updated by staff.',
        );
    }

    /**
     * The one incident-date rule. Throws ClaimRuleException with a user-ready message.
     * $applyWindow is true only for customer-portal claims (the 90-day reporting window).
     */
    public function assertIncidentCovered(string $type, array $formData, Policy $policy, bool $applyWindow): void
    {
        if (! ClaimFormSchema::has($type)) {
            throw new ClaimRuleException('claim_type_unsupported', 'This claim type is not supported.');
        }

        $event = ClaimFormSchema::eventDate($type, $formData);

        if (! $event) {
            throw new ClaimRuleException('incident_date_required', 'Please enter the date the incident happened.');
        }

        if ($event->copy()->startOfDay()->gt(today())) {
            throw new ClaimRuleException('incident_in_future', 'The incident date cannot be in the future.');
        }

        if ($error = ClaimFormSchema::periodError($policy, $event, $applyWindow)) {
            throw new ClaimRuleException('event_outside_cover', $error);
        }
    }

    /** On edits, re-check only when the incident date itself changed. */
    public function assertIncidentOnEdit(Claim $claim, array $newFormData, bool $applyWindow): void
    {
        $type = $claim->claim_type;

        if (! ClaimFormSchema::has($type) || ! $claim->policy) {
            return;
        }

        $new = ClaimFormSchema::eventDate($type, $newFormData)?->toDateString();
        $old = $claim->incident_date?->toDateString();

        if ($new === $old) {
            return;
        }

        $this->assertIncidentCovered($type, $newFormData, $claim->policy, $applyWindow);
    }

    // Shared activity logger
    private function logActivity(
        Claim $claim,
        ?User $user,
        string $action,
        ?string $note = null,
        array $meta = [],
        ?Customer $customer = null,
        ?Agent $agent = null
    ): void {
        ClaimActivity::create([
            'claim_id'    => $claim->id,
            'user_id'     => $user?->id,
            'customer_id' => $customer?->id,
            'agent_id'    => $agent?->id,
            'action'      => $action,
            'note'        => $note,
            'meta'        => ! empty($meta) ? $meta : null,
        ]);
    }

    // In ClaimService — add this public wrapper
    public function logActivityPublic(
        Claim $claim,
        ?User $user,
        string $action,
        ?string $note = null,
        array $meta = [],
        ?Customer $customer = null,
        ?Agent $agent = null
    ): void {
        $this->logActivity($claim, $user, $action, $note, $meta, $customer, $agent);
    }

    // Resolve branch from policy — fallback to head office
    private function resolveBranch(Policy $policy): int
    {
        $branchId = null;

        if ($policy->isFromGlims()) {
            $branchName = $policy->raw_payload['POLICY_BRANCH_NAME'] ?? null;

            if ($branchName) {
                $branchId = Branch::whereRaw('LOWER(name) = ?', [strtolower($branchName)])->value('id');
            }
        } else {
            // Genova (and anything else) — code is unique, pull it from the policy number
            if (preg_match('/^P-(\d+)-/', $policy->policy_number, $matches)) {
                $branchId = Branch::where('code', $matches[1])->value('id');
            }
        }

        if (! $branchId) {
            Log::warning('resolveBranch: could not resolve branch, falling back to Unresolved', [
                'policy_id'     => $policy->id,
                'source'        => $policy->source,
                'policy_number' => $policy->policy_number,
            ]);

            $branchId = Branch::where('code', 'UNRESOLVED')->value('id');
        }

        if (! $branchId) {
            throw new \RuntimeException(
                "resolveBranch: no Branch row for code 'UNRESOLVED' — seed a fallback branch."
            );
        }

        return $branchId;
    }

    /**
     * Store uploaded files and record them in claim_documents.
     */
    public function attachDocuments(
        Claim $claim,
        array $files,
        ?User $uploadedBy = null,
        string $type = 'supporting',
        ?Customer $uploadedByCustomer = null,
        ?Agent $uploadedByAgent = null
    ): void {
        foreach ($files as $file) {
            $originalName = $file->getClientOriginalName();

            // Unique stored name so same-named uploads never overwrite each other.
            // Strip anything odd from the original name, keep the extension intact.
            $safeName   = preg_replace('/[^A-Za-z0-9._-]/', '_', $originalName);
            $storedName = Str::uuid() . '-' . $safeName;

            // Store under claims/{claim_number}/{uuid}-filename (private disk)
            $path = $file->storeAs(
                "claims/{$claim->claim_number}",
                $storedName,
                'local'
            );

            ClaimDocument::create([
                'claim_id'                => $claim->id,
                'uploaded_by'             => $uploadedBy?->id,
                'uploaded_by_customer_id' => $uploadedByCustomer?->id,
                'uploaded_by_agent_id'    => $uploadedByAgent?->id,
                'type'                    => $type,
                'original_name'           => $originalName, // unchanged, for display
                'file_path'               => $path,         // now points to the unique file
                'mime_type'               => $file->getMimeType(),
                'file_size'               => $file->getSize(),
            ]);
        }

        $this->logActivity(
            claim: $claim,
            user: $uploadedBy,
            action: 'documents_uploaded',
            note: count($files) . ' document(s) uploaded.',
            meta: ['count' => count($files), 'type' => $type],
            customer: $uploadedByCustomer,
            agent: $uploadedByAgent,
        );
    }

    public function cancel(Claim $claim, User|Customer|Agent $cancelledBy, ?string $note = null): void
    {
        DB::transaction(function () use ($claim, $cancelledBy, $note) {
            $previousStatus = $claim->status;

            $claim->update(['status' => ClaimStatus::CANCELLED]);

            ClaimInfoRequest::where('claim_id', $claim->id)->pending()
                ->update(['status' => ClaimInfoRequest::CANCELLED]);

            $actorType = match (true) {
                $cancelledBy instanceof Customer => 'customer',
                $cancelledBy instanceof Agent    => 'agent',
                default                          => 'staff',
            };

            $this->logActivity(
                claim: $claim,
                user: $cancelledBy instanceof User ? $cancelledBy : null,
                action: 'cancelled',
                note: $note ?? "Claim cancelled by {$cancelledBy->name}.",
                meta: [
                    'cancelled_by'    => $cancelledBy->id,
                    'actor_type'      => $actorType,
                    'previous_status' => $previousStatus,
                    'assigned_to'     => $claim->assigned_to,
                ],
                customer: $cancelledBy instanceof Customer ? $cancelledBy : null,
                agent: $cancelledBy instanceof Agent ? $cancelledBy : null,
            );
        });
    }

    // Admin only: a cancelled claim goes back to the incoming list
    public function reopen(Claim $claim, User $admin, string $note): void
    {
        DB::transaction(function () use ($claim, $admin, $note) {
            $claim->update([
                'status'      => ClaimStatus::SUBMITTED,
                'assigned_to' => null,
                'assigned_by' => null,
                'assigned_at' => null,
            ]);

            $this->logActivity($claim, $admin, 'reopened', $note, ['reopened_by' => $admin->id]);
        });
    }

    // Staff sends a claim to survey
    public function sendToSurvey(Claim $claim, User $sentBy, ?string $note = null): void
    {
        $claim->update([
            'status'      => ClaimStatus::UNDER_SURVEY,
            'surveyed_at' => now(),
        ]);

        // SMS — notify customer
        $this->notifications->notifySentToSurvey($claim);

        $this->logActivity(
            $claim,
            $sentBy,
            'sent_to_survey',
            $note ?? "Claim sent to survey by {$sentBy->name}.",
            ['sent_by' => $sentBy->id]
        );
    }

    // Assign Surveyor
    public function assignSurveyor(Claim $claim, User $surveyor, ?string $note = null): void
    {
        $previous = $claim->surveyed_by;

        $claim->update([
            'surveyed_by' => $surveyor->id,
            'surveyed_at' => $claim->surveyed_at ?? now(),
        ]);

        $this->logActivity(
            $claim,
            $surveyor,
            'surveyor_assigned',
            $note ?? "Claim self-assigned to {$surveyor->name} for survey.",
            ['assigned_to' => $surveyor->id, 'previous_surveyor' => $previous]
        );
    }

    // Surveyor submits their findings
    public function completeSurvey(Claim $claim, User $surveyor, string $notes): void
    {
        $claim->update([
            'status'              => ClaimStatus::SURVEY_COMPLETED,
            'surveyed_by'         => $surveyor->id,
            'survey_notes'        => $notes,
            'survey_completed_at' => now(),
        ]);

        $this->logActivity(
            $claim,
            $surveyor,
            'survey_completed',
            "Survey completed by {$surveyor->name}.",
            ['surveyor_id' => $surveyor->id]
        );
    }

    // Staff escalates a claim to the committee
    public function sendToCommittee(Claim $claim, User $sentBy, ?string $note = null): void
    {
        $claim->update([
            'status'              => ClaimStatus::COMMITTEE_REVIEW,
            'committee_review_at' => now(),
        ]);

        // SMS — notify customer
        $this->notifications->notifySentToCommittee($claim);

        $this->logActivity(
            $claim,
            $sentBy,
            'sent_to_committee',
            $note ?? "Claim escalated to Claims Committee by {$sentBy->name}.",
            ['sent_by' => $sentBy->id]
        );
    }

    // Committee makes the final call
    public function makeCommitteeDecision(Claim $claim, string $decision, User $decidedBy, ?string $notes = null, ?float $approvedAmount = null): void
    {
        if (! in_array($decision, [ClaimStatus::APPROVED, ClaimStatus::REJECTED])) {
            throw new \InvalidArgumentException("Invalid committee decision: {$decision}");
        }

        $claim->update([
            'status'               => $decision,
            'committee_notes'      => $notes,
            'committee_decided_by' => $decidedBy->id,
            'committee_decided_at' => now(),
            'approved_amount'      => $decision === ClaimStatus::APPROVED ? $approvedAmount : null,
        ]);

        if ($decision === ClaimStatus::APPROVED) {
            $this->notifications->notifyApproved($claim);
        } else {
            $this->notifications->notifyRejected($claim);
        }

        $this->logActivity(
            $claim,
            $decidedBy,
            'committee_decision',
            $notes ?? "Committee decision: " . ClaimStatus::labels()[$decision] . " by {$decidedBy->name}.",
            ['decision' => $decision, 'decided_by' => $decidedBy->id, 'approved_amount' => $decision === ClaimStatus::APPROVED ? $approvedAmount : null]
        );
    }

    public function finalize(Claim $claim, User $finalizedBy, ?string $note = null): void
    {
        $wasRejected = $claim->status === ClaimStatus::REJECTED;

        $claim->update([
            'status'       => ClaimStatus::CLOSED,
            'finalized_by' => $finalizedBy->id,
            'finalized_at' => now(),
        ]);

        $this->logActivity(
            $claim,
            $finalizedBy,
            'finalized',
            $note ?? ($wasRejected
                ? "Rejected claim closed by {$finalizedBy->name}."
                : "Claim processing completed by {$finalizedBy->name}."),
            ['finalized_by' => $finalizedBy->id, 'outcome' => $wasRejected ? 'rejected' : 'approved']
        );

        // Rejected customers were already told at decision time, and the
        // "forwarded to Finance for payment" text doesn't apply to them.
        if (! $wasRejected) {
            $this->notifications->notifyFinalized($claim);
        }
    }
}
