<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Agent */
class AgentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'type'        => 'intermediary',
            'id'          => $this->id,
            'name'        => $this->name,
            'phone'       => $this->phone,
            'agent_code'  => $this->genova_agent_code ?? $this->glims_agent_code,
            'category'    => $this->user_category,
            'company_id'  => $this->portfolioAgentId(),
        ];
    }
}