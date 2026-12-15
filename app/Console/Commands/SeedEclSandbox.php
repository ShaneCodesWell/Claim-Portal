<?php

namespace App\Console\Commands;

use App\Enums\ClaimStatus;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Claim;
use App\Models\ClaimActivity;
use App\Models\ClaimInfoRequest;
use App\Models\Customer;
use App\Models\Policy;
use App\Models\User;
use App\Support\ClaimFormSchema;
use App\Support\Sandbox;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class SeedEclSandbox extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sandbox:seed-ecl';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create the ECL sandbox accounts, policies and claims (sandbox only)';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! Sandbox::active()) {
            $this->error('APP_SANDBOX is not true. Refusing to run.');
            return self::FAILURE;
        }

        $branchId  = Branch::where('code', 'UNRESOLVED')->value('id') ?? Branch::value('id');
        $passwords = [];

        // ── Staff ───────────────────────────────────────────────────────────
        $makeUser = function (string $email, string $name, string $role, array $extra = []) use (&$passwords, $branchId) {
            $u = User::where('email', $email)->first();

            if (! $u) {
                $pw = Str::random(16);
                $u  = User::create(array_merge([
                    'name' => $name,
                    'email' => $email,
                    'password' => $pw,
                    'role' => $role,
                    'is_active' => true,
                    'branch_id' => $branchId,
                ], $extra));
                $passwords[$email] = $pw;
            } else {
                $u->update(array_merge(['role' => $role, 'is_active' => true], $extra));
            }

            return $u;
        };

        $admin     = $makeUser('ecl-admin@example.com', 'ECL Test Admin', 'admin', ['is_admin' => true]);
        $claimHead = $makeUser('ecl-claimhead@example.com', 'ECL Test Claim Head', 'claim_head');
        $adjuster  = $makeUser('ecl-adjuster@example.com', 'ECL Test Claims Adjuster', 'claims_adjuster');
        $staff     = $makeUser('ecl-staff@example.com', 'ECL Test Staff', 'staff');
        $surveyor  = $makeUser('ecl-surveyor@example.com', 'ECL Test Surveyor', 'surveyor');
        $reviewer  = $makeUser('ecl-reviewer@example.com', 'ECL Test Reviewer', 'reviewer');
        $committee = $makeUser('ecl-committee@example.com', 'ECL Test Committee Member', 'staff', ['is_committee_member' => true]);

        // ── Customers (the two numbers ECL gave us) ─────────────────────────
        $c1 = Customer::updateOrCreate(['genova_customer_code' => 'ECLTEST1'], [
            'name' => 'ECL Test Customer One',
            'phone' => '0553880722',
            'email' => 'ecltest1@example.com',
            'sources' => ['genova'],
            'last_synced_at' => now(),
        ]);
        $c2 = Customer::updateOrCreate(['genova_customer_code' => 'ECLTEST2'], [
            'name' => 'ECL Test Customer Two',
            'phone' => '0505449648',
            'email' => 'ecltest2@example.com',
            'sources' => ['genova'],
            'last_synced_at' => now(),
        ]);

        // ── Intermediaries: one company with two users ──────────────────────
        $a1 = Agent::updateOrCreate(['genova_agent_code' => 'ECLAG-001'], [
            'name' => 'ECL Test Brokers Ltd',
            'phone' => '0553880722',
            'user_category' => 'Broker',
            'sub_user_category' => 'Broker',
            'sources' => ['genova'],
            'genova_last_synced_at' => now(),
            'primary_agent_id' => null,
        ]);
        Agent::updateOrCreate(['genova_agent_code' => 'ECLAG-002'], [
            'name' => 'ECL Test Brokers Ltd (User 2)',
            'phone' => '0505449648',
            'user_category' => 'Broker',
            'sub_user_category' => 'Broker',
            'sources' => ['genova'],
            'genova_last_synced_at' => now(),
            'primary_agent_id' => $a1->id,
        ]);

        // ── Policies ────────────────────────────────────────────────────────
        $vehicle = fn($plate, $make, $model, $year) => [
            'risk_ref_no' => $plate,
            'vehicle_make' => $make,
            'vehicle_model' => $model,
            'vehicle_yr_manufacture' => $year,
            'vehicle_chassis_no' => 'ECLCH' . Str::upper(Str::random(8)),
            'vehicle_colour' => 'WHITE',
            'vehicle_body_type' => 'SALOON',
            'sum_insured' => 100000,
            'total_premium' => 4500,
            'covers' => [['covername' => 'Comprehensive']],
        ];

        $policy = function (Customer $c, string $number, string $class, string $product, array $risks, bool $expired) use ($a1) {
            return Policy::updateOrCreate(['policy_number' => $number], [
                'customer_id' => $c->id,
                'agent_id' => $a1->id,
                'source' => 'genova',
                'external_policy_id' => 'ECLTEST-' . substr($number, -6),
                'product_name' => $product,
                'business_class_name' => $class,
                'start_date'     => $expired ? now()->subMonths(15)->toDateString() : now()->subMonths(6)->toDateString(),
                'effective_date' => $expired ? now()->subMonths(15)->toDateString() : now()->subMonths(6)->toDateString(),
                'end_date'       => $expired ? now()->subMonths(3)->toDateString() : now()->addYears(2)->toDateString(),
                'renewal_date'   => $expired ? now()->subMonths(3)->toDateString() : now()->addYears(2)->toDateString(),
                'raw_payload' => ['risks' => $risks],
                'last_synced_at' => now(),
            ]);
        };

        // Policies 000001 to 000004 already exist from earlier: link them to the test agency
        Policy::whereIn('policy_number', ['P-TEST-ECL-2026-000001', 'P-TEST-ECL-2026-000002', 'P-TEST-ECL-2026-000003', 'P-TEST-ECL-2026-000004'])
            ->update(['agent_id' => $a1->id]);

        $motor    = $policy($c1, 'P-TEST-ECL-2026-000010', 'MOTOR', 'MOTOR COMPREHENSIVE', [$vehicle('ECL 1010-26', 'TOYOTA', 'COROLLA', 2020)], false);
        $fire     = $policy($c1, 'P-TEST-ECL-2026-000011', 'FIRE', 'HAPPY HOME INSURANCE POLICY', [], false);
        $ga       = $policy($c1, 'P-TEST-ECL-2026-000012', 'GENERAL ACCIDENT', 'VANGUARD SAFE TRAVEL (VST)', [], false);
        $policy($c1, 'P-TEST-ECL-2026-000013', 'MOTOR', 'MOTOR COMPREHENSIVE', [$vehicle('ECL 1313-26', 'HONDA', 'CIVIC', 2018)], true);
        $policy($c2, 'P-TEST-ECL-2026-000014', 'FIRE', 'HAPPY HOME INSURANCE POLICY', [], true);
        $policy($c2, 'P-TEST-ECL-2026-000015', 'GENERAL ACCIDENT', 'VANGUARD SAFE TRAVEL (VST)', [], true);

        // ── Claims at every stage (fleet policy 000004 is left for fresh claims) ──
        $plan = [
            ['submitted',        $motor, 'motor'],
            ['under_review',     $motor, 'motor'],
            ['pending_info',     $fire,  'fire'],
            ['under_survey',     $motor, 'motor'],
            ['survey_completed', $motor, 'motor'],
            ['committee_review', $motor, 'motor'],
            ['approved',         $ga,    'general_accident'],
            ['rejected',         $motor, 'motor'],
            ['closed',           $motor, 'motor'],
            ['cancelled',        $motor, 'motor'],
        ];

        $assigned = ['assigned_to' => $staff->id, 'assigned_by' => $admin->id, 'assigned_at' => now()->subDays(5)];
        $survey   = ['surveyed_by' => $surveyor->id, 'surveyed_at' => now()->subDays(4)];
        $decided  = [
            'committee_review_at' => now()->subDays(2),
            'committee_decided_by' => $committee->id,
            'committee_decided_at' => now()->subDay(),
            'committee_notes' => 'Seeded sandbox decision.'
        ];

        $created = 0;

        foreach ($plan as [$status, $pol, $type]) {
            $marker = 'ecl-seed-' . $status;

            if (Claim::where('form_data->_seed', $marker)->exists()) {
                continue;
            }

            $eventField = ClaimFormSchema::definition($type)['event_field'];
            $eventDay   = now()->subDays(10)->toDateString();

            $formData = [
                '_seed' => $marker,
                'fullname' => 'ECL Test Customer One',
                $eventField => $type === 'fire' ? $eventDay . 'T10:00' : $eventDay,
                'exact_location' => 'Accra (sandbox)',
                'accident_description' => 'Seeded sandbox claim, please ignore.',
                'registration_no' => $pol->raw_payload['risks'][0]['risk_ref_no'] ?? null,
            ];

            $extra = match ($status) {
                'submitted'        => [],
                'under_review', 'pending_info', 'cancelled' => $assigned,
                'under_survey'     => $assigned + $survey,
                'survey_completed' => $assigned + $survey + ['survey_completed_at' => now()->subDays(3), 'survey_notes' => 'Seeded survey notes.'],
                'committee_review' => $assigned + ['committee_review_at' => now()->subDays(2)],
                'approved', 'rejected' => $assigned + $decided,
                'closed'           => $assigned + $decided + ['finalized_by' => $claimHead->id, 'finalized_at' => now()],
            };

            $claim = Claim::create(array_merge([
                'claim_number' => Claim::generateClaimNumber(),
                'customer_id' => $c1->id,
                'policy_id' => $pol->id,
                'branch_id' => $branchId,
                'claim_type' => $type,
                'source' => 'customer_portal',
                'status' => $status,
                'amount' => 100000,
                'form_data' => $formData,
                'submitted_at' => now()->subDays(8),
            ], $extra));

            ClaimActivity::create([
                'claim_id' => $claim->id,
                'customer_id' => $c1->id,
                'action' => 'submitted',
                'note' => 'Claim submitted (sandbox seed).',
            ]);

            if ($status === 'pending_info') {
                ClaimInfoRequest::create([
                    'claim_id' => $claim->id,
                    'requested_by' => $staff->id,
                    'note' => 'Please send the repair receipt.',
                    'previous_status' => 'under_review',
                    'status' => ClaimInfoRequest::PENDING,
                    'sms_status' => ClaimInfoRequest::SMS_SENT,
                    'sms_sent_at' => now(),
                ]);
            }

            $created++;
        }

        $this->info("Seeded. New claims created: {$created}.");

        if ($passwords) {
            $this->warn('New staff passwords (shown once, send each through a secure channel):');
            $this->table(['Email', 'Password'], collect($passwords)->map(fn($p, $e) => [$e, $p])->values()->all());
        } else {
            $this->line('No new staff users were created, so no passwords to show.');
        }

        return self::SUCCESS;
    }
}
