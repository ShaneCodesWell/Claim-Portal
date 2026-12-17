<?php

namespace App\Support;

class LiabilityGuideRules
{
    public static function rules(): array
    {
        return [
            'branch_dept'              => ['nullable', 'string', 'max:255'],
            'form_date'                => ['nullable', 'date'],
            'claim_number'             => ['nullable', 'string', 'max:255'],
            'vehicle_number'           => ['nullable', 'string', 'max:255'],
            'references'               => ['nullable', 'array'],
            'references.*'             => ['string'],
            'insured'                  => ['nullable', 'string', 'max:255'],
            'insured_name_arf'         => ['nullable', 'string', 'max:255'],
            'vehicle_owner_name_pr'    => ['nullable', 'string', 'max:255'],
            'driver_name_arf'          => ['nullable', 'string', 'max:255'],
            'driver_name_pr'           => ['nullable', 'string', 'max:255'],
            'license_first_issued'     => ['nullable', 'date'],
            'driver_age'               => ['nullable', 'integer', 'min:0', 'max:120'],
            'period_of_insurance_from' => ['nullable', 'date'],
            'period_of_insurance_to'   => ['nullable', 'date', 'after_or_equal:period_of_insurance_from'],
            'date_of_accident'         => ['nullable', 'date'],
            'use_clause'               => ['nullable', 'string', 'max:255'],
            'premium_payable'          => ['nullable', 'numeric', 'min:0'],
            'premium_paid'             => ['nullable', 'numeric', 'min:0'],
            'brief_facts'              => ['nullable', 'string'],
            'recommendation'           => ['nullable', 'string'],
            'staff_signature'          => ['nullable', 'string', 'max:255'],
            'comments'                 => ['nullable', 'array'],
            'comments.*.text'          => ['nullable', 'string'],
            'comments.*.signature'     => ['nullable', 'string', 'max:255'],
            'reinsurance_recovery'     => ['nullable', 'in:Y,N'],
            'reinsurance_type'         => ['nullable', 'array'],
            'reinsurance_type.*'       => ['string'],
            'reinsurance_notified'     => ['nullable', 'in:Y,N'],
            'notification_date'        => ['nullable', 'date'],
            'facultative'              => ['nullable', 'array'],
            'facultative.*.company'    => ['nullable', 'string', 'max:255'],
            'facultative.*.percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'manager_decision'         => ['nullable', 'string', 'max:255'],
            'manager_signature'        => ['nullable', 'string', 'max:255'],
        ];
    }
}
