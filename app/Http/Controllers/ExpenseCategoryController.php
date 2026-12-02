<?php

namespace App\Http\Controllers;

use App\Models\ExpenseCategory;
use App\Models\Company;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ExpenseCategoryController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('manage-expense-categories')) {
            abort(403, 'Unauthorized.');
        }

        $query = ExpenseCategory::with('company');

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $query->where(function($q) use ($assignedIds) {
                    $q->whereIn('company_id', $assignedIds)
                      ->orWhereNull('company_id');
                });
            } else {
                $query->whereNull('company_id');
            }
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $categories = $query->orderBy('name')->get();
        $companies = $user->isAdmin() ? Company::orderBy('name')->get(['id', 'name']) : [];

        return Inertia::render('Expenses/Categories/Index', [
            'categories' => $categories,
            'companies' => $companies,
            'filters' => $request->only(['search']),
        ]);
    }

    public function store(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('manage-expense-categories')) {
            abort(403, 'Unauthorized.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:50',
            'description' => 'nullable|string|max:1000',
            'policy_limit_amount' => 'nullable|numeric|min:0',
            'requires_receipt' => 'boolean',
            'is_tax_deductible' => 'boolean',
            'is_active' => 'boolean',
            'company_id' => 'nullable|exists:companies,id',
        ]);

        if ($user->isAdmin()) {
            $companyId = $validated['company_id'] ?? null;
        } else {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isEmpty()) {
                abort(403, 'Unauthorized. No assigned branch.');
            }
            $requestedCompanyId = isset($validated['company_id']) ? (int) $validated['company_id'] : null;
            if ($requestedCompanyId && !$assignedIds->contains($requestedCompanyId)) {
                abort(403, 'Unauthorized. Cannot create expense category for another branch.');
            }
            $companyId = $requestedCompanyId ?: $assignedIds->first();
        }

        ExpenseCategory::create(array_merge($validated, [
            'company_id' => $companyId,
        ]));

        return redirect()->back()->with('success', 'Expense category created successfully.');
    }

    public function update(Request $request, ExpenseCategory $expenseCategory)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('manage-expense-categories')) {
            abort(403, 'Unauthorized.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($expenseCategory->company_id)) {
            abort(403, 'Unauthorized access to expense category of another branch.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:50',
            'description' => 'nullable|string|max:1000',
            'policy_limit_amount' => 'nullable|numeric|min:0',
            'requires_receipt' => 'boolean',
            'is_tax_deductible' => 'boolean',
            'is_active' => 'boolean',
            'company_id' => 'nullable|exists:companies,id',
        ]);

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            $requestedCompanyId = isset($validated['company_id']) ? (int) $validated['company_id'] : null;
            $validated['company_id'] = ($requestedCompanyId && $assignedIds->contains($requestedCompanyId))
                ? $requestedCompanyId
                : $expenseCategory->company_id;
        }

        $expenseCategory->update($validated);

        return redirect()->back()->with('success', 'Expense category updated successfully.');
    }

    public function destroy(ExpenseCategory $expenseCategory)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('manage-expense-categories')) {
            abort(403, 'Unauthorized.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($expenseCategory->company_id)) {
            abort(403, 'Unauthorized access to expense category of another branch.');
        }

        if ($expenseCategory->claims()->exists()) {
            return redirect()->back()->with('error', 'Cannot delete category that has existing expense claims. You can deactivate it instead.');
        }

        $expenseCategory->delete();
        return redirect()->back()->with('success', 'Expense category deleted.');
    }
}
