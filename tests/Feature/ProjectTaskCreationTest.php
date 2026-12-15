<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectTaskCreationTest extends TestCase
{
    use RefreshDatabase;

    protected Company $branchA;
    protected Company $branchB;
    protected User $admin;
    protected User $managerA;
    protected Employee $empA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchA = Company::create(['name' => 'Branch A']);
        $this->branchB = Company::create(['name' => 'Branch B']);

        $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $managerRole = Role::firstOrCreate(['slug' => 'manager'], ['name' => 'Manager']);

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin_tasks@example.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
        $this->admin->roles()->sync([$adminRole->id]);

        $this->empA = Employee::create([
            'name' => 'Alice A',
            'gender' => 'Female',
            'employee_code' => 'EMP-TA-01',
            'company_id' => $this->branchA->id,
            'basic_salary' => 1500,
        ]);

        $this->managerA = User::create([
            'name' => 'Manager A',
            'email' => 'manager_a_tasks@example.com',
            'password' => bcrypt('password'),
            'role' => 'manager',
            'company_id' => $this->branchA->id,
        ]);
        $this->managerA->roles()->sync([$managerRole->id]);
    }

    public function test_selecting_project_and_creating_task_without_branch_id_succeeds(): void
    {
        $project = Project::create([
            'name' => 'Website Launch',
            'status' => 'active',
            'visibility' => 'public',
            'priority' => 'high',
            'branch_id' => $this->branchA->id,
            'created_by' => $this->admin->id,
        ]);

        // Mimic Inertia submitting branch_id = '' (converted to null) when project_id is selected
        $response = $this->actingAs($this->admin)->post(route('tasks.store'), [
            'project_id' => $project->id,
            'branch_id' => '',
            'title' => 'Build Landing Page',
            'priority' => 'high',
            'status' => 'pending',
            'due_date' => now()->addDays(5)->toDateString(),
            'assigned_employee_ids' => [$this->empA->id],
        ]);

        $response->assertRedirect(route('tasks.index'));
        $response->assertSessionHasNoErrors();

        $task = Task::withoutGlobalScope('company')->where('title', 'Build Landing Page')->first();
        $this->assertNotNull($task);
        $this->assertSame($project->id, (int) $task->project_id);
        $this->assertSame($this->branchA->id, (int) $task->branch_id);
        $this->assertDatabaseHas('task_assignments', [
            'task_id' => $task->id,
            'employee_id' => $this->empA->id,
        ]);
    }

    public function test_creating_task_on_branchless_project_and_updating_project_without_branch_id_succeeds(): void
    {
        $branchlessProject = Project::create([
            'name' => 'Global Initiative',
            'status' => 'active',
            'visibility' => 'public',
            'priority' => 'medium',
            'branch_id' => null,
            'created_by' => $this->admin->id,
        ]);

        $createResponse = $this->actingAs($this->admin)->post(route('tasks.store'), [
            'project_id' => $branchlessProject->id,
            'branch_id' => '',
            'title' => 'Global Policy Sync',
            'priority' => 'medium',
            'status' => 'pending',
            'due_date' => now()->addDays(3)->toDateString(),
            'assigned_employee_ids' => [$this->empA->id],
        ]);

        $createResponse->assertRedirect(route('tasks.index'));
        $createResponse->assertSessionHasNoErrors();

        $task = Task::withoutGlobalScope('company')->where('title', 'Global Policy Sync')->firstOrFail();

        $branchProject = Project::create([
            'name' => 'Branch A Project',
            'status' => 'active',
            'visibility' => 'public',
            'priority' => 'low',
            'branch_id' => $this->branchA->id,
            'created_by' => $this->admin->id,
        ]);

        $updateResponse = $this->actingAs($this->admin)->put(route('tasks.update', $task->id), [
            'project_id' => $branchProject->id,
            'branch_id' => '',
            'title' => 'Global Policy Sync Updated',
            'priority' => 'high',
            'status' => 'in_progress',
            'due_date' => now()->addDays(4)->toDateString(),
            'assigned_employee_ids' => [$this->empA->id],
        ]);

        $updateResponse->assertSessionHasNoErrors();
        $task->refresh();
        $this->assertSame($branchProject->id, (int) $task->project_id);
        $this->assertSame($this->branchA->id, (int) $task->branch_id);
    }

    public function test_manager_cannot_create_task_for_foreign_branch_project_unless_lead(): void
    {
        $foreignProject = Project::create([
            'name' => 'Branch B Secret Project',
            'status' => 'active',
            'visibility' => 'public',
            'priority' => 'high',
            'branch_id' => $this->branchB->id,
            'created_by' => $this->admin->id,
        ]);

        $forbidden = $this->actingAs($this->managerA)->post(route('tasks.store'), [
            'project_id' => $foreignProject->id,
            'branch_id' => '',
            'title' => 'Unauthorized Cross Branch Task',
            'priority' => 'medium',
            'status' => 'pending',
            'due_date' => now()->addDays(2)->toDateString(),
        ]);

        $forbidden->assertStatus(403);
    }
}
