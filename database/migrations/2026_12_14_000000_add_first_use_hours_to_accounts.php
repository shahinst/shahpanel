<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('accounts', 'first_use_hours')) {
            return;
        }

        Schema::table('accounts', function (Blueprint $table): void {
            // Set while the period waits for the first connection; cleared once it starts.
            $table->unsignedInteger('first_use_hours')->nullable()->after('expiry_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('accounts', 'first_use_hours')) {
            Schema::table('accounts', fn (Blueprint $table) => $table->dropColumn('first_use_hours'));
        }
    }
};
