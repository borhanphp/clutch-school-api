<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Co-curricular activities: clubs, sports teams, arts and community groups, with their members. */
class ActivityController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $mine = $user->accessibleStudentIds();

        $query = Activity::query()
            ->with('teacher.user:id,name')
            ->withCount('students')
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->query('category')))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($mine !== null, fn ($q) => $q->where('is_active', true))
            ->orderBy('name');

        $page = $this->paginate($this->applySearch($query, $request, ['name', 'description', 'venue']), $request);

        // Families also see which of their children belong to each activity.
        if ($mine !== null) {
            $enrolled = Student::whereIn('id', $mine)->with('activities:id')->get()
                ->flatMap(fn ($s) => $s->activities->map(fn ($a) => [$a->id, $s->full_name]))
                ->groupBy(0)->map(fn ($pairs) => $pairs->pluck(1)->all());
            $page->getCollection()->transform(fn (Activity $a) => [...$a->toArray(), 'my_members' => $enrolled[$a->id] ?? []]);
        } else {
            $page->getCollection()->transform(fn (Activity $a) => [...$a->toArray(), 'can_manage' => $a->managedBy($user)]);
        }

        return $page;
    }

    public function show(Request $request, Activity $activity): JsonResponse
    {
        $user = $request->user();
        $ids = $user->accessibleStudentIds();

        $members = $activity->students()
            ->with('section.schoolClass:id,name')
            ->when($ids !== null, fn ($q) => $q->whereIn('students.id', $ids))
            ->orderBy('first_name')
            ->get(['students.id', 'first_name', 'last_name', 'admission_no', 'section_id']);

        return response()->json([
            ...$activity->load('teacher.user:id,name')->loadCount('students')->toArray(),
            'members' => $members->map(fn ($s) => [
                'student_id' => $s->id,
                'name' => $s->full_name,
                'admission_no' => $s->admission_no,
                'class' => $s->section ? $s->section->schoolClass?->name.' - '.$s->section->name : null,
                'role' => $s->pivot->role,
                'joined_on' => $s->pivot->joined_on,
            ]),
            'achievements' => $activity->achievements()->with('student:id,first_name,last_name')
                ->when($ids !== null, fn ($q) => $q->whereIn('student_id', $ids))
                ->latest('date')->limit(20)->get(),
            'can_manage' => $activity->managedBy($user),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(Activity::create($this->validated($request)), 201);
    }

    public function update(Request $request, Activity $activity): Activity
    {
        $activity->update($this->validated($request, $activity));

        return $activity->load('teacher.user:id,name')->loadCount('students');
    }

    public function destroy(Activity $activity): JsonResponse
    {
        $activity->delete();

        return response()->json(null, 204);
    }

    /** Enrol students (admin or the teacher in charge). */
    public function addMembers(Request $request, Activity $activity): JsonResponse
    {
        abort_unless($activity->managedBy($request->user()), 403, 'Only an admin or the teacher in charge can change members.');

        $data = $request->validate([
            'student_ids' => ['required', 'array', 'min:1'],
            'student_ids.*' => ['integer', 'distinct', Rule::exists('students', 'id')->where('status', 'active')],
            'role' => ['nullable', 'string', 'max:30'],
        ]);

        $existing = $activity->students()->pluck('students.id')->all();
        $new = array_values(array_diff($data['student_ids'], $existing));

        if ($activity->capacity && count($existing) + count($new) > $activity->capacity) {
            abort(422, "{$activity->name} has room for ".max(0, $activity->capacity - count($existing)).' more member(s).');
        }

        $activity->students()->attach(
            collect($new)->mapWithKeys(fn ($id) => [$id => ['role' => $data['role'] ?? 'member', 'joined_on' => now()->toDateString()]])->all()
        );

        return response()->json(['message' => count($new).' student(s) added.', 'count' => count($new)]);
    }

    public function updateMember(Request $request, Activity $activity, Student $student): JsonResponse
    {
        abort_unless($activity->managedBy($request->user()), 403, 'Only an admin or the teacher in charge can change members.');
        $data = $request->validate(['role' => ['required', 'string', 'max:30']]);
        $activity->students()->updateExistingPivot($student->id, $data);

        return response()->json(['message' => 'Member updated.']);
    }

    public function removeMember(Request $request, Activity $activity, Student $student): JsonResponse
    {
        abort_unless($activity->managedBy($request->user()), 403, 'Only an admin or the teacher in charge can change members.');
        $activity->students()->detach($student->id);

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?Activity $activity = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('activities')->ignore($activity)],
            'category' => ['required', Rule::in(Activity::CATEGORIES)],
            'description' => ['nullable', 'string'],
            'teacher_id' => ['nullable', 'exists:teachers,id'],
            'schedule' => ['nullable', 'string', 'max:255'],
            'venue' => ['nullable', 'string', 'max:255'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'fee' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['boolean'],
        ]);
    }
}
