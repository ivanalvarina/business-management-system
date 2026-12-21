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
        Schema::create('thirteenth_month_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thirteenth_month_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->string('employee_number', 50);
            $table->string('employee_name');
            $table->string('department')->nullable();
            $table->string('job_title');
            $table->string('employment_type');
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('remarks')->nullable();
            $table->timestamps();

            $table->unique(['thirteenth_month_run_id', 'employee_id'], 'thirteenth_month_items_run_employee_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('thirteenth_month_items');
    }
};
