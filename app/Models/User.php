<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, \App\Traits\BelongsToCompany;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'employee_id',
        'company_id',
        'image',
        'dashboard_settings',
        'pin_hash',
        'pin_set_at',
        'pin_failed_attempts',
        'pin_locked_until',
        'pin_enabled',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'pin_hash',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'dashboard_settings' => 'array',
            'pin_set_at' => 'datetime',
            'pin_locked_until' => 'datetime',
            'pin_enabled' => 'boolean',
            'pin_failed_attempts' => 'integer',
        ];
    }

    /**
     * Get the employee associated with the user.
     */
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Get the trusted devices registered for this user.
     */
    public function trustedDevices()
    {
        return $this->hasMany(UserTrustedDevice::class);
    }

    /**
     * Determine if this user is eligible for PIN login.
     * Employees, Managers, and HR are eligible provided their account and employee status are active.
     */
    public function isPinEligible(): bool
    {
        // Account must be active if employee record exists
        if ($this->employee_id && $this->employee) {
            if (!$this->employee->is_active || in_array($this->employee->exit_status, ['resigned', 'terminated', 'absconded'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if user has a valid PIN configured and enabled.
     */
    public function hasPinConfigured(): bool
    {
        return !empty($this->pin_hash) && (bool)$this->pin_enabled;
    }

    /**
     * Determine if user's PIN is currently locked due to repeated failures.
     */
    public function isPinLocked(): bool
    {
        return $this->pin_locked_until !== null && $this->pin_locked_until->isFuture();
    }

    /**
     * Return remaining seconds of PIN lockout.
     */
    public function pinLockRemainingSeconds(): int
    {
        if (!$this->isPinLocked()) {
            return 0;
        }

        return max(0, now()->diffInSeconds($this->pin_locked_until, false));
    }

    /**
     * Record a failed PIN attempt and lock account if max attempts reached.
     */
    public function recordFailedPinAttempt(int $maxAttempts = 5, int $lockoutMinutes = 15): void
    {
        $attempts = ($this->pin_failed_attempts ?? 0) + 1;
        $lockedUntil = $this->pin_locked_until;

        if ($attempts >= $maxAttempts) {
            $lockedUntil = now()->addMinutes($lockoutMinutes);
        }

        $this->update([
            'pin_failed_attempts' => $attempts,
            'pin_locked_until'    => $lockedUntil,
        ]);
    }

    /**
     * Reset failed PIN attempts and clear lockout timestamp.
     */
    public function resetPinFailures(): void
    {
        if ($this->pin_failed_attempts > 0 || $this->pin_locked_until !== null) {
            $this->update([
                'pin_failed_attempts' => 0,
                'pin_locked_until'    => null,
            ]);
        }
    }

    /**
     * Get all permissions for the user (through roles and direct).
     */
    public function getAllPermissions()
    {
        // Admin has all permissions
        if ($this->isAdmin()) {
            return \Illuminate\Support\Facades\Cache::remember('all_active_permissions', 3600, fn() => Permission::where('is_active', true)->get());
        }

        $this->loadMissing('permissions');
        $this->loadMissing('roles.permissions');

        $permissions = collect()->merge($this->permissions);

        $roles = collect($this->roles);
        if (!empty($this->role) && !$roles->contains('slug', $this->role)) {
            $matchingRole = Role::where('slug', $this->role)->with('permissions')->first();
            if ($matchingRole) {
                $roles->push($matchingRole);
            }
        }

        foreach ($roles as $role) {
            $permissions = $permissions->merge($role->permissions);
        }

        return $permissions->unique('id')->values();
    }

    /**
     * Get the roles that belong to the user.
     */
    public function roles()
    {
        return $this->belongsToMany(Role::class, 'user_roles');
    }

    /**
     * Get the permissions that belong to the user directly.
     */
    public function permissions()
    {
        return $this->belongsToMany(Permission::class, 'user_permissions');
    }

    /**
     * Check if user has a specific role.
     */
    public function hasRole($role)
    {
        // Check legacy role field first for backward compatibility
        if ($this->role === $role) {
            return true;
        }

        // Load roles if not already loaded
        if (!$this->relationLoaded('roles')) {
            $this->load('roles');
        }

        // Check roles relationship
        if (is_string($role)) {
            return $this->roles->contains('slug', $role);
        }
        return $this->roles->contains('id', $role);
    }

    /**
     * Check if user is admin.
     */
    public function isAdmin()
    {
        return $this->role === 'admin' || $this->hasRole('admin');
    }

    /**
     * Check if user is HR.
     */
    public function isHR()
    {
        return $this->role === 'hr' || $this->hasRole('hr');
    }

    /**
     * Check if user is manager.
     */
    public function isManager()
    {
        return $this->role === 'manager' || $this->hasRole('manager');
    }

    /**
     * Check if user has a specific permission.
     *
     * @param string|int $permission
     * @param bool $allowAdminBypass When false, strictly checks assigned role/user permissions even for admin
     */
    public function hasPermission($permission, bool $allowAdminBypass = true)
    {
        // Admin has all permissions unless bypass is explicitly disabled
        if ($allowAdminBypass && $this->isAdmin()) {
            return true;
        }

        // Load relationships if not already loaded
        if (!$this->relationLoaded('permissions')) {
            $this->load('permissions');
        }
        if (!$this->relationLoaded('roles')) {
            $this->load('roles');
        }

        // Check direct permissions
        $hasDirectPermission = is_string($permission)
            ? $this->permissions->contains('slug', $permission)
            : $this->permissions->contains('id', $permission);

        if ($hasDirectPermission) {
            return true;
        }

        // Check permissions through roles
        foreach ($this->roles as $role) {
            if ($role->hasPermission($permission)) {
                return true;
            }
        }

        // Fallback: Check role via $this->role column if user_roles relation had no match
        if (!empty($this->role)) {
            $matchingRole = Role::where('slug', $this->role)->first();
            if ($matchingRole && $matchingRole->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Assign role to user.
     */
    public function assignRole($role)
    {
        if (is_numeric($role)) {
            $role = Role::find($role);
        } elseif (is_string($role)) {
            $role = Role::where('slug', $role)->first();
        }

        if ($role && !$this->roles()->where('roles.id', $role->id)->exists()) {
            $this->roles()->attach($role->id);
            try {
                $this->update(['role' => $role->slug]);
            } catch (\Throwable $e) {
                $fallback = in_array($role->slug, ['admin', 'hr', 'manager']) ? $role->slug : 'employee';
                $this->update(['role' => $fallback]);
            }
        }
    }

    /**
     * Remove role from user.
     */
    public function removeRole($role)
    {
        if (is_numeric($role)) {
            $role = Role::find($role);
        } elseif (is_string($role)) {
            $role = Role::where('slug', $role)->first();
        }

        if ($role) {
            $this->roles()->detach($role->id);
            if ($this->role === $role->slug) {
                $nextRole = $this->roles()->first();
                $this->update(['role' => $nextRole ? $nextRole->slug : 'employee']);
            }
        }
    }

    /**
     * Assign permission to user.
     */
    public function assignPermission($permission)
    {
        if (is_numeric($permission)) {
            $permission = Permission::find($permission);
        } elseif (is_string($permission)) {
            $permission = Permission::where('slug', $permission)->first();
        }

        if ($permission && !$this->permissions()->where('permissions.id', $permission->id)->exists()) {
            $this->permissions()->attach($permission->id);
        }
    }

    /**
     * Remove permission from user.
     */
    public function removePermission($permission)
    {
        if (is_numeric($permission)) {
            $permission = Permission::find($permission);
        } elseif (is_string($permission)) {
            $permission = Permission::where('slug', $permission)->first();
        }

        if ($permission) {
            $this->permissions()->detach($permission->id);
        }
    }

    /**
     * Send the password reset notification.
     *
     * @param  string  $token
     * @return void
     */
    public function sendPasswordResetNotification($token)
    {
        $this->notify(new \App\Notifications\Auth\ResetPasswordNotification($token));
    }

    /**
     * Check if user is employee.
     */
    public function isEmployee()
    {
        return $this->role === 'employee' || $this->hasRole('employee');
    }

    /**
     * Get the assigned company / branch IDs for this user.
     * Admin gets all company IDs.
     * Non-admins get their primary company and any companies linked via employee_company pivot.
     *
     * @return \Illuminate\Support\Collection<int>
     */
    public function getAssignedCompanyIds(): \Illuminate\Support\Collection
    {
        if ($this->isAdmin()) {
            return Company::withoutGlobalScope('company')->pluck('id');
        }

        $ids = collect();

        $employee = null;
        if ($this->employee_id) {
            $employee = Employee::withoutGlobalScope('company')->find($this->employee_id);
        } elseif (!empty($this->email)) {
            $employee = Employee::withoutGlobalScope('company')->where('email', $this->email)->first();
        }

        if ($employee) {
            if ($employee->company_id) {
                $ids->push((int) $employee->company_id);
            }
            $pivotIds = \Illuminate\Support\Facades\DB::table('employee_company')
                ->where('employee_id', $employee->id)
                ->pluck('company_id');
            $ids = $ids->merge($pivotIds->map(fn($id) => (int) $id));
        }

        if ($this->company_id) {
            $ids->push((int) $this->company_id);
        }

        return $ids->filter()->unique()->values();
    }

    /**
     * Check whether the user is allowed to access the specified branch/company.
     */
    public function canAccessCompany($companyId): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        if (!$companyId) {
            return false;
        }

        return $this->getAssignedCompanyIds()->contains((int) $companyId);
    }

    /**
     * Get the assigned department IDs for this user.
     * Admin gets all department IDs.
     * Non-admins get their primary department and any departments linked via employee_department pivot.
     *
     * @return \Illuminate\Support\Collection<int>
     */
    public function getAssignedDepartmentIds(): \Illuminate\Support\Collection
    {
        if ($this->isAdmin()) {
            return Department::withoutGlobalScope('company')->pluck('id');
        }

        $ids = collect();

        $employee = null;
        if ($this->employee_id) {
            $employee = Employee::withoutGlobalScope('company')->find($this->employee_id);
        } elseif (!empty($this->email)) {
            $employee = Employee::withoutGlobalScope('company')->where('email', $this->email)->first();
        }

        if ($employee) {
            if ($employee->department_id) {
                $ids->push((int) $employee->department_id);
            }
            $pivotIds = \Illuminate\Support\Facades\DB::table('employee_department')
                ->where('employee_id', $employee->id)
                ->pluck('department_id');
            $ids = $ids->merge($pivotIds->map(fn($id) => (int) $id));
        }

        return $ids->filter()->unique()->values();
    }

    /**
     * Determine if this user is the reporting manager for a given employee.
     */
    public function isReportingManagerFor($employee): bool
    {
        return \App\Services\EmployeeAuthorizationService::isReportingPerson($this, $employee);
    }

    /**
     * Get all subordinate employee IDs for this user.
     *
     * @return \Illuminate\Support\Collection<int>
     */
    public function getSubordinateEmployeeIds(bool $recursive = true): \Illuminate\Support\Collection
    {
        return \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($this, $recursive);
    }

    /**
     * Check if this user can manage the given employee for a specified action.
     */
    public function canManageEmployee($employee, string $action = 'view'): bool
    {
        return \App\Services\EmployeeAuthorizationService::canManageEmployee($this, $employee, $action);
    }
}
