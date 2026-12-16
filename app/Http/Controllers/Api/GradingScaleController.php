<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GradingScale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Grading scales with their grade bands. Each class can use its own scale (e.g. descriptive
 * grades for the early years, A*–U for Cambridge classes); others use the default scale.
 */
class GradingScaleController extends Controller
{
    public function index(Request $request)
    {
        $query = GradingScale::query()
            ->with(['bands', 'classes:id,name,grading_scale_id'])
            ->orderByDesc('is_default')
            ->orderBy('name');

        return $this->paginate($this->applySearch($query, $request, ['name']), $request);
    }

    public function show(GradingScale $gradingScale): GradingScale
    {
        return $gradingScale->load(['bands', 'classes:id,name,grading_scale_id']);
    }

    public function store(Request $request): JsonResponse
    {
        $scale = $this->save(new GradingScale, $this->validated($request));

        return response()->json($scale, 201);
    }

    public function update(Request $request, GradingScale $gradingScale): GradingScale
    {
        return $this->save($gradingScale, $this->validated($request, $gradingScale));
    }

    public function destroy(GradingScale $gradingScale): JsonResponse
    {
        if ($gradingScale->is_default) {
            throw ValidationException::withMessages(['is_default' => 'This is the default scale. Make another scale the default before deleting it.']);
        }

        // Classes using it fall back to the default scale (foreign key is set to null).
        $gradingScale->delete();

        return response()->json(null, 204);
    }

    private function save(GradingScale $scale, array $data): GradingScale
    {
        DB::transaction(function () use ($scale, $data) {
            $makeDefault = (bool) ($data['is_default'] ?? false);
            // The only scale is always the default; the default cannot be switched off directly.
            if (! GradingScale::whereKeyNot($scale->id ?? 0)->exists() || $scale->is_default) {
                $makeDefault = true;
            }

            $scale->fill(['name' => $data['name'], 'description' => $data['description'] ?? null, 'is_default' => $makeDefault])->save();

            if ($makeDefault) {
                GradingScale::whereKeyNot($scale->id)->where('is_default', true)->update(['is_default' => false]);
            }

            $scale->bands()->delete();
            foreach ($data['bands'] as $band) {
                $scale->bands()->create([
                    'grade' => $band['grade'],
                    'min_percent' => $band['min_percent'],
                    'grade_point' => $band['grade_point'] ?? null,
                    'remark' => $band['remark'] ?? null,
                    'is_fail' => (bool) ($band['is_fail'] ?? false),
                ]);
            }
        });

        return $scale->load(['bands', 'classes:id,name,grading_scale_id']);
    }

    private function validated(Request $request, ?GradingScale $scale = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('grading_scales')->ignore($scale)],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_default' => ['boolean'],
            'bands' => ['required', 'array', 'min:1', 'max:20'],
            'bands.*.grade' => ['required', 'string', 'max:10', 'distinct:ignore_case'],
            'bands.*.min_percent' => ['required', 'numeric', 'min:0', 'max:100', 'distinct'],
            'bands.*.grade_point' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'bands.*.remark' => ['nullable', 'string', 'max:100'],
            'bands.*.is_fail' => ['boolean'],
        ]);

        // Every percentage must map to a grade, so the lowest band has to start at 0.
        if (min(array_map(fn ($b) => (float) $b['min_percent'], $data['bands'])) > 0) {
            throw ValidationException::withMessages(['bands' => 'The lowest grade must start at 0%.']);
        }

        // GPA is only worked out when every band has a point: all or none.
        $withPoints = collect($data['bands'])->filter(fn ($b) => isset($b['grade_point']) && $b['grade_point'] !== '')->count();
        if ($withPoints > 0 && $withPoints < count($data['bands'])) {
            throw ValidationException::withMessages(['bands' => 'Give a grade point for every grade, or leave all grade points empty (no GPA).']);
        }

        return $data;
    }
}
