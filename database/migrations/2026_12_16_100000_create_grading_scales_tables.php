<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Grading scales that can differ per class: e.g. descriptive grades for Playgroup to KG,
 * A*–U for Class 1 to A Level. A class without a scale uses the default scale.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grading_scales', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('grade_bands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grading_scale_id')->constrained()->cascadeOnDelete();
            $table->string('grade', 10);
            $table->decimal('min_percent', 5, 2);       // lowest percentage that earns this grade
            $table->decimal('grade_point', 4, 2)->nullable(); // null: the scale has no GPA
            $table->string('remark', 100)->nullable();   // e.g. "Outstanding"
            $table->boolean('is_fail')->default(false);
            $table->timestamps();
            $table->unique(['grading_scale_id', 'grade']);
        });

        Schema::table('school_classes', function (Blueprint $table) {
            $table->foreignId('grading_scale_id')->nullable()->after('numeric_level')->constrained()->nullOnDelete();
        });

        // Keep results unchanged for schools that already have data: the scale used until now.
        $now = now();
        $id = DB::table('grading_scales')->insertGetId([
            'name' => 'Standard (GPA 4.0)',
            'description' => 'Letter grades with a 4-point GPA. Below 50% is a fail.',
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('grade_bands')->insert(array_map(fn ($b) => [
            'grading_scale_id' => $id, 'grade' => $b[0], 'min_percent' => $b[1], 'grade_point' => $b[2],
            'remark' => null, 'is_fail' => $b[0] === 'F', 'created_at' => $now, 'updated_at' => $now,
        ], [['A+', 90, 4.0], ['A', 80, 3.7], ['B', 70, 3.0], ['C', 60, 2.0], ['D', 50, 1.0], ['F', 0, 0.0]]));
    }

    public function down(): void
    {
        Schema::table('school_classes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('grading_scale_id');
        });
        Schema::dropIfExists('grade_bands');
        Schema::dropIfExists('grading_scales');
    }
};
