<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guardians', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('relation', 30)->default('parent'); // father | mother | guardian ...
            $table->string('phone', 30);
            $table->string('email')->nullable();
            $table->string('occupation')->nullable();
            $table->text('address')->nullable();
            $table->timestamps();
        });

        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('admission_no', 40)->unique();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('gender', 10);
            $table->date('date_of_birth')->nullable();
            $table->string('blood_group', 5)->nullable();
            $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('guardian_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('roll_no')->nullable();
            $table->date('admission_date')->nullable();
            $table->text('address')->nullable();
            $table->string('status', 20)->default('active')->index(); // active | inactive | graduated
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('students');
        Schema::dropIfExists('guardians');
    }
};
