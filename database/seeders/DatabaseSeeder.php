<?php

namespace Database\Seeders;

use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\Exam;
use App\Models\FeeInvoice;
use App\Models\FeeType;
use App\Models\GradingScale;
use App\Models\Guardian;
use App\Models\Mark;
use App\Models\Notice;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Support\SchoolCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Demo English medium school in Bangladesh following the Cambridge curriculum:
 * Playgroup, Nursery and KG, Class 1 to 8, O Level (Class 9 and 10) and A Level (AS and A2).
 * The week runs Sunday to Thursday and fees are in taka (BDT).
 *
 * Every account's password is "password".
 *   admin@school.test   teacher1@school.test   student@school.test   parent@school.test
 */
class DatabaseSeeder extends Seeder
{
    /** Students per section. */
    public const PER_SECTION = 8;

    private const BOYS = ['Ayaan', 'Rayan', 'Zayan', 'Arham', 'Ishan', 'Farhan', 'Tahmid', 'Nabil', 'Rafsan', 'Saad', 'Arnob', 'Shayan', 'Adib', 'Fahim'];

    private const GIRLS = ['Anika', 'Nusaiba', 'Raisa', 'Ayesha', 'Zara', 'Inaya', 'Samira', 'Tasnim', 'Maliha', 'Nabila', 'Prova', 'Orpa', 'Labiba', 'Mehreen'];

    private const SURNAMES = [
        'Rahman', 'Hossain', 'Ahmed', 'Chowdhury', 'Islam', 'Khan', 'Karim', 'Haque', 'Siddique', 'Sarkar',
        'Das', 'Roy', 'Barua', 'Talukder', 'Mahmud', 'Alam', 'Kabir', 'Uddin', 'Bhuiyan', 'Majumder',
    ];

    /** [name, gender, qualification] */
    private const TEACHERS = [
        ['Farzana Rahman', 'female', 'MA in English, B.Ed'], ['Tanvir Ahmed', 'male', 'MSc in Mathematics'],
        ['Nusrat Jahan', 'female', 'BSc in Physics, PGCE'], ['Shafiqul Islam', 'male', 'MSc in Chemistry'],
        ['Sharmin Akter', 'female', 'MA in Bangla'], ['Rezaul Karim', 'male', 'MSc in Computer Science'],
        ['Tahmina Chowdhury', 'female', 'MSc in Botany'], ['Imran Hossain', 'male', 'MBA, BSc in Economics'],
        ['Laila Arjumand', 'female', 'Diploma in Early Childhood Education'], ['Mahbub Alam', 'male', 'MA in History'],
        ['Sadia Haque', 'female', 'BA in English, CELTA'], ['Arif Mahmud', 'male', 'MSc in Applied Mathematics'],
        ['Jessica Hart', 'female', 'BA (Hons) English Literature, PGCE'], ['Kamrul Hasan', 'male', 'BSc in Physics'],
        ['Nazia Sultana', 'female', 'MSS in Social Science'], ['Ridwan Kabir', 'male', 'Kamil (Islamic Studies), MA'],
        ['Sumaiya Islam', 'female', 'BFA in Fine Arts'], ['David Mitchell', 'male', 'BSc (Hons) Biology, PGCE'],
        ['Fahmida Khan', 'female', 'Montessori Diploma, BA'], ['Rakib Uddin', 'male', 'BSc in ICT'],
        ['Shirin Akhter', 'female', 'MSc in Zoology'], ['Anupam Das', 'male', 'MSc in Mathematics, B.Ed'],
    ];

