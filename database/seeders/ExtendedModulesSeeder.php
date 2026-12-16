<?php

namespace Database\Seeders;

use App\Models\AccountCategory;
use App\Models\AccountTransaction;
use App\Models\Achievement;
use App\Models\Activity;
use App\Models\Attendance;
use App\Models\Event;
use App\Models\Homework;
use App\Models\HomeworkSubmission;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffAttendance;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SyllabusTopic;
use App\Models\Teacher;
use App\Models\User;
use App\Support\SchoolCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Demo data for leave, staff attendance, accounts, co-curricular activities,
 * events, syllabus and homework. Runs after DatabaseSeeder has built the school.
 */
class ExtendedModulesSeeder extends Seeder
{
    public function run(): void
    {
        $today = CarbonImmutable::today();
        $adminId = User::where('role', 'admin')->value('id');
        $teachers = Teacher::with('user')->orderBy('id')->get();
        $students = Student::with('section')->orderBy('id')->get();

        $this->leave($today, $adminId, $teachers, $students);
        $this->staffAttendance($today, $adminId, $teachers);
        $this->accounts($today, $adminId, $teachers);
        $this->coCurricular($today, $teachers, $students);
        $this->events($today, $adminId);
        $this->syllabus($today);
        $this->homework($today, $teachers);
    }

    private function leave(CarbonImmutable $today, int $adminId, $teachers, $students): void
    {
        $types = collect([
            ['Casual leave', 'staff', 10, true],
            ['Sick leave', 'staff', 12, true],
            ['Annual leave', 'staff', 20, true],
            ['Unpaid leave', 'staff', null, false],
            ['Sick leave', 'student', null, true],
            ['Family reason', 'student', null, true],
            ['Other', 'student', null, true],
        ])->map(fn ($t) => LeaveType::create(['name' => $t[0], 'applies_to' => $t[1], 'days_per_year' => $t[2], 'is_paid' => $t[3]]));

        $staffType = fn ($name) => $types->first(fn ($t) => $t->name === $name && $t->applies_to === 'staff');
        $studentType = fn ($name) => $types->first(fn ($t) => $t->name === $name && $t->applies_to === 'student');

        $make = function (array $attrs) {
            $attrs['days'] = count(LeaveRequest::schoolDays($attrs['start_date'], $attrs['end_date']));

            return LeaveRequest::create($attrs);
        };

        // Staff: a past approved sick leave, a pending request next week, a rejected one.
        $t1 = $teachers[1];
        $make([
            'user_id' => $t1->user_id, 'teacher_id' => $t1->id, 'leave_type_id' => $staffType('Sick leave')->id,
            'start_date' => $this->weekday($today->subDays(9)), 'end_date' => $this->weekday($today->subDays(9)),
            'reason' => 'Flu, doctor certificate attached at the office.', 'status' => 'approved',
            'reviewed_by' => $adminId, 'reviewed_at' => $today->subDays(10),
        ]);
        $t2 = $teachers[2];
        $make([
            'user_id' => $t2->user_id, 'teacher_id' => $t2->id, 'leave_type_id' => $staffType('Casual leave')->id,
            'start_date' => $this->weekday($today->addDays(7)), 'end_date' => $this->weekday($today->addDays(8)),
            'reason' => 'Family wedding out of town.', 'status' => 'pending',
        ]);
        $t0 = $teachers[0];
        $make([
            'user_id' => $t0->user_id, 'teacher_id' => $t0->id, 'leave_type_id' => $staffType('Annual leave')->id,
            'start_date' => $this->weekday($today->addDays(14)), 'end_date' => $this->weekday($today->addDays(18)),
            'reason' => 'Overseas trip.', 'status' => 'rejected', 'review_note' => 'Clashes with final exams. Please choose other dates.',
            'reviewed_by' => $adminId, 'reviewed_at' => $today->subDay(),
        ]);

        // Students: the demo parent has a pending request; a few others approved.
        $demo = Student::whereHas('user', fn ($q) => $q->where('email', 'student@school.test'))->first() ?? $students->first();
        $parent = User::where('email', 'parent@school.test')->first();
        $make([
            'user_id' => $parent?->id, 'student_id' => $demo->id, 'leave_type_id' => $studentType('Family reason')->id,
            'start_date' => $this->weekday($today->addDays(3)), 'end_date' => $this->weekday($today->addDays(3)),
            'reason' => 'Attending a family function.', 'status' => 'pending',
        ]);
        foreach ($students->slice(3, 4)->values() as $i => $s) {
            $start = $this->weekday($today->subDays(4 + $i * 2));
            $make([
                'user_id' => $adminId, 'student_id' => $s->id, 'leave_type_id' => $studentType('Sick leave')->id,
                'start_date' => $start, 'end_date' => $start,
                'reason' => 'Unwell (reported by guardian).', 'status' => 'approved',
                'reviewed_by' => $adminId, 'reviewed_at' => $today->subDays(4 + $i * 2),
            ]);
            Attendance::where('student_id', $s->id)->whereDate('date', $start)->update(['status' => 'excused', 'remarks' => 'Approved leave']);
        }
        foreach ($students->slice(10, 2)->values() as $s) {
            $make([
                'user_id' => $adminId, 'student_id' => $s->id, 'leave_type_id' => $studentType('Other')->id,
                'start_date' => $this->weekday($today->addDays(2)), 'end_date' => $this->weekday($today->addDays(4)),
                'reason' => 'Representing the school at a regional chess tournament.', 'status' => 'pending',
            ]);
        }
    }

