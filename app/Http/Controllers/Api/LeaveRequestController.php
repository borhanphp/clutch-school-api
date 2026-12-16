<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\StaffAttendance;
use App\Models\Teacher;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Leave for staff (teachers apply for themselves) and students (students or parents apply).
 * Admins review everything; a class teacher reviews student leave for their own sections.
 * Admins may also record leave on someone's behalf, which is approved straight away.
 */
class LeaveRequestController extends Controller
{
    private const WITH = [
        'leaveType:id,name,applies_to,is_paid',
        'teacher:id,user_id,employee_no', 'teacher.user:id,name',
        'student:id,first_name,last_name,admission_no,section_id', 'student.section.schoolClass:id,name',
        'applicant:id,name,role', 'reviewer:id,name',
    ];

    public function index(Request $request)
    {
        $user = $request->user();

        $query = LeaveRequest::query()
            ->with(self::WITH)
            ->tap(fn ($q) => $this->scopeFor($q, $user))
            ->when($request->query('kind') === 'staff', fn ($q) => $q->whereNotNull('teacher_id'))
            ->when($request->query('kind') === 'student', fn ($q) => $q->whereNotNull('student_id'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('leave_type_id'), fn ($q) => $q->where('leave_type_id', $request->integer('leave_type_id')))
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->latest('start_date')
            ->latest('id');

        $page = $this->paginate(
            $this->applySearch($query, $request, ['reason', 'student.first_name', 'student.last_name', 'student.admission_no', 'teacher.user.name']),
            $request,
        );
        $page->getCollection()->transform(fn (LeaveRequest $l) => $this->present($l, $user));

        return $page;
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'leave_type_id' => ['required', 'exists:leave_types,id'],
            'teacher_id' => ['nullable', 'exists:teachers,id'],
            'student_id' => ['nullable', 'exists:students,id'],
            'start_date' => ['required', 'date', 'after_or_equal:'.now()->subDays(30)->toDateString()],
            'end_date' => ['required', 'date', 'after_or_equal:start_date', 'before_or_equal:'.now()->addYear()->toDateString()],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        // Work out whose leave this is.
        [$teacherId, $studentId] = match ($user->role) {
            'teacher' => [$user->teacher?->id, null],
            'student', 'parent' => [null, $data['student_id'] ?? ($user->accessibleStudentIds()[0] ?? null)],
            default => [$data['teacher_id'] ?? null, $data['student_id'] ?? null],
        };

        if (! $teacherId && ! $studentId) {
            throw ValidationException::withMessages(['student_id' => 'Choose the teacher or student this leave is for.']);
        }
        if ($teacherId && $studentId) {
            throw ValidationException::withMessages(['student_id' => 'A leave request is for one teacher or one student, not both.']);
        }
        if ($studentId) {
            $this->authorizeStudent($request, (int) $studentId);
        }

        $type = LeaveType::findOrFail($data['leave_type_id']);
        if ($type->applies_to !== ($teacherId ? 'staff' : 'student')) {
            throw ValidationException::withMessages(['leave_type_id' => 'This leave type is not available for '.($teacherId ? 'staff' : 'students').'.']);
        }

        $days = count(LeaveRequest::schoolDays($data['start_date'], $data['end_date']));
        if ($days === 0) {
            throw ValidationException::withMessages(['end_date' => 'The selected dates contain no school days.']);
        }

        $overlap = LeaveRequest::whereIn('status', ['pending', 'approved'])
            ->where($teacherId ? 'teacher_id' : 'student_id', $teacherId ?: $studentId)
            ->whereDate('start_date', '<=', $data['end_date'])
            ->whereDate('end_date', '>=', $data['start_date'])
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['start_date' => 'There is already a pending or approved leave request covering these dates.']);
        }

        if ($teacherId && $type->days_per_year) {
            $year = CarbonImmutable::parse($data['start_date'])->year;
            $taken = $this->daysTaken($teacherId, $type->id, $year, ['pending', 'approved']);
            if ($taken + $days > $type->days_per_year) {
                throw ValidationException::withMessages([
                    'end_date' => 'Only '.max(0, $type->days_per_year - $taken)." day(s) of {$type->name} remain for {$year} (including pending requests).",
                ]);
            }
        }

        $byAdmin = $user->role === 'admin';

        $leave = DB::transaction(function () use ($data, $user, $teacherId, $studentId, $days, $byAdmin) {
            $leave = LeaveRequest::create([
                'user_id' => $user->id,
                'teacher_id' => $teacherId,
                'student_id' => $studentId,
                'leave_type_id' => $data['leave_type_id'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'days' => $days,
                'reason' => $data['reason'],
                'status' => $byAdmin ? 'approved' : 'pending',
                'reviewed_by' => $byAdmin ? $user->id : null,
                'reviewed_at' => $byAdmin ? now() : null,
            ]);
            if ($byAdmin) {
                $this->applyApproval($leave, $user);
            }

            return $leave;
        });

        return response()->json($this->present($leave->load(self::WITH), $user), 201);
    }

