<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_invoice_schedules', function (Blueprint $table): void {
            $table->id();
            $table->uuid('creation_token')->unique();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('label', 150);
            $table->string('kind', 20);
            $table->string('status', 20);
            $table->string('timezone', 64);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->date('next_on')->nullable();
            $table->unsignedInteger('generated_count')->default(0);
            $table->unsignedSmallInteger('installment_count')->nullable();
            $table->json('recurrence');
            $table->json('invoice_snapshot');
            $table->timestamps();
            $table->index(['status', 'next_on']);
        });

        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->foreignId('billing_invoice_schedule_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('scheduled_on')->nullable();
            $table->unsignedInteger('schedule_sequence')->nullable();
            $table->unique(['billing_invoice_schedule_id', 'scheduled_on'], 'billing_invoice_schedule_date_unique');
            $table->unique(['billing_invoice_schedule_id', 'schedule_sequence'], 'billing_invoice_schedule_sequence_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('billing_invoice_schedules')->exists()) {
            throw new RuntimeException('Cannot remove Billing schedules while schedule history exists.');
        }

        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->dropUnique('billing_invoice_schedule_date_unique');
            $table->dropUnique('billing_invoice_schedule_sequence_unique');
            $table->dropConstrainedForeignId('billing_invoice_schedule_id');
            $table->dropColumn(['scheduled_on', 'schedule_sequence']);
        });
        Schema::dropIfExists('billing_invoice_schedules');
    }
};