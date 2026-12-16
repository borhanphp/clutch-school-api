<?php

namespace Tests\Feature;

use App\Models\AccountCategory;
use App\Models\Activity;
use App\Models\Attendance;
use App\Models\Exam;
use App\Models\FeeInvoice;
use App\Models\FeePayment;
use App\Models\FeeType;
use App\Models\Homework;
use App\Models\LeaveType;
use App\Models\Section;
use App\Models\StaffAttendance;
use App\Models\Student;
use App\Models\SyllabusTopic;
use App\Models\Teacher;
use App\Models\User;
use App\Support\SchoolCalendar;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExtendedModulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function actingAsEmail(string $email): User
    {
        $user = User::where('email', $email)->firstOrFail();
        Sanctum::actingAs($user);

        return $user;
    }

    /** The next school day (not Friday or Saturday) on or after today + $days. */
    private function schoolDay(int $days): string
    {
        return SchoolCalendar::nearestSchoolDay(CarbonImmutable::today()->addDays($days))->toDateString();
    }

    private function pastSchoolDay(): string
    {
        return SchoolCalendar::nearestSchoolDay(CarbonImmutable::today()->subDay(), -1)->toDateString();
    }

    public function test_teacher_leave_flow_with_balance_and_approval(): void
    {
        $teacherUser = $this->actingAsEmail('teacher5@school.test');
        $teacher = $teacherUser->teacher;
        $casual = LeaveType::where('name', 'Casual leave')->where('applies_to', 'staff')->first();
        $studentType = LeaveType::where('applies_to', 'student')->first();

        // Student leave types are not for staff.
        $this->postJson('/api/leave-requests', [
            'leave_type_id' => $studentType->id, 'start_date' => $this->schoolDay(20), 'end_date' => $this->schoolDay(20), 'reason' => 'x',
        ])->assertStatus(422)->assertJsonValidationErrors('leave_type_id');

        // More days than the yearly allowance (10).
        $this->postJson('/api/leave-requests', [
            'leave_type_id' => $casual->id, 'start_date' => $this->schoolDay(30), 'end_date' => CarbonImmutable::parse($this->schoolDay(30))->addDays(20)->toDateString(), 'reason' => 'Long trip',
        ])->assertStatus(422)->assertJsonValidationErrors('end_date');

        $day = $this->pastSchoolDay();
        StaffAttendance::where('teacher_id', $teacher->id)->whereDate('date', $day)->delete();
        StaffAttendance::create(['teacher_id' => $teacher->id, 'date' => $day, 'status' => 'absent']);

        $leave = $this->postJson('/api/leave-requests', [
            'leave_type_id' => $casual->id, 'start_date' => $day, 'end_date' => $day, 'reason' => 'Unwell',
        ])->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('days', 1)->json();

        // Overlapping request is refused.
        $this->postJson('/api/leave-requests', [
            'leave_type_id' => $casual->id, 'start_date' => $day, 'end_date' => $day, 'reason' => 'Again',
        ])->assertStatus(422);

        // Teachers cannot review their own leave.
        $this->putJson("/api/leave-requests/{$leave['id']}/review", ['status' => 'approved'])->assertForbidden();
        $this->getJson('/api/leave-balance')->assertOk()->assertJsonFragment(['name' => 'Casual leave', 'pending' => 1]);

        $this->actingAsEmail('admin@school.test');
        $this->putJson("/api/leave-requests/{$leave['id']}/review", ['status' => 'approved', 'review_note' => 'Get well'])
            ->assertOk()->assertJsonPath('status', 'approved');

        // The absence already recorded becomes leave, and the staff register flags it.
        $this->assertSame('leave', StaffAttendance::where('teacher_id', $teacher->id)->whereDate('date', $day)->value('status'));
        $register = $this->getJson("/api/staff-attendance/register?date={$day}")->assertOk()->json('teachers');
        $this->assertTrue(collect($register)->firstWhere('teacher_id', $teacher->id)['on_leave']);

        // Approved leave in the past cannot be cancelled.
        $this->putJson("/api/leave-requests/{$leave['id']}/cancel")->assertForbidden();
    }

    public function test_parent_applies_for_child_and_class_teacher_reviews(): void
    {
        $parent = $this->actingAsEmail('parent@school.test');
        $child = $parent->guardian->students()->first();
        $other = Student::whereKeyNot($child->id)->first();
        $type = LeaveType::where('applies_to', 'student')->first();
        $day = $this->schoolDay(21);

        $this->postJson('/api/leave-requests', [
            'leave_type_id' => $type->id, 'student_id' => $other->id, 'start_date' => $day, 'end_date' => $day, 'reason' => 'x',
        ])->assertForbidden();

        $leave = $this->postJson('/api/leave-requests', [
            'leave_type_id' => $type->id, 'student_id' => $child->id, 'start_date' => $day, 'end_date' => $day, 'reason' => 'Dentist',
        ])->assertCreated()->assertJsonPath('can_cancel', true)->json();

        $this->getJson('/api/leave-requests')->assertOk()->assertJsonMissing(['student_id' => $other->id]);

        // A teacher who is not the class teacher cannot review it.
        $classTeacherId = $child->section->class_teacher_id;
        $outsider = Teacher::whereKeyNot($classTeacherId)->whereDoesntHave('sections', fn ($q) => $q->whereKey($child->section_id))->first();
        Sanctum::actingAs($outsider->user);
        $this->putJson("/api/leave-requests/{$leave['id']}/review", ['status' => 'approved'])->assertForbidden();

        Sanctum::actingAs(Teacher::find($classTeacherId)->user);
        $this->getJson('/api/leave-requests?kind=student&status=pending')->assertOk()->assertJsonFragment(['id' => $leave['id'], 'can_review' => true]);
        $this->putJson("/api/leave-requests/{$leave['id']}/review", ['status' => 'approved'])->assertOk();

        // The register for that day shows the child on leave.
        $register = $this->getJson("/api/attendance/register?section_id={$child->section_id}&date={$day}")->assertOk()->json('students');
        $this->assertTrue(collect($register)->firstWhere('student_id', $child->id)['on_leave']);

        // Future approved leave can still be cancelled by the parent.
        $this->actingAsEmail('parent@school.test');
        $this->putJson("/api/leave-requests/{$leave['id']}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
    }

    public function test_approving_student_leave_excuses_recorded_absence(): void
    {
        $this->actingAsEmail('admin@school.test');
        $student = Student::first();
        $day = $this->pastSchoolDay();
        Attendance::updateOrCreate(['student_id' => $student->id, 'date' => $day], ['section_id' => $student->section_id, 'status' => 'absent']);

        $this->postJson('/api/leave-requests', [
            'leave_type_id' => LeaveType::where('applies_to', 'student')->value('id'),
            'student_id' => $student->id, 'start_date' => $day, 'end_date' => $day, 'reason' => 'Sick note received',
        ])->assertCreated()->assertJsonPath('status', 'approved'); // recorded by admin: approved at once

        $this->assertSame('excused', Attendance::where('student_id', $student->id)->whereDate('date', $day)->value('status'));
    }

    public function test_staff_attendance_is_admin_only_and_reports(): void
    {
        $this->actingAsEmail('teacher1@school.test');
        $this->getJson('/api/staff-attendance/register?date='.now()->toDateString())->assertForbidden();
        $this->getJson('/api/staff-attendance/teacher')->assertOk()->assertJsonStructure(['records', 'summary' => ['percentage']]);

        $this->actingAsEmail('admin@school.test');
        $teacher = Teacher::first();
        $this->postJson('/api/staff-attendance', [
            'date' => now()->toDateString(),
            'records' => [['teacher_id' => $teacher->id, 'status' => 'late', 'check_in' => '08:50']],
        ])->assertOk();
        $this->assertSame('late', StaffAttendance::where('teacher_id', $teacher->id)->whereDate('date', now())->value('status'));
        $this->getJson('/api/staff-attendance/report')->assertOk()->assertJsonCount(Teacher::count(), 'rows');
    }

    public function test_fee_types_discounts_collections_and_receipts(): void
    {
        $this->actingAsEmail('admin@school.test');
        $type = FeeType::where('name', 'Exam fee')->first();
        $section = Section::first();

        // Title and amount (3,000 taka) come from the fee type.
        $this->postJson('/api/fee-invoices', [
            'section_id' => $section->id, 'fee_type_id' => $type->id, 'discount' => 500, 'due_date' => now()->addWeek()->toDateString(),
        ])->assertCreated()->assertJsonPath('count', 8);

        $invoice = FeeInvoice::where('fee_type_id', $type->id)->first();
        $this->assertSame('Exam fee', $invoice->title);
        $this->assertSame(2500.0, $invoice->balance);

        $this->postJson('/api/fee-invoices', [
            'student_id' => $invoice->student_id, 'title' => 'Bad', 'amount' => 10, 'discount' => 20, 'due_date' => now()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('discount');

        // Paid by mobile banking (bKash / Nagad).
        $payment = $this->postJson('/api/fee-payments', [
            'fee_invoice_id' => $invoice->id, 'amount' => 2500, 'paid_on' => now()->toDateString(), 'method' => 'mobile', 'reference' => 'TrxID 9F3K2L',
        ])->assertCreated()->json();
        $this->assertSame('paid', $invoice->fresh()->status);

        // A full discount after payment would make the invoice "overpaid": refused.
        $this->putJson("/api/fee-invoices/{$invoice->id}", [
            'title' => 'Exam fee', 'amount' => 3000, 'discount' => 3000, 'due_date' => now()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->getJson('/api/fees/collections')->assertOk()->assertJsonStructure(['total', 'by_method', 'by_day']);
        $this->getJson("/api/fee-payments/{$payment['id']}")->assertOk()->assertJsonPath('receipt_no', sprintf('RCPT-%06d', $payment['id']));

        // The family can open its own receipts only; teachers cannot.
        $parent = User::where('email', 'parent@school.test')->first();
        $childPayment = FeePayment::whereHas('invoice', fn ($q) => $q->whereIn('student_id', $parent->accessibleStudentIds()))->first();
        $otherPayment = FeePayment::whereHas('invoice', fn ($q) => $q->whereNotIn('student_id', $parent->accessibleStudentIds()))->first();
        Sanctum::actingAs($parent);
        $this->getJson("/api/fee-payments/{$childPayment->id}")->assertOk();
        $this->getJson("/api/fee-payments/{$otherPayment->id}")->assertForbidden();
        $this->actingAsEmail('teacher1@school.test');
        $this->getJson("/api/fee-payments/{$childPayment->id}")->assertForbidden();
    }

    public function test_accounts_summary_transactions_and_payroll(): void
    {
        $this->actingAsEmail('admin@school.test');

        $summary = $this->getJson('/api/accounts/summary')->assertOk()->assertJsonCount(12, 'monthly')->json();
        $this->assertGreaterThan(0, $summary['totals']['fees']);
        $this->assertGreaterThan(0, $summary['totals']['expense']);

        $income = AccountCategory::where('type', 'income')->first();
        $expense = AccountCategory::where('type', 'expense')->first();
        $this->postJson('/api/account-transactions', [
            'type' => 'expense', 'account_category_id' => $income->id, 'amount' => 10, 'date' => now()->toDateString(), 'description' => 'Wrong', 'method' => 'cash',
        ])->assertStatus(422)->assertJsonValidationErrors('account_category_id');
        $this->postJson('/api/account-transactions', [
            'type' => 'expense', 'account_category_id' => $expense->id, 'amount' => 10, 'date' => now()->toDateString(), 'description' => 'Pens', 'method' => 'cash',
        ])->assertCreated();
        $this->deleteJson("/api/account-categories/{$expense->id}")->assertStatus(422);

        $month = now()->format('Y-m');
        $payroll = $this->getJson("/api/accounts/payroll?month={$month}")->assertOk()->json();
        $this->assertNull($payroll['rows'][0]['payment']);

        $this->postJson('/api/accounts/payroll', ['month' => $month, 'date' => now()->toDateString(), 'method' => 'bank'])
            ->assertCreated()->assertJsonPath('count', Teacher::count());
        // Paying again finds nobody left to pay.
        $this->postJson('/api/accounts/payroll', ['month' => $month, 'date' => now()->toDateString(), 'method' => 'bank'])->assertStatus(422);

        $this->actingAsEmail('teacher1@school.test');
        $this->getJson('/api/accounts/summary')->assertForbidden();
    }

    public function test_user_account_management(): void
    {
        $admin = $this->actingAsEmail('admin@school.test');
        $teacher = User::where('email', 'teacher1@school.test')->first();
        $teacher->createToken('device');

        $this->getJson('/api/users?role=teacher')->assertOk()->assertJsonPath('total', 22);
        $this->postJson('/api/users', ['name' => 'Office', 'email' => 'Office@School.test', 'password' => 'secret123'])
            ->assertCreated()->assertJsonPath('role', 'admin')->assertJsonPath('email', 'office@school.test');

        $this->putJson("/api/users/{$teacher->id}", ['name' => $teacher->name, 'email' => $teacher->email, 'is_active' => false])
            ->assertOk()->assertJsonPath('tokens_count', 0);
        $this->postJson('/api/login', ['email' => 'teacher1@school.test', 'password' => 'password'])->assertStatus(422);

        $this->putJson("/api/users/{$admin->id}", ['name' => $admin->name, 'email' => $admin->email, 'is_active' => false])->assertStatus(422);
        $this->deleteJson("/api/users/{$teacher->id}")->assertStatus(422);
        $this->deleteJson("/api/users/{$admin->id}")->assertStatus(422);

        $student = User::where('email', 'student@school.test')->first();
        $this->putJson("/api/users/{$student->id}/password", ['password' => 'newpass123', 'password_confirmation' => 'newpass123'])->assertOk();
        $this->deleteJson("/api/users/{$student->id}")->assertNoContent();
        $this->assertNotNull(Student::where('admission_no', 'like', 'ADM%0001')->first()); // profile kept

        $this->actingAsEmail('teacher2@school.test');
        $this->getJson('/api/users')->assertForbidden();
    }

    public function test_student_promotion_and_graduation(): void
    {
        $this->actingAsEmail('admin@school.test');
        $from = Section::orderBy('id')->first();
        $to = Section::orderBy('id')->skip(2)->first();
        $moving = Student::where('section_id', $from->id)->orderBy('roll_no')->take(3)->pluck('id')->all();

        $this->postJson('/api/students/promote', ['action' => 'promote', 'student_ids' => $moving, 'to_section_id' => $to->id])
            ->assertOk()->assertJsonPath('count', 3);
        $this->assertSame([9, 10, 11], Student::whereIn('id', $moving)->orderBy('roll_no')->pluck('roll_no')->all());
        $this->assertSame(11, Student::where('section_id', $to->id)->count());

        $this->postJson('/api/students/promote', ['action' => 'graduate', 'student_ids' => [$moving[0]]])->assertOk();
        $this->assertSame('graduated', Student::find($moving[0])->status);
    }

    public function test_tabulation_sheet(): void
    {
        $this->actingAsEmail('teacher1@school.test');
        $exam = Exam::where('is_published', true)->first();
        $section = Section::first();

        $sheet = $this->getJson("/api/results/tabulation?exam_id={$exam->id}&section_id={$section->id}")
            ->assertOk()->assertJsonCount(8, 'rows')->assertJsonCount($section->schoolClass->subjects()->count(), 'subjects')->json();

        $ranks = collect($sheet['rows'])->pluck('rank')->sort()->values();
        $this->assertSame(1, $ranks->first());
        $this->assertSame($sheet['summary']['passed'] + $sheet['summary']['failed'], $sheet['summary']['with_results']);

        $this->actingAsEmail('parent@school.test');
        $this->getJson("/api/results/tabulation?exam_id={$exam->id}&section_id={$section->id}")->assertForbidden();
    }

    public function test_activities_members_and_achievements(): void
    {
        $activity = Activity::where('name', 'Robotics Club')->first();
        $inCharge = $activity->teacher->user;
        $student = Student::whereDoesntHave('activities', fn ($q) => $q->whereKey($activity->id))->first();

        // A teacher who is not in charge cannot change members.
        Sanctum::actingAs(Teacher::whereKeyNot($activity->teacher_id)->first()->user);
        $this->postJson("/api/activities/{$activity->id}/members", ['student_ids' => [$student->id]])->assertForbidden();

        Sanctum::actingAs($inCharge);
        $this->postJson("/api/activities/{$activity->id}/members", ['student_ids' => [$student->id], 'role' => 'member'])->assertOk()->assertJsonPath('count', 1);
        // Capacity 16, already full after the seeder (14) + 1 + these two.
        $more = Student::whereDoesntHave('activities', fn ($q) => $q->whereKey($activity->id))->take(3)->pluck('id')->all();
        $this->postJson("/api/activities/{$activity->id}/members", ['student_ids' => $more])->assertStatus(422);
        $this->deleteJson("/api/activities/{$activity->id}/members/{$student->id}")->assertNoContent();

        $this->postJson('/api/achievements', [
            'student_id' => $student->id, 'activity_id' => $activity->id, 'title' => 'Robot Olympiad', 'level' => 'state', 'position' => 'Bronze', 'date' => now()->toDateString(),
        ])->assertCreated();

        $parent = $this->actingAsEmail('parent@school.test');
        $mine = $parent->accessibleStudentIds();
        $ids = collect($this->getJson('/api/achievements')->assertOk()->json('data'))->pluck('student_id')->unique()->all();
        $this->assertEmpty(array_diff($ids, $mine));
        $this->getJson('/api/activities')->assertOk()->assertJsonStructure(['data' => [['my_members']]]);
        $this->postJson('/api/activities', ['name' => 'X', 'category' => 'club'])->assertForbidden();
    }

    public function test_events_are_filtered_by_audience(): void
    {
        $this->actingAsEmail('student@school.test');
        $audiences = collect($this->getJson('/api/events?per_page=100')->assertOk()->json('data'))->pluck('audience')->unique()->sort()->values()->all();
        $this->assertSame(['all'], $audiences);

        $this->actingAsEmail('admin@school.test');
        $from = now()->startOfMonth()->toDateString();
        $to = now()->endOfMonth()->toDateString();
        $this->getJson("/api/events?from={$from}&to={$to}&per_page=100")->assertOk();
        $this->postJson('/api/events', ['title' => 'Open day', 'type' => 'event', 'start_date' => now()->toDateString(), 'audience' => 'all'])
            ->assertCreated()->assertJsonPath('end_date', now()->toDateString());
        $this->getJson('/api/dashboard')->assertOk()->assertJsonStructure(['upcoming_events', 'pending_leave', 'staff_attendance_today']);
    }

    public function test_syllabus_progress_and_family_scope(): void
    {
        $this->actingAsEmail('teacher1@school.test');
        $topic = SyllabusTopic::where('status', 'planned')->first();

        $this->putJson("/api/syllabus/{$topic->id}/status", ['status' => 'completed'])->assertOk()->assertJsonPath('completed_on', now()->toDateString());
        $this->putJson("/api/syllabus/{$topic->id}/status", ['status' => 'in_progress'])->assertOk()->assertJsonPath('completed_on', null);
        $planned = SyllabusTopic::where('school_class_id', $topic->school_class_id)->distinct()->count('subject_id');
        $this->getJson("/api/syllabus/progress?school_class_id={$topic->school_class_id}")->assertOk()->assertJsonCount($planned, 'subjects');

        $student = $this->actingAsEmail('student@school.test');
        $myClass = $student->student->section->school_class_id;
        $classes = collect($this->getJson('/api/syllabus?per_page=200')->assertOk()->json('data'))->pluck('school_class_id')->unique()->values()->all();
        $this->assertSame([$myClass], $classes);
        $otherClass = Section::where('school_class_id', '!=', $myClass)->value('school_class_id');
        $this->getJson("/api/syllabus/progress?school_class_id={$otherClass}")->assertForbidden();
        $this->postJson('/api/syllabus', [])->assertForbidden();
    }

    public function test_homework_flow(): void
    {
        $teacher = $this->actingAsEmail('teacher3@school.test');
        $section = Section::first();
        $students = Student::where('section_id', $section->id)->pluck('id');

        $hw = $this->postJson('/api/homework', [
            'section_id' => $section->id, 'subject_id' => $section->schoolClass->subjects()->value('subjects.id'), 'title' => 'Essay',
            'assigned_on' => now()->toDateString(), 'due_date' => now()->addDays(2)->toDateString(),
        ])->assertCreated()->json();

        $this->putJson("/api/homework/{$hw['id']}/submissions", [
            'records' => [['student_id' => $students[0], 'status' => 'submitted'], ['student_id' => $students[1], 'status' => 'late']],
        ])->assertOk();
        $this->getJson("/api/homework/{$hw['id']}")->assertOk()->assertJsonPath('students.0.status', 'submitted')->assertJsonPath('can_edit', true);

        // A student from another section cannot be recorded here.
        $outsider = Student::where('section_id', '!=', $section->id)->value('id');
        $this->putJson("/api/homework/{$hw['id']}/submissions", ['records' => [['student_id' => $outsider, 'status' => 'submitted']]])->assertStatus(422);

        // Another teacher cannot edit it.
        $this->actingAsEmail('teacher4@school.test');
        $this->putJson("/api/homework/{$hw['id']}", ['section_id' => $section->id, 'subject_id' => 1, 'title' => 'Changed', 'assigned_on' => now()->toDateString(), 'due_date' => now()->toDateString()])->assertForbidden();

        // The student sees their own homework and status only.
        $student = $this->actingAsEmail('student@school.test');
        $list = $this->getJson('/api/homework?per_page=50')->assertOk()->json('data');
        $this->assertNotEmpty($list);
        $this->assertSame([$student->student->section_id], collect($list)->pluck('section_id')->unique()->values()->all());
        $other = Homework::where('section_id', '!=', $student->student->section_id)->first();
        $this->getJson("/api/homework/{$other->id}")->assertForbidden();
        $this->getJson('/api/dashboard')->assertOk()->assertJsonStructure(['children' => [['homework_due']]]);
    }
}
