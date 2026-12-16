<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SchoolClass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SchoolClassController extends Controller
{
    public function index(Request $request)
    {
        $query = SchoolClass::query()
            ->withCount(['sections', 'students'])
            ->with(['subjects:id,name,code', 'gradingScale:id,name'])
            ->orderBy('numeric_level')
            ->orderBy('name');

        return $this->paginate($this->applySearch($query, $request, ['name']), $request);
    }

    public function store(Request $request): JsonResponse
    {
        $class = SchoolClass::create($this->validated($request));

        return response()->json($class, 201);
    }

    public function show(SchoolClass $schoolClass): SchoolClass
    {
        return $schoolClass->load(['sections.classTeacher.user:id,name', 'subjects', 'gradingScale.bands'])
            ->loadCount(['sections', 'students']);
    }

    public function update(Request $request, SchoolClass $schoolClass): SchoolClass
    {
        $schoolClass->update($this->validated($request, $schoolClass));

        return $schoolClass->load('gradingScale:id,name');
    }

    public function destroy(SchoolClass $schoolClass): JsonResponse
    {
        $schoolClass->delete();

        return response()->json(null, 204);
    }

    /** Replace the subjects taught in a class: subjects[] = {subject_id, teacher_id?}. */
    public function syncSubjects(Request $request, SchoolClass $schoolClass): SchoolClass
    {
        $data = $request->validate([
            'subjects' => ['present', 'array'],
            'subjects.*.subject_id' => ['required', 'distinct', 'exists:subjects,id'],
            'subjects.*.teacher_id' => ['nullable', 'exists:teachers,id'],
        ]);

        $sync = collect($data['subjects'])
            ->mapWithKeys(fn ($row) => [$row['subject_id'] => ['teacher_id' => $row['teacher_id'] ?? null]]);

        $schoolClass->subjects()->sync($sync);

        return $schoolClass->load('subjects');
    }

    private function validated(Request $request, ?SchoolClass $class = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('school_classes')->ignore($class)],
            'numeric_level' => ['nullable', 'integer', 'min:0', 'max:100'],
            'grading_scale_id' => ['nullable', 'exists:grading_scales,id'],
            'description' => ['nullable', 'string'],
        ]);
    }
}
