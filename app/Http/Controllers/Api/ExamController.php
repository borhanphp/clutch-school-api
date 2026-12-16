<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExamController extends Controller
{
    public function index(Request $request)
    {
        $query = Exam::query()
            ->with('academicYear:id,name')
            ->withCount('marks')
            ->when(! $request->user()->isStaff(), fn ($q) => $q->where('is_published', true))
            ->when($request->filled('academic_year_id'), fn ($q) => $q->where('academic_year_id', $request->integer('academic_year_id')))
            ->orderByDesc('start_date');

        return $this->paginate($this->applySearch($query, $request, ['name']), $request);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(Exam::create($this->validated($request))->load('academicYear'), 201);
    }

    public function show(Request $request, Exam $exam): Exam
    {
        abort_unless($exam->is_published || $request->user()->isStaff(), 404);

        return $exam->load('academicYear');
    }

    public function update(Request $request, Exam $exam): Exam
    {
        $exam->update($this->validated($request));

        return $exam->load('academicYear');
    }

    public function destroy(Exam $exam): JsonResponse
    {
        $exam->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'academic_year_id' => ['nullable', 'exists:academic_years,id'],
            'name' => ['required', 'string', 'max:255'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'is_published' => ['boolean'],
        ]);
    }
}
