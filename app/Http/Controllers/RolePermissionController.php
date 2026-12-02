<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Role;
use App\Models\Permission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class RolePermissionController extends Controller
{
    // Authorization is handled by route middleware 'permission:manage-roles' in routes/web.php

    /**
     * Resolve user by ID bypassing BelongsToCompany global scope.
     * Without this, route model binding returns 404 when the target user
     * belongs to a different company or has no company_id.
     */
    private function resolveUser(int $userId): User
    {
        $targetUser = User::find($userId);
        if (!$targetUser) {
            abort(404, 'User not found.');
        }

        $actingUser = auth()->user();
        if (!$actingUser || !$actingUser->isAdmin()) {
            if (!$actingUser || (int) $targetUser->id === (int) $actingUser->id) {
                abort(403, 'Unauthorized. You cannot modify your own roles or permissions.');
            }
            if ($targetUser->isAdmin()) {
                abort(403, 'Unauthorized. Only administrators can modify admin accounts.');
            }
            $actingCompanyIds = $actingUser->getAssignedCompanyIds();
            $targetCompanyIds = $targetUser->getAssignedCompanyIds();
            if ($actingCompanyIds->isEmpty() || $targetCompanyIds->isEmpty() || $targetCompanyIds->intersect($actingCompanyIds)->isEmpty()) {
                abort(403, 'Unauthorized access to user of another branch.');
            }
        }

        return $targetUser;
    }

    public function assignRoleToUser(Request $request, $userId)
    {
        $user = $this->resolveUser((int) $userId);

        $validated = $request->validate([
            'role_id' => 'required|exists:roles,id',
        ]);

        $role = Role::with('permissions')->findOrFail($validated['role_id']);
        $actingUser = auth()->user();
        if (!$actingUser->isAdmin()) {
            if ($role->slug === 'admin') {
                abort(403, 'Unauthorized. Only administrators can assign the admin role.');
            }
            $unheld = $role->permissions->filter(fn($perm) => !$actingUser->hasPermission($perm->slug));
            if ($unheld->isNotEmpty()) {
                abort(403, 'Unauthorized. Cannot assign a role containing permissions you do not possess.');
            }
        }

        $user->assignRole($role);

        return redirect()->back()->with('success', 'Role assigned successfully!');
    }

    public function removeRoleFromUser(Request $request, $userId, $roleId)
    {
        $user = $this->resolveUser((int) $userId);
        $role = Role::findOrFail($roleId);

        if ($role->slug === 'admin' && !auth()->user()->isAdmin()) {
            abort(403, 'Unauthorized. Only administrators can remove the admin role.');
        }

        $user->removeRole($role->id);

        return redirect()->back()->with('success', 'Role removed successfully!');
    }

    public function assignPermissionToUser(Request $request, $userId)
    {
        $user = $this->resolveUser((int) $userId);

        $validated = $request->validate([
            'permission_id' => 'required|exists:permissions,id',
        ]);

        $permission = Permission::findOrFail($validated['permission_id']);
        $actingUser = auth()->user();
        if (!$actingUser->isAdmin() && !$actingUser->hasPermission($permission->slug)) {
            abort(403, 'Unauthorized. Cannot grant a permission you do not possess.');
        }

        $user->assignPermission($permission->id);

        return redirect()->back()->with('success', 'Permission assigned successfully!');
    }

    public function removePermissionFromUser(Request $request, $userId, $permissionId)
    {
        $user = $this->resolveUser((int) $userId);
        $permission = Permission::findOrFail($permissionId);

        $actingUser = auth()->user();
        if (!$actingUser->isAdmin() && !$actingUser->hasPermission($permission->slug)) {
            abort(403, 'Unauthorized. Cannot revoke a permission you do not possess.');
        }

        $user->removePermission($permission->id);

        return redirect()->back()->with('success', 'Permission removed successfully!');
    }

    public function assignPermissionToRole(Request $request, Role $role)
    {
        $actingUser = auth()->user();
        if (!$actingUser->isAdmin()) {
            if ($role->slug === 'admin') {
                abort(403, 'Unauthorized.');
            }
            if ($actingUser->role === $role->slug || $actingUser->roles()->where('roles.id', $role->id)->exists()) {
                abort(403, 'Unauthorized. You cannot modify permissions on your own role.');
            }
        }

        $validated = $request->validate([
            'permission_ids' => 'required|array',
            'permission_ids.*' => 'exists:permissions,id',
        ]);

        if (!$actingUser->isAdmin()) {
            $requestedSlugs = Permission::whereIn('id', $validated['permission_ids'])->pluck('slug');
            $unauthorized = $requestedSlugs->filter(fn($slug) => !$actingUser->hasPermission($slug));
            if ($unauthorized->isNotEmpty()) {
                abort(403, 'Unauthorized. Cannot grant permissions you do not possess.');
            }
        }

        $role->assignPermissions($validated['permission_ids']);

        return redirect()->back()->with('success', 'Permissions assigned to role successfully!');
    }
}
