<?php

namespace App\Models;

use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class Agent extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\AgentFactory> */
    use HasApiTokens, HasFactory;

    protected $fillable = [
        'glims_agent_code',
        'genova_agent_code',
        'primary_agent_id',
        'name',
        'email',
        'phone',
        'password',
        'glims_last_synced_at',
        'genova_last_synced_at',
        'sources',
        'local_password',
        'local_password_set_at',
        'user_category',
        'sub_user_category',
        'gender',
        'league',
        'branch_id',
    ];

    protected $hidden = [
        'password',
        'local_password',
        'remember_token',
    ];

    protected $casts = [
        'password'               => 'hashed',
        'glims_last_synced_at'   => 'datetime',
        'genova_last_synced_at'  => 'datetime',
        'local_password_set_at'  => 'datetime',
        'sources'                => 'array',
    ];

    // Relationships
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * All policies this agent is associated with.
     * Policies are still owned by a customer (customer_id),
     * but agent_id links them here for the agent's view.
     */
    public function policies(): HasMany
    {
        return $this->hasMany(Policy::class);
    }

    public function primaryAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'primary_agent_id');
    }

    public function portfolioAgentId(): int
    {
        return $this->primary_agent_id ?? $this->id;
    }
}