    /** Subject catalogue: code => [name, type]. O Level and A Level codes are the Cambridge syllabus codes. */
    private const SUBJECTS = [
        // Early years (Playgroup to KG)
        'EY-ENG' => ['English (Phonics & Reading)', 'theory'],
        'EY-BAN' => ['Bangla (Early Years)', 'theory'],
        'EY-MATH' => ['Numeracy', 'theory'],
        'EY-RHY' => ['Rhymes & Stories', 'practical'],
        'EY-ART' => ['Art & Craft', 'practical'],
        // Class 1 to 8
        'ENG' => ['English Language', 'theory'],
        'ELIT' => ['English Literature', 'theory'],
        'BAN' => ['Bangla', 'theory'],
        'MATH' => ['Mathematics', 'theory'],
        'SCI' => ['Science', 'theory'],
        'SOC' => ['Bangladesh & Global Studies', 'theory'],
        'REL' => ['Religious Studies', 'theory'],
        'ICT' => ['ICT', 'practical'],
        'ART' => ['Art', 'practical'],
        // Cambridge O Level
        '1123' => ['English Language', 'theory'],
        '3204' => ['Bangla', 'theory'],
        '4024' => ['Mathematics (Syllabus D)', 'theory'],
        '5054' => ['Physics', 'theory'],
        '5070' => ['Chemistry', 'theory'],
        '5090' => ['Biology', 'theory'],
        '7094' => ['Bangladesh Studies', 'theory'],
        '2210' => ['Computer Science', 'practical'],
        // Cambridge International AS & A Level
        '9709' => ['Mathematics', 'theory'],
        '9702' => ['Physics', 'theory'],
        '9701' => ['Chemistry', 'theory'],
        '9618' => ['Computer Science', 'practical'],
    ];

    /** Stage => subject codes taught. */
    private const STAGE_SUBJECTS = [
        'early' => ['EY-ENG', 'EY-BAN', 'EY-MATH', 'EY-RHY', 'EY-ART'],
        'primary' => ['ENG', 'BAN', 'MATH', 'SCI', 'SOC', 'REL', 'ICT', 'ART'],
        'middle' => ['ENG', 'ELIT', 'BAN', 'MATH', 'SCI', 'SOC', 'REL', 'ICT'],
        'olevel' => ['1123', '3204', '4024', '5054', '5070', '5090', '7094', '2210'],
        'alevel' => ['9709', '9702', '9701', '9618'],
    ];

    /** [class name, level (for ordering and promotion), stage, sections] */
    private const CLASSES = [
        ['Playgroup', 1, 'early', ['A']],
        ['Nursery', 2, 'early', ['A']],
        ['KG', 3, 'early', ['A']],
        ['Class 1', 4, 'primary', ['A', 'B']],
        ['Class 2', 5, 'primary', ['A', 'B']],
        ['Class 3', 6, 'primary', ['A', 'B']],
        ['Class 4', 7, 'primary', ['A', 'B']],
        ['Class 5', 8, 'primary', ['A', 'B']],
        ['Class 6', 9, 'middle', ['A']],
        ['Class 7', 10, 'middle', ['A']],
        ['Class 8', 11, 'middle', ['A']],
        ['Class 9 (O Level)', 12, 'olevel', ['A']],
        ['Class 10 (O Level)', 13, 'olevel', ['A']],
        ['Class 11 (AS Level)', 14, 'alevel', ['A']],
        ['Class 12 (A2 Level)', 15, 'alevel', ['A']],
    ];

    /** The demo student's class, and their younger sibling's (same parent login). */
    public const DEMO_CLASS = 'Class 9 (O Level)';

    public const SIBLING_CLASS = 'Class 4';

