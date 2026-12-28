<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('branch_transfers')) {
            return;
        }

        if (! Schema::hasColumn('branch_transfers', 'effective_date')) {
            Schema::table('branch_transfers', function (Blueprint $table) {
                $table->date('effective_date')->nullable()->after('transfer_date');
            });
        }

        if (! Schema::hasColumn('branch_transfers', 'remarks')) {
            Schema::table('branch_transfers', function (Blueprint $table) {
                $table->string('remarks', 500)->nullable()->after('reason');
            });
        }

        if (! Schema::hasColumn('branch_transfers', 'metadata')) {
            Schema::table('branch_transfers', function (Blueprint $table) {
                $table->json('metadata')->nullable()->after('remarks');
            });
        }

        if (! Schema::hasColumn('branch_transfers', 'requested_by')) {
            Schema::table('branch_transfers', function (Blueprint $table) {
                $table->foreignId('requested_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            });
        }

        DB::statement("ALTER TABLE branch_transfers MODIFY status ENUM('Pending','Approved','Rejected','Completed','Cancelled') NOT NULL DEFAULT 'Pending'");
    }

    public function down(): void
    {
        if (! Schema::hasTable('branch_transfers')) {
            return;
        }

        if (Schema::hasColumn('branch_transfers', 'requested_by')) {
            Schema::table('branch_transfers', function (Blueprint $table) {
                $table->dropConstrainedForeignId('requested_by');
            });
        }

        foreach (['effective_date', 'remarks', 'metadata'] as $column) {
            if (Schema::hasColumn('branch_transfers', $column)) {
                Schema::table('branch_transfers', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
