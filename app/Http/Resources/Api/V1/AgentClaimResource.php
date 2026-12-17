<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;

/** @mixin \App\Models\Claim */
class AgentClaimResource extends ClaimResource
{
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'customer' => $this->whenLoaded('customer', fn () => $this->customer ? [
                'id'    => $this->customer->id,
                'name'  => $this->customer->name,
                'phone' => $this->customer->phone,
            ] : null),
            /** Who opened the claim: `customer`, `intermediary` or `staff`. */
            'filed_by' => $this->initiated_by_agent ? 'intermediary' : ($this->initiated_by_staff ? 'staff' : 'customer'),
        ]);
    }
}