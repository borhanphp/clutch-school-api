<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leave, staff attendance, fee types and discounts, accounts, co-curricular
 * activities, events, syllabus and homework.
 */
return new class extends Migration
{
    public function up(): void
    {
        // --- Leave ---------------------------------------------------------------
        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('applies_to', 20)->default('staff'); // staff | student
            $table->unsignedSmallInteger('days_per_year')->nullable(); // null = no yearly limit
            $table->boolean('is_paid')->default(true);
            $table->timestamps();
            $table->unique(['name', 'applies_to']);
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who applied
            $table->foreignId('teacher_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('leave_type_id')->constrained()->restrictOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedSmallInteger('days');
            $table->text('reason');
            $table->string('status', 20)->default('pending')->index(); // pending | approved | rejected | cancelled
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note')->nullable();
            $table->timestamps();
            $table->index(['start_date', 'end_date']);
        });

        // --- Staff attendance ------------------------------------------------------
        Schema::create('staff_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->constrained()->cascadeOnDelete();
            $table->date('date')->index();
            $table->string('status', 20); // present | absent | late | half_day | leave
            $table->time('check_in')->nullable();
            $table->time('check_out')->nullable();
            $table->string('remarks')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['teacher_id', 'date']);
        });

        // --- Fees ------------------------------------------------------------------
        Schema::create('fee_types', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->decimal('amount', 12, 2);
            $table->string('frequency', 20)->default('monthly'); // one_time | monthly | term | annual
            $table->foreignId('school_class_id')->nullable()->constrained()->nullOnDelete(); // null = all classes
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::table('fee_invoices', function (Blueprint $table) {
            $table->foreignId('fee_type_id')->nullable()->after('academic_year_id')->constrained()->nullOnDelete();
            $table->decimal('discount', 12, 2)->default(0)->after('amount');
        });

        // --- Accounts --------------------------------------------------------------
        Schema::create('account_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type', 10); // income | expense
            $table->timestamps();
            $table->unique(['name', 'type']);
        });

        Schema::create('account_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('type', 10)->index(); // income | expense
            $table->foreignId('account_category_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->date('date')->index();
            $table->string('description');
            $table->string('payee')->nullable(); // paid to / received from
            $table->string('method', 20)->default('cash');
            $table->string('reference')->nullable();
            $table->foreignId('teacher_id')->nullable()->constrained()->nullOnDelete(); // salary payments
            $table->string('period', 7)->nullable(); // YYYY-MM for salary payments
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['teacher_id', 'period']);
        });

        // --- Co-curricular ---------------------------------------------------------
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('category', 30); // club | sport | arts | academic | community
            $table->text('description')->nullable();
            $table->foreignId('teacher_id')->nullable()->constrained()->nullOnDelete(); // teacher in charge
            $table->string('schedule')->nullable(); // e.g. "Wednesdays 3:30 pm"
            $table->string('venue')->nullable();
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->decimal('fee', 10, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('activity_student', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('role', 30)->default('member'); // member | captain | secretary ...
            $table->date('joined_on')->nullable();
            $table->timestamps();
            $table->unique(['activity_id', 'student_id']);
        });

        Schema::create('achievements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('activity_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->string('level', 20)->default('school'); // school | district | state | national | international
            $table->string('position')->nullable(); // e.g. "1st place", "Gold"
            $table->date('date');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('type', 20)->default('event'); // holiday | event | exam | meeting | sports | cultural
            $table->date('start_date')->index();
            $table->date('end_date');
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->string('venue')->nullable();
            $table->string('audience', 20)->default('all'); // all | staff | students | parents
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // --- Curriculum ------------------------------------------------------------
        Schema::create('syllabus_topics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_year_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('term', 30)->nullable();
            $table->date('planned_start')->nullable();
            $table->date('planned_end')->nullable();
            $table->string('status', 20)->default('planned'); // planned | in_progress | completed
            $table->date('completed_on')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['school_class_id', 'subject_id']);
        });

        Schema::create('homework', function (Blueprint $table) {
            $table->id();
            $table->foreignId('section_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->date('assigned_on');
            $table->date('due_date')->index();
            $table->timestamps();
        });

        Schema::create('homework_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('homework_id')->constrained('homework')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20); // submitted | late | missing
            $table->string('remarks')->nullable();
            $table->timestamps();
            $table->unique(['homework_id', 'student_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('homework_submissions');
        Schema::dropIfExists('homework');
        Schema::dropIfExists('syllabus_topics');
        Schema::dropIfExists('events');
        Schema::dropIfExists('achievements');
        Schema::dropIfExists('activity_student');
        Schema::dropIfExists('activities');
        Schema::dropIfExists('account_transactions');
        Schema::dropIfExists('account_categories');
        Schema::table('fee_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fee_type_id');
            $table->dropColumn('discount');
        });
        Schema::dropIfExists('fee_types');
        Schema::dropIfExists('staff_attendances');
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('leave_types');
    }
};
