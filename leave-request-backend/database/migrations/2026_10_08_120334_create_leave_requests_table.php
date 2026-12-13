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
        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();

            // Foreign key constraint enforcing referential integrity to employees.id
            $table->foreignId('employee_id')
                  ->constrained('employees')
                  ->restrictOnDelete();

            $table->text('reason');
            $table->date('start_date');
            $table->date('end_date');

            $table->enum('status', ['pending', 'approved', 'rejected'])
                  ->default('pending');

            $table->text('rejection_reason')->nullable();

            $table->timestamps();

            // Composite index to speed up lockForUpdate() overlap & status queries per employee
            $table->index(['employee_id', 'status', 'start_date', 'end_date'], 'idx_employee_leave_dates');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('leave_requests');
    }
};
