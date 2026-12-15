<?php

namespace App\Console\Commands;

use App\Models\Partner;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class CreatePartner extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'partner:create {name} {--live : Create a live key (blocked until live is enabled)} {--roles=client,intermediary,staff}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create a partner key. The key is shown once.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $live  = (bool) $this->option('live');
        $roles = array_values(array_intersect(
            explode(',', (string) $this->option('roles')),
            ['client', 'intermediary', 'staff']
        ));

        $key = 'ecl_' . ($live ? 'live' : 'sbx') . '_' . Str::random(48);

        Partner::create([
            'name'          => $this->argument('name'),
            'key_prefix'    => substr($key, 0, 12),
            'key_hash'      => Partner::hashKey($key),
            'allowed_roles' => $roles,
            'sandbox_only'  => ! $live,
        ]);

        $this->info('Partner created. Copy this key now. It cannot be shown again:');
        $this->line($key);

        return self::SUCCESS;
    }
}
