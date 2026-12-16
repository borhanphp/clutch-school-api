<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TeacherController extends Controller
{
    private const USER_FIELDS = ['name', 'email', 'phone', 'password', 'is_active'];

    private const PRIVATE_FIELDS = ['salary', 'date_of_birth', 'address'];

    public function index(Request $request)
    {
        $query = Teacher::query()
            ->with('user:id,name,email,phone,is_active')
            ->withCount('sections')
            ->latest('id');

        $page = $this->paginate(
            $this->applySearch($query, $request, ['employee_no', 'qualification', 'user.name', 'user.email']),
            $request,
        );

        if ($request->user()->role !== 'admin') {
            $page->getCollection()->each(fn (Teacher $t) => $t->makeHidden(self::PRIVATE_FIELDS));
        }

        return $page;
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $teacher = DB::transaction(function () use ($data) {
            $user = User::create([...Arr::only($data, self::USER_FIELDS), 'role' => 'teacher']);

            return Teacher::create([...Arr::except($data, self::USER_FIELDS), 'user_id' => $user->id]);
        });

        return response()->json($teacher->load('user'), 201);
    }

    public function show(Request $request, Teacher $teacher): JsonResponse
    {
        // Colleagues see the working profile; pay and personal details are for admins and the teacher.
        $user = $request->user();
        if ($user->role !== 'admin' && $user->id !== $teacher->user_id) {
            $teacher->makeHidden(self::PRIVATE_FIELDS);
        }

        $teacher->load([
            'user',
            'sections' => fn ($q) => $q->with('schoolClass:id,name')->withCount('students'),
            'activities:id,name,category,teacher_id',
            'timetableEntries' => fn ($q) => $q->with(['subject:id,name', 'section.schoolClass:id,name'])
                ->orderBy('day_of_week')->orderBy('start_time'),
        ]);

        // Subjects this teacher is assigned to teach, per class.
        $subjects = DB::table('class_subject')
            ->join('school_classes', 'school_classes.id', '=', 'class_subject.school_class_id')
            ->join('subjects', 'subjects.id', '=', 'class_subject.subject_id')
            ->where('class_subject.teacher_id', $teacher->id)
            ->orderBy('school_classes.numeric_level')
            ->get(['school_classes.name as class', 'subjects.name as subject', 'subjects.code']);

        return response()->json([
            ...$teacher->toArray(),
            'subjects' => $subjects,
            'periods_per_week' => $teacher->timetableEntries->count(),
        ]);
    }

    public function update(Request $request, Teacher $teacher): Teacher
    {
        $data = $this->validated($request, $teacher);

        DB::transaction(function () use ($teacher, $data) {
            $userData = Arr::only($data, self::USER_FIELDS);
            if (empty($userData['password'])) {
                unset($userData['password']);
            }
            $teacher->user->update($userData);
            $teacher->update(Arr::except($data, self::USER_FIELDS));
        });

        return $teacher->load('user');
    }

    public function destroy(Teacher $teacher): JsonResponse
    {
        // Deleting the login cascades to the teacher record.
        $teacher->user->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?Teacher $teacher = null): array
    {
        $request->merge(['email' => strtolower((string) $request->input('email'))]);

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($teacher?->user_id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => [$teacher ? 'nullable' : 'required', 'string', 'min:8'],
            'is_active' => ['boolean'],
            'employee_no' => ['required', 'string', 'max:40', Rule::unique('teachers')->ignore($teacher)],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'qualification' => ['nullable', 'string', 'max:255'],
            'joining_date' => ['nullable', 'date'],
            'salary' => ['nullable', 'numeric', 'min:0'],
            'address' => ['nullable', 'string'],
        ]);
    }
}
