<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (['approval_workflow_steps', 'approvals'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreignId('approver_id')->nullable()->after('role_id')->constrained('users')->nullOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['approval_workflow_steps', 'approvals'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropConstrainedForeignId('approver_id');
            });
        }
    }
};
