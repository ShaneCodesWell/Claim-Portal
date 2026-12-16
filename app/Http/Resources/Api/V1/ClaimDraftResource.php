<?php

namespace App\Http\Resources\Api\V1;

use App\Support\ClaimFormSchema;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\ClaimDraft */
class ClaimDraftResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $risks = $this->policy?->raw_payload['risks'] ?? [];

        return [
            'id'            => $this->id,
            'claim_type'    => $this->claim_type,
            'policy'        => $this->whenLoaded('policy', fn () => $this->policy ? [
                'id'             => $this->policy->id,
                'policy_number'  => $this->policy->policy_number,
                'business_class' => $this->policy->business_class_name,
            ] : null),
            /** Registration number of the vehicle, for a draft on a fleet policy. */
            'risk_id'       => $this->risk_id !== null ? ($risks[$this->risk_id]['risk_ref_no'] ?? null) : null,
            'form_data'     => ClaimFormSchema::present($this->claim_type, $this->form_data ?? []),
            /** @var array<int, array{id: int, name: string, mime_type: string|null, size_bytes: int|null, uploaded_at: string|null, url: string}> */
            'documents'     => $this->whenLoaded('documents', fn () => $this->documents->map(fn ($d) => [
                'id'          => $d->id,
                'name'        => $d->original_name,
                'mime_type'   => $d->mime_type,
                'size_bytes'  => $d->file_size,
                'uploaded_at' => $d->created_at?->toIso8601String(),
                'url'         => route('api.v1.drafts.documents.show', [$this->id, $d->id]),
            ])->values()),
            'last_saved_at' => $this->last_saved_at?->toIso8601String(),
        ];
    }
}