<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('clients', 'atl_status')) {
            return;
        }

        Schema::table('clients', function (Blueprint $table) {
            $table->string('atl_status', 20)->nullable();
            $table->timestamp('atl_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['atl_status', 'atl_checked_at']);
        });
    }
};
