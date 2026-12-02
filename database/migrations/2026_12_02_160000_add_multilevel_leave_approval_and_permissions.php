<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('leave_requests', 'manager_approved_by')) {
                $table->unsignedBigInteger('manager_approved_by')->nullable()->after('manager_approved_at');
                $table->foreign('manager_approved_by')->references('id')->on('users')->nullOnDelete();
            }

            if (!Schema::hasColumn('leave_requests', 'hr_approved_by')) {
                $table->unsignedBigInteger('hr_approved_by')->nullable()->after('hr_approval_status');
                $table->foreign('hr_approved_by')->references('id')->on('users')->nullOnDelete();
            }

            if (!Schema::hasColumn('leave_requests', 'hr_approved_at')) {
                $table->timestamp('hr_approved_at')->nullable()->after('hr_approved_by');
            }
        });

        $l1Perm = Permission::firstOrCreate(
            ['slug' => 'approve-leave-manager'],
            [
                'name' => 'Approve Leave Requests (Level 1 / Manager)',
                'module' => 'leave',
                'description' => 'Can perform Level 1 (Manager) approval for branch or direct-report leave requests',
                'is_active' => true,
            ]
        );

        $l2Perm = Permission::firstOrCreate(
            ['slug' => 'approve-leave-hr'],
            [
                'name' => 'Approve Leave Requests (Level 2 / HR Final)',
                'module' => 'leave',
                'description' => 'Can perform Level 2 (Branch HR / Final) approval for branch leave requests',
                'is_active' => true,
            ]
        );

        if ($adminRole = Role::where('slug', 'admin')->first()) {
            $adminRole->permissions()->syncWithoutDetaching([$l1Perm->id, $l2Perm->id]);
        }

        if ($managerRole = Role::where('slug', 'manager')->first()) {
            $managerRole->permissions()->syncWithoutDetaching([$l1Perm->id]);
        }

        if ($hrRole = Role::where('slug', 'hr')->first()) {
            $hrRole->permissions()->syncWithoutDetaching([$l2Perm->id]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            if (Schema::hasColumn('leave_requests', 'manager_approved_by')) {
                $table->dropForeign(['manager_approved_by']);
                $table->dropColumn('manager_approved_by');
            }
            if (Schema::hasColumn('leave_requests', 'hr_approved_by')) {
                $table->dropForeign(['hr_approved_by']);
                $table->dropColumn('hr_approved_by');
            }
            if (Schema::hasColumn('leave_requests', 'hr_approved_at')) {
                $table->dropColumn('hr_approved_at');
            }
        });

        $perms = Permission::whereIn('slug', ['approve-leave-manager', 'approve-leave-hr'])->get();
        foreach ($perms as $perm) {
            $perm->roles()->detach();
            $perm->users()->detach();
            $perm->delete();
        }
    }
};
