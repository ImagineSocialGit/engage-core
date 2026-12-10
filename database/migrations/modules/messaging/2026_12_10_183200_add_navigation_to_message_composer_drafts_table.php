<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('message_composer_drafts', function (Blueprint $table): void {
            $table->string('creation_method', 16)->default('new');
            $table->json('visited_panels')->nullable();
            $table->string('purpose_choice', 128)->nullable();
            $table->string('channel_choice', 16)->nullable();
            $table->unsignedBigInteger('source_version_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('message_composer_drafts', function (Blueprint $table): void {
            $table->dropColumn(['creation_method', 'visited_panels', 'source_version_id', 'purpose_choice', 'channel_choice']);
        });
    }
};