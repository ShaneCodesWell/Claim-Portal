<?php

namespace App\Models;

use App\Enums\ClaimStatus;
use App\Support\ClaimFormSchema;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Builder;

class Claim extends Model
{
    /** @use HasFactory<\Database\Factories\ClaimFactory> */
    use HasFactory;

    protected $fillable = [
        'claim_number',
        'customer_id',
        'policy_id',
        'branch_id',
        'assigned_to',
        'assigned_by',
        'assigned_at',
        'claim_type',
        'source',
        'status',
        'amount',
        'approved_amount',
        'form_data',
        'submitted_at',
        'surveyed_by',
        'surveyed_at',
        'survey_completed_at',
        'survey_notes',
        'committee_review_at',
        'committee_notes',
        'committee_decided_by',
        'committee_decided_at',
        'finalized_by',
        'finalized_at',
        'initiated_by_staff',
        'initiated_by',
        'initiated_by_agent',
        'initiated_by_agent_id',
    ];

    protected $casts = [
        'approved_amount'      => 'decimal:2',
        'form_data'            => 'array',
        'incident_date'        => 'date',
        'assigned_at'          => 'datetime',
        'submitted_at'         => 'datetime',
        'surveyed_at'          => 'datetime',
        'survey_completed_at'  => 'datetime',
        'committee_review_at'  => 'datetime',
        'committee_decided_at' => 'datetime',
        'finalized_at'         => 'datetime',
        'initiated_by_staff'   => 'boolean',
        'initiated_by_agent'   => 'boolean',
    ];

    // Relationships
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(Policy::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(ClaimActivity::class)->latest();
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ClaimDocument::class);
    }

    public function liabilityGuide(): HasOne
    {
        return $this->hasOne(LiabilityGuide::class);
    }

    public function surveyor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'surveyed_by');
    }

    public function committeeDecidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'committee_decided_by');
    }

    public function infoRequests()
    {
        return $this->hasMany(ClaimInfoRequest::class)->latest();
    }

    public function pendingInfoRequest()
    {
        return $this->hasOne(ClaimInfoRequest::class)
            ->where('status', ClaimInfoRequest::PENDING)
            ->latest('id');
    }

    // Status helpers
    public function isTerminal(): bool
    {
        return in_array($this->status, ClaimStatus::terminal());
    }

    public function isPendingInfo(): bool
    {
        return $this->status === ClaimStatus::PENDING_INFO;
    }

    public function isAssigned(): bool
    {
        return ! is_null($this->assigned_to);
    }

    public function isUnderSurvey(): bool
    {
        return $this->status === ClaimStatus::UNDER_SURVEY;
    }

    public function isSurveyCompleted(): bool
    {
        return $this->status === ClaimStatus::SURVEY_COMPLETED;
    }

    public function isCommitteeReview(): bool
    {
        return $this->status === ClaimStatus::COMMITTEE_REVIEW;
    }

    public function isEditable(): bool
    {
        return ClaimStatus::isEditable($this->status);
    }

    public function finalizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    public function isFinalizableBy(User $user): bool
    {
        return $user->isAdmin()
            || $user->isClaimHead()
            || $this->assigned_to === $user->id;
    }

    public function canBeActedOn(): bool
    {
        return $this->isEditable() && ! is_null($this->assigned_to);
    }

    // Other helpers
    public static function generateClaimNumber(): string
    {
        $year     = now()->year;
        $latest   = self::whereYear('created_at', $year)->count();
        $sequence = str_pad($latest + 1, 6, '0', STR_PAD_LEFT);

        return "CLM-{$year}-{$sequence}";
    }

    public function getRegistrationNumberAttribute(): ?string
    {
        return $this->form_data['registration_no'] ?? null;
    }

    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function initiatedByAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'initiated_by_agent_id');
    }

    public function getRepairEstimateAttribute(): float
    {
        return (float) ($this->estimated_repair_cost
            ?? $this->form_data['estimated_repair_cost']
            ?? $this->form_data['repair_estimate_amount']
            ?? 0);
    }

    protected static function booted(): void
    {
        static::saving(function (Claim $claim) {
            // Only recompute when form_data is new or changed.
            if ($claim->exists && ! $claim->isDirty('form_data')) {
                return;
            }

            $data = $claim->form_data;
            if (is_string($data)) $data = json_decode($data, true);
            $data = is_array($data) ? $data : [];

            $value = null;
            foreach (['estimated_repair_cost', 'repair_estimate_amount'] as $key) {
                $v = $data[$key] ?? null;
                if (is_string($v)) $v = trim($v);
                if ($v !== null && $v !== '' && is_numeric($v)) {
                    $value = $v;
                    break;
                }
            }

            $claim->estimated_repair_cost = $value;

            // The day the incident happened, whatever the form calls it
            $claim->incident_date = ClaimFormSchema::has($claim->claim_type)
                ? ClaimFormSchema::eventDate($claim->claim_type, $data)?->toDateString()
                : null;
        });
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        // Escape LIKE wildcards the user may type, and make it case-insensitive (Postgres LIKE is case-sensitive).
        $like = '%' . addcslashes(mb_strtolower($term), '\%_') . '%';

        return $query->where(function ($q) use ($like) {
            $q->whereRaw('LOWER(claim_number) LIKE ?', [$like])
                ->orWhereHas('customer', fn($c) => $c->whereRaw('LOWER(name) LIKE ?', [$like]))
                ->orWhereHas('policy', fn($p) => $p->whereRaw('LOWER(policy_number) LIKE ?', [$like]));
        });
    }
}