    public function run(): void
    {
        mt_srand(42);
        $password = Hash::make('password');
        $today = CarbonImmutable::today();

        User::create(['name' => 'School Admin', 'email' => 'admin@school.test', 'password' => $password, 'role' => 'admin']);

        $year = AcademicYear::create([
            'name' => (string) $today->year,
            'start_date' => $today->startOfYear(),
            'end_date' => $today->endOfYear(),
            'is_current' => true,
        ]);

        $scales = $this->seedGradingScales();

        // Subjects ---------------------------------------------------------------
        $subjects = collect(self::SUBJECTS)->map(fn ($s, $code) => Subject::create([
            'name' => $s[0], 'code' => (string) $code, 'type' => $s[1],
        ]));

        // Teachers ---------------------------------------------------------------
        $teachers = collect(self::TEACHERS)->map(function ($t, $i) use ($password, $today) {
            $user = User::create([
                'name' => $t[0],
                'email' => 'teacher'.($i + 1).'@school.test',
                'password' => $password,
                'role' => 'teacher',
                'phone' => sprintf('+880 1711 %03d %03d', 100 + $i, 200 + $i * 7),
            ]);

            return Teacher::create([
                'user_id' => $user->id,
                'employee_no' => sprintf('EMP%03d', $i + 1),
                'gender' => $t[1],
                'qualification' => $t[2],
                'joining_date' => $today->subYears(1 + $i % 8)->startOfMonth(),
                'salary' => 35000 + ($i % 6) * 5000,
            ]);
        });

        // Classes, sections, class subjects -------------------------------------------
        $sections = collect();
        $classSubjects = [];
        foreach (self::CLASSES as $ci => [$name, $level, $stage, $sectionNames]) {
            $class = SchoolClass::create([
                'name' => $name,
                'numeric_level' => $level,
                'grading_scale_id' => $scales[$stage === 'early' ? 'early' : ($stage === 'olevel' || $stage === 'alevel' ? 'cambridge' : 'junior')]->id,
                'description' => match ($stage) {
                    'early' => 'Early years.',
                    'primary' => 'Primary (Cambridge Primary aligned).',
                    'middle' => 'Lower secondary.',
                    'olevel' => 'Cambridge O Level.',
                    'alevel' => 'Cambridge International AS & A Level.',
                },
            ]);

            $codes = self::STAGE_SUBJECTS[$stage];
            $classSubjects[$class->id] = $subjects->only($codes)->values();
            $class->subjects()->sync(collect($codes)->mapWithKeys(fn ($code, $i) => [
                $subjects[$code]->id => ['teacher_id' => $teachers[($ci * 3 + $i) % $teachers->count()]->id],
            ]));

            foreach ($sectionNames as $sectionName) {
                $index = $sections->count();
                $sections->push(Section::create([
                    'school_class_id' => $class->id,
                    'name' => $sectionName,
                    'class_teacher_id' => $teachers[$index % $teachers->count()]->id,
                    'capacity' => $stage === 'early' ? 20 : 30,
                    'room' => 'Room '.(101 + $index),
                ]));
            }
        }

        // Guardians & students ----------------------------------------------------
        $demoGuardian = Guardian::create([
            'user_id' => User::create(['name' => 'Kamal Hossain', 'email' => 'parent@school.test', 'password' => $password, 'role' => 'parent'])->id,
            'name' => 'Kamal Hossain',
            'relation' => 'father',
            'phone' => '+880 1819 200 100',
            'email' => 'parent@school.test',
            'occupation' => 'Engineer',
            'address' => 'House 12, Road 5, Dhanmondi, Dhaka',
        ]);

        $students = collect();
        $n = 0;
        foreach ($sections as $section) {
            $className = $section->schoolClass->name;
            foreach (range(1, self::PER_SECTION) as $roll) {
                $isDemo = $className === self::DEMO_CLASS && $section->name === 'A' && $roll === 1;
                $isSibling = $className === self::SIBLING_CLASS && $section->name === 'A' && $roll === 1;
                $female = $n % 2 === 1;
                $first = $isDemo ? 'Ayaan' : ($isSibling ? 'Inaya' : ($female ? self::GIRLS : self::BOYS)[intdiv($n, 2) % 14]);
                $last = $isDemo || $isSibling ? 'Hossain' : self::SURNAMES[($n * 7) % count(self::SURNAMES)];
                $female = $isSibling || ($female && ! $isDemo);

                $guardian = $isDemo || $isSibling ? $demoGuardian : Guardian::create([
                    'name' => ($n % 3 ? ['Rashed', 'Mizanur', 'Shahidul', 'Ashraf', 'Habibur'][$n % 5] : ['Nasrin', 'Rokeya', 'Shahana', 'Farida', 'Dilruba'][$n % 5]).' '.$last,
                    'relation' => $n % 3 ? 'father' : 'mother',
                    'phone' => sprintf('+880 1819 %03d %03d', 201 + $n % 700, 100 + $n % 900),
                    'occupation' => ['Engineer', 'Doctor', 'Banker', 'Business owner', 'Teacher', 'Government officer'][$n % 6],
                    'address' => ['Dhanmondi', 'Gulshan', 'Uttara', 'Mirpur', 'Mohammadpur', 'Banani', 'Bashundhara'][$n % 7].', Dhaka',
                ]);

                $studentUser = $isDemo ? User::create([
                    'name' => "{$first} {$last}", 'email' => 'student@school.test', 'password' => $password, 'role' => 'student',
                ]) : null;

                $level = $section->schoolClass->numeric_level;
                $students->push(Student::create([
                    'user_id' => $studentUser?->id,
                    'admission_no' => sprintf('ADM%s%04d', $today->year, $n + 1),
                    'first_name' => $first,
                    'last_name' => $last,
                    'gender' => $female ? 'female' : 'male',
                    // Playgroup children are about 3; Class 1 about 6; A2 about 17.
                    'date_of_birth' => $today->subYears(2 + $level)->subDays($n * 11 % 300),
                    'blood_group' => ['A+', 'B+', 'O+', 'AB+', 'O-'][$n % 5],
                    'section_id' => $section->id,
                    'guardian_id' => $guardian->id,
                    'roll_no' => $roll,
                    'admission_date' => $today->startOfYear(),
                    'status' => 'active',
                ]));
                $n++;
            }
        }

        $this->seedTimetable($sections, $classSubjects, $teachers);
        $this->seedAttendance($students, $today);
        $this->seedExams($year, $students, $classSubjects, $today);
        $this->seedFees($year, $students, $today);

        $adminId = User::where('role', 'admin')->value('id');
        foreach ([
            ['Welcome to the new term', 'Classes resume on Sunday. Please make sure uniforms, ID cards and stationery are ready.', 'all', 20],
            ['Mid-term results published', 'Mid-term results are now available in the portal under Report cards.', 'all', 6],
            ['Staff meeting on Thursday', 'All teaching staff: meeting in the library at 2:00 pm.', 'teachers', 2],
            ['Cambridge exam registration', 'Registration for the next Cambridge O Level and A Level exam series is open. Please submit the forms and fees to the exam office before the deadline.', 'parents', 3],
            ['Parent-teacher meeting', 'Book a 10-minute slot with your child\'s class teacher next week.', 'parents', 1],
        ] as [$title, $body, $audience, $daysAgo]) {
            Notice::create([
                'title' => $title, 'body' => $body, 'audience' => $audience,
                'published_at' => $today->subDays($daysAgo)->setTime(9, 0), 'created_by' => $adminId,
            ]);
        }

        $this->call(ExtendedModulesSeeder::class);
    }

