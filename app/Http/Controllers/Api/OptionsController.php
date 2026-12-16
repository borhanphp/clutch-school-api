<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\AccountCategory;
use App\Models\Activity;
use App\Models\Exam;
use App\Models\FeeType;
use App\Models\GradingScale;
use App\Models\Guardian;
use App\Models\LeaveType;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Models\Teacher;
use App\Support\SchoolCalendar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lightweight {value, label} lists used to fill dropdowns in the frontend.
 */
class OptionsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $staff = $user->isStaff();

        $sections = Section::with('schoolClass:id,name,numeric_level')->get()
            ->sortBy(fn ($s) => sprintf('%05d-%s-%s', $s->schoolClass?->numeric_level ?? 0, $s->schoolClass?->name, $s->name))
            ->values()
            ->map(fn ($s) => [
                'value' => $s->id,
                'label' => trim(($s->schoolClass?->name ?? '').' - '.$s->name),
                'school_class_id' => $s->school_class_id,
            ]);

        return response()->json([
            'academic_years' => AcademicYear::orderByDesc('start_date')->get()
                ->map(fn ($y) => ['value' => $y->id, 'label' => $y->name, 'is_current' => $y->is_current]),
            'classes' => SchoolClass::orderBy('numeric_level')->orderBy('name')->get()
                ->map(fn ($c) => ['value' => $c->id, 'label' => $c->name]),
            'sections' => $sections,
            'subjects' => Subject::orderBy('name')->get()
                ->map(fn ($s) => ['value' => $s->id, 'label' => "{$s->name} ({$s->code})"]),
            'teachers' => $staff ? Teacher::with('user:id,name')->get()
                ->sortBy('user.name')->values()
                ->map(fn ($t) => ['value' => $t->id, 'label' => $t->user?->name.' ('.$t->employee_no.')']) : [],
            'guardians' => $staff ? Guardian::orderBy('name')->get()
                ->map(fn ($g) => ['value' => $g->id, 'label' => "{$g->name} ({$g->phone})"]) : [],
            'exams' => Exam::when(! $staff, fn ($q) => $q->where('is_published', true))
                ->orderByDesc('start_date')->get()
                ->map(fn ($e) => ['value' => $e->id, 'label' => $e->name, 'is_published' => $e->is_published]),
            'leave_types' => LeaveType::when(! $staff, fn ($q) => $q->where('applies_to', 'student'))
                ->orderBy('name')->get()
                ->map(fn ($t) => ['value' => $t->id, 'label' => $t->name, 'applies_to' => $t->applies_to]),
            'fee_types' => $user->role === 'admin' ? FeeType::orderBy('name')->get()
                ->map(fn ($t) => [
                    'value' => $t->id, 'label' => $t->name, 'amount' => $t->amount,
                    'frequency' => $t->frequency, 'school_class_id' => $t->school_class_id,
                ]) : [],
            'account_categories' => $user->role === 'admin' ? AccountCategory::orderBy('name')->get()
                ->map(fn ($c) => ['value' => $c->id, 'label' => $c->name, 'type' => $c->type]) : [],
            'activities' => Activity::where('is_active', true)->orderBy('name')->get()
                ->map(fn ($a) => ['value' => $a->id, 'label' => $a->name]),
            'grading_scales' => $staff ? GradingScale::orderByDesc('is_default')->orderBy('name')->get()
                ->map(fn ($g) => ['value' => $g->id, 'label' => $g->name.($g->is_default ? ' (default)' : ''), 'is_default' => $g->is_default]) : [],
            'school' => [
                'weekend_days' => SchoolCalendar::weekendDays(),
            ],
        ]);
    }
}
