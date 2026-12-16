<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StaffAttendance;
use App\Models\Teacher;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Daily attendance for teaching staff, kept by the office (admin). */
class StaffAttendanceController extends Controller
{
    /** Every active teacher with their record for a date (?date=). */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date']]);
        $date = CarbonImmutable::parse($data['date'])->toDateString();

        $records = StaffAttendance::whereDate('date', $date)->get()->keyBy('teacher_id');
        $onLeave = LeaveRequestController::teachersOnLeave($date);

        $teachers = Teacher::with('user:id,name,is_active')
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->get()
            ->sortBy('user.name')
            ->values();

        return response()->json([
            'date' => $date,
            'is_marked' => $records->isNotEmpty(),
            'teachers' => $teachers->map(fn (Teacher $t) => [
                'teacher_id' => $t->id,
                'name' => $t->user?->name,
                'employee_no' => $t->employee_no,
                'status' => $records[$t->id]->status ?? null,
                'check_in' => self::hhmm($records[$t->id]->check_in ?? null),
                'check_out' => self::hhmm($records[$t->id]->check_out ?? null),
                'remarks' => $records[$t->id]->remarks ?? null,
                'on_leave' => in_array($t->id, $onLeave, true),
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'records' => ['required', 'array', 'min:1'],
            'records.*.teacher_id' => ['required', 'distinct', 'exists:teachers,id'],
            'records.*.status' => ['required', Rule::in(StaffAttendance::STATUSES)],
            'records.*.check_in' => ['nullable', 'date_format:H:i,H:i:s'],
            'records.*.check_out' => ['nullable', 'date_format:H:i,H:i:s'],
            'records.*.remarks' => ['nullable', 'string', 'max:255'],
        ]);
        $date = CarbonImmutable::parse($data['date'])->toDateString();
        $userId = $request->user()->id;

        DB::transaction(function () use ($data, $date, $userId) {
            foreach ($data['records'] as $row) {
                $existing = StaffAttendance::where('teacher_id', $row['teacher_id'])->whereDate('date', $date)->first();
                $values = [
                    'status' => $row['status'],
                    'check_in' => $row['check_in'] ?? null,
                    'check_out' => $row['check_out'] ?? null,
                    'remarks' => $row['remarks'] ?? null,
                    'recorded_by' => $userId,
                ];
                $existing
                    ? $existing->update($values)
                    : StaffAttendance::create([...$values, 'teacher_id' => $row['teacher_id'], 'date' => $date]);
            }
        });

        return response()->json(['message' => 'Staff attendance saved.', 'count' => count($data['records'])]);
    }

    /** Monthly summary per teacher (?month=YYYY-MM). */
    public function report(Request $request): JsonResponse
    {
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = CarbonImmutable::parse(($data['month'] ?? now()->format('Y-m')).'-01');

        $counts = StaffAttendance::whereBetween('date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->select('teacher_id', 'status', DB::raw('count(*) as total'))
            ->groupBy('teacher_id', 'status')
            ->get()
            ->groupBy('teacher_id');

        $teachers = Teacher::with('user:id,name')->get()->sortBy('user.name')->values();

        return response()->json([
            'month' => $month->format('Y-m'),
            'rows' => $teachers->map(function (Teacher $t) use ($counts) {
                $byStatus = ($counts[$t->id] ?? collect())->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();

                return [
                    'teacher_id' => $t->id,
                    'name' => $t->user?->name,
                    'employee_no' => $t->employee_no,
                    ...self::summarise($byStatus),
                ];
            }),
        ]);
    }

    /** A teacher's own attendance for a month, or any teacher's for an admin (?teacher_id=&month=). */
    public function teacher(Request $request): JsonResponse
    {
        $user = $request->user();
        $teacherId = $user->role === 'admin' ? $request->integer('teacher_id') : $user->teacher?->id;
        abort_unless($teacherId, 404, 'Teacher not found.');
        $month = CarbonImmutable::parse(($request->query('month') ?: now()->format('Y-m')).'-01');

        $records = StaffAttendance::where('teacher_id', $teacherId)
            ->whereBetween('date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->orderBy('date')
            ->get(['id', 'date', 'status', 'check_in', 'check_out', 'remarks']);

        return response()->json([
            'month' => $month->format('Y-m'),
            'records' => $records,
            'summary' => self::summarise($records->countBy('status')->all()),
        ]);
    }

    private static function hhmm(?string $time): ?string
    {
        return $time ? substr($time, 0, 5) : null;
    }

    public static function summarise(array $byStatus): array
    {
        $total = array_sum($byStatus);
        $attended = ($byStatus['present'] ?? 0) + ($byStatus['late'] ?? 0) + ($byStatus['half_day'] ?? 0);

        return [
            'total' => $total,
            'present' => $byStatus['present'] ?? 0,
            'absent' => $byStatus['absent'] ?? 0,
            'late' => $byStatus['late'] ?? 0,
            'half_day' => $byStatus['half_day'] ?? 0,
            'leave' => $byStatus['leave'] ?? 0,
            'percentage' => $total ? round($attended / $total * 100, 1) : null,
        ];
    }
}