    /**
     * Early years get descriptive grades, Class 1 to 8 and the Cambridge classes get A*–U.
     * The scale the migration created (GPA 4.0) stays available but is no longer the default.
     *
     * @return array<string, GradingScale>
     */
    private function seedGradingScales(): array
    {
        $make = function (string $name, string $description, array $bands, bool $default = false) {
            $scale = GradingScale::create(['name' => $name, 'description' => $description, 'is_default' => $default]);
            foreach ($bands as [$grade, $min, $point, $remark, $fail]) {
                $scale->bands()->create(['grade' => $grade, 'min_percent' => $min, 'grade_point' => $point, 'remark' => $remark, 'is_fail' => $fail]);
            }

            return $scale;
        };

        GradingScale::where('is_default', true)->update(['is_default' => false]);

        $scales = [
            'early' => $make('Early Years (descriptive)', 'Playgroup to KG. Descriptive grades; no child fails.', [
                ['EX', 90, null, 'Excellent', false],
                ['VG', 80, null, 'Very good', false],
                ['G', 65, null, 'Good', false],
                ['S', 50, null, 'Satisfactory', false],
                ['NI', 0, null, 'Needs improvement', false],
            ]),
            'junior' => $make('Junior School (A*–U)', 'Class 1 to 8. Cambridge-style letter grades; below 40% is ungraded (fail).', [
                ['A*', 90, null, 'Outstanding', false],
                ['A', 80, null, 'Excellent', false],
                ['B', 70, null, 'Very good', false],
                ['C', 60, null, 'Good', false],
                ['D', 50, null, 'Satisfactory', false],
                ['E', 40, null, 'Pass', false],
                ['U', 0, null, 'Ungraded', true],
            ]),
            'cambridge' => $make('Cambridge O & A Level (A*–U)', 'School exams for O Level and A Level classes, graded like Cambridge results. Grade thresholds are set by the school; board thresholds change every series.', [
                ['A*', 90, null, 'Outstanding', false],
                ['A', 80, null, 'Excellent', false],
                ['B', 70, null, 'Very good', false],
                ['C', 60, null, 'Good', false],
                ['D', 50, null, 'Satisfactory', false],
                ['E', 40, null, 'Pass', false],
                ['U', 0, null, 'Ungraded', true],
            ], true),
        ];

        // Optional: the Bangladesh national-curriculum GPA scale, for schools that report it.
        $make('Bangladesh GPA 5.0', 'National curriculum grading (SSC / HSC style). Below 33% is a fail.', [
            ['A+', 80, 5.0, 'Outstanding', false],
            ['A', 70, 4.0, 'Excellent', false],
            ['A-', 60, 3.5, 'Very good', false],
            ['B', 50, 3.0, 'Good', false],
            ['C', 40, 2.0, 'Satisfactory', false],
            ['D', 33, 1.0, 'Pass', false],
            ['F', 0, 0.0, 'Fail', true],
        ]);

        return $scales;
    }

