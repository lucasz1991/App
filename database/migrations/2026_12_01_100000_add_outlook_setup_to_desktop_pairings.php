<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outlook_desktop_pairings', function (Blueprint $table): void {
            $table->unsignedBigInteger('setup_identity_id')->nullable();
            $table->timestamp('setup_downloaded_at')->nullable();
            $table->char('setup_challenge', 64)->nullable();
            $table->timestamp('setup_grant_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('outlook_desktop_pairings', function (Blueprint $table): void {
            $table->dropColumn(['setup_identity_id', 'setup_downloaded_at', 'setup_challenge', 'setup_grant_expires_at']);
        });
    }
};
