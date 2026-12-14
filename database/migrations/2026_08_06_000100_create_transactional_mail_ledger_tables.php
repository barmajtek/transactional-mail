<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactional_mail_attempts', function (Blueprint $table): void {
            $table->string('attempt_id', 64)->primary();
            $table->string('profile_id', 128)->index();
            $table->string('provider', 64)->index();
            $table->string('application_id', 128)->index();
            $table->string('purpose', 128);
            $table->char('idempotency_hash', 64)->index();
            $table->unsignedInteger('recipient_count');
            $table->unsignedSmallInteger('sequence');
            $table->string('status', 64)->nullable()->index();
            $table->string('provider_message_id', 255)->nullable();
            $table->char('provider_message_id_hash', 64)->nullable()->index();
            $table->string('error_code', 128)->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('occurred_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('transactional_mail_receipts', function (Blueprint $table): void {
            $table->char('event_id_hash', 64)->primary();
            $table->string('profile_id', 128)->index();
            $table->string('provider', 64)->index();
            $table->string('status', 64)->index();
            $table->char('provider_message_id_hash', 64)->index();
            $table->char('recipient_hash', 64)->nullable()->index();
            $table->timestampTz('occurred_at');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactional_mail_receipts');
        Schema::dropIfExists('transactional_mail_attempts');
    }
};