    /**
     * Six periods a day (four for the early years), Sunday to Thursday.
     * A teacher is never booked twice in the same slot.
     */
    private function seedTimetable($sections, array $classSubjects, $teachers): void
    {
        $periods = [['08:00', '08:45'], ['08:45', '09:30'], ['09:30', '10:15'], ['10:45', '11:30'], ['11:30', '12:15'], ['12:15', '13:00']];
        $days = array_values(array_diff([7, 1, 2, 3, 4, 5, 6], SchoolCalendar::weekendDays()));

        foreach ($days as $d => $day) {
            foreach ($periods as $p => [$start, $end]) {
                $busy = [];
                foreach ($sections as $si => $section) {
                    $class = $section->schoolClass;
                    $early = $class->numeric_level <= 3;
                    if ($early && $p >= 4) {
                        continue; // the early years go home at 11:30
                    }

                    $subjects = $classSubjects[$class->id];
                    $subject = $subjects[($p + $d + $si) % $subjects->count()];
                    $preferred = $class->subjects->firstWhere('id', $subject->id)?->pivot->teacher_id;
                    $teacherId = ! in_array($preferred, $busy, true)
                        ? $preferred
                        : $teachers->pluck('id')->first(fn ($id) => ! in_array($id, $busy, true));
                    $busy[] = $teacherId;

                    TimetableEntry::create([
                        'section_id' => $section->id,
                        'subject_id' => $subject->id,
                        'teacher_id' => $teacherId,
                        'day_of_week' => $day,
                        'start_time' => $start,
                        'end_time' => $end,
                        'room' => $section->room,
                    ]);
                }
            }
        }
    }

