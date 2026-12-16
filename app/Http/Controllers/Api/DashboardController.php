<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Event;
use App\Models\Exam;
use App\Models\FeeInvoice;
use App\Models\Guardian;
use App\Models\Homework;
use App\Models\LeaveRequest;
use App\Models\Mark;
use App\Models\Notice;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffAttendance;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        $notices = Notice::visibleTo($user)->whereNotNull('published_at')
            ->latest('published_at')->limit(5)->get(['id', 'title', 'audience', 'published_at']);

        $data = $user->isStaff() ? $this->staff($user) : $this->family($user);

        $events = Event::visibleTo($user)
            ->whereDate('end_date', '>=', now()->toDateString())
            ->orderBy('start_date')->limit(5)
            ->get(['id', 'title', 'type', 'start_date', 'end_date', 'start_time', 'venue']);

        return response()->json([...$data, 'notices' => $notices, 'upcoming_events' => $events]);
    }

    private function staff(User $user): array
    {
        $today = now()->toDateString();
        $todayCounts = Attendance::whereDate('date', $today)
            ->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');

        $from = CarbonImmutable::today()->subDays(13);
        $trend = Attendance::where('date', '>=', $from->toDateString())
            ->select('date', DB::raw("SUM(CASE WHEN status IN ('present','late') THEN 1 ELSE 0 END) as attended"), DB::raw('count(*) as total'))
            ->groupBy('date')->orderBy('date')->get()
            ->map(fn ($r) => [
                'date' => CarbonImmutable::parse($r->date)->toDateString(),
                'percentage' => $r->total ? round($r->attended / $r->total * 100, 1) : 0,
            ]);

        $invoiced = (float) FeeInvoice::sum('amount') - (float) FeeInvoice::sum('discount');
        $collected = (float) DB::table('fee_payments')->sum('amount');

        $sectionsTotal = Section::count();
        $sectionsMarked = Attendance::whereDate('date', $today)->distinct()->count('section_id');

        return [
            'role' => $user->role,
            'counts' => [
                'students' => Student::where('status', 'active')->count(),
                'teachers' => Teacher::count(),
                'guardians' => Guardian::count(),
                'classes' => SchoolClass::count(),
                'sections' => $sectionsTotal,
            ],
            'attendance_today' => [
                'present' => (int) ($todayCounts['present'] ?? 0),
                'absent' => (int) ($todayCounts['absent'] ?? 0),
                'late' => (int) ($todayCounts['late'] ?? 0),
                'excused' => (int) ($todayCounts['excused'] ?? 0),
                'sections_marked' => $sectionsMarked,
                'sections_total' => $sectionsTotal,
            ],
            'attendance_trend' => $trend,
            'fees' => $user->role !== 'admin' ? null : [
                'invoiced' => round($invoiced, 2),
                'collected' => round($collected, 2),
                'outstanding' => round($invoiced - $collected, 2),
                'overdue_count' => FeeInvoice::where('status', '!=', 'paid')->whereDate('due_date', '<', $today)->count(),
            ],
            'students_per_class' => SchoolClass::withCount(['students' => fn ($q) => $q->where('status', 'active')])
                ->orderBy('numeric_level')->orderBy('name')->get()
                ->map(fn ($c) => ['class' => $c->name, 'students' => $c->students_count]),
            'gender' => Student::where('status', 'active')
                ->select('gender', DB::raw('count(*) as total'))->groupBy('gender')->pluck('total', 'gender'),
            'my_sections' => $user->teacher
                ? $user->teacher->sections()->with('schoolClass:id,name')->withCount('students')->get()
                : [],
            'pending_leave' => LeaveRequest::where('status', 'pending')
                ->when($user->role === 'teacher', fn ($q) => $q->whereHas(
                    'student.section', fn ($s) => $s->where('class_teacher_id', $user->teacher?->id ?? 0)
                ))
                ->count(),
            'staff_attendance_today' => $user->role === 'admin'
                ? StaffAttendance::whereDate('date', $today)->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status')
                : null,
        ];
    }

    /** Student / parent view: one card per child. */
    private function family(User $user): array
    {
        $students = Student::with('section.schoolClass:id,name')
            ->whereIn('id', $user->accessibleStudentIds() ?? [])
            ->get();

        $latestExam = Exam::where('is_published', true)->latest('start_date')->first();
        $monthStart = now()->startOfMonth()->toDateString();

        return [
            'role' => $user->role,
            'latest_exam' => $latestExam?->only(['id', 'name']),
            'children' => $students->map(function (Student $s) use ($latestExam, $monthStart) {
                $month = $s->attendances()->where('date', '>=', $monthStart)->get(['status']);
                $attended = $month->whereIn('status', ['present', 'late'])->count();
                $marks = $latestExam ? Mark::where('exam_id', $latestExam->id)->where('student_id', $s->id)->get() : collect();
                $max = $marks->sum('max_marks');

                return [
                    'id' => $s->id,
                    'name' => $s->full_name,
                    'admission_no' => $s->admission_no,
                    'class' => $s->section ? $s->section->schoolClass?->name.' - '.$s->section->name : null,
                    'attendance_this_month' => $month->count() ? round($attended / $month->count() * 100, 1) : null,
                    'days_absent_this_month' => $month->where('status', 'absent')->count(),
                    'fees_due' => round($s->invoices()->withSum('payments', 'amount')->get()->sum('balance'), 2),
                    'latest_exam_percentage' => $max > 0 ? round($marks->sum('marks_obtained') / $max * 100, 1) : null,
                    'homework_due' => $s->section_id ? Homework::where('section_id', $s->section_id)
                        ->whereDate('due_date', '>=', now()->toDateString())
                        ->whereDoesntHave('submissions', fn ($q) => $q->where('student_id', $s->id))
                        ->count() : 0,
                ];
            }),
        ];
    }
}
