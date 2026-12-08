<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_manual_payment_methods', function (Blueprint $table): void {
            $table->string('key', 64)->primary();
            $table->string('label', 120);
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(100);
            $table->boolean('reference_required')->default(false);
            $table->timestamps();
        });

        // Preserve the identities used by the first manual reconciliation workflow.
        $defaults = [
            'check' => 'Check', 'cash' => 'Cash', 'ach' => 'ACH transfer',
            'wire' => 'Wire transfer', 'external' => 'Externally processed payment', 'other' => 'Other',
        ];
        $order = 0;
        foreach ($defaults as $key => $label) {
            DB::table('billing_manual_payment_methods')->insert([
                'key' => $key, 'label' => $label, 'active' => true,
                'sort_order' => $order += 10, 'reference_required' => false,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_manual_payment_methods');
    }
};