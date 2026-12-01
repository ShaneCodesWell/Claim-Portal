<?php

namespace App\Console\Commands;

use App\Models\Claim;
use App\Support\ClaimFormSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillIncidentDates extends Command
{
    protected $signature = 'claims:backfill-incident-date {--dry-run : Count only, change nothing}';
    protected $description = 'Fill claims.incident_date from each claim\'s stored form data';

    public function handle(): int
    {
        $dry    = (bool) $this->option('dry-run');
        $filled = 0;
        $empty  = 0;
        $sample = [];

        Claim::whereNull('incident_date')->chunkById(500, function ($claims) use ($dry, &$filled, &$empty, &$sample) {
            foreach ($claims as $claim) {
                $date = ClaimFormSchema::has($claim->claim_type)
                    ? ClaimFormSchema::eventDate($claim->claim_type, $claim->form_data ?? [])
                    : null;

                if (! $date) {
                    $empty++;
                    if (count($sample) < 20) {
                        $sample[] = $claim->claim_number;
                    }
                    continue;
                }

                if (! $dry) {
                    // Direct update: no model events, and updated_at is left alone
                    DB::table('claims')->where('id', $claim->id)->update(['incident_date' => $date->toDateString()]);
                }

                $filled++;
            }
        });

        $this->info(($dry ? '[dry run] ' : '') . "Filled: {$filled}   Left empty (missing or unreadable date): {$empty}");

        if ($sample) {
            $this->line('First empty claims: ' . implode(', ', $sample));
        }

        return self::SUCCESS;
    }
}
