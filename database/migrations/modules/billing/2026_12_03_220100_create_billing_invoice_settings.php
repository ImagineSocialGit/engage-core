<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_invoice_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('issuer');
            $table->text('terms')->nullable();
            $table->unsignedSmallInteger('due_days');
            $table->json('branding');
            $table->json('services');
            $table->timestamps();
        });

        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->json('branding')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('billing_invoices', 'branding')) {
            Schema::table('billing_invoices', function (Blueprint $table): void {
                $table->dropColumn('branding');
            });
        }
        Schema::dropIfExists('billing_invoice_settings');
    }
};