<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penalty waivers: management forgives a loan's late / overdue penalty. Installment penalty owed becomes
 * penalty_charged − penalty_paid − penalty_waived. No journal — penalties only become income when paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loan_schedules', function (Blueprint $table) {
            $table->decimal('penalty_waived', 15, 2)->default(0)->after('penalty_paid');
        });

        Schema::create('loan_penalty_waivers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained()->cascadeOnDelete();
            $table->date('waive_date');
            $table->decimal('amount', 15, 2);
            $table->text('reason');
            $table->json('lines');                       // [{schedule_id, installment_no, amount, charged_now}]
            $table->string('status', 20)->default('applied');   // applied | reversed | cleared
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_penalty_waivers');
        Schema::table('loan_schedules', function (Blueprint $table) {
            $table->dropColumn('penalty_waived');
        });
    }
};
