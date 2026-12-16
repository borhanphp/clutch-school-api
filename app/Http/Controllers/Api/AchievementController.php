<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Achievement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Awards and competition results, recorded by staff. Families see their own children's. */
class AchievementController extends Controller
{
    public function index(Request $request)
    {
        $ids = $request->user()->accessibleStudentIds();

        $query = Achievement::query()
            ->with(['student:id,first_name,last_name,admission_no,section_id', 'student.section.schoolClass:id,name', 'activity:id,name'])
            ->when($ids !== null, fn ($q) => $q->whereIn('student_id', $ids))
            ->when($request->filled('student_id'), fn ($q) => $q->where('student_id', $request->integer('student_id')))
            ->when($request->filled('activity_id'), fn ($q) => $q->where('activity_id', $request->integer('activity_id')))
            ->when($request->filled('level'), fn ($q) => $q->where('level', $request->query('level')))
            ->latest('date')
            ->latest('id');

        return $this->paginate(
            $this->applySearch($query, $request, ['title', 'position', 'student.first_name', 'student.last_name', 'student.admission_no']),
            $request,
        );
    }

    public function store(Request $request): JsonResponse
    {
        $achievement = Achievement::create($this->validated($request));

        return response()->json($achievement->load(['student:id,first_name,last_name', 'activity:id,name']), 201);
    }

    public function update(Request $request, Achievement $achievement): Achievement
    {
        $achievement->update($this->validated($request));

        return $achievement->load(['student:id,first_name,last_name', 'activity:id,name']);
    }

    public function destroy(Achievement $achievement): JsonResponse
    {
        $achievement->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'student_id' => ['required', 'exists:students,id'],
            'activity_id' => ['nullable', 'exists:activities,id'],
            'title' => ['required', 'string', 'max:255'],
            'level' => ['required', Rule::in(Achievement::LEVELS)],
            'position' => ['nullable', 'string', 'max:100'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'description' => ['nullable', 'string'],
        ]);
    }
}
