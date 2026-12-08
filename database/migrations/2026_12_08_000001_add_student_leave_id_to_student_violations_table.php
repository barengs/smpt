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
        Schema::table('student_violations', function (Blueprint $table) {
            $table->unsignedBigInteger('student_leave_id')->nullable()->after('violation_id');
            $table->foreign('student_leave_id')->references('id')->on('student_leaves')->nullOnDelete();
            $table->index('student_leave_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('student_violations', function (Blueprint $table) {
            $table->dropForeign(['student_leave_id']);
            $table->dropIndex(['student_leave_id']);
            $table->dropColumn('student_leave_id');
        });
    }
};