    /** The last 15 school days, mostly present. */
    private function seedAttendance($students, CarbonImmutable $today): void
    {
        $days = collect();
        for ($d = $today; $days->count() < 15; $d = $d->subDay()) {
            if (! SchoolCalendar::isWeekend($d)) {
                $days->push($d->toDateString());
            }
        }

        $rows = [];
        foreach ($days as $date) {
            foreach ($students as $s) {
                $roll = mt_rand(1, 100);
                $rows[] = [
                    'student_id' => $s->id,
                    'section_id' => $s->section_id,
                    'date' => $date,
                    'status' => $roll <= 86 ? 'present' : ($roll <= 93 ? 'absent' : ($roll <= 98 ? 'late' : 'excused')),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            Attendance::insert($chunk);
        }
    }

    /** A published mid-term with marks in every subject of each student's class, and a draft final term. */
    private function seedExams(AcademicYear $year, $students, array $classSubjects, CarbonImmutable $today): void
    {
        $mid = Exam::create([
            'academic_year_id' => $year->id, 'name' => 'Mid Term '.$today->year,
            'start_date' => $today->subMonths(2), 'end_date' => $today->subMonths(2)->addDays(6), 'is_published' => true,
        ]);
        Exam::create([
            'academic_year_id' => $year->id, 'name' => 'Final Term '.$today->year,
            'start_date' => $today->addDays(10), 'end_date' => $today->addDays(17), 'is_published' => false,
        ]);

        $rows = [];
        foreach ($students as $i => $s) {
            $ability = 45 + ($i * 37 % 50);
            foreach ($classSubjects[$s->section->school_class_id] as $subject) {
                $rows[] = [
                    'exam_id' => $mid->id,
                    'student_id' => $s->id,
                    'subject_id' => $subject->id,
                    'marks_obtained' => max(20, min(100, $ability + mt_rand(-12, 15))),
                    'max_marks' => 100,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            Mark::insert($chunk);
        }
    }

    /** Monthly tuition (in taka) for the last three months, with a mix of paid, partial and unpaid. */
    private function seedFees(AcademicYear $year, $students, CarbonImmutable $today): void
    {
        $adminId = User::where('role', 'admin')->value('id');

        // Fee structure. Tuition rises with the class; the type holds the base amount.
        $tuition = FeeType::create(['name' => 'Tuition fee', 'amount' => 6000, 'frequency' => 'monthly', 'description' => 'Base monthly tuition; higher classes are billed more.']);
        foreach ([
            ['Admission fee', 50000, 'one_time', 'Charged once on enrolment.', null],
            ['Session fee', 12000, 'annual', 'Yearly session and development charge.', null],
            ['Exam fee', 3000, 'term', 'Per school exam term.', null],
            ['Library fee', 2000, 'annual', null, null],
            ['Transport fee', 4500, 'monthly', 'For students using the school bus.', null],
            ['Sports & co-curricular fee', 1500, 'term', null, null],
            ['Cambridge O Level registration', 35000, 'one_time', 'Board entry fees for the O Level series, collected on behalf of the exam board.', 'Class 10 (O Level)'],
            ['Cambridge A Level registration', 40000, 'one_time', 'Board entry fees for the A Level series, collected on behalf of the exam board.', 'Class 12 (A2 Level)'],
        ] as [$name, $amount, $frequency, $description, $className]) {
            $school_class_id = $className ? SchoolClass::where('name', $className)->value('id') : null;
            FeeType::create(compact('name', 'amount', 'frequency', 'description', 'school_class_id'));
        }

        foreach ([2, 1, 0] as $monthsAgo) {
            $month = $today->subMonths($monthsAgo)->startOfMonth();
            foreach ($students as $s) {
                $amount = 5000 + $s->section->schoolClass->numeric_level * 700;
                $invoice = FeeInvoice::create([
                    'student_id' => $s->id,
                    'academic_year_id' => $year->id,
                    'fee_type_id' => $tuition->id,
                    'title' => 'Tuition fee - '.$month->format('F Y'),
                    'amount' => $amount,
                    'due_date' => $month->addDays(9),
                ]);

                $roll = mt_rand(1, 100);
                $paid = match (true) {
                    $monthsAgo > 0 && $roll <= 85, $monthsAgo === 0 && $roll <= 45 => $amount,
                    $roll <= 93 => round($amount / 2, 2),
                    default => 0,
                };

                if ($paid > 0) {
                    $invoice->payments()->create([
                        'amount' => $paid,
                        'paid_on' => min($month->addDays(mt_rand(1, 20)), $today),
                        'method' => ['cash', 'bank', 'mobile', 'mobile', 'card'][mt_rand(0, 4)],
                        'received_by' => $adminId,
                    ]);
                }
                $invoice->refreshStatus();
            }
        }
    }
}
