<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\Agent;
use App\Models\Claim;
use App\Models\Policy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

trait ResolvesAgentScope
{
    private array $companyIdsCache = [];

    protected function agent(Request $request): Agent
    {
        return $request->user();
    }

    /** Every intermediary user that belongs to this agent's company */
    protected function companyIds(Agent $agent): array
    {
        $pid = $agent->portfolioAgentId();

        return $this->companyIdsCache[$pid] ??= Agent::where('id', $pid)
            ->orWhere('primary_agent_id', $pid)->pluck('id')->all();
    }

    /** Claims on the company's policies, or opened by anyone in the company */
    protected function scopeClaims(Builder $query, Agent $agent): Builder
    {
        $ids = $this->companyIds($agent);
        $pid = $agent->portfolioAgentId();

        return $query->where(fn($q) => $q
            ->whereIn('initiated_by_agent_id', $ids)
            ->orWhereHas('policy', fn($p) => $p->where('agent_id', $pid)));
    }

    protected function claimFor(Request $request, int $id): Claim
    {
        return $this->scopeClaims(Claim::query(), $this->agent($request))->findOrFail($id);
    }

    protected function policyFor(Request $request, int $id): Policy
    {
        return Policy::where('agent_id', $this->agent($request)->portfolioAgentId())->findOrFail($id);
    }
}
