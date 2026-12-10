<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_composer_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('panel', 32)->default('context');
            $table->unsignedInteger('revision')->default(1);
            $table->string('related_to', 128)->nullable();
            $table->string('authoring_option', 128)->nullable();
            $table->string('name', 191)->nullable();
            $table->string('subject', 255)->nullable();
            $table->text('body')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_composer_drafts');
    }
};