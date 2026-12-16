<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccountCategoryController extends Controller
{
    public function index(Request $request)
    {
        $query = AccountCategory::query()
            ->withCount('transactions')
            ->withSum('transactions', 'amount')
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->query('type')))
            ->orderBy('type')
            ->orderBy('name');

        return $this->paginate($this->applySearch($query, $request, ['name']), $request);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(AccountCategory::create($this->validated($request)), 201);
    }

    public function update(Request $request, AccountCategory $accountCategory): AccountCategory
    {
        $data = $this->validated($request, $accountCategory);
        abort_if(
            $data['type'] !== $accountCategory->type && $accountCategory->transactions()->exists(),
            422,
            'This category has transactions, so its type cannot change.',
        );
        $accountCategory->update($data);

        return $accountCategory;
    }

    public function destroy(AccountCategory $accountCategory): JsonResponse
    {
        abort_if($accountCategory->transactions()->exists(), 422, 'This category has transactions. Move or delete them first.');
        $accountCategory->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?AccountCategory $category = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('account_categories')->where('type', $request->input('type'))->ignore($category),
            ],
            'type' => ['required', Rule::in(AccountCategory::TYPES)],
        ]);
    }
}
