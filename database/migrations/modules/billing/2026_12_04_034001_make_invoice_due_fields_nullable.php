<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->date('due_date')->nullable()->change();
        });
        Schema::table('billing_invoice_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('due_days')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Do not invent due dates or terms merely to satisfy the previous schema.
        if (DB::table('billing_invoices')->whereNull('due_date')->exists()
            || DB::table('billing_invoice_settings')->whereNull('due_days')->exists()) {
            throw new RuntimeException('Cannot restore mandatory due dates while undated Billing records exist. Restore a reviewed backup instead.');
        }
        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->date('due_date')->nullable(false)->change();
        });
        Schema::table('billing_invoice_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('due_days')->nullable(false)->change();
        });
    }
};