    /** The last 15 school days, mostly present. */
    private function staffAttendance(CarbonImmutable $today, int $adminId, $teachers): void
    {
        $rows = [];
        $sick = $this->weekday($today->subDays(9));
        for ($d = $today, $n = 0; $n < 15; $d = $d->subDay()) {
            if (SchoolCalendar::isWeekend($d)) {
                continue;
            }
            $n++;
            foreach ($teachers as $i => $t) {
                $roll = mt_rand(1, 100);
                $status = $i === 1 && $d->toDateString() === $sick ? 'leave'
                    : ($roll <= 90 ? 'present' : ($roll <= 95 ? 'late' : ($roll <= 98 ? 'half_day' : 'absent')));
                $rows[] = [
                    'teacher_id' => $t->id,
                    'date' => $d->toDateString(),
                    'status' => $status,
                    'check_in' => in_array($status, ['present', 'half_day']) ? '07:'.str_pad((string) mt_rand(30, 50), 2, '0', STR_PAD_LEFT) : ($status === 'late' ? '08:1'.mt_rand(0, 9) : null),
                    'check_out' => $status === 'present' || $status === 'late' ? '14:'.str_pad((string) mt_rand(30, 59), 2, '0', STR_PAD_LEFT) : ($status === 'half_day' ? '11:00' : null),
                    'remarks' => $status === 'leave' ? 'Approved leave' : null,
                    'recorded_by' => $adminId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            StaffAttendance::insert($chunk);
        }
    }

    private function accounts(CarbonImmutable $today, int $adminId, $teachers): void
    {
        $cat = fn ($name, $type) => AccountCategory::create(['name' => $name, 'type' => $type]);
        $income = [
            'donation' => $cat('Donations', 'income'),
            'canteen' => $cat('Canteen lease', 'income'),
            'hall' => $cat('Hall hire', 'income'),
            'sponsor' => $cat('Sponsorships', 'income'),
        ];
        $expense = [
            'salaries' => $cat(AccountCategory::SALARIES, 'expense'),
            'utilities' => $cat('Utilities', 'expense'),
            'supplies' => $cat('Supplies & stationery', 'expense'),
            'maintenance' => $cat('Maintenance', 'expense'),
            'events' => $cat('Events', 'expense'),
            'transport' => $cat('Transport', 'expense'),
        ];

        $tx = fn (array $a) => AccountTransaction::create([...$a, 'created_by' => $adminId]);

        foreach ([2, 1] as $monthsAgo) {
            $month = $today->subMonths($monthsAgo)->startOfMonth();

            // Payroll for completed months.
            foreach ($teachers as $t) {
                $tx([
                    'type' => 'expense', 'account_category_id' => $expense['salaries']->id, 'amount' => $t->salary,
                    'date' => $month->endOfMonth()->toDateString(), 'description' => 'Salary - '.$month->format('F Y'),
                    'payee' => $t->user->name, 'method' => 'bank', 'teacher_id' => $t->id, 'period' => $month->format('Y-m'),
                ]);
            }
        }

        foreach ([2, 1, 0] as $monthsAgo) {
            $month = $today->subMonths($monthsAgo)->startOfMonth();
            $day = fn (int $d) => min($month->addDays($d - 1), $today)->toDateString();

            $tx(['type' => 'expense', 'account_category_id' => $expense['utilities']->id, 'amount' => 85000 + mt_rand(0, 15000), 'date' => $day(5), 'description' => 'Electricity, gas and water', 'payee' => 'Utility providers', 'method' => 'bank']);
            $tx(['type' => 'expense', 'account_category_id' => $expense['supplies']->id, 'amount' => 25000 + mt_rand(0, 10000), 'date' => $day(9), 'description' => 'Classroom stationery', 'payee' => 'Stationery supplier', 'method' => 'mobile']);
            $tx(['type' => 'expense', 'account_category_id' => $expense['transport']->id, 'amount' => 120000, 'date' => $day(3), 'description' => 'School bus contract', 'payee' => 'Transport contractor', 'method' => 'bank']);
            $tx(['type' => 'income', 'account_category_id' => $income['canteen']->id, 'amount' => 40000, 'date' => $day(1), 'description' => 'Monthly canteen lease', 'payee' => 'Canteen operator', 'method' => 'bank']);
        }
        $tx(['type' => 'expense', 'account_category_id' => $expense['maintenance']->id, 'amount' => 220000, 'date' => $today->subDays(40)->toDateString(), 'description' => 'Classroom AC servicing and repairs', 'payee' => 'Maintenance contractor', 'method' => 'bank', 'reference' => 'INV-5521']);
        $tx(['type' => 'expense', 'account_category_id' => $expense['events']->id, 'amount' => 65000, 'date' => $today->subDays(20)->toDateString(), 'description' => 'Sports day equipment and refreshments', 'method' => 'cash']);
        $tx(['type' => 'income', 'account_category_id' => $income['sponsor']->id, 'amount' => 200000, 'date' => $today->subDays(30)->toDateString(), 'description' => 'Annual sports day sponsorship', 'payee' => 'Corporate sponsor', 'method' => 'bank']);
        $tx(['type' => 'income', 'account_category_id' => $income['donation']->id, 'amount' => 500000, 'date' => $today->subDays(25)->toDateString(), 'description' => 'Alumni library fund', 'payee' => 'Alumni Association', 'method' => 'bank']);
        $tx(['type' => 'income', 'account_category_id' => $income['hall']->id, 'amount' => 35000, 'date' => $today->subDays(12)->toDateString(), 'description' => 'Weekend auditorium hire', 'payee' => 'Cultural organisation', 'method' => 'cash']);
    }

    private function coCurricular(CarbonImmutable $today, $teachers, $students): void
    {
        $activities = collect([
            ['Football Team', 'sport', 'Sundays & Tuesdays, 2:00 pm', 'School field', 22, 0],
            ['Chess Club', 'club', 'Wednesdays, 1:15 pm', 'Library', 20, 0],
            ['Music & Cultural Club', 'arts', 'Mondays, 2:00 pm', 'Music room', 40, 0],
            ['Robotics Club', 'academic', 'Thursdays, 2:00 pm', 'ICT lab', 16, 2000],
            ['Debating & Model UN', 'academic', 'Wednesdays, 2:00 pm', 'Auditorium', 20, 0],
            ['Cricket Team', 'sport', 'Mondays & Wednesdays, 2:00 pm', 'School field', 30, 0],
        ])->map(fn ($a, $i) => Activity::create([
            'name' => $a[0], 'category' => $a[1], 'schedule' => $a[2], 'venue' => $a[3], 'capacity' => $a[4], 'fee' => $a[5],
            'teacher_id' => $teachers[$i % $teachers->count()]->id,
            'description' => match ($a[1]) {
                'sport' => 'Training and inter-school fixtures.',
                'arts' => 'Rabindra and Nazrul sangeet, dance and recitation for Pohela Boishakh and the annual cultural programme.',
                'academic' => 'Hands-on projects and competitions.',
                default => 'Weekly sessions for all levels.',
            },
        ]));

        foreach ($activities as $i => $activity) {
            $members = $students->filter(fn ($s, $k) => ($k + $i) % 5 === 0)->take($activity->capacity - 2)->values();
            $activity->students()->attach($members->mapWithKeys(fn ($s, $k) => [
                $s->id => ['role' => $k === 0 ? 'captain' : 'member', 'joined_on' => $today->startOfYear()->addDays(20 + $k)->toDateString()],
            ])->all());
        }

        $chess = $activities[1];
        $football = $activities[0];
        $choir = $activities[2];
        $first = fn ($activity) => $activity->students()->orderBy('students.id')->first();
        $demo = Student::whereHas('user', fn ($q) => $q->where('email', 'student@school.test'))->first() ?? $students->first();

        foreach ([
            [$first($chess), $chess, 'Inter-school Chess Championship', 'district', '2nd place', 30],
            [$first($football), $football, 'Inter-school Football Cup', 'district', 'Winners', 45],
            [$first($choir), $choir, 'National Children\'s Music Competition', 'national', 'Gold award', 60],
            [$students[5], null, 'National Spelling Bee', 'national', 'Finalist', 80],
            [$demo, null, 'Science Fair', 'school', '1st place', 15],
            [$demo, null, 'International Mathematics Olympiad (national round)', 'national', 'Merit award', 50],
        ] as [$student, $activity, $title, $level, $position, $daysAgo]) {
            Achievement::create([
                'student_id' => $student->id, 'activity_id' => $activity?->id, 'title' => $title,
                'level' => $level, 'position' => $position, 'date' => $today->subDays($daysAgo)->toDateString(),
            ]);
        }
    }

    private function events(CarbonImmutable $today, int $adminId): void
    {
        foreach ([
            ['Annual Sports Day', 'sports', 9, 9, '08:30', '13:00', 'School field', 'all', 'Track events and house competitions. Students wear house colours.'],
            ['Parent-teacher meeting', 'meeting', 5, 5, '13:30', '16:30', 'Classrooms', 'parents', 'Ten-minute meetings with class teachers.'],
            ['Final Term exams', 'exam', 10, 17, null, null, null, 'all', 'See the exam timetable for each class.'],
            ['Staff professional development', 'meeting', 4, 4, '13:30', '16:00', 'Library', 'staff', 'Workshop on Cambridge assessment and marking.'],
            ['Science Fair', 'event', 20, 21, null, null, 'Science labs', 'all', 'Projects by Class 6 to A Level students.'],
            ['Annual Cultural Programme', 'cultural', 28, 28, '15:00', '18:00', 'Auditorium', 'all', 'Songs, dance and drama by students of every class.'],
            ['Excursion: Liberation War Museum', 'event', -6, -6, '09:00', '13:00', 'Liberation War Museum, Dhaka', 'all', 'Class 6 to 8.'],
        ] as [$title, $type, $from, $to, $st, $et, $venue, $audience, $desc]) {
            $start = SchoolCalendar::nearestSchoolDay($today->addDays($from));
            Event::create([
                'title' => $title, 'type' => $type, 'description' => $desc,
                'start_date' => $start->toDateString(), 'end_date' => $start->addDays($to - $from)->toDateString(),
                'start_time' => $st, 'end_time' => $et, 'venue' => $venue, 'audience' => $audience, 'created_by' => $adminId,
            ]);
        }

        // National days on which schools in Bangladesh are closed (fixed dates).
        foreach ([
            ['International Mother Language Day', '02-21', 'Shaheed Dibosh. School closed; students join the morning tribute.'],
            ['Independence Day', '03-26', 'School closed.'],
            ['Pohela Boishakh', '04-14', 'Bangla New Year. School closed.'],
            ['Victory Day', '12-16', 'School closed.'],
        ] as [$title, $monthDay, $desc]) {
            $date = $today->year.'-'.$monthDay;
            Event::create([
                'title' => $title, 'type' => 'holiday', 'description' => $desc,
                'start_date' => $date, 'end_date' => $date, 'audience' => 'all', 'created_by' => $adminId,
            ]);
        }
    }

    private function syllabus(CarbonImmutable $today): void
    {
        // Topic plans by subject code; each class gets the plans for the subjects it takes.
        $plans = [
            'EY-ENG' => ['Letter sounds (phonics)', 'Tracing and writing letters', 'Sight words', 'Simple sentences', 'Story time and retelling'],
            'EY-MATH' => ['Counting 1 to 20', 'Shapes and colours', 'Writing numbers', 'More and less', 'Simple addition'],
            'MATH' => ['Number sense and place value', 'Addition and subtraction', 'Multiplication and division', 'Fractions and decimals', 'Measurement', 'Geometry and shapes', 'Data and graphs', 'Problem solving'],
            'ENG' => ['Reading comprehension', 'Grammar and punctuation', 'Creative writing', 'Poetry', 'Spelling and vocabulary', 'Persuasive writing', 'Novel study'],
            'SCI' => ['Living things', 'Materials and their properties', 'Forces and motion', 'Earth and space', 'Energy', 'Ecosystems'],
            '1123' => ['Directed writing', 'Narrative and descriptive writing', 'Reading comprehension', 'Summary writing', 'Past paper practice'],
            '4024' => ['Number and percentages', 'Algebraic manipulation', 'Equations and inequalities', 'Geometry and mensuration', 'Trigonometry', 'Coordinate geometry', 'Statistics and probability', 'Vectors and matrices'],
            '5054' => ['Physical quantities and units', 'Kinematics and dynamics', 'Thermal physics', 'Waves, light and sound', 'Electricity and magnetism', 'Atomic physics'],
            '9709' => ['Quadratics and functions', 'Coordinate geometry and circular measure', 'Trigonometry and series', 'Differentiation', 'Integration', 'Probability and statistics', 'Mechanics'],
            '9702' => ['Kinematics and dynamics', 'Work, energy and power', 'Deformation of solids', 'Waves and superposition', 'Electricity and D.C. circuits', 'Particle physics'],
        ];
        $subjects = Subject::whereIn('code', array_map('strval', array_keys($plans)))->get()->keyBy('code');
        // A 40-week plan that is about three quarters through today.
        $year = $today->subWeeks(30)->startOfWeek();

        foreach (SchoolClass::with('subjects:id')->orderBy('numeric_level')->get() as $class) {
            foreach ($plans as $code => $topics) {
                $subject = $subjects[(string) $code] ?? null;
                if (! $subject || ! $class->subjects->contains('id', $subject->id)) {
                    continue;
                }
                $n = count($topics);
                foreach ($topics as $i => $title) {
                    $start = $year->addWeeks((int) floor($i * 40 / $n));
                    $end = $start->addWeeks(max(1, (int) floor(40 / $n)) - 1)->addDays(4);
                    $status = $end->lt($today) ? 'completed' : ($start->lte($today) ? 'in_progress' : 'planned');
                    // Leave a little slippage so progress is not uniform across classes.
                    if ($status === 'completed' && $end->gt($today->subWeeks(1 + ($class->numeric_level % 3) * 3))) {
                        $status = 'in_progress';
                    }
                    SyllabusTopic::create([
                        'school_class_id' => $class->id, 'subject_id' => $subject->id,
                        'title' => $title, 'term' => 'Term '.min(3, 1 + (int) floor($i * 3 / $n)),
                        'planned_start' => $start->toDateString(), 'planned_end' => $end->toDateString(),
                        'status' => $status, 'completed_on' => $status === 'completed' ? $end->toDateString() : null,
                        'sort_order' => $i + 1,
                    ]);
                }
            }
        }
    }

    private function homework(CarbonImmutable $today, $teachers): void
    {
        // Each section gets the tasks for the subjects its class takes.
        $tasks = [
            ['EY-ENG', 'Letter tracing: A to E', 'Trace each letter five times in the activity book.', -6, -1],
            ['EY-MATH', 'Count and colour', 'Count the objects on page 12 and colour the right number.', 0, 3],
            ['MATH', 'Fractions worksheet', 'Complete questions 1 to 20 on page 54.', -8, -3],
            ['ENG', 'Book report', 'Write one page about the book you are reading.', -6, -1],
            ['SCI', 'Plant observation diary', 'Record your bean plant growth every day for a week.', -2, 5],
            ['MATH', 'Times tables practice', 'Practise the 7 and 8 times tables for 15 minutes a day.', 0, 3],
            ['ENG', 'Spelling list 12', 'Learn the words for Thursday\'s test.', -1, 4],
            ['4024', 'Trigonometry past paper', 'Paper 2: questions 5 to 9 from the last exam series.', -7, -2],
            ['1123', 'Directed writing practice', 'Write a 350-word report for the school magazine.', -3, 2],
            ['5054', 'Electricity worksheet', 'Answer the circuit questions on the worksheet.', 0, 4],
            ['9709', 'Integration exercise', 'Exercise 8B, questions 1 to 15.', -5, -1],
            ['9702', 'Practical write-up', 'Write up the pendulum experiment, including uncertainties.', -1, 3],
        ];
        $subjects = Subject::whereIn('code', array_unique(array_map(fn ($t) => (string) $t[0], $tasks)))->get()->keyBy('code');

        foreach (Section::with('schoolClass.subjects')->get() as $section) {
            $students = Student::where('section_id', $section->id)->where('status', 'active')->pluck('id');
            foreach ($tasks as [$code, $title, $desc, $assigned, $due]) {
                $subject = $subjects[(string) $code] ?? null;
                $taught = $subject ? $section->schoolClass->subjects->firstWhere('id', $subject->id) : null;
                if (! $taught) {
                    continue;
                }
                $userId = $teachers->firstWhere('id', $taught->pivot->teacher_id)?->user_id;
                $hw = Homework::create([
                    'section_id' => $section->id, 'subject_id' => $subject->id, 'created_by' => $userId,
                    'title' => $title, 'description' => $desc,
                    'assigned_on' => $this->weekday($today->addDays($assigned)), 'due_date' => $this->weekday($today->addDays($due)),
                ]);

                // Past-due homework has been checked.
                if ($due < 0) {
                    foreach ($students as $id) {
                        $roll = mt_rand(1, 100);
                        HomeworkSubmission::create([
                            'homework_id' => $hw->id, 'student_id' => $id,
                            'status' => $roll <= 80 ? 'submitted' : ($roll <= 92 ? 'late' : 'missing'),
                        ]);
                    }
                }
            }
        }
    }

    /** The date itself, or the next school day if it falls on a weekend. */
    private function weekday(CarbonImmutable $date): string
    {
        return SchoolCalendar::nearestSchoolDay($date)->toDateString();
    }
}
