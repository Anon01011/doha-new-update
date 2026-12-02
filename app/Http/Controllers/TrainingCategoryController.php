<?php

namespace App\Http\Controllers;

use App\Models\TrainingCategory;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TrainingCategoryController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();

        // If it's an API request (expects JSON), return JSON for dropdowns
        if ($request->wantsJson()) {
            $categories = TrainingCategory::active()->get();
            return response()->json($categories);
        }

        // Otherwise return the management view (Admin/HR/Manager only)
        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && !$user->hasPermission('manage-trainings')) {
            abort(403, 'Unauthorized access.');
        }

        $query = TrainingCategory::query();

        // Filter by company for multi-tenancy
        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $query->whereIn('company_id', $assignedIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($user->isAdmin() && $request->has('company_id')) {
            $query->where('company_id', $request->input('company_id'));
        }

        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where('name', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%");
        }

        $categories = $query->orderBy('name')->paginate(10);

        return Inertia::render('Training/Categories/Index', [
            'categories' => $categories,
            'filters' => $request->only(['search', 'company_id']),
        ]);
    }

    public function store(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && !$user->hasPermission('manage-trainings')) {
            abort(403, 'Unauthorized access.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'color_code' => 'nullable|string|max:7',
        ]);

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isEmpty()) {
                abort(403, 'Unauthorized. No branch assigned.');
            }
            $requestedCompanyId = $request->input('company_id');
            if ($requestedCompanyId && !$assignedIds->contains((int) $requestedCompanyId)) {
                abort(403, 'Unauthorized access to another branch.');
            }
            $validated['company_id'] = $requestedCompanyId ? (int) $requestedCompanyId : $assignedIds->first();
        } else {
            $validated['company_id'] = $request->input('company_id') ?? (\App\Models\Company::value('id') ?? 1);
        }
        $validated['is_active'] = true;

        $category = TrainingCategory::create($validated);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'category' => $category,
                'message' => 'Category created successfully!'
            ]);
        }

        return redirect()->back()->with('success', 'Category created successfully!');
    }

    public function update(Request $request, TrainingCategory $trainingCategory)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && !$user->hasPermission('manage-trainings')) {
            abort(403, 'Unauthorized access.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'color_code' => 'nullable|string|max:7',
            'is_active' => 'boolean',
        ]);

        if (!$user->isAdmin() && !$user->canAccessCompany($trainingCategory->company_id)) {
            abort(403, 'Unauthorized access.');
        }
        $trainingCategory->update($validated);

        return redirect()->back()->with('success', 'Category updated successfully!');
    }

    public function destroy(TrainingCategory $trainingCategory)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && !$user->hasPermission('manage-trainings')) {
            abort(403, 'Unauthorized access.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($trainingCategory->company_id)) {
            abort(403, 'Unauthorized access.');
        }
        $trainingCategory->delete();

        return redirect()->back()->with('success', 'Category deleted successfully!');
    }
}
