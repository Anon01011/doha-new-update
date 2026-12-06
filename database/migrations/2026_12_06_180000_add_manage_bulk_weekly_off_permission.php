<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $permission = Permission::updateOrCreate(
            ['slug' => 'manage-bulk-weekly-off'],
            [
                'name' => 'Manage Bulk Weekly Off',
                'module' => 'employee',
                'description' => 'Can bulk assign and update weekly off days for multiple employees',
                'is_active' => true,
            ]
        );

        foreach (['admin', 'hr', 'manager'] as $roleSlug) {
            if ($role = Role::where('slug', $roleSlug)->first()) {
                $role->permissions()->syncWithoutDetaching([$permission->id]);
            }
        }

        Cache::forget('all_active_permissions');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if ($permission = Permission::where('slug', 'manage-bulk-weekly-off')->first()) {
            $permission->roles()->detach();
            $permission->users()->detach();
            $permission->delete();
        }
    }
};
