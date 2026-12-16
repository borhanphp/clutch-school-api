<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TimetableEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TimetableController extends Controller
{
    /**
     * Timetable entries filtered by ?section_id= or ?teacher_id=.
     * Students default to their own section, teachers to their own schedule.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $sectionId = $request->integer('section_id') ?: null;
        $teacherId = $request->integer('teacher_id') ?: null;

        if ($user->role === 'student') {
            $sectionId = $user->student?->section_id ?? 0;
        } elseif ($user->role === 'parent') {
            $allowed = $user->guardian?->students()->pluck('section_id')->filter()->all() ?? [];
            $sectionId = in_array($sectionId, $allowed, true) ? $sectionId : ($allowed[0] ?? 0);
        } elseif ($user->role === 'teacher' && ! $sectionId && ! $teacherId) {
            $teacherId = $user->teacher?->id;
        }

        $query = TimetableEntry::query()
            ->with(['subject:id,name,code', 'teacher.user:id,name', 'section.schoolClass:id,name'])
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->when($teacherId, fn ($q) => $q->where('teacher_id', $teacherId))
            ->orderBy('day_of_week')
            ->orderBy('start_time');

        return $this->paginate($query, $request->merge(['per_page' => $request->input('per_page', 200)]));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $this->ensureNoClash($data);

        return response()->json(TimetableEntry::create($data)->load(['subject', 'teacher.user:id,name']), 201);
    }

    public function show(TimetableEntry $timetable): TimetableEntry
    {
        return $timetable->load(['subject', 'teacher.user:id,name', 'section.schoolClass']);
    }

    public function update(Request $request, TimetableEntry $timetable): TimetableEntry
    {
        $data = $this->validated($request);
        $this->ensureNoClash($data, $timetable->id);
        $timetable->update($data);

        return $timetable->load(['subject', 'teacher.user:id,name']);
    }

    public function destroy(TimetableEntry $timetable): JsonResponse
    {
        $timetable->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'section_id' => ['required', 'exists:sections,id'],
            'subject_id' => ['required', 'exists:subjects,id'],
            'teacher_id' => ['nullable', 'exists:teachers,id'],
            'day_of_week' => ['required', 'integer', 'between:1,7'],
            'start_time' => ['required', 'date_format:H:i,H:i:s'],
            'end_time' => ['required', 'date_format:H:i,H:i:s', 'after:start_time'],
            'room' => ['nullable', 'string', 'max:50'],
        ]);
    }

    /** A section, or a teacher, cannot be in two periods that overlap on the same day. */
    private function ensureNoClash(array $data, ?int $ignoreId = null): void
    {
        $overlapping = TimetableEntry::query()
            ->where('day_of_week', $data['day_of_week'])
            ->where('start_time', '<', $data['end_time'])
            ->where('end_time', '>', $data['start_time'])
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId));

        if ((clone $overlapping)->where('section_id', $data['section_id'])->exists()) {
            throw ValidationException::withMessages(['start_time' => 'This section already has a period at that time.']);
        }

        if (! empty($data['teacher_id']) && (clone $overlapping)->where('teacher_id', $data['teacher_id'])->exists()) {
            throw ValidationException::withMessages(['teacher_id' => 'This teacher is already teaching at that time.']);
        }
    }
}
