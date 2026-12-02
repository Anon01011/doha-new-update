<?php

namespace App\Http\Controllers;

use App\Models\LeaveType;
use App\Models\Setting;
use Illuminate\Http\Request;
use Inertia\Inertia;

class LeaveTypeController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        if (!$user->can('manage-leave-types') && !$user->hasPermission('manage-leave-types')) {
            abort(403, 'Unauthorized. You do not have permission to view leave types.');
        }

        $query = LeaveType::with('company')->latest();

        // Multi-tenancy scoping
        $companyId = $user->company_id;
        if (!$companyId && $user->employee_id && $user->employee) {
            $companyId = $user->employee->company_id;
        }

        if (!$user->isAdmin() && $companyId) {
            $query->where('company_id', $companyId);
        }

        $leaveTypes = $query->paginate(10);
        return Inertia::render('LeaveType/Index', [
            'leaveTypes' => $leaveTypes,
        ]);
    }

    public function create()
    {
        // Check for permission instead of role
        $user = auth()->user();
        if (!$user->can('manage-leave-types') && !$user->hasPermission('manage-leave-types')) {
            abort(403, 'Unauthorized. You do not have permission to create leave types.');
        }

        $companyId = $user->company_id ?: ($user->employee_id && $user->employee ? $user->employee->company_id : null);
        $enableAttachment = (bool) Setting::get('enable_leave_attachment', false, $companyId);
        $defaultNoticeDays = (int) Setting::get('minimum_notice_period', 0, $companyId);

        return Inertia::render('LeaveType/Create', [
            'enableAttachment' => $enableAttachment,
            'defaultNoticeDays' => $defaultNoticeDays,
        ]);
    }

    public function store(Request $request)
    {
        // Check for permission instead of role
        $user = auth()->user();
        if (!$user->can('manage-leave-types') && !$user->hasPermission('manage-leave-types')) {
            abort(403, 'Unauthorized. You do not have permission to create leave types.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:255|unique:leave_types,code',
            'company_id' => 'nullable|exists:companies,id',
            'max_days_per_year' => 'required|integer|min:0',
            'min_notice_days' => 'nullable|integer|min:0|max:365',
            'carry_forward_allowed' => 'boolean',
            'carry_forward_max_days' => 'nullable|integer|min:0',
            'requires_approval' => 'boolean',
            'requires_attachment' => 'boolean',
            'is_paid' => 'boolean',
            'description' => 'nullable|string|max:1000',
            'is_active' => 'boolean',
        ]);

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isEmpty()) {
                abort(403, 'Unauthorized. No assigned branch.');
            }
            $requestedCompanyId = isset($validated['company_id']) ? (int) $validated['company_id'] : null;
            if (!$requestedCompanyId || !$assignedIds->contains($requestedCompanyId)) {
                $validated['company_id'] = $assignedIds->first();
            }
        }

        LeaveType::create($validated);
        return redirect()->route('leave-types.index')->with('success', 'Leave type created successfully!');
    }

    public function show(LeaveType $leaveType)
    {
        $user = auth()->user();
        if (!$user->can('manage-leave-types') && !$user->hasPermission('manage-leave-types')) {
            abort(403, 'Unauthorized. You do not have permission to view leave types.');
        }

        // Multi-tenancy check: non-admins may only view their assigned branches (or global defaults)
        if (!$user->isAdmin() && $leaveType->company_id && !$user->canAccessCompany($leaveType->company_id)) {
            abort(403, 'Unauthorized access to leave type of another branch.');
        }

        $companyId = $user->getAssignedCompanyIds()->first();
        $enableAttachment = (bool) Setting::get('enable_leave_attachment', false, $companyId);

        return Inertia::render('LeaveType/Show', [
            'leaveType'        => $leaveType,
            'enableAttachment' => $enableAttachment,
        ]);
    }

    public function edit(LeaveType $leaveType)
    {
        $user = auth()->user();
        if (!$user->can('manage-leave-types') && !$user->hasPermission('manage-leave-types')) {
            abort(403, 'Unauthorized. You do not have permission to edit leave types.');
        }

        // Non-admins can only edit leave types belonging strictly to their assigned branch
        if (!$user->isAdmin() && !$user->canAccessCompany($leaveType->company_id)) {
            abort(403, 'Unauthorized access to leave type of another branch.');
        }

        $companyId = $user->getAssignedCompanyIds()->first();
        $enableAttachment = (bool) Setting::get('enable_leave_attachment', false, $companyId);
        $defaultNoticeDays = (int) Setting::get('minimum_notice_period', 0, $companyId);

        return Inertia::render('LeaveType/Edit', [
            'leaveType' => $leaveType,
            'enableAttachment' => $enableAttachment,
            'defaultNoticeDays' => $defaultNoticeDays,
        ]);
    }

    public function update(Request $request, LeaveType $leaveType)
    {
        $user = auth()->user();
        if (!$user->can('manage-leave-types') && !$user->hasPermission('manage-leave-types')) {
            abort(403, 'Unauthorized. You do not have permission to update leave types.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($leaveType->company_id)) {
            abort(403, 'Unauthorized access to leave type of another branch.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:255|unique:leave_types,code,' . $leaveType->id,
            'company_id' => 'nullable|exists:companies,id',
            'max_days_per_year' => 'required|integer|min:0',
            'min_notice_days' => 'nullable|integer|min:0|max:365',
            'carry_forward_allowed' => 'boolean',
            'carry_forward_max_days' => 'nullable|integer|min:0',
            'requires_approval' => 'boolean',
            'requires_attachment' => 'boolean',
            'is_paid' => 'boolean',
            'description' => 'nullable|string|max:1000',
            'is_active' => 'boolean',
        ]);

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            $requestedCompanyId = isset($validated['company_id']) ? (int) $validated['company_id'] : null;
            if (!$requestedCompanyId || !$assignedIds->contains($requestedCompanyId)) {
                $validated['company_id'] = $leaveType->company_id;
            }
        }

        $leaveType->update($validated);
        return redirect()->route('leave-types.show', $leaveType)->with('success', 'Leave type updated successfully!');
    }

    public function destroy(LeaveType $leaveType)
    {
        // Check for permission instead of role
        $user = auth()->user();
        if (!$user->can('manage-leave-types') && !$user->hasPermission('manage-leave-types')) {
            abort(403, 'Unauthorized. You do not have permission to delete leave types.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($leaveType->company_id)) {
            abort(403, 'Unauthorized access to leave type of another branch.');
        }

        $leaveType->delete();
        return redirect()->route('leave-types.index')->with('success', 'Leave type deleted successfully!');
    }
}
