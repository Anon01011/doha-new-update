<?php

namespace App\Http\Controllers;

use App\Models\TrainingMaterial;
use App\Models\Training;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Response;

class TrainingMaterialController extends Controller
{
    public function store(Request $request, Training $training)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-trainings')) {
            abort(403, 'Unauthorized access.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($training->company_id)) {
            abort(403, 'Unauthorized access.');
        }

        $request->validate([
            'title' => 'required|string|max:255',
            // SECURITY FIX #12: Restrict upload extensions to document, media and archive types
            'file'  => 'required|file|max:10240|mimes:pdf,doc,docx,ppt,pptx,xls,xlsx,txt,jpg,jpeg,png,mp4,zip',
            'is_mandatory' => 'boolean',
        ]);

        $file = $request->file('file');
        $path = $file->store('training-materials', 'public');

        TrainingMaterial::create([
            'training_id' => $training->id,
            'company_id' => $training->company_id,
            'title' => $request->title,
            'description' => $request->description,
            'file_path' => $path,
            'file_type' => $file->getClientOriginalExtension(),
            'file_size' => $file->getSize(),
            'is_mandatory' => $request->is_mandatory ?? false,
            'uploaded_by' => auth()->id(),
        ]);

        return redirect()->back()->with('success', 'Material uploaded successfully!');
    }

    public function download(TrainingMaterial $material)
    {
        // Check access
        $user = auth()->user();
        $canManage = $user->isAdmin() || $user->isHR() || $user->hasPermission('manage-trainings') || $user->hasPermission('view-trainings');
        $empId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);
        $isAssigned = $empId && \App\Models\TrainingAssignment::where('training_id', $material->training_id)
            ->where('employee_id', $empId)
            ->exists();

        if (!$canManage && !$isAssigned) {
            abort(403, 'Unauthorized access.');
        }

        if (!$user->isAdmin() && !$isAssigned && !$user->canAccessCompany($material->company_id)) {
            abort(403, 'Unauthorized access.');
        }

        if ($empId && $isAssigned) {
            // Record view/download for progress tracking
            $this->recordMaterialView($material, $empId);
        }

        if (!Storage::disk('public')->exists($material->file_path)) {
            abort(404, 'File not found.');
        }

        $safeBase = str_replace(['/', '\\', "\0"], '_', $material->title ?: 'material');
        $safeExt = preg_replace('/[^a-zA-Z0-9]/', '', (string) $material->file_type) ?: 'bin';
        return Storage::disk('public')->download($material->file_path, $safeBase . '.' . $safeExt);
    }

    public function destroy(TrainingMaterial $material)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('manage-trainings')) {
            abort(403, 'Unauthorized access.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($material->company_id)) {
            abort(403, 'Unauthorized access.');
        }

        if (Storage::disk('public')->exists($material->file_path)) {
            Storage::disk('public')->delete($material->file_path);
        }

        $material->delete();

        return redirect()->back()->with('success', 'Material deleted successfully!');
    }

    private function recordMaterialView($material, $employeeId)
    {
        $assignment = \App\Models\TrainingAssignment::where('training_id', $material->training_id)
            ->where('employee_id', $employeeId)
            ->first();

        if ($assignment) {
            $viewed = $assignment->materials_viewed ?? [];
            if (!in_array($material->id, $viewed)) {
                $viewed[] = $material->id;
                $assignment->materials_viewed = $viewed; // Set attribute directly
                $assignment->save(); // Save to persist materials_viewed before recalculating

                $assignment->recalculateProgress();
            }
        }
    }
}
