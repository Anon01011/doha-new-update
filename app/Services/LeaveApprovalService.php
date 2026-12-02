<?php

namespace App\Services;

use App\Models\LeaveRequest;
use App\Models\Setting;
use App\Models\User;

class LeaveApprovalService
{
    /**
     * Load normalized multi-level leave approval configuration for a branch (or global fallback).
     */
    public function getPolicy(?int $companyId): array
    {
        $workflow = Setting::get('leave_approval_workflow', 'multi', $companyId);
        $l1Roles = Setting::get('leave_l1_approver_roles', ['manager'], $companyId);
        $l2Roles = Setting::get('leave_l2_approver_roles', ['hr', 'admin'], $companyId);

        if (is_string($l1Roles)) {
            $decoded = json_decode($l1Roles, true);
            $l1Roles = is_array($decoded) ? $decoded : ['manager'];
        }
        if (is_string($l2Roles)) {
            $decoded = json_decode($l2Roles, true);
            $l2Roles = is_array($decoded) ? $decoded : ['hr', 'admin'];
        }

        return [
            'leave_approval_workflow'         => in_array($workflow, ['single', 'multi'], true) ? $workflow : 'multi',
            'leave_l1_approver_roles'         => !empty($l1Roles) && is_array($l1Roles) ? array_values($l1Roles) : ['manager'],
            'leave_l2_approver_roles'         => !empty($l2Roles) && is_array($l2Roles) ? array_values($l2Roles) : ['hr', 'admin'],
            'leave_require_manager_before_hr' => filter_var(Setting::get('leave_require_manager_before_hr', true, $companyId), FILTER_VALIDATE_BOOLEAN),
            'leave_allow_admin_override'      => filter_var(Setting::get('leave_allow_admin_override', true, $companyId), FILTER_VALIDATE_BOOLEAN),
            'leave_no_manager_fallback'       => Setting::get('leave_no_manager_fallback', 'hr', $companyId),
        ];
    }

    /**
     * Check whether the user holds at least one matching role slug (primary column or pivot roles).
     */
    public function userMatchesAnyRole(User $user, array $roleSlugs): bool
    {
        foreach ($roleSlugs as $slug) {
            if ($user->hasRole((string) $slug)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Evaluate what actions (Level 1 Manager, Level 2 Branch HR, Reject) the user may perform
     * on the given leave request under current branch policy and role/permission assignments.
     */
    public function evaluateActor(User $user, LeaveRequest $leaveRequest): array
    {
        $companyId = $leaveRequest->company_id ?: $leaveRequest->employee?->company_id;
        $policy = $this->getPolicy($companyId ? (int) $companyId : null);
        $workflow = $policy['leave_approval_workflow'];

        $isSelf = $user->employee_id && (int) $user->employee_id === (int) $leaveRequest->employee_id;
        $hasBranchAccess = $user->isAdmin() || $user->canAccessCompany($companyId);
        $isDirectManager = ($user->employee_id && $leaveRequest->manager_id && (int) $user->employee_id === (int) $leaveRequest->manager_id)
            || ($leaveRequest->employee_id && $user->isReportingManagerFor($leaveRequest->employee_id));

        $hasL1Permission = $user->isAdmin()
            || $user->hasPermission('approve-leave-manager')
            || $user->hasPermission('approve-leave-requests')
            || $user->hasPermission('manage-leaves');

        $hasL2Permission = $user->isAdmin()
            || $user->hasPermission('approve-leave-hr')
            || $user->hasPermission('approve-leave-requests')
            || $user->hasPermission('manage-leaves');

        $hasRejectPermission = $user->isAdmin()
            || $user->isHR()
            || $user->hasPermission('reject-leave-requests')
            || $user->hasPermission('approve-leave-manager')
            || $user->hasPermission('approve-leave-hr')
            || $user->hasPermission('approve-leave-requests')
            || $user->hasPermission('manage-leaves');

        $matchesL1Role = $this->userMatchesAnyRole($user, $policy['leave_l1_approver_roles'])
            || ($user->isManager() && in_array('manager', $policy['leave_l1_approver_roles'], true));
        $matchesL2Role = $user->isAdmin() || $user->isHR() || $this->userMatchesAnyRole($user, $policy['leave_l2_approver_roles']);

        $isPending = $leaveRequest->status === 'pending';
        $l1Pending = $leaveRequest->manager_approval_status === 'pending';
        $l2Pending = ($leaveRequest->hr_approval_status ?? 'pending') === 'pending';

        // Level 1 eligibility: direct reporting manager OR same-branch user with allowed L1 role + L1 permission
        $eligibleAsL1 = !$isSelf && $hasL1Permission && (
            $isDirectManager || ($hasBranchAccess && $matchesL1Role)
        );
        $canApproveL1 = $isPending && $workflow === 'multi' && $l1Pending && $eligibleAsL1
            && !($user->isAdmin() && $policy['leave_allow_admin_override']);

        // Level 2 / Final eligibility: Admin OR same-branch user with L2 role + L2 permission
        $eligibleAsL2 = $hasBranchAccess && $hasL2Permission && $matchesL2Role && (!$isSelf || $user->isAdmin());

        $blockedReason = null;
        $l1Cleared = !$l1Pending || in_array($leaveRequest->manager_approval_status, ['approved', 'not_required'], true);
        $canOverrideL1 = $workflow === 'single'
            || $l1Cleared
            || !$policy['leave_require_manager_before_hr']
            || ($user->isAdmin() && $policy['leave_allow_admin_override']);

        if ($isPending && $l2Pending && $eligibleAsL2 && !$canOverrideL1 && !$canApproveL1) {
            $blockedReason = 'Level 1 (Manager) approval is required before Branch HR can give final approval.';
        }

        $canApproveL2 = $isPending && $l2Pending && $eligibleAsL2 && $canOverrideL1;

        // If user holds both (e.g., manager who also has HR permission), L1 runs while L1 is pending
        // unless they are Admin overriding in single/override mode when no manager approval happened yet.
        $canReject = $isPending && !$isSelf && $hasRejectPermission && (
            $isDirectManager || ($hasBranchAccess && ($matchesL1Role || $matchesL2Role))
        );

        return [
            'workflow'         => $workflow,
            'policy'           => $policy,
            'is_self'          => (bool) $isSelf,
            'has_branch_access'=> $hasBranchAccess,
            'is_direct_manager'=> $isDirectManager,
            'can_approve_l1'   => $canApproveL1,
            'can_approve_l2'   => $canApproveL2,
            'can_approve'      => $canApproveL1 || $canApproveL2,
            'can_reject'       => $canReject,
            'blocked_reason'   => $blockedReason,
        ];
    }
}
