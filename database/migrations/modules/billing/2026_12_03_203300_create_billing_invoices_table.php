<?php

use App\Modules\Billing\Models\BillingPaymentRequest;
use App\Modules\Core\Models\Contact;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignIdFor(Contact::class)->nullable()->constrained()->nullOnDelete();
            $table->foreignIdFor(BillingPaymentRequest::class)->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('number', 40)->nullable()->unique();
            $table->string('currency', 3);
            $table->unsignedBigInteger('total_cents');
            $table->json('issuer');
            $table->json('recipient');
            $table->json('line_items');
            $table->date('due_date');
            $table->text('terms')->nullable();
            $table->date('issue_date')->nullable();
            $table->timestamp('issued_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_invoices');
    }
};