    /** Approve or reject a pending request. */
    public function review(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->canReview($leaveRequest, $user), 403, 'You cannot review this leave request.');
        abort_if($leaveRequest->status !== 'pending', 422, 'Only pending requests can be reviewed.');

        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'review_note' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($leaveRequest, $data, $user) {
            $leaveRequest->update([...$data, 'reviewed_by' => $user->id, 'reviewed_at' => now()]);
            if ($data['status'] === 'approved') {
                $this->applyApproval($leaveRequest, $user);
            }
        });

        return response()->json($this->present($leaveRequest->load(self::WITH), $user));
    }

    /** The applicant (or an admin) withdraws a request that has not started yet. */
    public function cancel(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->canCancel($leaveRequest, $user), 403, 'This leave request can no longer be cancelled.');

        $leaveRequest->update(['status' => 'cancelled']);

        return response()->json($this->present($leaveRequest->load(self::WITH), $user));
    }

    /** Yearly balance per staff leave type for a teacher (?teacher_id= for admins; own for teachers). */
    public function balance(Request $request): JsonResponse
    {
        $user = $request->user();
        $teacherId = $user->role === 'admin' ? $request->integer('teacher_id') : $user->teacher?->id;
        abort_unless($teacherId && Teacher::whereKey($teacherId)->exists(), 404, 'Teacher not found.');
        $year = $request->integer('year', now()->year);

        return response()->json([
            'year' => $year,
            'types' => LeaveType::where('applies_to', 'staff')->orderBy('name')->get()->map(function (LeaveType $t) use ($teacherId, $year) {
                $used = $this->daysTaken($teacherId, $t->id, $year, ['approved']);
                $pending = $this->daysTaken($teacherId, $t->id, $year, ['pending']);

                return [
                    'id' => $t->id,
                    'name' => $t->name,
                    'is_paid' => $t->is_paid,
                    'allowed' => $t->days_per_year,
                    'used' => $used,
                    'pending' => $pending,
                    'remaining' => $t->days_per_year === null ? null : max(0, $t->days_per_year - $used - $pending),
                ];
            }),
        ]);
    }

    // ---------------------------------------------------------------------------

    private function scopeFor(Builder $query, User $user): void
    {
        match ($user->role) {
            'admin' => null,
            'teacher' => $query->where(function (Builder $q) use ($user) {
                $teacherId = $user->teacher?->id ?? 0;
                $q->where('teacher_id', $teacherId)
                    ->orWhereHas('student.section', fn ($s) => $s->where('class_teacher_id', $teacherId));
            }),
            default => $query->whereIn('student_id', $user->accessibleStudentIds() ?? []),
        };
    }

    private function canReview(LeaveRequest $leave, User $user): bool
    {
        if ($user->role === 'admin') {
            return true;
        }

        return $user->role === 'teacher'
            && $leave->student_id !== null
            && $user->teacher !== null
            && $leave->student?->section?->class_teacher_id === $user->teacher->id;
    }

    private function canCancel(LeaveRequest $leave, User $user): bool
    {
        $mine = $user->role === 'admin'
            || $leave->user_id === $user->id
            || ($leave->student_id && in_array($leave->student_id, $user->accessibleStudentIds() ?? [], true))
            || ($leave->teacher_id && $leave->teacher_id === $user->teacher?->id);

        return $mine && ($leave->status === 'pending'
            || ($leave->status === 'approved' && $leave->start_date->toDateString() > now()->toDateString()));
    }

    private function present(LeaveRequest $leave, User $user): array
    {
        return [
            ...$leave->toArray(),
            'for_name' => $leave->teacher?->user?->name ?? $leave->student?->full_name,
            'kind' => $leave->teacher_id ? 'staff' : 'student',
            'can_review' => $leave->status === 'pending' && $this->canReview($leave, $user),
            'can_cancel' => $this->canCancel($leave, $user),
        ];
    }

    private function daysTaken(int $teacherId, int $typeId, int $year, array $statuses): int
    {
        return (int) LeaveRequest::where('teacher_id', $teacherId)
            ->where('leave_type_id', $typeId)
            ->whereIn('status', $statuses)
            ->whereYear('start_date', $year)
            ->sum('days');
    }

    /**
     * Once approved, attendance already taken on the leave days is corrected:
     * a student's "absent" becomes "excused", a teacher's "absent" becomes "leave".
     * Registers for later days show the person as on leave (see the attendance registers).
     */
    private function applyApproval(LeaveRequest $leave, User $reviewer): void
    {
        $from = $leave->start_date->toDateString();
        $to = $leave->end_date->toDateString();

        if ($leave->student_id) {
            Attendance::where('student_id', $leave->student_id)
                ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
                ->where('status', 'absent')
                ->update(['status' => 'excused', 'remarks' => 'Approved leave', 'recorded_by' => $reviewer->id]);
        } else {
            StaffAttendance::where('teacher_id', $leave->teacher_id)
                ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
                ->where('status', 'absent')
                ->update(['status' => 'leave', 'remarks' => 'Approved leave', 'recorded_by' => $reviewer->id]);
        }
    }

    /** Ids of students on approved leave on a date (used by the attendance register). */
    public static function studentsOnLeave(string $date): array
    {
        return LeaveRequest::approvedOn($date)->whereNotNull('student_id')->pluck('student_id')->all();
    }

    /** Ids of teachers on approved leave on a date. */
    public static function teachersOnLeave(string $date): array
    {
        return LeaveRequest::approvedOn($date)->whereNotNull('teacher_id')->pluck('teacher_id')->all();
    }
}
