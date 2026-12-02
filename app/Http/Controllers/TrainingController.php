<?php

namespace App\Http\Controllers;

use App\Models\Training;
use App\Models\Employee;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Auth;

class TrainingController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $status = $request->query('status');
        $search = $request->query('search');
        $query = Training::with('creator', 'assignments.employee');

        // BelongsToCompany handles branch isolation.

        if (!$user->isAdmin() && !$user->hasPermission('view-trainings')) {
             // Employees see only their assigned trainings
             $query->whereHas('assignments', function($q) use ($user) {
                 $q->where('employee_id', $user->employee_id);
             });
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%")
                    ->orWhere('trainer_name', 'like', "%{$search}%");
            });
        }

        if ($status) {
            $query->where('status', $status);
        }

        $trainings = $query->latest()->paginate(10)->withQueryString();

        // Get companies for admin filter
        $companies = [];
        if ($user->role === 'admin') {
            $companies = \App\Models\Company::select('id', 'name')->get();
        }

        return Inertia::render('Training/Index', [
            'trainings' => $trainings,
            'status' => $status,
            'search' => $search,
            'userRole' => $user->role,
            'companies' => $companies,
            'filters' => $request->only(['search', 'status', 'company_id']),
        ]);
    }

    public function create()
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-trainings')) {
            abort(403, 'Unauthorized access.');
        }

        $companies = $user->isAdmin() ? \App\Models\Company::select('id', 'name')->get() : [];
        $categories = \App\Models\TrainingCategory::active()->get();

        // Load employees for trainer dropdown, scoped to user's company
        $employeeQuery = Employee::select('id', 'name', 'designation', 'company_id')
            ->where(function ($q) {
                $q->where('exit_status', '!=', 'exited')->orWhereNull('exit_status');
            })
            ->orderBy('name');
        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            if ($assignedCompanyIds->isNotEmpty()) {
                $employeeQuery->whereIn('company_id', $assignedCompanyIds);
            } else {
                $employeeQuery->whereRaw('1 = 0');
            }
        }
        $employees = $employeeQuery->get();

        return Inertia::render('Training/Create', [
            'companies'  => $companies,
            'categories' => $categories,
            'employees'  => $employees,
        ]);
    }

    public function store(Request $request)
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-trainings')) {
            abort(403, 'Unauthorized access.');
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'category' => 'required|string|max:255',
            'duration_hours' => 'required|numeric|gt:0',
            'trainer_name' => 'required|string|max:255',
            'location' => 'nullable|string|max:255',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'max_participants' => 'nullable|integer|min:1',
            'company_id' => 'required|exists:companies,id',
        ]);

        if (!$user->isAdmin() && !$user->canAccessCompany($validated['company_id'])) {
            abort(403, 'Unauthorized. Cannot create training for another branch.');
        }

        $validated['status'] = 'scheduled';
        $validated['created_by'] = Auth::id();

        Training::create($validated);
        return redirect()->route('trainings.index')->with('success', 'Training created successfully!');
    }

    public function show(Training $training)
    {
        $user = Auth::user();
        $canManage = $user->isAdmin() || $user->isHR() || $user->hasPermission('manage-trainings');

        if (!$canManage && !$user->hasPermission('view-trainings')) {
            $empId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);
            $isAssigned = $empId && $training->assignments()->where('employee_id', $empId)->exists();
            if (!$isAssigned) {
                abort(403, 'Unauthorized access.');
            }
        }

        // Load relationships including Quiz
        $training->load(['creator', 'assignments.employee', 'sessions.attendance', 'materials', 'certificates', 'evaluations', 'quiz.questions']);

        // Hide answer key from trainees / non-management viewers
        if (!$canManage && $training->quiz && $training->quiz->questions) {
            $training->quiz->questions->each->makeHidden(['correct_answer']);
        }

        // Calculate progress for current user if employee
        $userProgress = null;
        $quizAttempt = null;

        if ($user->employee_id) {
            $assignment = $training->assignments()->where('employee_id', $user->employee_id)->first();
            $userProgress = $assignment ? [
                'id' => $assignment->id,
                'progress_percentage' => $assignment->progress_percentage,
                'status' => $assignment->status,
                'certificate_issued' => $assignment->certificate_issued,
                'certificate_id' => $assignment->certificate?->id,
            ] : null;

            // Load user's attempt for the quiz if exists
            if ($training->quiz) {
                $quizAttempt = $training->quiz->attempts()
                    ->where('employee_id', $user->employee_id)
                    ->latest()
                    ->first();
            }
        }

        $companyId = $training->company_id;
        $settings = [
            'passing_score_percentage' => \App\Models\Setting::get('passing_score_percentage', 70, $companyId),
            'certificate_auto_generation' => \App\Models\Setting::get('certificate_auto_generation', false, $companyId),
        ];

        return Inertia::render('Training/Show', [
            'training' => $training,
            'userRole' => $user->role,
            'userProgress' => $userProgress,
            'quizAttempt' => $quizAttempt,
            'settings' => $settings,
        ]);
    }

    public function edit(Training $training)
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-trainings')) {
            abort(403, 'Unauthorized access.');
        }

        $companies = $user->isAdmin() ? \App\Models\Company::select('id', 'name')->get() : [];
        $categories = \App\Models\TrainingCategory::active()->get();

        // Load employees from the training's company for the trainer dropdown
        $employeeQuery = Employee::select('id', 'name', 'designation', 'company_id')
            ->orderBy('name');
        if ($training->company_id) {
            $employeeQuery->where('company_id', $training->company_id);
        } elseif (!$user->isAdmin() && $user->employee_id) {
            $companyId = $user->employee->company_id ?? null;
            if ($companyId) {
                $employeeQuery->where('company_id', $companyId);
            }
        }
        // Exclude exited employees but keep the current trainer if already set
        $employees = $employeeQuery
            ->where(function ($q) use ($training) {
                $q->where(function ($q2) {
                    $q2->where('exit_status', '!=', 'exited')->orWhereNull('exit_status');
                })->orWhere('name', $training->trainer_name);
            })
            ->get();

        return Inertia::render('Training/Edit', [
            'training'   => $training,
            'companies'  => $companies,
            'categories' => $categories,
            'employees'  => $employees,
        ]);
    }

    public function update(Request $request, Training $training)
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-trainings')) {
            abort(403, 'Unauthorized access.');
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'category' => 'required|string|max:255',
            'duration_hours' => 'required|numeric|gt:0',
            'trainer_name' => 'required|string|max:255',
            'location' => 'nullable|string|max:255',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'max_participants' => 'nullable|integer|min:1',
            'status' => 'required|in:scheduled,ongoing,completed,cancelled',
        ]);

        $training->update($validated);
        return redirect()->route('trainings.show', $training)->with('success', 'Training updated successfully!');
    }

    public function destroy(Training $training)
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-trainings')) {
            abort(403, 'Unauthorized access.');
        }
        $training->delete();
        return redirect()->route('trainings.index')->with('success', 'Training deleted successfully!');
    }
}
