<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Section;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SectionController extends Controller
{
    public function index(Request $request)
    {
        $query = Section::query()
            ->with(['schoolClass:id,name,numeric_level', 'classTeacher.user:id,name'])
            ->withCount('students')
            ->when($request->filled('school_class_id'), fn ($q) => $q->where('school_class_id', $request->integer('school_class_id')))
            ->orderBy('school_class_id')
            ->orderBy('name');

        return $this->paginate($this->applySearch($query, $request, ['name', 'schoolClass.name']), $request);
    }

    public function store(Request $request): JsonResponse
    {
        $section = Section::create($this->validated($request));

        return response()->json($section->load('schoolClass'), 201);
    }

    public function show(Section $section): Section
    {
        return $section->load(['schoolClass.subjects', 'classTeacher.user:id,name', 'students'])->loadCount('students');
    }

    public function update(Request $request, Section $section): Section
    {
        $section->update($this->validated($request, $section));

        return $section->load('schoolClass');
    }

    public function destroy(Section $section): JsonResponse
    {
        $section->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?Section $section = null): array
    {
        return $request->validate([
            'school_class_id' => ['required', 'exists:school_classes,id'],
            'name' => [
                'required', 'string', 'max:50',
                Rule::unique('sections')->where('school_class_id', $request->input('school_class_id'))->ignore($section),
            ],
            'class_teacher_id' => ['nullable', 'exists:teachers,id'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'room' => ['nullable', 'string', 'max:50'],
        ]);
    }
}
