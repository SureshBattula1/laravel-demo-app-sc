<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('branch_transfers') && ! Schema::hasColumn('branch_transfers', 'deleted_at')) {
            Schema::table('branch_transfers', function (Blueprint $table) {
                $table->softDeletes();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('branch_transfers') && Schema::hasColumn('branch_transfers', 'deleted_at')) {
            Schema::table('branch_transfers', function (Blueprint $table) {
                $table->dropSoftDeletes();
            });
        }
    }
};
