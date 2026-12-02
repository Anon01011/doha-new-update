<?php

namespace App\Http\Controllers;

use App\Models\TrainingCertificate;
use App\Models\TrainingAssignment;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TrainingCertificateController extends Controller
{
    public function show(TrainingCertificate $certificate)
    {
        $user = auth()->user();
        $canViewBranch = $user->isAdmin() || $user->isHR() || $user->isManager() || $user->hasPermission('manage-trainings') || $user->hasPermission('view-trainings');
        $empId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);

        if (!$canViewBranch) {
            if (!$empId || (int) $certificate->employee_id !== (int) $empId) {
                abort(403, 'Unauthorized access.');
            }
        } elseif (!$user->isAdmin() && !$user->canAccessCompany($certificate->company_id)) {
            if (!$empId || (int) $certificate->employee_id !== (int) $empId) {
                abort(403, 'Unauthorized access.');
            }
        }

        $certificate->load(['employee', 'training', 'company', 'issuer']);

        return view('certificates.training', compact('certificate'));
    }

    public function generate(Request $request, TrainingAssignment $assignment)
    {
        $user = auth()->user();
        $canManage = $user->isAdmin() || $user->isHR() || $user->isManager() || $user->hasPermission('manage-trainings');
        $empId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);

        // Allow if admin/manager for the branch OR if employee generating their own certificate once completed
        if (!$canManage) {
            if (!$empId || (int) $assignment->employee_id !== (int) $empId) {
                abort(403, 'Unauthorized access.');
            }
        } elseif (!$user->isAdmin() && !$user->canAccessCompany($assignment->company_id)) {
            if (!$empId || (int) $assignment->employee_id !== (int) $empId) {
                abort(403, 'Unauthorized access.');
            }
        }

        if ($assignment->status !== 'completed') {
            return back()->with('error', 'Training must be completed to generate certificate.');
        }

        if ($assignment->certificate) {
            return back()->with('info', 'Certificate already exists.');
        }

        $certificate = TrainingCertificate::create([
            'training_assignment_id' => $assignment->id,
            'employee_id' => $assignment->employee_id,
            'training_id' => $assignment->training_id,
            'company_id' => $assignment->company_id,
            'issue_date' => now(),
            'expiry_date' => now()->addYear(), // Default 1 year expiry
            'issued_by' => auth()->id(),
        ]);

        $assignment->update(['certificate_issued' => true]);

        return back()->with('success', 'Certificate generated successfully!');
    }

    public function verify($code)
    {
        $certificate = TrainingCertificate::where('verification_code', $code)->with(['employee', 'training', 'company'])->firstOrFail();

        return view('certificates.verify', compact('certificate'));
    }
}
