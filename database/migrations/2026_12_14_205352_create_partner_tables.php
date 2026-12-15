<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('partners', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('key_prefix', 20);
            $table->string('key_hash', 64)->unique();
            $table->json('allowed_roles');
            $table->json('allowed_ips')->nullable();
            $table->boolean('sandbox_only')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('partner_token_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->nullable()->index();
            $table->string('role', 20)->nullable();
            $table->string('identifier_masked', 100)->nullable();
            $table->string('outcome', 10);          // issued | denied
            $table->string('error_code', 40)->nullable();
            $table->string('actor_type', 20)->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('external_ref', 100)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('partner_token_logs');
        Schema::dropIfExists('partners');
    }
};
