<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\GradingScale;
use App\Models\Mark;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MarkController extends Controller
{
    /** Marks entry sheet: every active student of a section with their mark for one exam + subject. */
    public function sheet(Request $request): JsonResponse
    {
        $data = $request->validate([
            'exam_id' => ['required', 'exists:exams,id'],
            'section_id' => ['required', 'exists:sections,id'],
            'subject_id' => ['required', 'exists:subjects,id'],
        ]);

        $students = Student::where('section_id', $data['section_id'])
            ->where('status', 'active')
            ->orderBy('roll_no')->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'admission_no', 'roll_no']);

        $marks = Mark::where('exam_id', $data['exam_id'])
            ->where('subject_id', $data['subject_id'])
            ->whereIn('student_id', $students->pluck('id'))
            ->get()
            ->keyBy('student_id');

        return response()->json([
            'max_marks' => $marks->first()->max_marks ?? 100,
            'students' => $students->map(fn ($s) => [
                'student_id' => $s->id,
                'name' => $s->full_name,
                'admission_no' => $s->admission_no,
                'roll_no' => $s->roll_no,
                'marks_obtained' => $marks[$s->id]->marks_obtained ?? null,
                'remarks' => $marks[$s->id]->remarks ?? null,
            ]),
        ]);
    }

    /** Save marks for one exam + subject. Rows with empty marks are removed. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'exam_id' => ['required', 'exists:exams,id'],
            'subject_id' => ['required', 'exists:subjects,id'],
            'max_marks' => ['required', 'numeric', 'min:1', 'max:1000'],
            'records' => ['required', 'array', 'min:1'],
            'records.*.student_id' => ['required', 'distinct', 'exists:students,id'],
            'records.*.marks_obtained' => ['nullable', 'numeric', 'min:0', 'lte:max_marks'],
            'records.*.remarks' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($data) {
            foreach ($data['records'] as $row) {
                $key = ['exam_id' => $data['exam_id'], 'subject_id' => $data['subject_id'], 'student_id' => $row['student_id']];

                if ($row['marks_obtained'] === null || $row['marks_obtained'] === '') {
                    Mark::where($key)->delete();

                    continue;
                }

                Mark::updateOrCreate($key, [
                    'marks_obtained' => $row['marks_obtained'],
                    'max_marks' => $data['max_marks'],
                    'remarks' => $row['remarks'] ?? null,
                ]);
            }
        });

        return response()->json(['message' => 'Marks saved.']);
    }

    /** Report card for one student in one exam, including position within the section. */
    public function reportCard(Request $request, Student $student, Exam $exam): JsonResponse
    {
        $this->authorizeStudent($request, $student->id);
        abort_unless($exam->is_published || $request->user()->isStaff(), 403, 'Results for this exam are not published yet.');

        $student->load(['section.schoolClass', 'guardian:id,name']);

        $marks = Mark::with('subject:id,name,code')
            ->where('exam_id', $exam->id)
            ->where('student_id', $student->id)
            ->get()
            ->sortBy('subject.name')
            ->values();

        // The grading scale of the student's class (or the school default).
        $scale = GradingScale::forClass($student->section?->schoolClass);

        $subjects = $marks->map(function (Mark $m) use ($scale) {
            $percent = $m->max_marks > 0 ? $m->marks_obtained / $m->max_marks * 100 : 0;
            $grade = $scale->grade($percent);

            return [
                'subject' => $m->subject?->name,
                'code' => $m->subject?->code,
                'marks_obtained' => $m->marks_obtained,
                'max_marks' => $m->max_marks,
                'percentage' => round($percent, 1),
                'grade' => $grade['grade'],
                'grade_point' => $grade['point'],
                'grade_remark' => $grade['remark'],
                'fail' => $grade['fail'],
                'remarks' => $m->remarks,
            ];
        });

        $obtained = $marks->sum('marks_obtained');
        $max = $marks->sum('max_marks');
        $percentage = $max > 0 ? round($obtained / $max * 100, 2) : null;
        $failed = $subjects->contains('fail', true);

        return response()->json([
            'student' => $student,
            'exam' => $exam->load('academicYear:id,name'),
            'subjects' => $subjects,
            'total_obtained' => $obtained,
            'total_max' => $max,
            'percentage' => $percentage,
            'grade' => $percentage === null ? null : $scale->grade($percentage)['grade'],
            'gpa' => $subjects->isEmpty() || ! $scale->hasPoints() ? null : ($failed ? 0.0 : round($subjects->avg('grade_point'), 2)),
            'result' => $subjects->isEmpty() ? null : ($failed ? 'Fail' : 'Pass'),
            'position' => $student->section_id ? $this->position($exam->id, $student) : null,
            'grading_scale' => $scale->legend(),
        ]);
    }

    /**
     * Tabulation sheet (result sheet) for one exam and section: every student's marks in every
     * subject, totals, grade, GPA, pass/fail and rank, plus per-subject statistics.
     * Grades follow the grading scale of the section's class.
     */
    public function tabulation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'exam_id' => ['required', 'exists:exams,id'],
            'section_id' => ['required', 'exists:sections,id'],
        ]);

        $section = Section::with('schoolClass.subjects:id,name,code')->findOrFail($data['section_id']);
        $students = Student::where('section_id', $section->id)
            ->where('status', 'active')
            ->orderBy('roll_no')->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'admission_no', 'roll_no']);

        $marks = Mark::where('exam_id', $data['exam_id'])
            ->whereIn('student_id', $students->pluck('id'))
            ->get()
            ->groupBy('student_id');

        // The class's subjects, plus any other subject that has marks recorded.
        $subjects = $section->schoolClass->subjects->map(fn ($s) => $s->only(['id', 'name', 'code']))
            ->concat(Subject::whereIn('id', $marks->flatten()->pluck('subject_id')->unique())->get(['id', 'name', 'code'])->map->only(['id', 'name', 'code']))
            ->unique('id')->sortBy('name')->values();

        $scale = GradingScale::forClass($section->schoolClass);
        $hasPoints = $scale->hasPoints();

        $rows = $students->map(function (Student $s) use ($marks, $subjects, $scale, $hasPoints) {
            $mine = ($marks[$s->id] ?? collect())->keyBy('subject_id');
            $cells = [];
            $points = [];
            $failed = false;
            foreach ($subjects as $subject) {
                $m = $mine[$subject['id']] ?? null;
                if (! $m) {
                    $cells[$subject['id']] = null;

                    continue;
                }
                $pct = $m->max_marks > 0 ? $m->marks_obtained / $m->max_marks * 100 : 0;
                $grade = $scale->grade($pct);
                $points[] = $grade['point'];
                $failed = $failed || $grade['fail'];
                $cells[$subject['id']] = [
                    'obtained' => (float) $m->marks_obtained,
                    'max' => (float) $m->max_marks,
                    'percentage' => round($pct, 1),
                    'grade' => $grade['grade'],
                    'fail' => $grade['fail'],
                ];
            }

            $obtained = $mine->sum('marks_obtained');
            $max = $mine->sum('max_marks');
            $pct = $max > 0 ? round($obtained / $max * 100, 2) : null;

            return [
                'student_id' => $s->id,
                'name' => $s->full_name,
                'admission_no' => $s->admission_no,
                'roll_no' => $s->roll_no,
                'marks' => $cells,
                'total_obtained' => (float) $obtained,
                'total_max' => (float) $max,
                'percentage' => $pct,
                'grade' => $pct === null ? null : $scale->grade($pct)['grade'],
                'gpa' => $points && $hasPoints ? ($failed ? 0.0 : round(array_sum($points) / count($points), 2)) : null,
                'result' => $points ? ($failed ? 'Fail' : 'Pass') : null,
            ];
        });

        // Competition ranking (1, 2, 2, 4) by percentage among students with marks.
        $ranked = $rows->whereNotNull('percentage')->sortByDesc('percentage')->values();
        $rows = $rows->map(function ($r) use ($ranked) {
            $r['rank'] = $r['percentage'] === null ? null
                : $ranked->filter(fn ($o) => $o['percentage'] > $r['percentage'] + 0.0001)->count() + 1;

            return $r;
        });

        $subjectStats = $subjects->map(function ($subject) use ($rows) {
            $cells = $rows->pluck("marks.{$subject['id']}")->filter();

            return [
                ...$subject,
                'entered' => $cells->count(),
                'average' => $cells->isEmpty() ? null : round($cells->avg('percentage'), 1),
                'highest' => $cells->isEmpty() ? null : $cells->max('obtained'),
                'passed' => $cells->where('fail', false)->count(),
            ];
        });

        $withResults = $rows->whereNotNull('result');

        return response()->json([
            'exam' => Exam::find($data['exam_id'], ['id', 'name', 'is_published']),
            'section' => ['id' => $section->id, 'name' => $section->schoolClass?->name.' - '.$section->name],
            'grading_scale' => $scale->legend(),
            'subjects' => $subjectStats,
            'rows' => $rows->values(),
            'summary' => [
                'students' => $rows->count(),
                'with_results' => $withResults->count(),
                'passed' => $withResults->where('result', 'Pass')->count(),
                'failed' => $withResults->where('result', 'Fail')->count(),
                'average' => $withResults->isEmpty() ? null : round($withResults->avg('percentage'), 1),
                'highest' => $withResults->max('percentage'),
            ],
        ]);
    }

    /** Rank of the student within their section by total percentage, e.g. ['rank' => 2, 'of' => 30]. */
    private function position(int $examId, Student $student): ?array
    {
        $ranking = Mark::query()
            ->join('students', 'students.id', '=', 'marks.student_id')
            ->where('marks.exam_id', $examId)
            ->where('students.section_id', $student->section_id)
            ->groupBy('marks.student_id')
            ->select('marks.student_id', DB::raw('SUM(marks.marks_obtained) * 100.0 / NULLIF(SUM(marks.max_marks), 0) as pct'))
            ->orderByDesc('pct')
            ->pluck('pct', 'student_id');

        if (! $ranking->has($student->id)) {
            return null;
        }

        $mine = (float) $ranking[$student->id];
        $rank = $ranking->filter(fn ($pct) => (float) $pct > $mine + 0.0001)->count() + 1;

        return ['rank' => $rank, 'of' => $ranking->count()];
    }
}
