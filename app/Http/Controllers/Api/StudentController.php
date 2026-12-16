<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StudentController extends Controller
{
    public function index(Request $request)
    {
        $ids = $request->user()->accessibleStudentIds();

        $query = Student::query()
            ->with(['section.schoolClass:id,name', 'guardian:id,name,phone', 'user:id,email'])
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->when($request->filled('section_id'), fn ($q) => $q->where('section_id', $request->integer('section_id')))
            ->when($request->filled('school_class_id'), fn ($q) => $q->whereHas(
                'section', fn ($s) => $s->where('school_class_id', $request->integer('school_class_id'))
            ))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->orderBy('section_id')
            ->orderBy('roll_no')
            ->orderBy('first_name');

        return $this->paginate(
            $this->applySearch($query, $request, ['first_name', 'last_name', 'admission_no', 'guardian.name']),
            $request,
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $data['admission_no'] ??= $this->nextAdmissionNo();

        $student = DB::transaction(function () use ($data) {
            $student = Student::create(Arr::except($data, ['email', 'password']));
            $this->syncLogin($student, $data);

            return $student;
        });

        return response()->json($student->load(['section.schoolClass', 'guardian', 'user:id,email']), 201);
    }

    public function show(Request $request, Student $student): JsonResponse
    {
        $this->authorizeStudent($request, $student->id);

        $student->load(['section.schoolClass', 'section.classTeacher.user:id,name', 'guardian', 'user:id,email']);

        $attendance = Attendance::where('student_id', $student->id)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $days = (int) $attendance->sum();

        $invoices = $student->invoices()->withSum('payments', 'amount')->latest('due_date')->get();

        return response()->json([
            ...$student->toArray(),
            'attendance_summary' => [
                'total_days' => $days,
                'present' => (int) ($attendance['present'] ?? 0),
                'absent' => (int) ($attendance['absent'] ?? 0),
                'late' => (int) ($attendance['late'] ?? 0),
                'excused' => (int) ($attendance['excused'] ?? 0),
                'percentage' => $days ? round((($attendance['present'] ?? 0) + ($attendance['late'] ?? 0)) / $days * 100, 1) : null,
            ],
            'invoices' => $invoices,
            'fees_due' => round($invoices->sum('balance'), 2),
            'activities' => $student->activities()->orderBy('name')->get(['activities.id', 'name', 'category']),
            'achievements' => $student->achievements()->with('activity:id,name')->latest('date')->get(),
        ]);
    }

    /**
     * End-of-year promotion: move students to another section (roll numbers continue after the
     * highest in the target section, in their current roll order), or mark them graduated.
     */
    public function promote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['promote', 'graduate'])],
            'student_ids' => ['required', 'array', 'min:1'],
            'student_ids.*' => ['integer', 'distinct', 'exists:students,id'],
            'to_section_id' => ['required_if:action,promote', 'nullable', 'exists:sections,id'],
        ]);

        $students = Student::whereIn('id', $data['student_ids'])->orderBy('roll_no')->orderBy('first_name')->get();

        DB::transaction(function () use ($students, $data) {
            if ($data['action'] === 'graduate') {
                Student::whereIn('id', $students->pluck('id'))->update(['status' => 'graduated']);

                return;
            }

            $target = (int) $data['to_section_id'];
            $moving = $students->reject(fn ($s) => $s->section_id === $target);
            // Free the roll numbers first so they never clash mid-update.
            Student::whereIn('id', $moving->pluck('id'))->update(['roll_no' => null]);
            $next = (int) Student::where('section_id', $target)->max('roll_no');

            foreach ($moving as $s) {
                $s->update(['section_id' => $target, 'roll_no' => ++$next, 'status' => 'active']);
            }
        });

        return response()->json([
            'message' => $students->count().' student(s) '.($data['action'] === 'graduate' ? 'marked as graduated.' : 'promoted.'),
            'count' => $students->count(),
        ]);
    }

    public function update(Request $request, Student $student): Student
    {
        $data = $this->validated($request, $student);

        DB::transaction(function () use ($student, $data) {
            $student->update(Arr::except($data, ['email', 'password']));
            $this->syncLogin($student, $data);
        });

        return $student->load(['section.schoolClass', 'guardian', 'user:id,email']);
    }

    public function destroy(Student $student): JsonResponse
    {
        DB::transaction(function () use ($student) {
            $user = $student->user;
            $student->delete();
            $user?->delete();
        });

        return response()->json(null, 204);
    }

    /** Create or update the student-portal login when email + password are supplied. */
    private function syncLogin(Student $student, array $data): void
    {
        $name = trim($data['first_name'].' '.$data['last_name']);

        if ($student->user) {
            $update = ['name' => $name];
            if (! empty($data['email'])) {
                $update['email'] = $data['email'];
            }
            if (! empty($data['password'])) {
                $update['password'] = $data['password'];
            }
            $student->user->update($update);

            return;
        }

        if (! empty($data['email']) && ! empty($data['password'])) {
            $user = User::create([
                'name' => $name,
                'email' => $data['email'],
                'password' => $data['password'],
                'role' => 'student',
            ]);
            $student->update(['user_id' => $user->id]);
        }
    }

    private function nextAdmissionNo(): string
    {
        $year = now()->format('Y');
        $last = Student::where('admission_no', 'like', "ADM{$year}%")->orderByDesc('admission_no')->value('admission_no');
        $seq = $last ? ((int) substr($last, 7)) + 1 : 1;

        return sprintf('ADM%s%04d', $year, $seq);
    }

    private function validated(Request $request, ?Student $student = null): array
    {
        if ($request->filled('email')) {
            $request->merge(['email' => strtolower($request->input('email'))]);
        }

        return $request->validate([
            'admission_no' => ['nullable', 'string', 'max:40', Rule::unique('students')->ignore($student)],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'gender' => ['required', Rule::in(['male', 'female', 'other'])],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'blood_group' => ['nullable', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
            'section_id' => ['nullable', 'exists:sections,id'],
            'guardian_id' => ['nullable', 'exists:guardians,id'],
            'roll_no' => [
                'nullable', 'integer', 'min:1',
                Rule::unique('students')->where('section_id', $request->input('section_id'))->ignore($student),
            ],
            'admission_date' => ['nullable', 'date'],
            'address' => ['nullable', 'string'],
            'status' => ['required', Rule::in(['active', 'inactive', 'graduated'])],
            'email' => [
                Rule::requiredIf($request->filled('password') && ! $student?->user_id), 'nullable', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($student?->user_id),
            ],
            'password' => ['nullable', 'string', 'min:8'],
        ]);
    }
}
