<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if (!in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement("ALTER TABLE `tasks` MODIFY `status` ENUM('pending', 'in_progress', 'completed', 'cancelled', 'blocked') NOT NULL DEFAULT 'pending'");
        DB::statement("ALTER TABLE `task_assignments` MODIFY `status` ENUM('pending', 'in_progress', 'completed', 'cancelled', 'blocked') NOT NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if (!in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::table('tasks')->where('status', 'blocked')->update(['status' => 'pending', 'is_blocked' => true]);
        DB::table('task_assignments')->where('status', 'blocked')->update(['status' => 'pending']);

        DB::statement("ALTER TABLE `tasks` MODIFY `status` ENUM('pending', 'in_progress', 'completed', 'cancelled') NOT NULL DEFAULT 'pending'");
        DB::statement("ALTER TABLE `task_assignments` MODIFY `status` ENUM('pending', 'in_progress', 'completed', 'cancelled') NOT NULL DEFAULT 'pending'");
    }
};
