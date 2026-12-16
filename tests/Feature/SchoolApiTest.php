<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\FeeInvoice;
use App\Models\GradingScale;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Support\SchoolCalendar;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SchoolApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function actingAsRole(string $email): User
    {
        $user = User::where('email', $email)->firstOrFail();
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_login_returns_token_and_profile(): void
    {
        $this->postJson('/api/login', ['email' => 'admin@school.test', 'password' => 'password'])
            ->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'role']]);

        $this->postJson('/api/login', ['email' => 'admin@school.test', 'password' => 'wrong'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_admin_dashboard_and_lists(): void
    {
        $this->actingAsRole('admin@school.test');

        $this->getJson('/api/dashboard')->assertOk()
            ->assertJsonPath('counts.students', 20 * DatabaseSeeder::PER_SECTION)
            ->assertJsonPath('counts.teachers', 22)
            ->assertJsonStructure(['attendance_trend', 'fees' => ['invoiced', 'collected'], 'students_per_class', 'notices']);

        // Playgroup to A2 Level: 15 classes, 20 sections. Friday and Saturday are the weekend.
        $this->getJson('/api/options')->assertOk()
            ->assertJsonCount(20, 'sections')
            ->assertJsonCount(15, 'classes')
            ->assertJsonPath('classes.0.label', 'Playgroup')
            ->assertJsonPath('school.weekend_days', [5, 6])
            ->assertJsonCount(5, 'grading_scales');

        foreach (['students', 'teachers', 'guardians', 'classes', 'sections', 'subjects', 'academic-years', 'exams', 'notices', 'fee-invoices', 'fee-payments', 'timetable', 'grading-scales'] as $path) {
            $this->getJson("/api/{$path}")->assertOk()->assertJsonStructure(['data', 'total', 'last_page']);
        }

        $this->getJson('/api/students?search=adm'.now()->year.'0001')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/fees/summary')->assertOk();
    }

    public function test_admin_creates_teacher_student_and_guardian_with_logins(): void
    {
        $this->actingAsRole('admin@school.test');
        $section = Section::first();

        $this->postJson('/api/teachers', [
            'name' => 'New Teacher', 'email' => 'New.Teacher@School.test', 'password' => 'secret123', 'employee_no' => 'EMP999',
        ])->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'new.teacher@school.test', 'role' => 'teacher']);

        $guardian = $this->postJson('/api/guardians', [
            'name' => 'Pat Doe', 'relation' => 'father', 'phone' => '0400000000', 'email' => 'pat@example.com', 'password' => 'secret123',
        ])->assertCreated()->json();
        $this->assertDatabaseHas('users', ['email' => 'pat@example.com', 'role' => 'parent']);

        $student = $this->postJson('/api/students', [
            'first_name' => 'Sam', 'last_name' => 'Doe', 'gender' => 'male', 'status' => 'active',
            'section_id' => $section->id, 'guardian_id' => $guardian['id'], 'roll_no' => 99,
        ])->assertCreated()->json();
        $this->assertStringStartsWith('ADM', $student['admission_no']);

        // Roll numbers are unique within a section.
        $this->postJson('/api/students', [
            'first_name' => 'Dup', 'last_name' => 'Roll', 'gender' => 'male', 'status' => 'active',
            'section_id' => $section->id, 'roll_no' => 99,
        ])->assertStatus(422)->assertJsonValidationErrors('roll_no');

        $this->putJson("/api/students/{$student['id']}", [
            'first_name' => 'Samuel', 'last_name' => 'Doe', 'gender' => 'male', 'status' => 'active',
            'section_id' => $section->id, 'roll_no' => 99,
        ])->assertOk()->assertJsonPath('first_name', 'Samuel');

        $this->deleteJson("/api/students/{$student['id']}")->assertNoContent();
    }

    public function test_teacher_takes_attendance_and_enters_marks_but_cannot_manage_records(): void
    {
        $this->actingAsRole('teacher1@school.test');
        $section = Section::first();
        $students = Student::where('section_id', $section->id)->get();
        $exam = Exam::where('is_published', false)->first();
        $subject = $section->schoolClass->subjects()->first();

        $date = now()->toDateString();
        $register = $this->getJson("/api/attendance/register?section_id={$section->id}&date={$date}")->assertOk()->json();
        $this->assertCount($students->count(), $register['students']);

        $this->postJson('/api/attendance', [
            'section_id' => $section->id,
            'date' => $date,
            'records' => $students->map(fn ($s, $i) => ['student_id' => $s->id, 'status' => $i === 0 ? 'absent' : 'present'])->all(),
        ])->assertOk();
        $this->assertDatabaseHas('attendances', ['student_id' => $students[0]->id, 'status' => 'absent']);

        $this->getJson("/api/attendance/report?section_id={$section->id}")->assertOk()->assertJsonCount($students->count(), 'rows');

        $this->postJson('/api/marks', [
            'exam_id' => $exam->id, 'subject_id' => $subject->id, 'max_marks' => 50,
            'records' => [['student_id' => $students[0]->id, 'marks_obtained' => 60]],
        ])->assertStatus(422);

        $this->postJson('/api/marks', [
            'exam_id' => $exam->id, 'subject_id' => $subject->id, 'max_marks' => 50,
            'records' => [['student_id' => $students[0]->id, 'marks_obtained' => 42], ['student_id' => $students[1]->id, 'marks_obtained' => null]],
        ])->assertOk();
        $this->getJson("/api/marks/sheet?exam_id={$exam->id}&section_id={$section->id}&subject_id={$subject->id}")
            ->assertOk()->assertJsonPath('max_marks', 50)->assertJsonPath('students.0.marks_obtained', 42);

        $this->postJson('/api/subjects', ['name' => 'X', 'code' => 'X', 'type' => 'theory'])->assertForbidden();
        $this->deleteJson("/api/students/{$students[0]->id}")->assertForbidden();
        $this->getJson('/api/timetable')->assertOk(); // defaults to own schedule
        $this->getJson('/api/fee-invoices')->assertForbidden();
    }

    public function test_report_card_with_grades_and_position(): void
    {
        $this->actingAsRole('admin@school.test');
        $exam = Exam::where('is_published', true)->first();

        // O Level student: Cambridge A*–U grades, no GPA.
        $student = User::where('email', 'student@school.test')->first()->student;
        $card = $this->getJson("/api/students/{$student->id}/report-card/{$exam->id}")
            ->assertOk()
            ->assertJsonCount(8, 'subjects')
            ->assertJsonStructure(['percentage', 'grade', 'gpa', 'result', 'position' => ['rank', 'of'], 'grading_scale' => ['name', 'has_points', 'bands']])
            ->assertJsonPath('position.of', DatabaseSeeder::PER_SECTION)
            ->assertJsonPath('grading_scale.name', 'Cambridge O & A Level (A*–U)')
            ->assertJsonPath('gpa', null)
            ->json();
        $this->assertContains($card['grade'], ['A*', 'A', 'B', 'C', 'D', 'E', 'U']);
        $this->assertContains('5054', array_column($card['subjects'], 'code'));

        // Playgroup child: descriptive grades, never a fail.
        $young = Student::whereHas('section.schoolClass', fn ($q) => $q->where('name', 'Playgroup'))->first();
        $card = $this->getJson("/api/students/{$young->id}/report-card/{$exam->id}")->assertOk()
            ->assertJsonPath('grading_scale.name', 'Early Years (descriptive)')
            ->assertJsonPath('result', 'Pass')
            ->json();
        $this->assertContains($card['grade'], ['EX', 'VG', 'G', 'S', 'NI']);
    }

    public function test_grading_scales_are_managed_by_admin_and_applied_per_class(): void
    {
        $this->actingAsRole('admin@school.test');
        $student = Student::whereHas('section.schoolClass', fn ($q) => $q->where('name', 'Class 6'))->first();
        $class = $student->section->schoolClass;
        $exam = Exam::where('is_published', true)->first();

        // Validation: the lowest band must start at 0, and points are all-or-nothing.
        $this->postJson('/api/grading-scales', ['name' => 'Bad', 'bands' => [['grade' => 'P', 'min_percent' => 50]]])
            ->assertStatus(422)->assertJsonValidationErrors('bands');
        $this->postJson('/api/grading-scales', ['name' => 'Bad', 'bands' => [
            ['grade' => 'P', 'min_percent' => 50, 'grade_point' => 1], ['grade' => 'F', 'min_percent' => 0],
        ]])->assertStatus(422)->assertJsonValidationErrors('bands');

        $scale = $this->postJson('/api/grading-scales', ['name' => 'Pass / Fail with points', 'bands' => [
            ['grade' => 'P', 'min_percent' => 0.5, 'grade_point' => 1],
            ['grade' => 'F', 'min_percent' => 0, 'grade_point' => 0, 'is_fail' => true],
        ]])->assertCreated()->assertJsonPath('is_default', false)->assertJsonCount(2, 'bands')->json();

        $this->putJson("/api/classes/{$class->id}", ['name' => $class->name, 'numeric_level' => $class->numeric_level, 'grading_scale_id' => $scale['id']])
            ->assertOk()->assertJsonPath('grading_scale.id', $scale['id']);

        $this->getJson("/api/students/{$student->id}/report-card/{$exam->id}")->assertOk()
            ->assertJsonPath('grade', 'P')->assertJsonPath('gpa', 1)->assertJsonPath('grading_scale.has_points', true);
        $this->getJson("/api/results/tabulation?exam_id={$exam->id}&section_id={$student->section_id}")->assertOk()
            ->assertJsonPath('grading_scale.id', $scale['id'])->assertJsonPath('summary.failed', 0);

        // Making it the default switches the old default off; the default cannot be deleted.
        $old = GradingScale::where('is_default', true)->first();
        $this->putJson("/api/grading-scales/{$scale['id']}", ['name' => 'Pass / Fail', 'is_default' => true, 'bands' => [
            ['grade' => 'P', 'min_percent' => 50], ['grade' => 'F', 'min_percent' => 0, 'is_fail' => true],
        ]])->assertOk()->assertJsonPath('is_default', true);
        $this->assertFalse($old->fresh()->is_default);
        $this->deleteJson("/api/grading-scales/{$scale['id']}")->assertStatus(422);

        // Deleting a class's scale makes the class fall back to the default.
        $this->deleteJson("/api/grading-scales/{$old->id}")->assertNoContent();
        $this->assertNull(SchoolClass::where('grading_scale_id', $old->id)->first());

        $this->actingAsRole('teacher1@school.test');
        $this->getJson('/api/grading-scales')->assertOk();
        $this->postJson('/api/grading-scales', ['name' => 'X', 'bands' => [['grade' => 'X', 'min_percent' => 0]]])->assertForbidden();
    }

    public function test_leave_days_skip_the_friday_saturday_weekend(): void
    {
        // 2026-12-17 is a Thursday; Friday 18 and Saturday 19 are the weekend.
        $this->assertSame(['2026-12-17', '2026-12-20'], SchoolCalendar::schoolDays('2026-12-17', '2026-12-20'));
        $this->assertTrue(SchoolCalendar::isWeekend(CarbonImmutable::parse('2026-12-18')));
        $this->assertFalse(SchoolCalendar::isWeekend(CarbonImmutable::parse('2026-12-20')));

        // The timetable has no periods on the weekend.
        $this->assertSame(0, TimetableEntry::whereIn('day_of_week', [5, 6])->count());
    }

    public function test_fee_payments_update_invoice_status_and_reject_overpayment(): void
    {
        $this->actingAsRole('admin@school.test');
        $section = Section::first();

        $this->postJson('/api/fee-invoices', [
            'section_id' => $section->id, 'title' => 'Excursion', 'amount' => 40, 'due_date' => now()->addWeek()->toDateString(),
        ])->assertCreated()->assertJsonPath('count', 8);

        $invoice = FeeInvoice::where('title', 'Excursion')->first();
        $this->postJson('/api/fee-payments', [
            'fee_invoice_id' => $invoice->id, 'amount' => 15, 'paid_on' => now()->toDateString(), 'method' => 'cash',
        ])->assertCreated();
        $this->assertSame('partial', $invoice->fresh()->status);

        $this->postJson('/api/fee-payments', [
            'fee_invoice_id' => $invoice->id, 'amount' => 30, 'paid_on' => now()->toDateString(), 'method' => 'cash',
        ])->assertStatus(422);

        $payment = $this->postJson('/api/fee-payments', [
            'fee_invoice_id' => $invoice->id, 'amount' => 25, 'paid_on' => now()->toDateString(), 'method' => 'card',
        ])->assertCreated()->json();
        $this->assertSame('paid', $invoice->fresh()->status);

        $this->deleteJson("/api/fee-payments/{$payment['id']}")->assertNoContent();
        $this->assertSame('partial', $invoice->fresh()->status);

        $this->getJson("/api/fee-invoices/{$invoice->id}")->assertOk()->assertJsonPath('balance', 25);
    }

    public function test_timetable_rejects_clashes(): void
    {
        $this->actingAsRole('admin@school.test');
        $existing = TimetableEntry::whereNotNull('teacher_id')->first();
        $otherSection = Section::whereKeyNot($existing->section_id)->first();

        // Same section, overlapping time.
        $this->postJson('/api/timetable', [
            'section_id' => $existing->section_id, 'subject_id' => $existing->subject_id, 'day_of_week' => $existing->day_of_week,
            'start_time' => '08:45', 'end_time' => '09:00',
        ])->assertStatus(422)->assertJsonValidationErrors('start_time');

        // Same teacher in another section at the same time.
        $this->postJson('/api/timetable', [
            'section_id' => $otherSection->id, 'subject_id' => $existing->subject_id, 'teacher_id' => $existing->teacher_id,
            'day_of_week' => $existing->day_of_week, 'start_time' => substr($existing->start_time, 0, 5), 'end_time' => substr($existing->end_time, 0, 5),
        ])->assertStatus(422);

        // A free evening slot is fine.
        $this->postJson('/api/timetable', [
            'section_id' => $existing->section_id, 'subject_id' => $existing->subject_id, 'day_of_week' => 6,
            'start_time' => '09:00', 'end_time' => '10:00',
        ])->assertCreated();
    }

    public function test_parent_and_student_only_see_their_own_records(): void
    {
        $parent = $this->actingAsRole('parent@school.test');
        $child = $parent->guardian->students()->first();
        $other = Student::whereKeyNot($child->id)->first();

        // Two children: one in O Level, a younger sibling in Class 4.
        $this->getJson('/api/students')->assertOk()->assertJsonPath('total', 2);
        $this->getJson("/api/students/{$child->id}")->assertOk()->assertJsonStructure(['attendance_summary', 'invoices', 'fees_due']);
        $this->getJson("/api/students/{$other->id}")->assertForbidden();
        $this->getJson("/api/students/{$child->id}/attendance")->assertOk();
        $this->getJson('/api/fee-invoices')->assertOk()->assertJsonPath('total', 6);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonCount(2, 'children');
        $this->getJson('/api/teachers')->assertForbidden();
        $this->postJson('/api/attendance', [])->assertForbidden();

        $draft = Exam::where('is_published', false)->first();
        $this->getJson("/api/students/{$child->id}/report-card/{$draft->id}")->assertForbidden();
        $this->getJson('/api/exams')->assertOk()->assertJsonPath('total', 1);

        $student = $this->actingAsRole('student@school.test');
        $this->getJson('/api/students')->assertOk()->assertJsonPath('total', 1);
        // Six periods a day, Sunday to Thursday.
        $this->getJson('/api/timetable')->assertOk()->assertJsonPath('total', 30)
            ->assertJsonPath('total', TimetableEntry::where('section_id', $student->student->section_id)->count());
        $notices = collect($this->getJson('/api/notices')->assertOk()->json('data'))->pluck('audience')->unique()->values()->all();
        $this->assertSame(['all'], $notices);
    }

    public function test_password_change(): void
    {
        $this->actingAsRole('teacher1@school.test');

        $this->putJson('/api/me/password', ['current_password' => 'nope', 'password' => 'newpass123', 'password_confirmation' => 'newpass123'])
            ->assertStatus(422);
        $this->putJson('/api/me/password', ['current_password' => 'password', 'password' => 'newpass123', 'password_confirmation' => 'newpass123'])
            ->assertOk();
    }
}
