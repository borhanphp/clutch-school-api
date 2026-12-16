<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeeType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Fee structure: named fees with a default amount, optionally for one class. */
class FeeTypeController extends Controller
{
    public function index(Request $request)
    {
        $query = FeeType::query()
            ->with('schoolClass:id,name')
            ->withCount('invoices')
            ->orderBy('name');

        return $this->paginate($this->applySearch($query, $request, ['name', 'description']), $request);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(FeeType::create($this->validated($request))->load('schoolClass:id,name'), 201);
    }

    public function update(Request $request, FeeType $feeType): FeeType
    {
        $feeType->update($this->validated($request, $feeType));

        return $feeType->load('schoolClass:id,name');
    }

    public function destroy(FeeType $feeType): JsonResponse
    {
        // Invoices keep their title and amount; only the link is cleared.
        $feeType->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?FeeType $feeType = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('fee_types')->ignore($feeType)],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'frequency' => ['required', Rule::in(FeeType::FREQUENCIES)],
            'school_class_id' => ['nullable', 'exists:school_classes,id'],
            'description' => ['nullable', 'string'],
        ]);
    }
}
