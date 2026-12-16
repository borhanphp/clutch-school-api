<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AcademicYearController extends Controller
{
    public function index(Request $request)
    {
        $query = $this->applySearch(AcademicYear::query(), $request, ['name'])->orderByDesc('start_date');

        return $this->paginate($query, $request);
    }

    public function store(Request $request): JsonResponse
    {
        $year = DB::transaction(fn () => $this->save(new AcademicYear, $this->validated($request)));

        return response()->json($year, 201);
    }

    public function show(AcademicYear $academicYear): AcademicYear
    {
        return $academicYear;
    }

    public function update(Request $request, AcademicYear $academicYear): AcademicYear
    {
        return DB::transaction(fn () => $this->save($academicYear, $this->validated($request, $academicYear)));
    }

    public function destroy(AcademicYear $academicYear): JsonResponse
    {
        $academicYear->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?AcademicYear $year = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:50', Rule::unique('academic_years')->ignore($year)],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'is_current' => ['boolean'],
        ]);
    }

    /** Only one academic year can be current at a time. */
    private function save(AcademicYear $year, array $data): AcademicYear
    {
        if (! empty($data['is_current'])) {
            AcademicYear::where('is_current', true)->whereKeyNot($year->id ?? 0)->update(['is_current' => false]);
        }

        $year->fill($data)->save();

        return $year;
    }
}
