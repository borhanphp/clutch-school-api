<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeaveType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LeaveTypeController extends Controller
{
    public function index(Request $request)
    {
        $query = LeaveType::query()
            ->withCount('requests')
            ->when($request->filled('applies_to'), fn ($q) => $q->where('applies_to', $request->query('applies_to')))
            ->orderBy('applies_to')
            ->orderBy('name');

        return $this->paginate($this->applySearch($query, $request, ['name']), $request);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(LeaveType::create($this->validated($request)), 201);
    }

    public function update(Request $request, LeaveType $leaveType): LeaveType
    {
        $leaveType->update($this->validated($request, $leaveType));

        return $leaveType;
    }

    public function destroy(LeaveType $leaveType): JsonResponse
    {
        abort_if($leaveType->requests()->exists(), 422, 'This leave type has requests on record. Rename it instead of deleting it.');
        $leaveType->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?LeaveType $leaveType = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('leave_types')->where('applies_to', $request->input('applies_to'))->ignore($leaveType),
            ],
            'applies_to' => ['required', Rule::in(['staff', 'student'])],
            'days_per_year' => ['nullable', 'integer', 'min:1', 'max:366'],
            'is_paid' => ['boolean'],
        ]);
    }
}
