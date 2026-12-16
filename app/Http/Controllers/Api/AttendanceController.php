<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Section;
use App\Models\Student;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AttendanceController extends Controller
{
    /** The attendance register for one section on one date (every active student, marked or not). */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section_id' => ['required', 'exists:sections,id'],
            'date' => ['required', 'date'],
        ]);

        $students = Student::where('section_id', $data['section_id'])
            ->where('status', 'active')
            ->orderBy('roll_no')->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'admission_no', 'roll_no']);

        $records = Attendance::where('section_id', $data['section_id'])
            ->whereDate('date', $data['date'])
            ->get()
            ->keyBy('student_id');

        $onLeave = LeaveRequestController::studentsOnLeave(CarbonImmutable::parse($data['date'])->toDateString());

        return response()->json([
            'section' => Section::with('schoolClass:id,name')->find($data['section_id']),
            'date' => $data['date'],
            'is_marked' => $records->isNotEmpty(),
            'students' => $students->map(fn ($s) => [
                'student_id' => $s->id,
                'name' => $s->full_name,
                'admission_no' => $s->admission_no,
                'roll_no' => $s->roll_no,
                'status' => $records[$s->id]->status ?? null,
                'remarks' => $records[$s->id]->remarks ?? null,
                'on_leave' => in_array($s->id, $onLeave, true),
            ]),
        ]);
    }

    /** Save (insert or overwrite) the register for a section and date. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section_id' => ['required', 'exists:sections,id'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'records' => ['required', 'array', 'min:1'],
            'records.*.student_id' => [
                'required', 'distinct',
                Rule::exists('students', 'id')->where('section_id', $request->input('section_id')),
            ],
            'records.*.status' => ['required', Rule::in(Attendance::STATUSES)],
            'records.*.remarks' => ['nullable', 'string', 'max:255'],
        ]);

        $date = CarbonImmutable::parse($data['date'])->toDateString();
        $userId = $request->user()->id;

        DB::transaction(function () use ($data, $date, $userId) {
            foreach ($data['records'] as $row) {
                Attendance::updateOrCreate(
                    ['student_id' => $row['student_id'], 'date' => $date],
                    [
                        'section_id' => $data['section_id'],
                        'status' => $row['status'],
                        'remarks' => $row['remarks'] ?? null,
                        'recorded_by' => $userId,
                    ],
                );
            }
        });

        return response()->json(['message' => 'Attendance saved.', 'count' => count($data['records'])]);
    }

    /** One student's attendance for a month (?month=YYYY-MM). */
    public function student(Request $request, Student $student): JsonResponse
    {
        $this->authorizeStudent($request, $student->id);

        $month = CarbonImmutable::parse($request->query('month', now()->format('Y-m')).'-01');

        $records = $student->attendances()
            ->whereBetween('date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->orderBy('date')
            ->get(['id', 'date', 'status', 'remarks']);

        return response()->json([
            'student' => $student->only(['id', 'full_name', 'admission_no']),
            'month' => $month->format('Y-m'),
            'records' => $records,
            'summary' => $this->summarise($records->countBy('status')->all(), $records->count()),
        ]);
    }

    /** Monthly summary per student for a section (?section_id=&month=YYYY-MM). */
    public function report(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section_id' => ['required', 'exists:sections,id'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $month = CarbonImmutable::parse(($data['month'] ?? now()->format('Y-m')).'-01');

        $counts = Attendance::where('section_id', $data['section_id'])
            ->whereBetween('date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->select('student_id', 'status', DB::raw('count(*) as total'))
            ->groupBy('student_id', 'status')
            ->get()
            ->groupBy('student_id');

        $students = Student::where('section_id', $data['section_id'])
            ->orderBy('roll_no')->orderBy('first_name')->get();

        return response()->json([
            'month' => $month->format('Y-m'),
            'rows' => $students->map(function ($s) use ($counts) {
                $byStatus = ($counts[$s->id] ?? collect())->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();

                return [
                    'student_id' => $s->id,
                    'name' => $s->full_name,
                    'roll_no' => $s->roll_no,
                    ...$this->summarise($byStatus, array_sum($byStatus)),
                ];
            }),
        ]);
    }

    private function summarise(array $byStatus, int $total): array
    {
        $present = ($byStatus['present'] ?? 0) + ($byStatus['late'] ?? 0);

        return [
            'total' => $total,
            'present' => $byStatus['present'] ?? 0,
            'absent' => $byStatus['absent'] ?? 0,
            'late' => $byStatus['late'] ?? 0,
            'excused' => $byStatus['excused'] ?? 0,
            'percentage' => $total ? round($present / $total * 100, 1) : null,
        ];
    }
}
