<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Role;
use App\Models\Permission;
use App\Models\User;

class RolePermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Create default roles
        $adminRole = Role::updateOrCreate(
            ['slug' => 'admin'],
            [
                'name' => 'Administrator',
                'description' => 'Full system access with all permissions',
                'is_active' => true,
            ]
        );

        $hrRole = Role::updateOrCreate(
            ['slug' => 'hr'],
            [
                'name' => 'Human Resource Manager',
                'description' => 'HR management access',
                'is_active' => true,
            ]
        );

        $managerRole = Role::updateOrCreate(
            ['slug' => 'manager'],
            [
                'name' => 'Manager',
                'description' => 'Management and reporting access',
                'is_active' => true,
            ]
        );

        $financeRole = Role::updateOrCreate(
            ['slug' => 'finance'],
            [
                'name' => 'Finance & Payroll Approver',
                'description' => 'Finance, payroll review, approval, and accounting access',
                'is_active' => true,
            ]
        );

        $employeeRole = Role::updateOrCreate(
            ['slug' => 'employee'],
            [
                'name' => 'Employee',
                'description' => 'Basic employee access',
                'is_active' => true,
            ]
        );

        // Create permissions by module
        $permissions = [
            // Employee Module
            ['name' => 'View Employees', 'slug' => 'view-employees', 'module' => 'employee', 'description' => 'Can view employee list'],
            ['name' => 'View Employee Salary', 'slug' => 'view-employee-salary', 'module' => 'employee', 'description' => 'Can view employee salary details and salary tab on profile'],
            ['name' => 'Edit Employee Salary', 'slug' => 'edit-employee-salary', 'module' => 'employee', 'description' => 'Can edit employee salary details and structures in create/edit screens'],
            ['name' => 'Approve Salary Modifications', 'slug' => 'approve-salary-modifications', 'module' => 'employee', 'description' => 'Can review, approve, or reject pending employee salary modification requests'],
            ['name' => 'Create Employees', 'slug' => 'create-employees', 'module' => 'employee', 'description' => 'Can create new employees'],
            ['name' => 'Edit Employees', 'slug' => 'edit-employees', 'module' => 'employee', 'description' => 'Can edit employee information'],
            ['name' => 'Manage Bulk Weekly Off', 'slug' => 'manage-bulk-weekly-off', 'module' => 'employee', 'description' => 'Can bulk assign and update weekly off days for multiple employees'],
            ['name' => 'Delete Employees', 'slug' => 'delete-employees', 'module' => 'employee', 'description' => 'Can delete employees'],

            // Attendance Module
            ['name' => 'View Attendance', 'slug' => 'view-attendance', 'module' => 'attendance', 'description' => 'Can view attendance records'],
            ['name' => 'View Live Attendance Feed', 'slug' => 'view-live-attendance', 'module' => 'attendance', 'description' => 'Can view real-time live attendance and break feed'],
            ['name' => 'Create Attendance', 'slug' => 'create-attendance', 'module' => 'attendance', 'description' => 'Can create attendance records'],
            ['name' => 'Edit Attendance', 'slug' => 'edit-attendance', 'module' => 'attendance', 'description' => 'Can edit attendance records'],
            ['name' => 'Delete Attendance', 'slug' => 'delete-attendance', 'module' => 'attendance', 'description' => 'Can delete attendance records'],

            // Shift Roster Module
            ['name' => 'View Shift Rosters', 'slug' => 'view-shift-rosters', 'module' => 'shift-roster', 'description' => 'Can view shift rosters'],
            ['name' => 'Create Shift Rosters', 'slug' => 'create-shift-rosters', 'module' => 'shift-roster', 'description' => 'Can create shift rosters'],
            ['name' => 'Edit Shift Rosters', 'slug' => 'edit-shift-rosters', 'module' => 'shift-roster', 'description' => 'Can edit shift rosters'],
            ['name' => 'Delete Shift Rosters', 'slug' => 'delete-shift-rosters', 'module' => 'shift-roster', 'description' => 'Can delete shift rosters'],
            ['name' => 'Manage Shift Rosters', 'slug' => 'manage-shift-rosters', 'module' => 'shift-roster', 'description' => 'Can manage shift rosters (bulk operations, export, email)'],
            ['name' => 'Approve Shift Rosters', 'slug' => 'approve-shift-rosters', 'module' => 'shift-roster', 'description' => 'Can approve or reject shift rosters before broadcast to employees'],
            ['name' => 'View Shift Roster Management', 'slug' => 'view-shift-roster-management', 'module' => 'shift-roster', 'description' => 'Can view shift roster management, approval status overview, and schedule audit details'],

            // Leave Module
            ['name' => 'View Leave Requests', 'slug' => 'view-leave-requests', 'module' => 'leave', 'description' => 'Can view leave requests'],
            ['name' => 'Create Leave Requests', 'slug' => 'create-leave-requests', 'module' => 'leave', 'description' => 'Can create leave requests'],
            ['name' => 'Approve Leave Requests', 'slug' => 'approve-leave-requests', 'module' => 'leave', 'description' => 'Can approve leave requests'],
            ['name' => 'Approve Leave Requests (Level 1 / Manager)', 'slug' => 'approve-leave-manager', 'module' => 'leave', 'description' => 'Can perform Level 1 (Manager) approval for branch or direct-report leave requests'],
            ['name' => 'Approve Leave Requests (Level 2 / HR Final)', 'slug' => 'approve-leave-hr', 'module' => 'leave', 'description' => 'Can perform Level 2 (Branch HR / Final) approval for branch leave requests'],
            ['name' => 'Reject Leave Requests', 'slug' => 'reject-leave-requests', 'module' => 'leave', 'description' => 'Can reject leave requests'],
            ['name' => 'Manage Leave Types', 'slug' => 'manage-leave-types', 'module' => 'leave', 'description' => 'Can manage leave types'],

            // Salary Module
            ['name' => 'View Salary Postings', 'slug' => 'view-salary-postings', 'module' => 'salary', 'description' => 'Can view salary postings'],
            ['name' => 'Create Salary Postings', 'slug' => 'create-salary-postings', 'module' => 'salary', 'description' => 'Can create salary postings'],
            ['name' => 'Edit Salary Postings', 'slug' => 'edit-salary-postings', 'module' => 'salary', 'description' => 'Can edit salary postings'],
            ['name' => 'Approve Salary Postings', 'slug' => 'approve-salary-postings', 'module' => 'salary', 'description' => 'Can approve salary postings'],
            ['name' => 'Manage Salary Components', 'slug' => 'manage-salary-components', 'module' => 'salary', 'description' => 'Can manage salary components'],

            // Loan & Advance Module
            ['name' => 'View Loans', 'slug' => 'view-loans', 'module' => 'loan', 'description' => 'Can view loans'],
            ['name' => 'Create Loans', 'slug' => 'create-loans', 'module' => 'loan', 'description' => 'Can create loans'],
            ['name' => 'Approve Loans', 'slug' => 'approve-loans', 'module' => 'loan', 'description' => 'Can approve loans'],
            ['name' => 'Disburse Loans', 'slug' => 'disburse-loans', 'module' => 'loan', 'description' => 'Can disburse loans'],
            ['name' => 'View Advances', 'slug' => 'view-advances', 'module' => 'loan', 'description' => 'Can view advances'],
            ['name' => 'Create Advances', 'slug' => 'create-advances', 'module' => 'loan', 'description' => 'Can create advances'],
            ['name' => 'Approve Advances', 'slug' => 'approve-advances', 'module' => 'loan', 'description' => 'Can approve advances'],

            // Training Module
            ['name' => 'View Trainings', 'slug' => 'view-trainings', 'module' => 'training', 'description' => 'Can view trainings'],
            ['name' => 'Create Trainings', 'slug' => 'create-trainings', 'module' => 'training', 'description' => 'Can create trainings'],
            ['name' => 'Edit Trainings', 'slug' => 'edit-trainings', 'module' => 'training', 'description' => 'Can edit trainings'],
            ['name' => 'Delete Trainings', 'slug' => 'delete-trainings', 'module' => 'training', 'description' => 'Can delete trainings'],
            ['name' => 'Assign Trainings', 'slug' => 'assign-trainings', 'module' => 'training', 'description' => 'Can assign trainings to employees'],

            // Training Assignment Module
            ['name' => 'View Training Assignments', 'slug' => 'view-training-assignments', 'module' => 'training-assignment', 'description' => 'Can view training assignments'],
            ['name' => 'Create Training Assignments', 'slug' => 'create-training-assignments', 'module' => 'training-assignment', 'description' => 'Can create training assignments'],
            ['name' => 'Edit Training Assignments', 'slug' => 'edit-training-assignments', 'module' => 'training-assignment', 'description' => 'Can edit training assignments'],
            ['name' => 'Update Training Assignment Status', 'slug' => 'update-training-assignment-status', 'module' => 'training-assignment', 'description' => 'Can update training assignment status'],

            // Task Module
            ['name' => 'View Tasks', 'slug' => 'view-tasks', 'module' => 'task', 'description' => 'Can view tasks'],
            ['name' => 'Create Tasks', 'slug' => 'create-tasks', 'module' => 'task', 'description' => 'Can create tasks'],
            ['name' => 'Edit Tasks', 'slug' => 'edit-tasks', 'module' => 'task', 'description' => 'Can edit tasks'],
            ['name' => 'Delete Tasks', 'slug' => 'delete-tasks', 'module' => 'task', 'description' => 'Can delete tasks'],
            ['name' => 'Assign Tasks', 'slug' => 'assign-tasks', 'module' => 'task', 'description' => 'Can assign tasks to employees'],

            // Task Assignment Module
            ['name' => 'View Task Assignments', 'slug' => 'view-task-assignments', 'module' => 'task-assignment', 'description' => 'Can view task assignments'],
            ['name' => 'Create Task Assignments', 'slug' => 'create-task-assignments', 'module' => 'task-assignment', 'description' => 'Can create task assignments'],
            ['name' => 'Edit Task Assignments', 'slug' => 'edit-task-assignments', 'module' => 'task-assignment', 'description' => 'Can edit task assignments'],

            // Grievance Module
            ['name' => 'View Grievances', 'slug' => 'view-grievances', 'module' => 'grievance', 'description' => 'Can view grievances'],
            ['name' => 'Create Grievances', 'slug' => 'create-grievances', 'module' => 'grievance', 'description' => 'Can create grievances'],
            ['name' => 'Manage Grievances', 'slug' => 'manage-grievances', 'module' => 'grievance', 'description' => 'Can manage grievances'],

            // Warning Letter Module
            ['name' => 'View Warning Letters', 'slug' => 'view-warning-letters', 'module' => 'warning-letter', 'description' => 'Can view warning letters'],
            ['name' => 'Manage Warning Letters', 'slug' => 'manage-warning-letters', 'module' => 'warning-letter', 'description' => 'Can manage warning letters'],

            // Audit Log Module
            ['name' => 'View Audit Logs', 'slug' => 'view-audit-logs', 'module' => 'audit-log', 'description' => 'Can view system audit logs'],

            // Reports Module
            ['name' => 'View Reports', 'slug' => 'view-reports', 'module' => 'report', 'description' => 'Can view all reports'],
            ['name' => 'View Attendance Reports', 'slug' => 'view-attendance-reports', 'module' => 'report', 'description' => 'Can view attendance reports'],
            ['name' => 'View Leave Reports', 'slug' => 'view-leave-reports', 'module' => 'report', 'description' => 'Can view leave reports'],
            ['name' => 'View Salary Reports', 'slug' => 'view-salary-reports', 'module' => 'report', 'description' => 'Can view salary reports'],
            ['name' => 'View Loan Reports', 'slug' => 'view-loan-reports', 'module' => 'report', 'description' => 'Can view loan reports'],
            ['name' => 'View Training Reports', 'slug' => 'view-training-reports', 'module' => 'report', 'description' => 'Can view training reports'],
            ['name' => 'View Task Reports', 'slug' => 'view-task-reports', 'module' => 'report', 'description' => 'Can view task reports'],
            ['name' => 'View Grievance Reports', 'slug' => 'view-grievance-reports', 'module' => 'report', 'description' => 'Can view grievance reports'],

            // Settings Module
            ['name' => 'Manage Settings', 'slug' => 'manage-settings', 'module' => 'settings', 'description' => 'Can manage system settings'],

            // Role & Permission Module
            ['name' => 'Manage Roles', 'slug' => 'manage-roles', 'module' => 'role', 'description' => 'Can manage roles'],
            ['name' => 'Manage Permissions', 'slug' => 'manage-permissions', 'module' => 'role', 'description' => 'Can manage permissions'],
            ['name' => 'Assign Roles', 'slug' => 'assign-roles', 'module' => 'role', 'description' => 'Can assign roles to users'],
            ['name' => 'Assign Permissions', 'slug' => 'assign-permissions', 'module' => 'role', 'description' => 'Can assign permissions to users'],

            // Company & Department Module
            ['name' => 'Manage Companies', 'slug' => 'manage-companies', 'module' => 'company', 'description' => 'Can manage companies/branches'],
            ['name' => 'Manage Departments', 'slug' => 'manage-departments', 'module' => 'company', 'description' => 'Can manage departments'],

            // Added Permissions for sidebar and dashboard alignment
            ['name' => 'View Evaluations', 'slug' => 'view-evaluations', 'module' => 'employee', 'description' => 'Can view employee evaluations'],
            ['name' => 'Create Evaluations', 'slug' => 'create-evaluations', 'module' => 'employee', 'description' => 'Can create employee evaluations'],
            ['name' => 'View Holidays', 'slug' => 'view-holidays', 'module' => 'leave', 'description' => 'Can view upcoming holidays'],
            ['name' => 'Manage Holidays', 'slug' => 'manage-holidays', 'module' => 'leave', 'description' => 'Can manage holidays'],
            ['name' => 'View Projects', 'slug' => 'view-projects', 'module' => 'task', 'description' => 'Can view projects'],
            ['name' => 'Manage Projects', 'slug' => 'manage-projects', 'module' => 'task', 'description' => 'Can manage projects'],
            ['name' => 'View Documents', 'slug' => 'view-documents', 'module' => 'employee', 'description' => 'Can view documents'],
            ['name' => 'Manage Document Types', 'slug' => 'manage-document-types', 'module' => 'employee', 'description' => 'Can manage document types'],
            ['name' => 'View Expiring Documents', 'slug' => 'view-expiring-documents', 'module' => 'employee', 'description' => 'Can view expiring documents list'],
            ['name' => 'Manage Dropdowns', 'slug' => 'manage-dropdowns', 'module' => 'settings', 'description' => 'Can manage dropdown configurations'],
            ['name' => 'View Branches', 'slug' => 'view-branches', 'module' => 'company', 'description' => 'Can view branches list'],
            // Expense Module
            ['name' => 'View Expenses', 'slug' => 'view-expenses', 'module' => 'expense', 'description' => 'Can view expense claims'],
            ['name' => 'Create Expenses', 'slug' => 'create-expenses', 'module' => 'expense', 'description' => 'Can create and submit expense claims'],
            ['name' => 'Approve Expenses (Manager)', 'slug' => 'approve-expenses-manager', 'module' => 'expense', 'description' => 'Can verify and approve expense claims as manager'],
            ['name' => 'Approve Expenses (Finance)', 'slug' => 'approve-expenses-finance', 'module' => 'expense', 'description' => 'Can review, approve tax coding, and process payments as finance'],
            ['name' => 'Manage Expense Categories', 'slug' => 'manage-expense-categories', 'module' => 'expense', 'description' => 'Can manage expense categories and policy limits'],
            ['name' => 'View Expense Reports', 'slug' => 'view-expense-reports', 'module' => 'report', 'description' => 'Can view expense analytics and reports'],

            // Offboarding Module
            ['name' => 'View Offboarding', 'slug' => 'view-offboarding', 'module' => 'offboarding', 'description' => 'Can view employee offboarding & separation requests'],
            ['name' => 'Create Offboarding', 'slug' => 'create-offboarding', 'module' => 'offboarding', 'description' => 'Can initiate offboarding and resignation requests'],
            ['name' => 'Approve Offboarding', 'slug' => 'approve-offboarding', 'module' => 'offboarding', 'description' => 'Can approve offboarding requests as Manager or HR'],
            ['name' => 'Manage Clearance Tasks', 'slug' => 'manage-offboarding-tasks', 'module' => 'offboarding', 'description' => 'Can update and manage department clearance tasks'],
            ['name' => 'Conduct Exit Interview', 'slug' => 'conduct-exit-interview', 'module' => 'offboarding', 'description' => 'Can conduct and record employee exit interviews'],
            ['name' => 'Manage Final Settlement', 'slug' => 'manage-offboarding-settlement', 'module' => 'offboarding', 'description' => 'Can preview, calculate, and approve final settlement (F&F)'],
            ['name' => 'Unlock Separated Profiles', 'slug' => 'unlock-employee-profile', 'module' => 'offboarding', 'description' => 'Can unlock and reactivate separated/inactive employee profiles'],
            ['name' => 'View Offboarding Reports', 'slug' => 'view-offboarding-reports', 'module' => 'report', 'description' => 'Can view offboarding and attrition reports'],
        ];

        $permissionModels = [];
        foreach ($permissions as $permission) {
            $permissionModels[] = Permission::updateOrCreate(
                ['slug' => $permission['slug']],
                [
                    'name' => $permission['name'],
                    'module' => $permission['module'],
                    'description' => $permission['description'],
                    'is_active' => true,
                ]
            );
        }

        // Assign all permissions to admin role
        $adminRole->assignPermissions(collect($permissionModels)->pluck('id')->toArray());

        // Assign HR permissions
        $hrPermissions = collect($permissionModels)->filter(function ($p) {
            return in_array($p->module, ['employee', 'leave', 'salary', 'loan', 'grievance', 'attendance', 'report', 'shift-roster', 'training', 'training-assignment', 'task', 'task-assignment', 'warning-letter', 'company', 'expense', 'offboarding'])
                && !in_array($p->slug, ['delete-employees', 'manage-settings', 'manage-roles', 'manage-permissions', 'delete-trainings', 'delete-tasks', 'manage-companies', 'manage-departments']);
        })->pluck('id')->toArray();
        $hrRole->assignPermissions($hrPermissions);

        // Assign Manager permissions
        $managerPermissions = collect($permissionModels)->filter(function ($p) {
            return in_array($p->slug, [
                'view-employees',
                'manage-bulk-weekly-off',
                'view-attendance',
                'view-live-attendance',
                'view-leave-requests',
                'approve-leave-requests',
                'approve-leave-manager',
                'reject-leave-requests',
                'view-shift-rosters',
                'create-shift-rosters',
                'edit-shift-rosters',
                'manage-shift-rosters',
                'approve-shift-rosters',
                'view-shift-roster-management',
                'view-tasks',
                'create-tasks',
                'edit-tasks',
                'assign-tasks',
                'view-task-assignments',
                'create-task-assignments',
                'edit-task-assignments',
                'view-reports',
                'view-attendance-reports',
                'view-leave-reports',
                'view-task-reports',
                'manage-leave-types',
                'view-evaluations',
                'create-evaluations',
                'view-holidays',
                'view-projects',
                'manage-projects',
                'view-documents',
                'view-expiring-documents',
                'view-branches',
                'view-departments',
                'view-warning-letters',
                'view-expenses',
                'create-expenses',
                'approve-expenses-manager',
                'view-expense-reports',
                'view-offboarding',
                'create-offboarding',
                'approve-offboarding',
                'manage-offboarding-tasks',
                'conduct-exit-interview',
                'view-offboarding-reports',
            ]);
        })->pluck('id')->toArray();
        $managerRole->assignPermissions($managerPermissions);

        // Assign Finance permissions
        $financePermissions = collect($permissionModels)->filter(function ($p) {
            return in_array($p->module, ['salary', 'loan', 'report', 'expense']) ||
                in_array($p->slug, [
                    'view-employees',
                    'view-attendance',
                    'view-leave-requests',
                    'view-salary-postings',
                    'approve-salary-postings',
                    'view-salary-reports',
                    'view-loan-reports',
                    'view-attendance-reports',
                    'view-leave-reports',
                    'view-reports',
                    'manage-salary-components',
                    'view-expenses',
                    'create-expenses',
                    'approve-expenses-finance',
                    'manage-expense-categories',
                    'view-expense-reports',
                    'view-offboarding',
                    'manage-offboarding-tasks',
                    'manage-offboarding-settlement',
                    'view-offboarding-reports',
                ]);
        })->pluck('id')->toArray();
        $financeRole->assignPermissions($financePermissions);

        // Assign Employee permissions (limited)
        $employeePermissions = collect($permissionModels)->filter(function ($p) {
            return in_array($p->slug, [
                'view-attendance', // Only their own
                'view-leave-requests', // Only their own
                'create-leave-requests',
                'view-salary-postings', // Only their own
                'view-loans', // Only their own
                'create-loans',
                'view-advances', // Only their own
                'create-advances',
                'view-trainings', // Assigned to them
                'view-training-assignments', // Assigned to them
                'view-tasks', // Assigned to them
                'view-task-assignments', // Assigned to them
                'view-grievances', // Only their own
                'create-grievances',
                'view-evaluations',
                'view-holidays',
                'view-projects',
                'view-documents',
                'view-warning-letters',
                'view-expenses', // Only their own
                'create-expenses',
                'view-offboarding', // Only their own
                'create-offboarding', // Self-resignation
            ]);
        })->pluck('id')->toArray();
        $employeeRole->assignPermissions($employeePermissions);

        // Assign roles to existing users based on their role field (supports all dynamic roles)
        User::chunk(100, function ($users) {
            foreach ($users as $user) {
                if (!empty($user->role)) {
                    $roleObj = Role::where('slug', $user->role)->first();
                    if ($roleObj && !$user->roles()->where('roles.id', $roleObj->id)->exists()) {
                        $user->assignRole($roleObj);
                    }
                }
            }
        });

        // Seed default expense categories in INR
        $defaultCategories = [
            ['name' => 'Travel & Commute', 'code' => 'EXP-TRV', 'policy_limit_amount' => 5000.00, 'requires_receipt' => true, 'is_tax_deductible' => true, 'description' => 'Outstation travel, train/bus/flight bookings for Company business'],
            ['name' => 'Accommodation', 'code' => 'EXP-HOTEL', 'policy_limit_amount' => 3500.00, 'requires_receipt' => true, 'is_tax_deductible' => true, 'description' => 'Hotel and guest house stays for training or new branch setups'],
            ['name' => 'Meals & Per Diem', 'code' => 'EXP-MEAL', 'policy_limit_amount' => 1000.00, 'requires_receipt' => true, 'is_tax_deductible' => false, 'description' => 'Meals during official duty or late shifts'],
            ['name' => 'Local Conveyance & Auto/Cab', 'code' => 'EXP-CAB', 'policy_limit_amount' => 1500.00, 'requires_receipt' => true, 'is_tax_deductible' => false, 'description' => 'City travel for vendor visits, bank runs, or branch errands'],
            ['name' => 'Fuel & Mileage', 'code' => 'EXP-FUEL', 'policy_limit_amount' => 2000.00, 'requires_receipt' => true, 'is_tax_deductible' => true, 'description' => 'Vehicle fuel allowance for operational travel'],
            ['name' => 'Telephone & Mobile Bills', 'code' => 'EXP-TEL', 'policy_limit_amount' => 800.00, 'requires_receipt' => true, 'is_tax_deductible' => true, 'description' => 'Official mobile and broadband reimbursements'],
            ['name' => 'Client Meetings & Hospitality', 'code' => 'EXP-CLIENT', 'policy_limit_amount' => 2500.00, 'requires_receipt' => true, 'is_tax_deductible' => false, 'description' => 'Client consultations, VIP guest hospitality, refreshments'],
            ['name' => 'Company Consumables & Emergency Supplies', 'code' => 'EXP-SUPPLY', 'policy_limit_amount' => 5000.00, 'requires_receipt' => true, 'is_tax_deductible' => true, 'description' => 'Urgent beauty products, cleaning supplies, and Company utility purchases'],
        ];

        foreach ($defaultCategories as $cat) {
            \App\Models\ExpenseCategory::firstOrCreate(
                ['code' => $cat['code']],
                $cat
            );
        }

        $this->command->info('Roles, permissions, and expense categories seeded successfully!');
    }
}
