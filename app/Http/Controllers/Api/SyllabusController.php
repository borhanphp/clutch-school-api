<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Section;
use App\Models\SyllabusTopic;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Syllabus / lesson plan per class and subject, with progress tracking by teachers. */
class SyllabusController extends Controller
{
    public function index(Request $request)
    {
        $classIds = $this->familyClassIds($request->user());

        $query = SyllabusTopic::query()
            ->with(['schoolClass:id,name', 'subject:id,name,code'])
            ->when($classIds !== null, fn ($q) => $q->whereIn('school_class_id', $classIds))
            ->when($request->filled('school_class_id'), fn ($q) => $q->where('school_class_id', $request->integer('school_class_id')))
            ->when($request->filled('subject_id'), fn ($q) => $q->where('subject_id', $request->integer('subject_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->orderBy('school_class_id')
            ->orderBy('subject_id')
            ->orderBy('sort_order')
            ->orderBy('planned_start')
            ->orderBy('id');

        return $this->paginate($this->applySearch($query, $request, ['title', 'description', 'term']), $request);
    }

    /** Completion per subject for a class (?school_class_id=). */
    public function progress(Request $request): JsonResponse
    {
        $data = $request->validate(['school_class_id' => ['required', 'exists:school_classes,id']]);
        $classIds = $this->familyClassIds($request->user());
        abort_if($classIds !== null && ! in_array((int) $data['school_class_id'], $classIds, true), 403, 'You cannot view this class.');

        $topics = SyllabusTopic::with('subject:id,name,code')->where('school_class_id', $data['school_class_id'])->get();

        return response()->json([
            'subjects' => $topics->groupBy('subject_id')->map(fn ($rows) => [
                'subject_id' => $rows->first()->subject_id,
                'subject' => $rows->first()->subject?->name,
                'total' => $rows->count(),
                'completed' => $rows->where('status', 'completed')->count(),
                'in_progress' => $rows->where('status', 'in_progress')->count(),
                'percentage' => round($rows->where('status', 'completed')->count() / $rows->count() * 100),
            ])->sortBy('subject')->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $data['academic_year_id'] ??= AcademicYear::current()?->id;
        $data['sort_order'] ??= (int) SyllabusTopic::where('school_class_id', $data['school_class_id'])
            ->where('subject_id', $data['subject_id'])->max('sort_order') + 1;

        $topic = SyllabusTopic::create($this->withCompletion($data));

        return response()->json($topic->load(['schoolClass:id,name', 'subject:id,name,code']), 201);
    }

    public function update(Request $request, SyllabusTopic $syllabusTopic): SyllabusTopic
    {
        $syllabusTopic->update($this->withCompletion($this->validated($request), $syllabusTopic));

        return $syllabusTopic->load(['schoolClass:id,name', 'subject:id,name,code']);
    }

    /** Quick status change from the topic list. */
    public function status(Request $request, SyllabusTopic $syllabusTopic): SyllabusTopic
    {
        $data = $request->validate(['status' => ['required', Rule::in(SyllabusTopic::STATUSES)]]);
        $syllabusTopic->update($this->withCompletion($data, $syllabusTopic));

        return $syllabusTopic;
    }

    public function destroy(SyllabusTopic $syllabusTopic): JsonResponse
    {
        $syllabusTopic->delete();

        return response()->json(null, 204);
    }

    /** Completed topics get a completion date; reopened ones lose it. */
    private function withCompletion(array $data, ?SyllabusTopic $topic = null): array
    {
        if (($data['status'] ?? null) === 'completed') {
            $data['completed_on'] ??= $topic?->completed_on?->toDateString() ?? now()->toDateString();
        } elseif (isset($data['status'])) {
            $data['completed_on'] = null;
        }

        return $data;
    }

    /** @return array<int>|null */
    private function familyClassIds(User $user): ?array
    {
        $sections = $user->accessibleSectionIds();

        return $sections === null ? null : Section::whereIn('id', $sections)->pluck('school_class_id')->unique()->values()->all();
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'school_class_id' => ['required', 'exists:school_classes,id'],
            'subject_id' => ['required', 'exists:subjects,id'],
            'academic_year_id' => ['nullable', 'exists:academic_years,id'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'term' => ['nullable', 'string', 'max:30'],
            'planned_start' => ['nullable', 'date'],
            'planned_end' => ['nullable', 'date', 'after_or_equal:planned_start'],
            'status' => ['required', Rule::in(SyllabusTopic::STATUSES)],
            'completed_on' => ['nullable', 'date'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);
    }
}
