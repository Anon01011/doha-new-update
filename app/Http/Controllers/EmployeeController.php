<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use Illuminate\Http\Request;
use Inertia\Inertia;
use App\Models\Company;
use App\Models\Department;
use App\Http\Requests\EmployeeRequest;
use Illuminate\Support\Str;
use App\Models\DocumentType;
use App\Models\EmployeeDocument;
use App\Models\Role;
use App\Models\User;
use App\Services\RoleAssignmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Reader\Xls as XlsReader;
use PhpOffice\PhpSpreadsheet\Reader\Csv as CsvReader;
use PhpOffice\PhpSpreadsheet\Reader\IReader;

class EmployeeController extends Controller
{
    /**
     * The maximum number of data rows accepted from a single import file.
     *
     * This is a resource-exhaustion guard, not a business limit: a workbook
     * that expands to more rows than this is a spreadsheet bomb and is
     * rejected before any row is persisted.
     */
    public const MAX_IMPORT_ROWS = 5000;

    /**
     * Build an explicit spreadsheet reader for an uploaded import file.
     *
     * SECURITY (CRIT-03): the reader is chosen from the file EXTENSION through
     * a fixed allowlist. IOFactory::load() is deliberately NOT used, because
     * it probes every registered reader - including the Xml, Html and Gnumeric
     * readers, which resolve their input as a URL and therefore expose the
     * server to SSRF and local file disclosure (CVE-2026-34084).
     *
     * The extension is taken from the ORIGINAL client filename only to pick a
     * reader; the file content is then parsed by that specific reader, so a
     * renamed `.xml` file can never reach the Xml reader.
     *
     * @return \PhpOffice\PhpSpreadsheet\Reader\IReader|null
     */
    private function makeSpreadsheetReader(\Illuminate\Http\UploadedFile $file): ?IReader
    {
        $extension = strtolower($file->getClientOriginalExtension());

        switch ($extension) {
            case 'xlsx':
                return new XlsxReader();

            case 'xls':
                return new XlsReader();

            case 'csv':
            case 'txt':
                $reader = new CsvReader();
                $reader->setInputEncoding('UTF-8');
                $reader->setOutputEncoding('UTF-8');

                return $reader;

            default:
                return null;
        }
    }
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('view-employees') && !$user->hasPermission('manage-bulk-weekly-off')) {
            abort(403, 'Unauthorized. You do not have permission to view employees.');
        }

        $status = $request->query('status');
        $search = $request->query('search');
        $filter = $request->query('filter');
        $query = Employee::query();

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('employee_code', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%")
                    ->orWhere('designation', 'like', "%{$search}%");
            });
        }

        // Calculate stats before applying status filter
        $statsQuery = clone $query;
        $deptCountQuery = Department::query();
        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            if ($assignedCompanyIds->isNotEmpty()) {
                $deptCountQuery->where(function ($dq) use ($assignedCompanyIds) {
                    $dq->whereIn('departments.company_id', $assignedCompanyIds)
                       ->orWhereHas('companies', function ($q) use ($assignedCompanyIds) {
                           $q->whereIn('companies.id', $assignedCompanyIds);
                       });
                });
            }
        }
        $now = now();
        $threeMonthsAgo = $now->copy()->subMonths(3)->startOfDay()->toDateString();
        $today = $now->copy()->endOfDay()->toDateString();

        $stats = [
            'total'      => $statsQuery->count(),
            'active'     => (clone $statsQuery)->active()->count(),
            'pending_onboarding' => (clone $statsQuery)->pendingOnboarding()->count(),
            'departments'=> $deptCountQuery->count(),
            'new_hires'  => (clone $statsQuery)->whereNotNull('joined_date')
                ->where('joined_date', '>=', $threeMonthsAgo)
                ->where('joined_date', '<=', $today)
                ->count(),
            'this_month' => (clone $statsQuery)->whereNotNull('joined_date')
                ->where('joined_date', '>=', $threeMonthsAgo)
                ->where('joined_date', '<=', $today)
                ->count(),
            // Category counts
            'cat_permanent' => (clone $statsQuery)->where('employee_category', 'Permanent')->count(),
            'cat_contract'  => (clone $statsQuery)->where('employee_category', 'Contract')->count(),
            'cat_probation' => (clone $statsQuery)->where('employee_category', 'Probation')->count(),
            'cat_intern'    => (clone $statsQuery)->where('employee_category', 'Intern')->count(),
            // Probation: on probation = active + category Probation + no confirmation_date
            'on_probation'  => (clone $statsQuery)->active()
                ->where('employee_category', 'Probation')
                ->whereNull('confirmation_date')
                ->count(),
            // Probation ending soon (within 15 days)
            'probation_ending_soon' => (clone $statsQuery)->active()
                ->where('employee_category', 'Probation')
                ->whereNull('confirmation_date')
                ->whereNotNull('probation_end_date')
                ->whereBetween('probation_end_date', [$now->toDateString(), $now->copy()->addDays(15)->toDateString()])
                ->count(),
            // Contract expiring within 30 days
            'contract_expiring_soon' => (clone $statsQuery)->active()
                ->where('employee_category', 'Contract')
                ->whereNotNull('contract_expiry_date')
                ->whereBetween('contract_expiry_date', [$now->toDateString(), $now->copy()->addDays(30)->toDateString()])
                ->count(),
            // Internship active
            'on_internship' => (clone $statsQuery)->active()->where('employee_category', 'Intern')->count(),
        ];

        if ($filter === 'new_hires' || $status === 'new_hires') {
            $query->whereNotNull('joined_date')
                ->where('joined_date', '>=', $threeMonthsAgo)
                ->where('joined_date', '<=', $today);

            if ($status === 'active') {
                $query->active();
            } elseif ($status === 'inactive') {
                $query->inactive();
            } elseif ($status === 'waiting') {
                $query->pendingOnboarding();
            }
        } elseif ($status === 'active') {
            $query->active();
        } elseif ($status === 'inactive') {
            $query->inactive();
        } elseif ($status === 'waiting') {
            $query->pendingOnboarding();
        }

        if ($request->has('department_id') && $request->department_id) {
            $query->where('department_id', $request->department_id);
        }

        // Category filter
        $categoryFilter = $request->query('category');
        if ($categoryFilter && in_array($categoryFilter, ['Permanent', 'Contract', 'Probation', 'Intern'])) {
            $query->where('employee_category', $categoryFilter);
        }

        // Company/branch filter
        if ($request->has('company_id') && $request->company_id) {
            $query->where('company_id', $request->company_id);
        }

        $employeesQuery = $query->with(['department', 'company', 'user.roles', 'weeklyOffs']);
        if ($filter === 'new_hires' || $status === 'new_hires') {
            $employees = $employeesQuery->orderBy('joined_date', 'desc')
                ->paginate(50)
                ->withQueryString();
        } else {
            $employees = $employeesQuery->latest()
                ->paginate(50)
                ->withQueryString();
        }

        $companies = Company::orderBy('name')->get(['id', 'name']);
        // Branch-scope departments for non-admin users
        $departmentsQuery = Department::with('companies:id')->orderBy('name');
        if (!$user->isAdmin() && $user->employee_id && $user->employee) {
            $companyId = $user->employee->company_id;
            $departmentsQuery->whereHas('companies', function ($q) use ($companyId) {
                $q->where('companies.id', $companyId);
            });
        }
        $departments = $departmentsQuery->get(['departments.id', 'name', 'departments.company_id']);

        return Inertia::render('Employee/Index', [
            'employees'   => $employees,
            'status'      => $status,
            'filter'      => $filter,
            'search'      => $search,
            'category'    => $categoryFilter ?? null,
            'stats'       => $stats,
            'companies'   => $companies,
            'departments' => $departments,
            'probation_duration_months' => \App\Models\Employee::defaultProbationMonths(),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('create-employees')) {
            abort(403, 'Unauthorized. You do not have permission to create employees.');
        }

        $assignedCompanyIds = $user->getAssignedCompanyIds();
        $companiesQuery = Company::orderBy('name');
        if (!$user->isAdmin() && $assignedCompanyIds->isNotEmpty()) {
            $companiesQuery->whereIn('id', $assignedCompanyIds);
        }
        $companies = $companiesQuery->get(['id', 'name', 'weekly_off_days']);

        // Branch-scope departments
        $departmentsQuery = Department::orderBy('name');
        if (!$user->isAdmin()) {
            if ($assignedCompanyIds->isNotEmpty()) {
                $departmentsQuery->where(function ($q) use ($assignedCompanyIds) {
                    $q->whereIn('departments.company_id', $assignedCompanyIds)
                      ->orWhereHas('companies', function ($sub) use ($assignedCompanyIds) {
                          $sub->whereIn('companies.id', $assignedCompanyIds);
                      });
                });
            }
            $assignedDepartmentIds = $user->getAssignedDepartmentIds();
            if ($assignedDepartmentIds->isNotEmpty()) {
                $departmentsQuery->whereIn('departments.id', $assignedDepartmentIds);
            }
        }
        $departments = $departmentsQuery->distinct()->get(['departments.id', 'name']);
        $salaryComponents = \App\Models\SalaryComponent::where('is_active', true)->get();
        $availableRoles = Role::where('is_active', true)->get(['id', 'name', 'slug']);
        $defaultRole = Role::where('slug', 'employee')->where('is_active', true)->first()
            ?? Role::where('is_active', true)->first();
        $defaultRoleSlug = $defaultRole ? $defaultRole->slug : 'employee';

        // Salary tab is visible if user has any salary-related permission.
        // Strict opt-in: isAdmin/isHR alone are NOT enough; a salary permission must be explicitly granted.
        $canSeeSalary = $user->hasPermission('view-employee-salary', false)
            || $user->hasPermission('edit-employee-salary', false)
            || $user->hasPermission('approve-salary-modifications', false);
        $canEditSalary = $canSeeSalary && ($user->isAdmin() || $user->hasPermission('edit-employee-salary', false));

        return Inertia::render('Employee/Create', [
            'companies' => $companies,
            'departments' => $departments,
            'salaryComponents' => $salaryComponents,
            'availableRoles' => $availableRoles,
            'defaultRole' => $defaultRoleSlug,
            'leadershipEmployees' => $this->getLeadershipEmployees(),
            'managerEmployees' => $this->getManagerAndHrEmployees(),
            'constants' => $this->getConstants(),
            'can_see_salary' => $canSeeSalary,
            'can_edit_salary' => $canEditSalary,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(EmployeeRequest $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('create-employees')) {
            abort(403, 'Unauthorized. You do not have permission to create employees.');
        }

        $validated = $request->validated();

        // Resolve and authorize the requested role BEFORE any write happens, so a
        // rejected request never leaves a partially-created employee behind.
        $roleSlug = RoleAssignmentService::resolveRequestedRole($request, $user);

        // Multi-tenancy check: Restrict company_id for non-admins
        if (!$user->isAdmin()) {
            $assignedCompanies = $user->getAssignedCompanyIds();
            if ($assignedCompanies->isNotEmpty()) {
                if (empty($validated['company_id']) || !$assignedCompanies->contains((int)$validated['company_id'])) {
                    $validated['company_id'] = $assignedCompanies->first();
                }
            } elseif ($user->company_id) {
                $validated['company_id'] = $user->company_id;
            }
        }

        // Convert empty string unique fields to null
        foreach (['mobile', 'email', 'qid_number', 'passport_number', 'health_card_number'] as $field) {
            if (array_key_exists($field, $validated) && ($validated[$field] === '' || $validated[$field] === null)) {
                $validated[$field] = null;
            }
        }

        // Permission check: only users with edit-employee-salary or admin can set salary on creation
        if (!$user->isAdmin() && !$user->hasPermission('edit-employee-salary')) {
            unset(
                $validated['basic_salary'],
                $validated['payment_type'],
                $validated['bank_name'],
                $validated['bank_account_number'],
                $validated['iban'],
                $validated['upi_id'],
                $validated['salary_structures']
            );
        }

        // Auto-generate employee code if not provided
        if (empty($validated['employee_code'])) {
            $companyId = $validated['company_id'] ?? null;
            $validated['employee_code'] = Employee::generateCode($companyId);
        } else {
            // A manually entered code is stored in the same normalised form the
            // generator produces, so both paths produce comparable values.
            $validated['employee_code'] = strtoupper(trim($validated['employee_code']));
        }

        // Keep the legacy manager NAME in sync with the manager foreign key so
        // the profile page, exports and reports keep working unchanged.
        $this->syncReportingPerson($validated);

        $newUploadedFiles = [];

        // Handle file upload if present
        if ($request->hasFile('employee_image')) {
            $path = $request->file('employee_image')->store('employee-images', 'public');
            $validated['employee_image'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('agreement_doc')) {
            $path = $request->file('agreement_doc')->store('employee-docs', 'public');
            $validated['agreement_doc'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('resume_doc')) {
            $path = $request->file('resume_doc')->store('employee-docs', 'public');
            $validated['resume_doc'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('other_docs')) {
            $path = $request->file('other_docs')->store('employee-docs', 'public');
            $validated['other_docs'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('passport_file')) {
            $path = $request->file('passport_file')->store('employee-docs', 'public');
            $validated['passport_file_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('qid_file')) {
            $path = $request->file('qid_file')->store('employee-docs', 'public');
            $validated['qid_file_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('food_handler_file')) {
            $path = $request->file('food_handler_file')->store('employee-docs', 'public');
            $validated['food_handler_file_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('aadhar_file')) {
            $path = $request->file('aadhar_file')->store('employee-docs', 'public');
            $validated['aadhar_file_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('health_card_file')) {
            $path = $request->file('health_card_file')->store('employee-docs', 'public');
            $validated['health_card_file_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('pan_file')) {
            $path = $request->file('pan_file')->store('employee-docs', 'public');
            $validated['pan_file_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('education_doc')) {
            $path = $request->file('education_doc')->store('employee-docs', 'public');
            $validated['education_doc_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('relieving_doc')) {
            $path = $request->file('relieving_doc')->store('employee-docs', 'public');
            $validated['relieving_doc_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('bank_doc')) {
            $path = $request->file('bank_doc')->store('employee-docs', 'public');
            $validated['bank_doc_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        DB::beginTransaction();
        try {
            // Auto-update status based on exit status
            if (in_array($validated['exit_status'] ?? '', ['Abscond', 'Terminated', 'Resigned', 'End of Contract'])) {
                $validated['manual_status'] = 'inactive';
            }

            $employee = Employee::create($validated);

            // Sync multiple companies (branches) and departments
            if ($request->filled('company_ids') && is_array($request->input('company_ids'))) {
                $employee->companies()->sync($request->input('company_ids'));
            } elseif ($employee->company_id) {
                $employee->companies()->sync([$employee->company_id]);
            }

            if ($request->filled('department_ids') && is_array($request->input('department_ids'))) {
                $employee->departments()->sync($request->input('department_ids'));
            } elseif ($employee->department_id) {
                $employee->departments()->sync([$employee->department_id]);
            }

            // Sync Salary Structures
            if (isset($validated['salary_structures'])) {
                foreach ($validated['salary_structures'] as $struct) {
                    if (!empty($struct['component_id'])) {
                        $employee->salaryStructures()->create([
                            'component_id' => $struct['component_id'],
                            'amount' => $struct['amount'] ?? 0,
                            'effective_from' => now(),
                        ]);
                    }
                }
            }

            // Sync Weekly Offs (deduplicated by day + normalized effective_date)
            if (!empty($validated['weekly_offs'])) {
                $seenOffs = [];
                foreach ($validated['weekly_offs'] as $off) {
                    if (!empty($off['weekly_off_day']) && !empty($off['effective_date'])) {
                        $effDate = \Carbon\Carbon::parse($off['effective_date'])->toDateString();
                        $pairKey = $off['weekly_off_day'] . '|' . $effDate;
                        if (isset($seenOffs[$pairKey])) {
                            continue;
                        }
                        $seenOffs[$pairKey] = true;
                        $employee->weeklyOffs()->create([
                            'weekly_off_day' => $off['weekly_off_day'],
                            'effective_date' => $effDate,
                        ]);
                    }
                }
            }

            // Handle Passport Document Creation
            if (isset($validated['passport_file_path'])) {
                $this->createIdentityDocument($employee, 'Passport', $validated['passport_file_path'], $validated['passport_expiry_date'] ?? null, 'Identity');
            }

            // Handle QID Document Creation
            if (isset($validated['qid_file_path'])) {
                $this->createIdentityDocument($employee, 'QID', $validated['qid_file_path'], $validated['qid_expiry_date'] ?? null, 'Identity');
            }

            // Handle Food Handler Document Creation
            if (isset($validated['food_handler_file_path'])) {
                $this->createIdentityDocument($employee, 'Food Handler', $validated['food_handler_file_path'], $validated['food_handler_expiry_date'] ?? null, 'Medical');
            }

            // Handle Health Card Document Creation
            if (isset($validated['health_card_file_path'])) {
                $this->createIdentityDocument($employee, 'Health Card', $validated['health_card_file_path'], $validated['health_card_expiry_date'] ?? null, 'Medical');
            }

            // Handle Aadhar Document Creation
            if (isset($validated['aadhar_file_path'])) {
                $this->createIdentityDocument($employee, 'Aadhar Card', $validated['aadhar_file_path'], null, 'Identity');
            }

            // Handle PAN Document Creation
            if (isset($validated['pan_file_path'])) {
                $this->createIdentityDocument($employee, 'PAN Card', $validated['pan_file_path'], null, 'Identity');
            }

            // Handle Education Certificate Document Creation
            if (isset($validated['education_doc_path'])) {
                $this->createIdentityDocument($employee, 'Education Certificate', $validated['education_doc_path'], null, 'Academic');
            }

            // Handle Relieving Document Creation
            if (isset($validated['relieving_doc_path'])) {
                $this->createIdentityDocument($employee, 'Relieving Document', $validated['relieving_doc_path'], null, 'Experience');
            }

            // Handle Bank Document Creation
            if (isset($validated['bank_doc_path'])) {
                $this->createIdentityDocument($employee, 'Bank Details Document', $validated['bank_doc_path'], null, 'Financial');
            }

            // Create or Sync User and Role. The role was already resolved and
            // authorized by RoleAssignmentService at the top of this method, so a
            // user holding only `create-employees` cannot mint an `admin` account.

            $userEmail = !empty($employee->email) ? $employee->email : (!empty($validated['email']) ? $validated['email'] : null);

            if (!empty($userEmail)) {
                $employeeUser = $employee->user ?: User::where('employee_id', $employee->id)->orWhere('email', $userEmail)->first();
                if (!$employeeUser) {
                    $employeeUser = User::create([
                        'name' => $employee->name,
                        'email' => $userEmail,
                        'password' => !empty($validated['password'])
                            ? \Illuminate\Support\Facades\Hash::make($validated['password'])
                            : \Illuminate\Support\Facades\Hash::make('password123'),
                        'role' => $roleSlug,
                        'employee_id' => $employee->id,
                        'company_id' => $employee->company_id,
                    ]);
                } else {
                    $updatePayload = [
                        'employee_id' => $employee->id,
                        'role' => $roleSlug,
                        'email' => $userEmail,
                        'company_id' => $employee->company_id,
                    ];
                    if (!empty($validated['password'])) {
                        $updatePayload['password'] = \Illuminate\Support\Facades\Hash::make($validated['password']);
                    }
                    $employeeUser->update($updatePayload);
                }

                $role = Role::where('slug', $roleSlug)->first();
                if ($role) {
                    $employeeUser->roles()->sync([$role->id]);
                }
            }

            // Always persist role directly on employee
            $employee->role = $roleSlug;
            $employee->saveQuietly();

            // Sync image to user if created
            if ($employee->employee_image && $employee->user) {
                $employee->user->update(['image' => $employee->employee_image]);
            }

            DB::commit();
            \Log::info('Employee created successfully:', ['id' => $employee->id, 'name' => $employee->name]);

            return redirect()->route('employees.index')->with('success', 'Employee created successfully!');
        } catch (\Throwable $e) {
            DB::rollBack();

            // Clean up newly uploaded files on failure
            foreach ($newUploadedFiles as $fPath) {
                if ($fPath && Storage::disk('public')->exists($fPath)) {
                    Storage::disk('public')->delete($fPath);
                }
            }

            \Log::error('Error creating employee:', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return back()->withInput()->withErrors(['error' => 'Failed to create employee: ' . $e->getMessage()]);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Employee $employee)
    {
        $user = auth()->user();

        $isSelf = $user->employee_id && (int) $user->employee_id === (int) $employee->id;

        if (!$user->isAdmin() && !$isSelf) {
            if ($user->hasPermission('view-employees') || $user->isHR()) {
                if (!$user->canManageEmployee($employee, 'view') && !$user->canAccessCompany($employee->company_id)) {
                    abort(403, 'Unauthorized access.');
                }
            } elseif (!$user->isReportingManagerFor($employee)) {
                abort(403, 'Unauthorized access.');
            }
        }

        $employee->load(['company', 'companies', 'department', 'departments', 'salaryStructures.component', 'user.roles', 'evaluations.evaluator', 'weeklyOffs', 'expenseClaims.category', 'documents.documentType']);

        // Handle department - it can be either a string or a relationship
        $departmentName = null;
        if (is_string($employee->department)) {
            $departmentName = $employee->department;
        } elseif (is_object($employee->department) && isset($employee->department->name)) {
            $departmentName = $employee->department->name;
        }

        $companiesList = $employee->companies->isNotEmpty() 
            ? $employee->companies->map(fn($c) => ['id' => $c->id, 'name' => $c->name])->values()->all()
            : ($employee->company ? [['id' => $employee->company->id, 'name' => $employee->company->name]] : []);

        $departmentsList = $employee->departments->isNotEmpty()
            ? $employee->departments->map(fn($d) => ['id' => $d->id, 'name' => $d->name])->values()->all()
            : ($employee->department && is_object($employee->department) ? [['id' => $employee->department->id, 'name' => $employee->department->name]] : []);

        $linkedUser = $employee->user ?: User::where('employee_id', $employee->id)->first();
        if (!$linkedUser && !empty($employee->email)) {
            $linkedUser = User::where('email', $employee->email)->first();
        }

        $roleSlug = $employee->role;
        $roleName = null;

        if ($linkedUser) {
            $linkedUser->loadMissing('roles');
            $firstRole = $linkedUser->roles->first();
            if ($firstRole) {
                $roleSlug = $firstRole->slug;
                $roleName = $firstRole->name;
            } elseif (!empty($linkedUser->role)) {
                $roleSlug = $linkedUser->role;
            }
        }

        if (empty($roleSlug)) {
            $roleSlug = 'employee';
        }

        if (empty($roleName)) {
            $matchedRole = Role::where('slug', $roleSlug)->orWhere('name', $roleSlug)->first();
            $roleName = $matchedRole ? $matchedRole->name : ucfirst($roleSlug);
            $roleSlug = $matchedRole ? $matchedRole->slug : $roleSlug;
        }

        // Lifecycle data - computed server-side for consistency across show page and dashboard
        $probationLifecycle  = $employee->getProbationLifecycle();
        $internshipLifecycle = $employee->getInternshipLifecycle();
        $contractLifecycle   = $employee->getContractLifecycle();

        // Salary visibility: strict opt-in. A user can see salary if they have view-employee-salary,
        // edit-employee-salary, or approve-salary-modifications permission.
        $canSeeSalary = $user->hasPermission('view-employee-salary', false)
            || $user->hasPermission('edit-employee-salary', false)
            || $user->hasPermission('approve-salary-modifications', false);


        // Redact pay data at the source so it never reaches the browser for
        // viewers who are not the employee themselves.
        $employeePayload = $employee->toArray();
        if (!$canSeeSalary) {
            foreach ([
                'basic_salary',
                'salary_structures',
                'salaryStructures',
                'bank_account_number',
                'iban',
                'upi_id',
                'pan_number',
                'bank_name',
                'bank_code',
                'bank_branch',
            ] as $privateField) {
                unset($employeePayload[$privateField]);
            }
        }
        $pendingSalaryRequest = null;
        if ($canSeeSalary) {
            $pendingSalaryRequest = $employee->pendingSalaryModification()
                ->with(['requester:id,name,role', 'company:id,name'])
                ->first();
        }

        $canEditSalary = $canSeeSalary && ($user->isAdmin() || $user->hasPermission('edit-employee-salary', false));
        $isBranchHR = !$user->isAdmin() && $user->isHR() && (
            $user->company_id == $employee->company_id ||
            $user->getAssignedCompanyIds()->contains((int)$employee->company_id)
        );
        $hasApprovePerm = $user->hasPermission('approve-salary-modifications', false);
        $isRequester = $pendingSalaryRequest && $pendingSalaryRequest->requested_by === $user->id;

        $hasBranchAccess = (
            $user->company_id == $employee->company_id ||
            $user->getAssignedCompanyIds()->contains((int) $employee->company_id)
        );

        $canApproveSalary = false;
        $approveDisabledReason = null;

        if ($pendingSalaryRequest) {
            if ($isRequester) {
                // Cannot approve your own request
                $approveDisabledReason = 'You submitted this modification request. Approval must be performed by the Branch HR.';
            } elseif ($user->isAdmin()) {
                // Admins are ALWAYS blocked from approving regardless of permissions —
                // they initiate requests; Branch HR (or roles with the approve permission) approve them.
                $approveDisabledReason = 'Only the assigned Branch HR for this branch can approve salary modifications. Admin edits are queued for Branch HR approval.';
            } elseif (!$hasBranchAccess) {
                // User has no access to this employee's branch at all
                $approveDisabledReason = 'Only the Branch HR for ' . ($employee->company?->name ?? 'this branch') . ' can approve salary modifications.';
            } elseif (!$isBranchHR && !$hasApprovePerm) {
                // Has branch access but neither HR role nor explicit approve permission
                $approveDisabledReason = 'Role lacks "Approve Salary Modifications" permission.';
            } else {
                // APPROVED: isBranchHR (same-branch HR)
                //        OR non-admin user with approve permission + branch access
                $canApproveSalary = true;
            }
        }

        return Inertia::render('Employee/Show', [
            'employee' => array_merge($employeePayload, [
                // Explicit route key so the frontend can build slug URLs
                // without depending on the serialised column list.
                'slug' => $employee->slug ?: (string) $employee->id,
                'company_name' => $employee->company ? $employee->company->name : null,
                'department_name' => $departmentName,
                'companies_list' => $companiesList,
                'departments_list' => $departmentsList,
                'role_name' => $roleName,
                'role_slug' => $roleSlug,
                'leave_status' => $employee->current_leave_status,
                'shift' => $employee->current_shift,
            ]),
            'probationLifecycle'  => $probationLifecycle,
            'internshipLifecycle' => $internshipLifecycle,
            'contractLifecycle'   => $contractLifecycle,
            'probation_duration_months' => \App\Models\Employee::defaultProbationMonths(),
            'can_see_salary' => $canSeeSalary,
            'can_edit_salary' => $canEditSalary,
            'can_approve_salary' => $canApproveSalary,
            'approve_disabled_reason' => $approveDisabledReason,
            'pending_salary_modification' => $pendingSalaryRequest,
            'leaveBalances' => \App\Services\LeaveBalanceService::getOrSyncBalancesForEmployee($employee, (int) now()->year),
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Employee $employee)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('edit-employees')) {
            abort(403, 'Unauthorized. You do not have permission to edit employees.');
        }

        if (!$user->isAdmin() && !$user->canManageEmployee($employee, 'edit') && !$user->canAccessCompany($employee->company_id)) {
            abort(403, 'Unauthorized. Employee does not belong to your assigned branch.');
        }

        // Canonical redirect after authorization: redirect numeric ID to canonical slug URL
        if (is_numeric(request()->segment(2)) && !empty($employee->slug)) {
            return redirect()->route('employees.edit', $employee);
        }

        $employee->load(['salaryStructures.component', 'weeklyOffs', 'user.roles', 'companies', 'departments']);
        $assignedCompanyIds = $user->getAssignedCompanyIds();
        $companiesQuery = Company::orderBy('name');
        if (!$user->isAdmin() && $assignedCompanyIds->isNotEmpty()) {
            $companiesQuery->whereIn('id', $assignedCompanyIds);
        }
        $companies = $companiesQuery->get(['id', 'name', 'weekly_off_days']);

        // Branch-scope departments
        $departmentsQuery = Department::orderBy('name');
        if (!$user->isAdmin()) {
            if ($assignedCompanyIds->isNotEmpty()) {
                $departmentsQuery->where(function ($q) use ($assignedCompanyIds) {
                    $q->whereIn('departments.company_id', $assignedCompanyIds)
                      ->orWhereHas('companies', function ($sub) use ($assignedCompanyIds) {
                          $sub->whereIn('companies.id', $assignedCompanyIds);
                      });
                });
            }
            $assignedDepartmentIds = $user->getAssignedDepartmentIds();
            if ($assignedDepartmentIds->isNotEmpty()) {
                $departmentsQuery->whereIn('departments.id', $assignedDepartmentIds);
            }
        }
        $departments = $departmentsQuery->distinct()->get(['departments.id', 'name']);
        $salaryComponents = \App\Models\SalaryComponent::where('is_active', true)->get();
        $availableRoles = Role::where('is_active', true)->get(['id', 'name', 'slug']);

        $linkedUser = $employee->user ?: User::where('employee_id', $employee->id)->first();
        if (!$linkedUser && !empty($employee->email)) {
            $linkedUser = User::where('email', $employee->email)->first();
        }

        $employeeRole = $employee->role;
        if ($linkedUser) {
            $linkedUser->loadMissing('roles');
            $firstRole = $linkedUser->roles->first();
            if ($firstRole) {
                $employeeRole = $firstRole->slug;
            } elseif (!empty($linkedUser->role)) {
                $employeeRole = $linkedUser->role;
            }
        }

        if (empty($employeeRole)) {
            $defaultRole = Role::where('slug', 'employee')->where('is_active', true)->first();
            $employeeRole = $defaultRole ? $defaultRole->slug : 'employee';
        }

        $employeeData = $employee->toArray();
        $employeeData['company_ids'] = $employee->companies->pluck('id')->values()->all();
        if (empty($employeeData['company_ids']) && $employee->company_id) {
            $employeeData['company_ids'] = [(int)$employee->company_id];
        }
        $employeeData['department_ids'] = $employee->departments->pluck('id')->values()->all();
        if (empty($employeeData['department_ids']) && $employee->department_id) {
            $employeeData['department_ids'] = [(int)$employee->department_id];
        }

        $canSeeSalary = $user->hasPermission('view-employee-salary', false)
            || $user->hasPermission('edit-employee-salary', false)
            || $user->hasPermission('approve-salary-modifications', false);
        $canEditSalary = $canSeeSalary && ($user->isAdmin() || $user->hasPermission('edit-employee-salary', false));
        $pendingSalaryRequest = $canSeeSalary ? $employee->pendingSalaryModification()->with('requester:id,name,role')->first() : null;

        if (!$canSeeSalary) {
            foreach ([
                'basic_salary',
                'salary_structures',
                'salaryStructures',
                'bank_account_number',
                'iban',
                'upi_id',
                'pan_number',
                'bank_name',
                'bank_code',
                'bank_branch',
            ] as $privateField) {
                unset($employeeData[$privateField]);
            }
        }

        return Inertia::render('Employee/Edit', [
            'employee' => $employeeData,
            'canEditCode' => $user->isAdmin() && !$employee->is_code_edited,
            'companies' => $companies,
            'departments' => $departments,
            'salaryComponents' => $salaryComponents,
            'availableRoles' => $availableRoles,
            'leadershipEmployees' => $this->getLeadershipEmployees(),
            'managerEmployees' => $this->getManagerAndHrEmployees(),
            'employee_role' => $employeeRole,
            'constants' => $this->getConstants(),
            'can_see_salary' => $canSeeSalary,
            'can_edit_salary' => $canEditSalary,
            'pending_salary_modification' => $pendingSalaryRequest,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(EmployeeRequest $request, Employee $employee)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('edit-employees')) {
            abort(403, 'Unauthorized. You do not have permission to edit employees.');
        }

        if (!$user->isAdmin() && !$user->canManageEmployee($employee, 'edit') && !$user->canAccessCompany($employee->company_id)) {
            abort(403, 'Unauthorized. Employee does not belong to your assigned branch.');
        }

        $validated = $request->validated();

        // Resolve and authorize the requested role BEFORE any write happens.
        // `resolveRequestedRole` also refuses to let a user change their own
        // role, which closes the self-escalation path.
        $targetUser = $employee->user ?: User::where('employee_id', $employee->id)->first();
        $currentRoleSlug = $targetUser->role ?? $employee->role;
        $roleSlug = RoleAssignmentService::resolveRequestedRole($request, $user, $targetUser, $currentRoleSlug);

        // Convert empty string unique fields to null
        foreach (['mobile', 'email', 'qid_number', 'passport_number', 'health_card_number'] as $field) {
            if (array_key_exists($field, $validated) && ($validated[$field] === '' || $validated[$field] === null)) {
                $validated[$field] = null;
            }
        }

        // Permission check: only users with edit-employee-salary or admin can set salary on creation
        if (!$user->isAdmin() && !$user->hasPermission('edit-employee-salary')) {
            unset(
                $validated['basic_salary'],
                $validated['payment_type'],
                $validated['bank_name'],
                $validated['bank_account_number'],
                $validated['iban'],
                $validated['upi_id'],
                $validated['salary_structures']
            );
        }

        // Employee ID edit-once restriction for super admin / admin
        if ($user->isAdmin()) {
            if ($employee->is_code_edited) {
                // Already edited once by admin - cannot be modified again
                if (isset($validated['employee_code']) && $validated['employee_code'] !== $employee->employee_code) {
                    return back()->withErrors(['employee_code' => 'Employee ID has already been edited once and cannot be changed again.']);
                }
                unset($validated['employee_code']);
            } else {
                // Not edited yet - if changed, mark is_code_edited = true
                if (isset($validated['employee_code']) && $validated['employee_code'] !== $employee->employee_code) {
                    $validated['is_code_edited'] = true;
                } else {
                    unset($validated['employee_code']);
                }
            }
        } else {
            // Non-admin users cannot edit employee_code
            unset($validated['employee_code'], $validated['is_code_edited']);
        }

        // Role-based field protection: Only Admin and HR can change company, department, or status
        if (!$user->isAdmin() && !$user->isHR()) {
            unset($validated['company_id'], $validated['company_ids'], $validated['department_id'], $validated['department_ids'], $validated['manual_status']);
        }

        // Offboarding fields and the payroll overtime switch are restricted to
        // Admin and HR. A branch-level editor must not be able to offboard an
        // employee or silently exclude them from overtime calculation.
        if (!$user->isAdmin() && !$user->isHR()) {
            unset($validated['exit_status'], $validated['exit_date'], $validated['exit_reason'], $validated['no_overtime']);
        }

        // Keep the legacy manager NAME in sync with the manager foreign key so
        // the profile page, exports and reports keep working unchanged.
        $this->syncReportingPerson($validated);

        $managerId = $validated['reports_to_id'] ?? null;
        if ($managerId) {
            if ((int) $managerId === (int) $employee->id) {
                return back()->withErrors(['reports_to_id' => 'An employee cannot report to themselves.']);
            }

            if (\App\Services\EmployeeAuthorizationService::detectReportingCycle((int) $employee->id, (int) $managerId)) {
                return back()->withErrors(['reports_to_id' => 'Circular reporting detected. An employee cannot report to someone who reports to them.']);
            }
        }

        // Remove file fields from validated data so they don't overwrite with null if not uploaded
        unset($validated['employee_image'], $validated['agreement_doc'], $validated['resume_doc'], $validated['other_docs'], $validated['passport_file'], $validated['qid_file'], $validated['food_handler_file'], $validated['health_card_file']);

        // Handle file upload if present
        $newUploadedFiles = [];
        $oldFilesToDelete = [];

        if ($request->hasFile('employee_image')) {
            if ($employee->employee_image) {
                $oldFilesToDelete[] = $employee->employee_image;
            }
            $path = $request->file('employee_image')->store('employee-images', 'public');
            $validated['employee_image'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('agreement_doc')) {
            if ($employee->agreement_doc) {
                $oldFilesToDelete[] = $employee->agreement_doc;
            }
            $path = $request->file('agreement_doc')->store('employee-docs', 'public');
            $validated['agreement_doc'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('resume_doc')) {
            if ($employee->resume_doc) {
                $oldFilesToDelete[] = $employee->resume_doc;
            }
            $path = $request->file('resume_doc')->store('employee-docs', 'public');
            $validated['resume_doc'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('other_docs')) {
            if ($employee->other_docs) {
                $oldFilesToDelete[] = $employee->other_docs;
            }
            $path = $request->file('other_docs')->store('employee-docs', 'public');
            $validated['other_docs'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('passport_file')) {
            if ($employee->passport_file_path) {
                $oldFilesToDelete[] = $employee->passport_file_path;
            }
            $path = $request->file('passport_file')->store('employee-docs', 'public');
            $validated['passport_file_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('qid_file')) {
            if ($employee->qid_file_path) {
                $oldFilesToDelete[] = $employee->qid_file_path;
            }
            $path = $request->file('qid_file')->store('employee-docs', 'public');
            $validated['qid_file_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('food_handler_file')) {
            if ($employee->food_handler_file_path) {
                $oldFilesToDelete[] = $employee->food_handler_file_path;
            }
            $path = $request->file('food_handler_file')->store('employee-docs', 'public');
            $validated['food_handler_file_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('aadhar_file')) {
            if ($employee->aadhar_file_path) {
                $oldFilesToDelete[] = $employee->aadhar_file_path;
            }
            $path = $request->file('aadhar_file')->store('employee-docs', 'public');
            $validated['aadhar_file_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('health_card_file')) {
            if ($employee->health_card_file_path) {
                $oldFilesToDelete[] = $employee->health_card_file_path;
            }
            $path = $request->file('health_card_file')->store('employee-docs', 'public');
            $validated['health_card_file_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('pan_file')) {
            if ($employee->pan_file_path) {
                $oldFilesToDelete[] = $employee->pan_file_path;
            }
            $path = $request->file('pan_file')->store('employee-docs', 'public');
            $validated['pan_file_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('education_doc')) {
            if ($employee->education_doc_path) {
                $oldFilesToDelete[] = $employee->education_doc_path;
            }
            $path = $request->file('education_doc')->store('employee-docs', 'public');
            $validated['education_doc_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('relieving_doc')) {
            if ($employee->relieving_doc_path) {
                $oldFilesToDelete[] = $employee->relieving_doc_path;
            }
            $path = $request->file('relieving_doc')->store('employee-docs', 'public');
            $validated['relieving_doc_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        if ($request->hasFile('bank_doc')) {
            if ($employee->bank_doc_path) {
                $oldFilesToDelete[] = $employee->bank_doc_path;
            }
            $path = $request->file('bank_doc')->store('employee-docs', 'public');
            $validated['bank_doc_path'] = $path;
            $newUploadedFiles[] = $path;
        }

        $canEditSalary = $user->isAdmin() || $user->isHR() || $user->hasPermission('edit-employee-salary');
        // Only same branch HR can directly modify the salary without approval.
        // Even if an Admin has edit permission, changes must go to the branch HR for approval.
        $isBranchHR = !$user->isAdmin() && $user->isHR() && (
            $user->company_id == $employee->company_id ||
            $user->getAssignedCompanyIds()->contains((int)$employee->company_id)
        );
        $canDirectApplySalary = $isBranchHR;
        $salaryPendingApproval = false;

        if ($canEditSalary && !$canDirectApplySalary) {
            // Check if any salary field was modified
            $newBasic = isset($validated['basic_salary']) ? round((float)$validated['basic_salary'], 2) : round((float)$employee->basic_salary, 2);
            $currBasic = round((float)$employee->basic_salary, 2);
            $basicChanged = abs($newBasic - $currBasic) > 0.001;

            $paymentTypeChanged = isset($validated['payment_type']) && $validated['payment_type'] !== $employee->payment_type;
            $bankNameChanged = isset($validated['bank_name']) && $validated['bank_name'] !== $employee->bank_name;
            $accountChanged = isset($validated['bank_account_number']) && $validated['bank_account_number'] !== $employee->bank_account_number;
            $ibanChanged = isset($validated['iban']) && $validated['iban'] !== $employee->iban;
            $structuresChanged = isset($validated['salary_structures']);

            if ($basicChanged || $paymentTypeChanged || $bankNameChanged || $accountChanged || $ibanChanged || $structuresChanged) {
                // Snapshot current salary structures
                $employee->loadMissing('salaryStructures.component');
                $currentStructures = $employee->salaryStructures->map(function ($s) {
                    return [
                        'component_id' => $s->component_id,
                        'name' => $s->component?->name ?? 'Component',
                        'type' => $s->component?->type ?? 'allowance',
                        'amount' => (float)$s->amount,
                        'value_type' => $s->value_type ?? 'flat',
                    ];
                })->all();

                $proposedStructures = null;
                if (isset($validated['salary_structures'])) {
                    $components = \App\Models\SalaryComponent::whereIn('id', collect($validated['salary_structures'])->pluck('component_id'))->get()->keyBy('id');
                    $proposedStructures = collect($validated['salary_structures'])->map(function ($s) use ($components) {
                        $comp = $components->get($s['component_id'] ?? 0);
                        return [
                            'component_id' => $s['component_id'] ?? null,
                            'name' => $comp?->name ?? 'Component',
                            'type' => $comp?->type ?? 'allowance',
                            'amount' => (float)($s['amount'] ?? 0),
                            'value_type' => $s['value_type'] ?? 'flat',
                        ];
                    })->all();
                }

                \App\Models\SalaryModificationRequest::updateOrCreate(
                    [
                        'employee_id' => $employee->id,
                        'status' => 'pending',
                    ],
                    [
                        'company_id' => $employee->company_id,
                        'requested_by' => $user->id,
                        'current_basic_salary' => $currBasic,
                        'proposed_basic_salary' => $newBasic,
                        'current_payment_type' => $employee->payment_type,
                        'proposed_payment_type' => $validated['payment_type'] ?? $employee->payment_type,
                        'current_bank_name' => $employee->bank_name,
                        'proposed_bank_name' => $validated['bank_name'] ?? $employee->bank_name,
                        'current_bank_account_number' => $employee->bank_account_number,
                        'proposed_bank_account_number' => $validated['bank_account_number'] ?? $employee->bank_account_number,
                        'current_iban' => $employee->iban,
                        'proposed_iban' => $validated['iban'] ?? $employee->iban,
                        'current_salary_structures' => $currentStructures,
                        'proposed_salary_structures' => $proposedStructures,
                        'reason' => 'Submitted by ' . $user->name . ' (' . ($user->role ?: 'Manager') . ') during employee update.',
                    ]
                );

                // Send notification to Branch HR and Admins
                \App\Services\NotificationService::notifyHrAndAdmins(
                    new \App\Notifications\GenericHrNotification(
                        'Salary Modification Pending Approval',
                        "{$user->name} requested salary changes for {$employee->name}. Branch HR approval required.",
                        route('salary-modifications.index'),
                        'salary_modification_requested'
                    ),
                    $employee->company_id,
                    $user->id
                );

                // Strip salary fields from immediate update so the live employee record is NOT altered
                unset(
                    $validated['basic_salary'],
                    $validated['payment_type'],
                    $validated['bank_name'],
                    $validated['bank_account_number'],
                    $validated['iban'],
                    $validated['salary_structures']
                );
                $salaryPendingApproval = true;
            }
        }

        DB::beginTransaction();
        try {
            // Auto-update status based on exit status
            if (in_array($validated['exit_status'] ?? '', ['Abscond', 'Terminated', 'Resigned', 'End of Contract'])) {
                $validated['manual_status'] = 'inactive';
            }

            $employee->update($validated);

            // Sync multiple companies (branches) and departments
            if ($user->isAdmin() || $user->isHR()) {
                if ($request->filled('company_ids') && is_array($request->input('company_ids'))) {
                    $employee->companies()->sync($request->input('company_ids'));
                } elseif ($employee->company_id) {
                    $employee->companies()->sync([$employee->company_id]);
                }

                if ($request->filled('department_ids') && is_array($request->input('department_ids'))) {
                    $employee->departments()->sync($request->input('department_ids'));
                } elseif ($employee->department_id) {
                    $employee->departments()->sync([$employee->department_id]);
                }
            }

            // Sync Salary Structures (only when authorized to apply directly)
            if ($canDirectApplySalary && isset($validated['salary_structures'])) {
                $employee->salaryStructures()->delete();
                foreach ($validated['salary_structures'] as $struct) {
                    if (!empty($struct['component_id'])) {
                        $employee->salaryStructures()->create([
                            'component_id' => $struct['component_id'],
                            'amount' => $struct['amount'] ?? 0,
                            'value_type' => $struct['value_type'] ?? 'flat',
                            'effective_from' => now(),
                        ]);
                    }
                }
            }

            // Sync Weekly Offs (also when Edit form explicitly clears all weekly offs via sync_weekly_offs)
            if (isset($validated['weekly_offs']) || $request->boolean('sync_weekly_offs')) {
                $employee->weeklyOffs()->delete();
                $seenOffs = [];
                foreach (($validated['weekly_offs'] ?? []) as $off) {
                    if (!empty($off['weekly_off_day']) && !empty($off['effective_date'])) {
                        $effDate = \Carbon\Carbon::parse($off['effective_date'])->toDateString();
                        $pairKey = $off['weekly_off_day'] . '|' . $effDate;
                        if (isset($seenOffs[$pairKey])) {
                            continue;
                        }
                        $seenOffs[$pairKey] = true;
                        $employee->weeklyOffs()->create([
                            'weekly_off_day' => $off['weekly_off_day'],
                            'effective_date' => $effDate,
                        ]);
                    }
                }
            }

            // Handle Passport Document Creation (only if new file uploaded)
            if (isset($validated['passport_file_path'])) {
                $this->createIdentityDocument($employee, 'Passport', $validated['passport_file_path'], $validated['passport_expiry_date'] ?? null, 'Identity');
            }

            // Handle QID Document Creation (only if new file uploaded)
            if (isset($validated['qid_file_path'])) {
                $this->createIdentityDocument($employee, 'QID', $validated['qid_file_path'], $validated['qid_expiry_date'] ?? null, 'Identity');
            }

            // Handle Food Handler Document Creation (only if new file uploaded)
            if (isset($validated['food_handler_file_path'])) {
                $this->createIdentityDocument($employee, 'Food Handler', $validated['food_handler_file_path'], $validated['food_handler_expiry_date'] ?? null, 'Medical');
            }

            // Handle Aadhar Document Creation
            if (isset($validated['aadhar_file_path'])) {
                $this->createIdentityDocument($employee, 'Aadhar Card', $validated['aadhar_file_path'], null, 'Identity');
            }

            // Handle PAN Document Creation
            if (isset($validated['pan_file_path'])) {
                $this->createIdentityDocument($employee, 'PAN Card', $validated['pan_file_path'], null, 'Identity');
            }

            // Handle Education Certificate Document Creation
            if (isset($validated['education_doc_path'])) {
                $this->createIdentityDocument($employee, 'Education Certificate', $validated['education_doc_path'], null, 'Academic');
            }

            // Handle Relieving Document Creation
            if (isset($validated['relieving_doc_path'])) {
                $this->createIdentityDocument($employee, 'Relieving Document', $validated['relieving_doc_path'], null, 'Experience');
            }

            // Handle Bank Document Creation
            if (isset($validated['bank_doc_path'])) {
                $this->createIdentityDocument($employee, 'Bank Details Document', $validated['bank_doc_path'], null, 'Financial');
            }

            // Create or Sync User and Role. The role was already resolved and
            // authorized by RoleAssignmentService at the top of this method.
            $role = Role::where('slug', $roleSlug)
                ->orWhere('id', $roleSlug)
                ->orWhere('name', $roleSlug)
                ->first();
            if ($role) {
                $roleSlug = $role->slug;
            }

            // Always persist role directly on employee
            $employee->role = $roleSlug;
            $employee->saveQuietly();

            $userEmail = !empty($employee->email) ? $employee->email : (!empty($validated['email']) ? $validated['email'] : null);

            // Always locate existing user by relation, employee_id, or email
            $employeeUser = $employee->user ?: User::where('employee_id', $employee->id)->first();
            if (!$employeeUser && !empty($userEmail)) {
                $employeeUser = User::where('email', $userEmail)->first();
            }

            if ($employeeUser) {
                $updatePayload = [
                    'employee_id' => $employee->id,
                    'role' => $roleSlug,
                    'company_id' => $employee->company_id,
                ];
                if (!empty($userEmail)) {
                    $updatePayload['email'] = $userEmail;
                }
                if (!empty($validated['password'])) {
                    $updatePayload['password'] = \Illuminate\Support\Facades\Hash::make($validated['password']);
                }
                $employeeUser->update($updatePayload);

                if ($role) {
                    $employeeUser->roles()->sync([$role->id]);
                }
            } elseif (!empty($userEmail)) {
                $employeeUser = User::create([
                    'name' => $employee->name,
                    'email' => $userEmail,
                    'password' => !empty($validated['password'])
                        ? \Illuminate\Support\Facades\Hash::make($validated['password'])
                        : \Illuminate\Support\Facades\Hash::make('password123'),
                    'role' => $roleSlug,
                    'employee_id' => $employee->id,
                    'company_id' => $employee->company_id,
                ]);

                if ($role) {
                    $employeeUser->roles()->sync([$role->id]);
                }
            } elseif ($employee->user) {
                $employee->user->roles()->detach();
                $employee->user->update(['role' => null]);
            }

            if ($employee->employee_image && $employee->user) {
                $employee->user->update(['image' => $employee->employee_image]);
            }

            DB::commit();

            // Clean up old replaced files now that transaction succeeded
            foreach ($oldFilesToDelete as $oldFile) {
                if ($oldFile && Storage::disk('public')->exists($oldFile)) {
                    Storage::disk('public')->delete($oldFile);
                }
            }

            if ($salaryPendingApproval) {
                return redirect()->route('employees.show', $employee)->with('warning', 'Employee details updated. Salary modification has been submitted to ' . ($employee->company?->name ?? 'Branch') . ' HR for approval.');
            }

            return redirect()->route('employees.show', $employee)->with('success', 'Employee updated successfully!');
        } catch (\Throwable $e) {
            DB::rollBack();

            // Revert newly uploaded files
            foreach ($newUploadedFiles as $newFile) {
                if ($newFile && Storage::disk('public')->exists($newFile)) {
                    Storage::disk('public')->delete($newFile);
                }
            }

            \Log::error('Error updating employee:', ['id' => $employee->id, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return back()->withInput()->withErrors(['error' => 'Failed to update employee: ' . $e->getMessage()]);
        }
    }

    /**
     * Approve a waiting employee.
     */
    public function approve(Employee $employee)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('edit-employees')) {
            abort(403, 'Unauthorized. You do not have permission to approve employees.');
        }

        if (!$user->isAdmin() && !$user->canManageEmployee($employee, 'edit') && !$user->canAccessCompany($employee->company_id)) {
            abort(403, 'Unauthorized. Employee does not belong to your assigned branch.');
        }

        try {
            $employee->update(['manual_status' => 'active']);
            \Log::info('Employee approved:', ['id' => $employee->id, 'name' => $employee->name, 'approved_by' => $user->id]);
            return back()->with('success', 'Employee approved successfully!');
        } catch (\Throwable $e) {
            \Log::error('Error approving employee:', ['error' => $e->getMessage()]);
            return back()->withErrors(['error' => 'Failed to approve employee: ' . $e->getMessage()]);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Employee $employee)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('delete-employees')) {
            abort(403, 'Unauthorized. You do not have permission to delete employees.');
        }

        if (!$user->isAdmin() && !$user->canManageEmployee($employee, 'delete') && !$user->canAccessCompany($employee->company_id)) {
            abort(403, 'Unauthorized. Employee does not belong to your assigned branch.');
        }

        // Check if employee has any related transactional records
        $relatedCounts = [
            'Attendance Records' => $employee->attendances()->count(),
            'Salary Postings' => $employee->salaryPostings()->count(),
            'Loans' => $employee->loans()->count(),
            'Advances' => $employee->advances()->count(),
            'Leave Requests' => $employee->leaveRequests()->count(),
            'Grievances' => $employee->grievances()->count(),
            'Warning Letters' => $employee->warningLetters()->count(),
            'Task Assignments' => $employee->taskAssignments()->count(),
            'Training Assignments' => $employee->trainingAssignments()->count(),
            'Evaluations' => $employee->evaluations()->count(),
            'Shift Rosters' => $employee->shiftRosters()->count(),
            'Uploaded Documents' => $employee->documents()->count(),
            'Project Memberships' => $employee->projectMembers()->count(),
            'Direct Reports (Subordinates)' => $employee->subordinates()->count(),
        ];

        $blockingRelations = array_filter($relatedCounts, fn($count) => $count > 0);

        if (!empty($blockingRelations)) {
            $details = collect($blockingRelations)->map(fn($count, $name) => "{$name} ({$count})")->join(', ');
            return back()->withErrors([
                'error' => "Cannot delete employee '{$employee->name}' because related records exist: {$details}. Please mark the employee as Inactive instead."
            ]);
        }

        DB::beginTransaction();
        try {
            // Delete associated stored files
            $rawFileFields = [
                $employee->employee_image,
                $employee->agreement_doc,
                $employee->resume_doc,
                $employee->other_docs,
                $employee->passport_file_path,
                $employee->qid_file_path,
                $employee->food_handler_file_path,
                $employee->aadhar_file_path,
                $employee->health_card_file_path,
                $employee->pan_file_path,
                $employee->education_doc_path,
                $employee->relieving_doc_path,
                $employee->bank_doc_path,
            ];
            foreach ($rawFileFields as $rawPath) {
                if (!$rawPath) {
                    continue;
                }
                foreach (explode(',', $rawPath) as $singlePath) {
                    $filePath = trim($singlePath);
                    if ($filePath && Storage::disk('public')->exists($filePath)) {
                        Storage::disk('public')->delete($filePath);
                    }
                }
            }

            // Remove setup data
            $employee->salaryStructures()->delete();
            $employee->weeklyOffs()->delete();
            $employee->leaveBalances()->delete();

            // Delete associated user account if one exists
            if ($employee->user) {
                $employee->user->roles()->detach();
                $employee->user->delete();
            }

            $employee->delete();
            DB::commit();

            return redirect()->route('employees.index')->with('success', 'Employee deleted successfully.');
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('Error deleting employee:', ['id' => $employee->id, 'error' => $e->getMessage()]);
            return back()->withErrors(['error' => 'Failed to delete employee: ' . $e->getMessage()]);
        }
    }

    /**
     * Return employees for a given company_id as JSON (for AJAX)
     */
    public function getByCompany(Request $request)
    {
        try {
            $companyId = $request->input('company_id');
            $user = auth()->user();
            if (!$user) {
                return response()->json(['error' => 'Unauthenticated.'], 401);
            }

            // Multi-tenancy scoping: non-admins are restricted to their assigned branches
            if (!$user->isAdmin()) {
                $assignedCompanyIds = $user->getAssignedCompanyIds();
                if ($companyId && !$assignedCompanyIds->contains((int) $companyId)) {
                    abort(403, 'Unauthorized access to another branch.');
                }
                $companyId = $companyId ?: $assignedCompanyIds->first();
            }

            if (!$companyId) {
                return response()->json(['employees' => []]);
            }
            $employees = Employee::where('company_id', $companyId)->orderBy('name')->get();
            return response()->json(['employees' => $employees]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Log::error('Error in getByCompany:', ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Failed to load employees.', 'employees' => []], 500);
        }
    }

    /**
     * Return employees for a given department_id & company_id as JSON (for AJAX)
     */
    public function getByDepartment(Request $request)
    {
        try {
            $user = auth()->user();
            if (!$user) {
                return response()->json(['error' => 'Unauthenticated.'], 401);
            }

            $canQueryEmployees = $user->isAdmin()
                || $user->isHR()
                || $user->isManager()
                || $user->hasPermission('create-employees')
                || $user->hasPermission('edit-employees')
                || $user->hasPermission('view-employees')
                || $user->hasPermission('create-evaluations');

            if (!$canQueryEmployees) {
                abort(403, 'Unauthorized access to employee directory.');
            }

            $companyIds = array_values(array_filter(array_map('intval', (array) ($request->input('company_ids') ?: ($request->input('company_id') ? [$request->input('company_id')] : [])))));
            $departmentIds = array_values(array_filter(array_map('intval', (array) ($request->input('department_ids') ?: ($request->input('department_id') ? [$request->input('department_id')] : [])))));

            $assignedCompanyIds = $user->isAdmin() ? collect() : $user->getAssignedCompanyIds();
            $canQueryCrossBranchManagers = $user->isAdmin()
                || $user->hasPermission('create-employees')
                || $user->hasPermission('edit-employees')
                || $user->hasPermission('view-employees');

            // Non-admins without cross-branch employee permissions cannot query foreign companies
            if (!$canQueryCrossBranchManagers) {
                if ($assignedCompanyIds->isEmpty()) {
                    abort(403, 'Unauthorized. No assigned branch.');
                }
                if (!empty($companyIds)) {
                    $hasUnauthorized = collect($companyIds)->some(fn($id) => !$assignedCompanyIds->contains((int)$id));
                    if ($hasUnauthorized) {
                        abort(403, 'Unauthorized access to another branch employees.');
                    }
                } else {
                    $companyIds = $assignedCompanyIds->all();
                }
            }

            $scopedCompanyIds = $user->isAdmin()
                ? $companyIds
                : (!empty($companyIds) ? array_values(array_intersect($companyIds, $assignedCompanyIds->all())) : $assignedCompanyIds->all());

            $departmentEmployees = collect();
            if (!empty($departmentIds) && ($user->isAdmin() || !empty($scopedCompanyIds))) {
                $departmentEmployees = Employee::withoutGlobalScope('company')
                    ->with(['company:id,name', 'department:id,name'])
                    ->whereIn('department_id', $departmentIds)
                    ->when($user->isAdmin() && !empty($companyIds), fn ($q) => $q->whereIn('company_id', $companyIds))
                    ->when(!$user->isAdmin(), fn ($q) => $q->whereIn('company_id', $scopedCompanyIds))
                    ->active()
                    ->orderBy('name')
                    ->get(['id', 'name', 'designation', 'company_id', 'department_id', 'role']);
            }

            $branchEmployees = collect();
            if (!empty($companyIds)) {
                $rawBranchEmployees = Employee::withoutGlobalScope('company')
                    ->with(['company:id,name', 'department:id,name'])
                    ->whereIn('company_id', $companyIds)
                    ->active()
                    ->orderBy('name')
                    ->get(['id', 'name', 'designation', 'company_id', 'department_id', 'role']);

                $branchEmployees = $user->isAdmin()
                    ? $rawBranchEmployees
                    : $rawBranchEmployees->filter(fn($emp) => $assignedCompanyIds->contains((int) $emp->company_id))->values();

                $branchManagers = $rawBranchEmployees->filter(function ($emp) {
                    $desig = strtolower($emp->designation ?? '');
                    $role = strtolower($emp->role ?? '');
                    return str_contains($desig, 'manager')
                        || str_contains($desig, 'lead')
                        || str_contains($desig, 'head')
                        || str_contains($desig, 'director')
                        || str_contains($desig, 'supervisor')
                        || str_contains($desig, 'hr')
                        || in_array($role, ['manager', 'hr', 'admin', 'branch-manager'], true);
                })->values();

                if ($branchManagers->isEmpty() && $branchEmployees->isNotEmpty()) {
                    $branchManagers = $branchEmployees;
                }
            } else {
                $branchManagers = collect();
            }

            return response()->json([
                'employees' => $departmentEmployees,
                'department_employees' => $departmentEmployees,
                'branch_employees' => $branchEmployees,
                'branch_managers' => $branchManagers,
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Log::error('Error in getByDepartment:', ['error' => $e->getMessage()]);
            return response()->json([
                'error' => 'Failed to load branch department employees.',
                'employees' => [],
                'department_employees' => [],
                'branch_employees' => [],
                'branch_managers' => []
            ], 500);
        }
    }

    /**
     * Keep reported_to (legacy name) aligned with reports_to_id (FK).
     * The create/edit forms may send either the id, the name, or both.
     */
    private function syncReportingPerson(array &$validated): void
    {
        if (!empty($validated['reports_to_id'])) {
            $manager = Employee::withoutGlobalScopes()->find($validated['reports_to_id']);
            $validated['reported_to'] = $manager ? $manager->name : null;
            if (!$manager) {
                $validated['reports_to_id'] = null;
            }
            return;
        }

        if (!empty($validated['reported_to'])) {
            $manager = Employee::withoutGlobalScopes()
                ->where('name', $validated['reported_to'])
                ->first();
            $validated['reports_to_id'] = $manager ? $manager->id : null;
            return;
        }

        $validated['reports_to_id'] = null;
        if (array_key_exists('reported_to', $validated)) {
            $validated['reported_to'] = $validated['reported_to'] ?: null;
        }
    }

    private function getLeadershipEmployees()
    {
        $leadership = Employee::withoutGlobalScope('company')
            ->with('company:id,name')
            ->where(function ($q) {
                $q->where('designation', 'LIKE', '%CEO%')
                  ->orWhere('designation', 'LIKE', '%Founder%')
                  ->orWhere('designation', 'LIKE', '%Owner%')
                  ->orWhere('designation', 'LIKE', '%COO%')
                  ->orWhere('designation', 'LIKE', '%Chief Operating Officer%')
                  ->orWhere('designation', 'LIKE', '%Director%')
                  ->orWhere('designation', 'LIKE', '%General Manager%');
            })
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'designation', 'company_id']);

        // Fallback: If no employee with CEO/Founder designation exists yet, include admin users
        if ($leadership->isEmpty()) {
            $adminUsers = User::where(function ($q) {
                $q->where('role', 'admin')
                  ->orWhereHas('roles', function ($rq) {
                      $rq->whereIn('slug', ['admin', 'owner', 'founder', 'ceo', 'coo']);
                  });
            })->get();

            foreach ($adminUsers as $admin) {
                $leadership->push((object)[
                    'id' => $admin->employee_id ?: null,
                    'name' => $admin->name,
                    'designation' => 'Founder / CEO',
                    'company_id' => $admin->company_id,
                    'company' => null,
                ]);
            }
        }

        return $leadership;
    }

    /**
     * Get real users/employees with Manager / HR / Supervisor designations
     * across all branches so a reporting person can be assigned cross-branch.
     */
    private function getManagerAndHrEmployees()
    {
        $employees = Employee::withoutGlobalScope('company')
            ->with(['company:id,name', 'department:id,name'])
            ->where(function ($q) {
                $q->where(function ($inner) {
                    $inner->where('designation', 'LIKE', '%Manager%')
                        ->orWhere('designation', 'LIKE', '%HR%')
                        ->orWhere('designation', 'LIKE', '%Human Resource%')
                        ->orWhere('designation', 'LIKE', '%Supervisor%')
                        ->orWhere('designation', 'LIKE', '%Lead%')
                        ->orWhere('designation', 'LIKE', '%Head%')
                        ->orWhere('designation', 'LIKE', '%Director%')
                        ->orWhere('designation', 'LIKE', '%COO%')
                        ->orWhereIn('role', ['admin', 'hr', 'manager', 'branch-manager']);
                })->orWhereHas('user', function ($uq) {
                    $uq->whereIn('role', ['admin', 'hr', 'manager', 'branch-manager'])
                        ->orWhereHas('roles', function ($rq) {
                            $rq->whereIn('slug', ['admin', 'hr', 'manager', 'branch-manager']);
                        });
                });
            })
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'designation', 'company_id', 'department_id', 'role']);

        $existingIds = $employees->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();

        $mgmtUsers = User::query()
            ->where(function ($q) {
                $q->whereIn('role', ['admin', 'hr', 'manager', 'branch-manager'])
                    ->orWhereHas('roles', function ($rq) {
                        $rq->whereIn('slug', ['admin', 'hr', 'manager', 'branch-manager']);
                    });
            })
            ->where(function ($q) use ($existingIds) {
                $q->whereNull('employee_id');
                if (!empty($existingIds)) {
                    $q->orWhereNotIn('employee_id', $existingIds);
                }
            })
            ->get(['id', 'name', 'role', 'employee_id', 'company_id']);

        $companyIds = $mgmtUsers->pluck('company_id')->filter()->unique()->values();
        $companies = $companyIds->isEmpty()
            ? collect()
            : Company::withoutGlobalScope('company')->whereIn('id', $companyIds)->get(['id', 'name'])->keyBy('id');

        foreach ($mgmtUsers as $user) {
            if ($user->employee_id && in_array((int) $user->employee_id, $existingIds, true)) {
                continue;
            }

            $company = $user->company_id ? $companies->get($user->company_id) : null;
            $employees->push((object) [
                'id' => $user->employee_id ?: null,
                'name' => $user->name,
                'designation' => $user->role ? ucwords(str_replace('-', ' ', $user->role)) : 'Manager',
                'company_id' => $user->company_id,
                'department_id' => null,
                'role' => $user->role,
                'company' => $company,
            ]);
        }

        return $employees->unique(function ($item) {
            if (!empty($item->id) && is_numeric($item->id)) {
                return 'id:' . $item->id;
            }
            return 'name:' . strtolower((string) $item->name);
        })->values();
    }

    private function getConstants()
    {
        // Fetch dynamic options
        $options = \App\Models\DropdownOption::where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('value')
            ->get()
            ->groupBy('category')
            ->map(function ($group) {
                return $group->pluck('value')->values()->toArray();
            });

        return [
            'genders' => !empty($options['Gender']) ? $options['Gender'] : ['Male', 'Female'],
            'marital_statuses' => !empty($options['Marital Status']) ? $options['Marital Status'] : ['Single', 'Married', 'Divorced', 'Widowed', 'Separated'],
            'designations' => !empty($options['Designation']) ? $options['Designation'] : [
                'Owner / Founder',
                'Chief Operating Officer',
                'Founder / CEO',
                'General Manager',
                'HR Manager',
                'HR Executive',
                'Branch Manager',
                'Operations Manager',
                'Department Head',
                'Supervisor / Team Lead',
                'Receptionist / Front Desk',
                'Accountant',
                'Administrative Assistant',
                'Sales Executive',
                'Office Assistant / Helper',
            ],
            'visa_types' => !empty($options['Visa Type']) ? $options['Visa Type'] : ['Work Visa', 'Visit Visa', 'Family Visa', 'Business Visa'],
            'visa_designations' => !empty($options['Visa Designation']) ? $options['Visa Designation'] : ['Manager', 'Engineer', 'Technician', 'Laborer', 'Driver', 'Accountant', 'Sales'],
            'employee_categories' => !empty($options['Employee Category']) ? $options['Employee Category'] : ['Permanent', 'Contract', 'Probation', 'Intern'],
            'contract_durations' => !empty($options['Contract Duration']) ? $options['Contract Duration'] : ['1 Year', '2 Years', '3 Years', '5 Years', 'Unlimited'],
            'exit_statuses' => !empty($options['Exit Status']) ? $options['Exit Status'] : ['Resigned', 'Terminated', 'End of Contract', 'Absconded'],
            'payment_types' => !empty($options['Payment Type']) ? $options['Payment Type'] : ['Bank Transfer', 'Cash', 'Cheque'],
            'leave_statuses' => !empty($options['Leave Status']) ? $options['Leave Status'] : ['Available', 'On Leave', 'Unpaid Leave'],
            'shifts' => !empty($options['Shift']) ? $options['Shift'] : ['Morning', 'Evening', 'Night', 'General'],
            // A non-persisted sample of the code that will be auto generated,
            // so the form can show the real format (<PREFIX><8 digits>).
            'employee_code_preview' => Employee::codePreview(),
            'employee_code_prefix' => Employee::codePrefix(),
            'probation_duration_months' => Employee::defaultProbationMonths(),
        ];
    }



    private function createIdentityDocument($employee, $type, $path, $expiryDate = null, $category = 'Identity')
    {
        $docType = DocumentType::firstOrCreate(
            ['name' => $type],
            ['category' => $category, 'is_active' => true]
        );

        EmployeeDocument::updateOrCreate(
            [
                'employee_id' => $employee->id,
                'document_type_id' => $docType->id,
            ],
            [
                'document_name' => $type . ' - ' . ($employee->name),
                'file_path' => $path,
                'file_type' => pathinfo($path, PATHINFO_EXTENSION),
                'file_size' => Storage::disk('public')->exists($path) ? Storage::disk('public')->size($path) : 0,
                'expiry_date' => $expiryDate,
                'uploaded_by' => auth()->id(),
            ]
        );
    }

    public function bulkTransfer(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('edit-employees')) {
            abort(403, 'Unauthorized. You do not have permission to transfer employees.');
        }

        $validated = $request->validate([
            'employee_ids' => 'required|array|min:1',
            'employee_ids.*' => 'exists:employees,id',
            'company_id' => 'required|exists:companies,id',
            'department_id' => 'required|exists:departments,id',
        ]);

        DB::beginTransaction();
        try {
            // Multi-tenancy check for target company
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            if (!$user->isAdmin() && !$assignedCompanyIds->contains((int)$validated['company_id'])) {
                abort(403, 'Unauthorized. You can only transfer employees to an authorized branch.');
            }

            // Verify all employees being transferred belong to the user's branch or report to user
            if (!$user->isAdmin()) {
                $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
                $unauthorizedCount = Employee::withoutGlobalScope('company')
                    ->whereIn('id', $validated['employee_ids'])
                    ->where(function ($q) use ($assignedCompanyIds, $subordinateIds) {
                        $q->whereNotIn('company_id', $assignedCompanyIds);
                        if ($subordinateIds->isNotEmpty()) {
                            $q->whereNotIn('id', $subordinateIds);
                        }
                    })
                    ->count();
                if ($unauthorizedCount > 0) {
                    abort(403, 'Unauthorized. One or more selected employees belong to another branch.');
                }
            }

            // Verify department belongs to company (supports both direct company_id and pivot)
            $department = Department::where('id', $validated['department_id'])
                ->where(function ($q) use ($validated) {
                    $q->where('company_id', $validated['company_id'])
                      ->orWhereHas('companies', function ($sub) use ($validated) {
                          $sub->where('companies.id', $validated['company_id']);
                      });
                })
                ->first();

            if (!$department) {
                DB::rollBack();
                return back()->withErrors(['department_id' => 'The selected department does not belong to the selected branch.']);
            }

            Employee::whereIn('id', $validated['employee_ids'])->update([
                'company_id' => $validated['company_id'],
                'department_id' => $validated['department_id'],
            ]);

            // Transfer future shift rosters to the new company
            \App\Models\ShiftRoster::whereIn('employee_id', $validated['employee_ids'])
                ->where('week_start', '>=', now()->startOfWeek()->toDateString())
                ->update(['company_id' => $validated['company_id']]);

            DB::commit();

            return back()->with('success', count($validated['employee_ids']) . ' employees transferred successfully.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('Error generating bulk transfer:', ['error' => $e->getMessage()]);
            return back()->withErrors(['error' => 'Failed to transfer employees: ' . $e->getMessage()]);
        }
    }

    /**
     * Export employees to styled Excel (.xlsx) based on current filters
     */
    public function export(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('view-employees')) {
            abort(403, 'Unauthorized.');
        }

        try {
            $query = Employee::with(['company', 'department', 'user.roles']);

            // Multi-tenancy scoping
            if (!$user->isAdmin()) {
                $assignedCompanyIds = $user->getAssignedCompanyIds();
                if ($request->filled('company_id')) {
                    if (!$assignedCompanyIds->contains((int) $request->company_id)) {
                        abort(403, 'Unauthorized.');
                    }
                    $query->where('company_id', $request->company_id);
                } elseif ($assignedCompanyIds->isNotEmpty()) {
                    $query->whereIn('company_id', $assignedCompanyIds);
                } else {
                    $query->whereRaw('1 = 0');
                }
            } elseif ($request->has('company_id') && $request->company_id) {
                $query->where('company_id', $request->company_id);
            }

            if ($request->has('department_id') && $request->department_id) {
                $query->where('department_id', $request->department_id);
            }

            if ($request->has('search') && $request->search) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('employee_code', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('mobile', 'like', "%{$search}%")
                        ->orWhere('designation', 'like', "%{$search}%");
                });
            }

            if ($request->has('status') && $request->status) {
                if ($request->status === 'active') {
                    $query->active();
                } elseif ($request->status === 'inactive') {
                    $query->inactive();
                } elseif ($request->status === 'waiting') {
                    $query->pendingOnboarding();
                }
            }

            if ($request->query('filter') === 'new_hires' || $request->query('status') === 'new_hires') {
                $threeMonthsAgo = now()->copy()->subMonths(3)->startOfDay()->toDateString();
                $today = now()->copy()->endOfDay()->toDateString();
                $query->whereNotNull('joined_date')
                    ->where('joined_date', '>=', $threeMonthsAgo)
                    ->where('joined_date', '<=', $today);
            }

            $categoryFilter = $request->query('category');
            if ($categoryFilter && in_array($categoryFilter, ['Permanent', 'Contract', 'Probation', 'Intern'], true)) {
                $query->where('employee_category', $categoryFilter);
            }

            $employees = $query->orderBy('name')->get();

            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Employees Directory');

            // Column definitions
            $columns = [
                'Employee Code',
                'Full Name',
                'Branch / Company',
                'Department',
                'Designation',
                'System Role',
                'Mobile',
                'Email',
                'Gender',
                'DOB',
                'Nationality',
                'Marital Status',
                'Sponsor',
                'Basic Salary',
                'Overtime Eligibility',
                'Reported To',
                'Joined Date',
                'Rejoined Date',
                'Shift',
                'Visa Type',
                'Visa Designation',
                'Employee Category',
                'Contract Duration',
                'Exit Status',
                'Exit Date',
                'Exit Reason',
                'Payment Type',
                'Leave Status',
                'Status',
                'Passport Number',
                'Passport Expiry Date',
                'QID Number',
                'QID Expiry Date',
                'Health Card Number',
                'Health Card Expiry Date',
                'Contract Issue Date',
                'Contract Expiry Date',
            ];

            // Format Header Row
            $sheet->getRowDimension(1)->setRowHeight(32);
            foreach ($columns as $idx => $colName) {
                $colLetter = Coordinate::stringFromColumnIndex($idx + 1);
                $sheet->setCellValue($colLetter . '1', $colName);
            }

            $lastColLetter = Coordinate::stringFromColumnIndex(count($columns));

            // Style Header Row (Deep Slate/Indigo, Bold White, Centered)
            $sheet->getStyle("A1:{$lastColLetter}1")->applyFromArray([
                'font' => [
                    'bold' => true,
                    'color' => ['rgb' => 'FFFFFF'],
                    'size' => 11,
                    'name' => 'Segoe UI',
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '1E293B'],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                    'wrapText' => false,
                ],
                'borders' => [
                    'bottom' => [
                        'borderStyle' => Border::BORDER_MEDIUM,
                        'color' => ['rgb' => '0F172A'],
                    ],
                ],
            ]);

            $fmtDate = function ($val) {
                if (!$val) return '';
                if ($val instanceof \Carbon\Carbon || $val instanceof \DateTimeInterface) {
                    return $val->format('Y-m-d');
                }
                try {
                    return \Carbon\Carbon::parse($val)->format('Y-m-d');
                } catch (\Throwable $e) {
                    return (string)$val;
                }
            };

            // Legacy `employees.department` is a string column that shares its
            // name with the department() relation. Property access returns the
            // string, so `->name` throws "Attempt to read property name on string".
            $relatedName = function ($model, string $relation): string {
                if (!$model) {
                    return '';
                }
                if ($model->relationLoaded($relation)) {
                    $related = $model->getRelation($relation);
                    if (is_object($related)) {
                        return (string) ($related->name ?? '');
                    }
                }
                $raw = $model->getAttributes()[$relation] ?? null;
                return is_string($raw) ? $raw : '';
            };

            $rowNum = 2;
            foreach ($employees as $emp) {
                $roleName = '';
                $userAccount = $emp->relationLoaded('user') ? $emp->getRelation('user') : null;
                if (is_object($userAccount)) {
                    $roles = $userAccount->relationLoaded('roles') ? $userAccount->getRelation('roles') : null;
                    $firstRole = (is_object($roles) && method_exists($roles, 'first')) ? $roles->first() : null;
                    if (is_object($firstRole)) {
                        $roleName = (string) ($firstRole->name ?? '');
                    } elseif (is_string($firstRole)) {
                        $roleName = $firstRole;
                    } else {
                        $legacyRole = $userAccount->getAttributes()['role'] ?? ($emp->getAttributes()['role'] ?? '');
                        $roleName = is_string($legacyRole) ? $legacyRole : '';
                    }
                } else {
                    $legacyRole = $emp->getAttributes()['role'] ?? '';
                    $roleName = is_string($legacyRole) ? $legacyRole : '';
                }

                $rowData = [
                    $emp->employee_code,
                    $emp->name,
                    $relatedName($emp, 'company'),
                    $relatedName($emp, 'department'),
                    $emp->designation,
                    $roleName,
                    $emp->mobile,
                    $emp->email,
                    $emp->gender,
                    $fmtDate($emp->dob),
                    $emp->nationality,
                    $emp->marital_status,
                    $emp->sponsor,
                    $emp->basic_salary ? (float)$emp->basic_salary : 0,
                    $emp->no_overtime ? 'Excluded' : 'Eligible',
                    $emp->reported_to,
                    $fmtDate($emp->joined_date),
                    $fmtDate($emp->rejoined_date),
                    $emp->shift,
                    $emp->visa_type,
                    $emp->visa_designation,
                    $emp->employee_category,
                    $emp->contract_duration,
                    $emp->exit_status,
                    $fmtDate($emp->exit_date),
                    $emp->exit_reason,
                    $emp->payment_type,
                    $emp->leave_status,
                    $emp->manual_status ?: ($emp->is_active ? 'active' : 'inactive'),
                    $emp->passport_number,
                    $fmtDate($emp->passport_expiry_date),
                    $emp->qid_number,
                    $fmtDate($emp->qid_expiry_date),
                    $emp->health_card_number,
                    $fmtDate($emp->health_card_expiry_date),
                    $fmtDate($emp->contract_issue_date),
                    $fmtDate($emp->contract_expiry_date),
                ];

                $sheet->getRowDimension($rowNum)->setRowHeight(22);
                foreach ($rowData as $cIdx => $val) {
                    $cLetter = Coordinate::stringFromColumnIndex($cIdx + 1);
                    $sheet->setCellValue($cLetter . $rowNum, $val);
                }

                // Alternating zebra row colors
                $bgColor = ($rowNum % 2 === 0) ? 'FFFFFF' : 'F8FAFC';
                $sheet->getStyle("A{$rowNum}:{$lastColLetter}{$rowNum}")->applyFromArray([
                    'font' => [
                        'size' => 10,
                        'name' => 'Segoe UI',
                        'color' => ['rgb' => '334155'],
                    ],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => $bgColor],
                    ],
                    'alignment' => [
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => 'E2E8F0'],
                        ],
                    ],
                ]);

                // Specific alignments
                $sheet->getStyle("A{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("I{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("J{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("M{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                $sheet->getStyle("M{$rowNum}")->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->getStyle("O{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("P{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("Q{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("Y{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                $rowNum++;
            }

            // Auto-fit column widths
            foreach (range(1, count($columns)) as $colIdx) {
                $colLetter = Coordinate::stringFromColumnIndex($colIdx);
                $sheet->getColumnDimension($colLetter)->setAutoSize(true);
            }

            // Freeze top header row
            $sheet->freezePane('A2');

            $filename = "employees_export_" . now()->format('Ymd_His') . ".xlsx";

            return response()->streamDownload(function () use ($spreadsheet) {
                $writer = new Xlsx($spreadsheet);
                $writer->save('php://output');
            }, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'max-age=0',
                'Pragma' => 'public',
            ]);
        } catch (\Throwable $e) {
            \Log::error('Error exporting employees:', ['error' => $e->getMessage()]);
            return back()->withErrors(['error' => 'Failed to export employees: ' . $e->getMessage()]);
        }
    }

    /**
     * Download styled sample Excel template for employee import
     */
    public function downloadTemplate()
    {
        try {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Template');

            $columns = [
                'Employee Code',
                'Full Name',
                'Branch / Company',
                'Department',
                'Designation',
                'System Role',
                'Mobile',
                'Email',
                'Gender',
                'DOB',
                'Nationality',
                'Marital Status',
                'Sponsor',
                'Basic Salary',
                'Reported To',
                'Joined Date',
                'Shift',
                'Visa Type',
                'Visa Designation',
                'Employee Category',
                'Contract Duration',
                'Payment Type',
                'Passport Number',
                'QID Number',
            ];

            // Format Header Row
            $sheet->getRowDimension(1)->setRowHeight(32);
            foreach ($columns as $idx => $colName) {
                $colLetter = Coordinate::stringFromColumnIndex($idx + 1);
                $sheet->setCellValue($colLetter . '1', $colName);
            }

            $lastColLetter = Coordinate::stringFromColumnIndex(count($columns));

            // Style Header Row (Deep Blue/Slate, Bold White)
            $sheet->getStyle("A1:{$lastColLetter}1")->applyFromArray([
                'font' => [
                    'bold' => true,
                    'color' => ['rgb' => 'FFFFFF'],
                    'size' => 11,
                    'name' => 'Segoe UI',
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '1E293B'],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
                'borders' => [
                    'bottom' => [
                        'borderStyle' => Border::BORDER_MEDIUM,
                        'color' => ['rgb' => '0F172A'],
                    ],
                ],
            ]);

            $samples = [
                [
                    'EMP-001',
                    'Jane Doe',
                    'Main Company Branch',
                    'Human Resources',
                    'HR Executive',
                    'employee',
                    '+97412345678',
                    'jane.doe@example.com',
                    'Female',
                    '1995-05-15',
                    'Qatari',
                    'Company Sponsor',
                    4500,
                    'HR Manager',
                    '2024-01-10',
                    'Morning',
                    'Work Visa',
                    'Technician',
                    'Permanent',
                    '2 Years',
                    'Bank Transfer',
                    'N12345678',
                    '29500000001',
                ],
                [
                    'EMP-002',
                    'Ahmed Ali',
                    'Main Company Branch',
                    'Management',
                    'HR Manager',
                    'hr',
                    '+97487654321',
                    'ahmed.ali@example.com',
                    'Male',
                    '1990-08-20',
                    'Qatari',
                    'Company Sponsor',
                    8000,
                    'Founder / CEO',
                    '2023-06-01',
                    'General',
                    'Work Visa',
                    'Manager',
                    'Permanent',
                    '3 Years',
                    'Bank Transfer',
                    'P87654321',
                    '29000000002',
                ]
            ];

            $rowNum = 2;
            foreach ($samples as $row) {
                $sheet->getRowDimension($rowNum)->setRowHeight(22);
                foreach ($row as $cIdx => $val) {
                    $cLetter = Coordinate::stringFromColumnIndex($cIdx + 1);
                    $sheet->setCellValue($cLetter . $rowNum, $val);
                }

                $bgColor = ($rowNum % 2 === 0) ? 'FFFFFF' : 'F8FAFC';
                $sheet->getStyle("A{$rowNum}:{$lastColLetter}{$rowNum}")->applyFromArray([
                    'font' => [
                        'size' => 10,
                        'name' => 'Segoe UI',
                        'color' => ['rgb' => '334155'],
                    ],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => $bgColor],
                    ],
                    'alignment' => [
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => 'E2E8F0'],
                        ],
                    ],
                ]);

                $sheet->getStyle("A{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("I{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("J{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("M{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                $sheet->getStyle("M{$rowNum}")->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->getStyle("O{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                $rowNum++;
            }

            // Auto-fit column widths
            foreach (range(1, count($columns)) as $colIdx) {
                $colLetter = Coordinate::stringFromColumnIndex($colIdx);
                $sheet->getColumnDimension($colLetter)->setAutoSize(true);
            }

            $sheet->freezePane('A2');

            $filename = "employee_import_template.xlsx";

            return response()->streamDownload(function () use ($spreadsheet) {
                $writer = new Xlsx($spreadsheet);
                $writer->save('php://output');
            }, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'max-age=0',
                'Pragma' => 'public',
            ]);
        } catch (\Throwable $e) {
            \Log::error('Error generating template:', ['error' => $e->getMessage()]);
            return back()->withErrors(['error' => 'Failed to download template: ' . $e->getMessage()]);
        }
    }

    /**
     * Import employees from uploaded Excel (.xlsx, .xls) or CSV file
     */
    public function import(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('create-employees')) {
            abort(403, 'Unauthorized. You do not have permission to import employees.');
        }

        $request->validate([
            // SECURITY: Restrict to legitimate spreadsheet/CSV MIME types only.
            // Without `mimes`, any file (e.g. PHP script) could be uploaded
            // and potentially executed if moved to a public location.
            'file' => [
                'required',
                'file',
                'max:15360', // 15 MB
                'mimes:xlsx,xls,csv,txt',
            ],
            'company_id' => 'nullable|exists:companies,id',
        ], [
            'file.mimes' => 'Only Excel (.xlsx, .xls) or CSV (.csv) files are allowed for import.',
            'file.max'   => 'Import file must not exceed 15 MB.',
        ]);

        $defaultCompanyId = $request->input('company_id');
        if (!$user->isAdmin() && $user->employee_id && $user->employee) {
            $defaultCompanyId = $user->employee->company_id;
        }

        $file = $request->file('file');
        $realPath = $file->getRealPath();

        // SECURITY FIX (CRIT-03): never use IOFactory::load() on a user supplied
        // file.
        //
        // IOFactory::load() auto-detects the reader by trying EVERY registered
        // reader until one claims the file (IOFactory::createReaderForFile()).
        // That set includes the Xml, Html and Gnumeric readers, and those
        // readers resolve the "filename" as a URL - the Xml reader calls
        // file_get_contents($filename) directly. A crafted upload can therefore
        // make the server issue outbound HTTP requests (SSRF against internal
        // services and cloud metadata) or read local files. This is
        // CVE-2026-34084 (advisory PKSA-8cfg-tzhf-fr83), and the installed
        // phpoffice/phpspreadsheet 5.4.0 is inside the affected range.
        //
        // The fix is structural: an explicit reader is instantiated here, so
        // only the three intended formats can ever be parsed. The dangerous
        // readers are not "filtered out" - they are never constructed.
        $reader = $this->makeSpreadsheetReader($file);

        if ($reader === null) {
            return back()->withErrors([
                'file' => 'Only Excel (.xlsx, .xls) or CSV (.csv) files are allowed for import.',
            ]);
        }

        try {
            $spreadsheet = $reader->load($realPath);
            $sheet = $spreadsheet->getActiveSheet();
            $allRows = $sheet->toArray(null, true, true, false);
        } catch (\Throwable $e) {
            \Log::error('Spreadsheet Load Error: ' . $e->getMessage());
            return back()->withErrors(['file' => 'Unable to read the uploaded file. Please ensure it is a valid Excel or CSV file.']);
        }

        if (empty($allRows) || count($allRows) < 2) {
            return back()->withErrors(['file' => 'The uploaded file contains no data rows.']);
        }

        // SECURITY FIX (HIGH-06): bound the number of rows that are parsed.
        //
        // The 15 MB upload limit is NOT a bound on the decompressed / expanded
        // size of a workbook. A crafted spreadsheet can declare millions of
        // rows in its dimension metadata and make the reader allocate and
        // serialise them (CVE-2026-40902, CVE-2026-40863), or contain a
        // self-referencing sector chain that loops forever (CVE-2026-59933).
        // Either way a single upload can exhaust the memory or the CPU of a
        // PHP worker. The cap is applied immediately after the load, before a
        // single row is written to the database.
        if (count($allRows) > self::MAX_IMPORT_ROWS) {
            \Log::warning('Employee import rejected: row count ' . count($allRows) . ' exceeds limit ' . self::MAX_IMPORT_ROWS);

            return back()->withErrors([
                'file' => 'The uploaded file contains too many rows. The maximum is ' . self::MAX_IMPORT_ROWS . ' data rows.',
            ]);
        }

        // Header mapping
        $rawHeader = array_shift($allRows);
        $cleanHeader = array_map(function ($h) {
            return strtolower(trim(preg_replace('/[\x00-\x1F\x80-\xFF]/', '', (string)$h)));
        }, $rawHeader);

        $findCol = function (array $aliases) use ($cleanHeader) {
            foreach ($aliases as $alias) {
                $idx = array_search(strtolower(trim($alias)), $cleanHeader);
                if ($idx !== false) return $idx;
            }
            return false;
        };

        $colMap = [
            'code' => $findCol(['employee code', 'code', 'emp code', 'employee_code', 'id']),
            'name' => $findCol(['full name', 'name', 'employee name', 'fullname']),
            'branch' => $findCol(['branch / Company', 'branch', 'Company', 'company', 'company name']),
            'department' => $findCol(['department', 'dept', 'department name']),
            'designation' => $findCol(['designation', 'job title', 'title', 'position']),
            'role' => $findCol(['system role', 'role', 'user role']),
            'mobile' => $findCol(['mobile', 'phone', 'mobile number', 'contact']),
            'email' => $findCol(['email', 'email address', 'e-mail']),
            'gender' => $findCol(['gender', 'sex']),
            'dob' => $findCol(['dob', 'date of birth', 'birth date']),
            'nationality' => $findCol(['nationality', 'country']),
            'marital_status' => $findCol(['marital status', 'marital_status', 'marital']),
            'sponsor' => $findCol(['sponsor', 'sponsorship']),
            'basic_salary' => $findCol(['basic salary', 'salary', 'basic_salary', 'basic']),
            'reported_to' => $findCol(['reported to', 'reporting manager', 'manager', 'reports to']),
            'joined_date' => $findCol(['joined date', 'joining date', 'hire date', 'joined_date']),
            'rejoined_date' => $findCol(['rejoined date', 'rejoining date']),
            'shift' => $findCol(['shift', 'work shift']),
            'visa_type' => $findCol(['visa type', 'visa_type']),
            'visa_designation' => $findCol(['visa designation', 'visa_designation']),
            'employee_category' => $findCol(['employee category', 'category', 'type']),
            'contract_duration' => $findCol(['contract duration', 'contract_duration', 'duration']),
            'exit_status' => $findCol(['exit status', 'exit_status']),
            'exit_date' => $findCol(['exit date', 'exit_date', 'last working day']),
            'exit_reason' => $findCol(['exit reason', 'exit_reason', 'reason for exit']),
            'payment_type' => $findCol(['payment type', 'payment_type', 'payment method']),
            'leave_status' => $findCol(['leave status', 'leave_status']),
            'status' => $findCol(['status', 'manual_status', 'active status']),
            'passport_number' => $findCol(['passport number', 'passport_number', 'passport']),
            'passport_expiry_date' => $findCol(['passport expiry date', 'passport expiry', 'passport_expiry_date']),
            'qid_number' => $findCol(['qid number', 'qid', 'qid_number', 'qatar id', 'national id']),
            'qid_expiry_date' => $findCol(['qid expiry date', 'qid expiry', 'qid_expiry_date']),
            'health_card_number' => $findCol(['health card number', 'health card', 'health_card_number']),
            'health_card_expiry_date' => $findCol(['health card expiry date', 'health_card_expiry_date']),
            'contract_issue_date' => $findCol(['contract issue date', 'contract_issue_date']),
            'contract_expiry_date' => $findCol(['contract expiry date', 'contract_expiry_date']),
        ];

        if ($colMap['name'] === false) {
            return back()->withErrors(['file' => 'File must include a "Full Name" or "Name" column header.']);
        }

        $imported = 0;
        $updated = 0;
        $rowNum = 1;

        $companies = Company::all();
        $roles = Role::where('is_active', true)->get();

        DB::beginTransaction();
        try {
            foreach ($allRows as $row) {
                $rowNum++;
                if (empty(array_filter($row, function($v) { return $v !== null && $v !== ''; }))) continue;

                $getVal = function ($key) use ($colMap, $row) {
                    if ($colMap[$key] !== false && isset($row[$colMap[$key]])) {
                        $val = $row[$colMap[$key]];
                        return is_string($val) ? trim($val) : $val;
                    }
                    return null;
                };

                $name = $getVal('name');
                if (!$name) continue;

                // Resolve company/branch
                $branchName = (string)$getVal('branch');
                $companyId = $defaultCompanyId;
                if ($branchName) {
                    $matchedCompany = $companies->first(function ($c) use ($branchName) {
                        return strcasecmp($c->name, $branchName) === 0 || (string)$c->id === $branchName;
                    });
                    if ($matchedCompany) {
                        $companyId = $matchedCompany->id;
                    }
                }

                if (!$companyId && $companies->isNotEmpty()) {
                    $companyId = $companies->first()->id;
                }

                // Resolve department
                $deptName = (string)$getVal('department');
                $departmentId = null;
                if ($deptName && $companyId) {
                    $dept = Department::where('name', $deptName)->first();
                    if (!$dept) {
                        $dept = Department::create([
                            'name' => $deptName,
                            'company_id' => $companyId,
                            'status' => 'active',
                        ]);
                    }
                    $departmentId = $dept->id;
                }

                // Resolve code
                $code = $getVal('code');
                if (empty($code)) {
                    $code = Employee::generateCode($companyId);
                }

                // Parse dates helper
                $parseDate = function ($val) {
                    if (!$val) return null;
                    try {
                        return \Carbon\Carbon::parse($val)->format('Y-m-d');
                    } catch (\Throwable $e) {
                        return null;
                    }
                };

                $data = [
                    'name' => $name,
                    'company_id' => $companyId,
                    'department_id' => $departmentId,
                    'designation' => $getVal('designation'),
                    'mobile' => $getVal('mobile') ?: null,
                    'email' => $getVal('email') ?: null,
                    'gender' => $getVal('gender'),
                    'dob' => $parseDate($getVal('dob')),
                    'nationality' => $getVal('nationality'),
                    'marital_status' => $getVal('marital_status') ?: null,
                    'sponsor' => $getVal('sponsor'),
                    'basic_salary' => is_numeric($getVal('basic_salary')) ? $getVal('basic_salary') : 0,
                    'reported_to' => $getVal('reported_to'),
                    'joined_date' => $parseDate($getVal('joined_date')) ?: now()->format('Y-m-d'),
                    'rejoined_date' => $parseDate($getVal('rejoined_date')),
                    'shift' => $getVal('shift') ?: 'Morning',
                    'visa_type' => $getVal('visa_type') ?: 'Work Visa',
                    'visa_designation' => $getVal('visa_designation'),
                    'employee_category' => $getVal('employee_category') ?: 'Permanent',
                    'contract_duration' => $getVal('contract_duration') ?: '2 Years',
                    'exit_status' => $getVal('exit_status'),
                    'exit_date' => $parseDate($getVal('exit_date')),
                    'exit_reason' => $getVal('exit_reason') ?: null,
                    'payment_type' => $getVal('payment_type') ?: 'Bank Transfer',
                    'leave_status' => $getVal('leave_status') ?: 'Available',
                    'manual_status' => $getVal('status') ?: 'active',
                    'passport_number' => $getVal('passport_number') ?: null,
                    'passport_expiry_date' => $parseDate($getVal('passport_expiry_date')),
                    'qid_number' => $getVal('qid_number') ?: null,
                    'qid_expiry_date' => $parseDate($getVal('qid_expiry_date')),
                    'health_card_number' => $getVal('health_card_number') ?: null,
                    'health_card_expiry_date' => $parseDate($getVal('health_card_expiry_date')),
                    'contract_issue_date' => $parseDate($getVal('contract_issue_date')),
                    'contract_expiry_date' => $parseDate($getVal('contract_expiry_date')),
                ];

                // Check existing by employee_code or email
                $existingEmployee = Employee::where('employee_code', $code)->first();
                if (!$existingEmployee && !empty($data['email'])) {
                    $existingEmployee = Employee::where('email', $data['email'])->first();
                }

                if ($existingEmployee) {
                    $existingEmployee->update($data);
                    $employee = $existingEmployee;
                    $updated++;
                } else {
                    $data['employee_code'] = $code;
                    $employee = Employee::create($data);
                    $imported++;
                }

                // Handle system role & user account creation if role and email specified
                $roleSlug = strtolower(trim((string)$getVal('role')));
                if ($employee->email && $roleSlug) {
                    $matchedRole = $roles->first(function ($r) use ($roleSlug) {
                        return strcasecmp($r->slug, $roleSlug) === 0 || strcasecmp($r->name, $roleSlug) === 0;
                    });

                    $userAccount = User::where('email', $employee->email)->first();
                    if (!$userAccount) {
                        $userAccount = User::create([
                            'name' => $employee->name,
                            'email' => $employee->email,
                            'password' => bcrypt('password123'),
                            'employee_id' => $employee->id,
                            'company_id' => $companyId,
                            'role' => $matchedRole ? $matchedRole->slug : 'employee',
                        ]);
                    } else {
                        $userAccount->update([
                            'name' => $employee->name,
                            'employee_id' => $employee->id,
                            'company_id' => $companyId,
                            'role' => $matchedRole ? $matchedRole->slug : $userAccount->role,
                        ]);
                    }

                    if ($matchedRole) {
                        $userAccount->roles()->syncWithoutDetaching([$matchedRole->id]);
                    }
                }
            }

            DB::commit();

            $msg = "Import completed successfully: {$imported} new employees created, {$updated} existing employees updated.";
            return back()->with('success', $msg);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('Employee Import error: ' . $e->getMessage());
            return back()->withErrors(['file' => 'Import failed on row ' . $rowNum . ': ' . $e->getMessage()]);
        }
    }

    /**
     * Unlock and reactivate a separated/inactive employee profile (Admin & HR only).
     */
    public function unlockProfile(Request $request, Employee $employee)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('edit-employees')) {
            abort(403, 'Unauthorized. Only HR or Administrator can unlock an employee profile.');
        }

        if (!$user->isAdmin() && !$user->canManageEmployee($employee, 'edit') && !$user->canAccessCompany($employee->company_id)) {
            abort(403, 'Unauthorized. Employee does not belong to your assigned branch.');
        }

        DB::transaction(function () use ($employee) {
            $employee->update([
                'manual_status' => 'active',
                'exit_status'   => null,
                'exit_date'     => null,
                'exit_reason'   => null,
            ]);
        });

        return back()->with('success', "Employee {$employee->name}'s profile has been unlocked and reactivated.");
    }
}
