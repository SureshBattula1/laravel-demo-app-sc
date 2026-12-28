<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('holidays') || ! Schema::hasColumn('holidays', 'type')) {
            return;
        }

        DB::statement("ALTER TABLE holidays MODIFY COLUMN type VARCHAR(50) NOT NULL DEFAULT 'School'");
    }

    public function down(): void
    {
        // Keep the widened type column; reversing to a narrower enum can drop Event rows.
    }
};
