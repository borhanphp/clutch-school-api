<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Homework;
use App\Models\HomeworkSubmission;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Homework set by section and subject; teachers record who handed it in. */
class HomeworkController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $sections = $user->accessibleSectionIds();

        $query = Homework::query()
            ->with(['section.schoolClass:id,name', 'subject:id,name,code', 'creator:id,name'])
            ->withCount([
                'submissions as submitted_count' => fn ($q) => $q->whereIn('status', ['submitted', 'late']),
            ])
            ->when($sections !== null, fn ($q) => $q->whereIn('section_id', $sections))
            ->when($request->filled('section_id'), fn ($q) => $q->where('section_id', $request->integer('section_id')))
            ->when($request->filled('subject_id'), fn ($q) => $q->where('subject_id', $request->integer('subject_id')))
            ->when($request->query('due') === 'upcoming', fn ($q) => $q->whereDate('due_date', '>=', now()))
            ->when($request->query('due') === 'past', fn ($q) => $q->whereDate('due_date', '<', now()))
            ->when($request->boolean('mine') && $user->role === 'teacher', fn ($q) => $q->where('created_by', $user->id))
            ->latest('due_date')
            ->latest('id');

        $page = $this->paginate($this->applySearch($query, $request, ['title', 'description', 'subject.name']), $request);

        // Families see their own children's submission status on each item.
        $ids = $user->accessibleStudentIds();
        if ($ids !== null) {
            $subs = HomeworkSubmission::whereIn('student_id', $ids)
                ->whereIn('homework_id', $page->getCollection()->pluck('id'))
                ->get()->groupBy('homework_id');
            $page->getCollection()->transform(fn (Homework $h) => [
                ...$h->toArray(),
                'my_submissions' => ($subs[$h->id] ?? collect())->map->only(['student_id', 'status', 'remarks'])->values(),
            ]);
        } else {
            $page->getCollection()->transform(fn (Homework $h) => [
                ...$h->toArray(),
                'students_count' => Student::where('section_id', $h->section_id)->where('status', 'active')->count(),
                'can_edit' => $this->canEdit($h, $user),
            ]);
        }

        return $page;
    }

    /** One homework with the section's submission checklist (staff) or the family's own status. */
    public function show(Request $request, Homework $homework): JsonResponse
    {
        $user = $request->user();
        $sections = $user->accessibleSectionIds();
        abort_if($sections !== null && ! in_array($homework->section_id, $sections, true), 403, 'You cannot view this homework.');

        $ids = $user->accessibleStudentIds();
        $students = Student::where('section_id', $homework->section_id)
            ->where('status', 'active')
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->orderBy('roll_no')->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'admission_no', 'roll_no']);
        $subs = $homework->submissions()->get()->keyBy('student_id');

        return response()->json([
            ...$homework->load(['section.schoolClass:id,name', 'subject:id,name,code', 'creator:id,name'])->toArray(),
            'can_edit' => $this->canEdit($homework, $user),
            'students' => $students->map(fn ($s) => [
                'student_id' => $s->id,
                'name' => $s->full_name,
                'admission_no' => $s->admission_no,
                'roll_no' => $s->roll_no,
                'status' => $subs[$s->id]->status ?? null,
                'remarks' => $subs[$s->id]->remarks ?? null,
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $homework = Homework::create([...$this->validated($request), 'created_by' => $request->user()->id]);

        return response()->json($homework->load(['section.schoolClass:id,name', 'subject:id,name,code']), 201);
    }

    public function update(Request $request, Homework $homework): Homework
    {
        abort_unless($this->canEdit($homework, $request->user()), 403, 'Only the teacher who set this homework (or an admin) can change it.');
        $homework->update($this->validated($request));

        return $homework->load(['section.schoolClass:id,name', 'subject:id,name,code']);
    }

    public function destroy(Request $request, Homework $homework): JsonResponse
    {
        abort_unless($this->canEdit($homework, $request->user()), 403, 'Only the teacher who set this homework (or an admin) can delete it.');
        $homework->delete();

        return response()->json(null, 204);
    }

    /** Save the submission checklist. A null status clears the row. */
    public function submissions(Request $request, Homework $homework): JsonResponse
    {
        $data = $request->validate([
            'records' => ['required', 'array', 'min:1'],
            'records.*.student_id' => [
                'required', 'distinct',
                Rule::exists('students', 'id')->where('section_id', $homework->section_id),
            ],
            'records.*.status' => ['nullable', Rule::in(HomeworkSubmission::STATUSES)],
            'records.*.remarks' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($data, $homework) {
            foreach ($data['records'] as $row) {
                $key = ['homework_id' => $homework->id, 'student_id' => $row['student_id']];
                if (empty($row['status'])) {
                    HomeworkSubmission::where($key)->delete();

                    continue;
                }
                HomeworkSubmission::updateOrCreate($key, ['status' => $row['status'], 'remarks' => $row['remarks'] ?? null]);
            }
        });

        return response()->json(['message' => 'Submissions saved.']);
    }

    private function canEdit(Homework $homework, User $user): bool
    {
        return $user->role === 'admin' || ($user->role === 'teacher' && $homework->created_by === $user->id);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'section_id' => ['required', 'exists:sections,id'],
            'subject_id' => ['required', 'exists:subjects,id'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'assigned_on' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:assigned_on'],
        ]);
    }
}
