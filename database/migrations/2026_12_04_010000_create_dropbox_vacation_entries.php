<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dropbox_vacation_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->constrained('dropbox_sources')->cascadeOnDelete();
            $table->string('revision', 100);
            $table->string('sheet', 100);
            $table->string('cell', 16);
            $table->json('cells');
            $table->date('day');
            $table->string('code', 16);
            $table->string('kind', 40);
            $table->string('meaning', 128);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['source_id', 'sheet', 'cell']);
        });
        // Files uploaded before this source profile existed must be listed again.
        DB::table('dropbox_folders')->whereNotNull('cursor')->update(['cursor' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('dropbox_vacation_entries');
    }
};
