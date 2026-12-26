<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Portal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_creation_defaults_and_duplicate_protection(): void
    {
        $portal = app(Portal::class);
        $portal->write('employees', 'admin', ['employee_name' => 'Admin', 'Role' => 'Admin',
            'email_address' => 'admin@example.test', 'employment_status' => 'Active', 'employee_code' => '001']);
        $this->actingAs(User::factory()->create(['employee_id' => 'admin', 'email' => 'admin@example.test']));
        $path = '/api/records/employees';
        foreach (['002', '003'] as $code) {
            $email = "employee$code@example.test";
            $record = ['employee_name' => "Employee $code", 'email_address' => $email, 'Password' => bin2hex(random_bytes(12))];
            $id = $this->postJson($path, compact('record'))->assertCreated()->json('data.ID');
            $row = $portal->record('employees', $id)->payload;
            $this->assertSame($code, $row['employee_code']);
            $this->assertSame(8, $row['working_hours_per_day']);
            $this->assertSame(today()->toDateString(), $row['joining_date']);
            $this->assertSame('Employee', $row['Role']);
            $this->assertNull($row['designation'] ?? null);
            $this->assertArrayNotHasKey('Password', $row);
            $this->assertTrue((bool) User::where('email', $email)->firstOrFail()->must_change_password);
            $record['email_address'] = strtoupper($email);
            $this->postJson($path, compact('record'))->assertConflict();
            $this->patchJson("$path/$id", ['record' => ['employee_code' => '001']])->assertStatus(422);
        }
    }

    public function test_temporary_logins_require_password_change_before_role_access(): void
    {
        $portal = app(Portal::class);
        $portal->write('employees', 'other', ['email_address' => 'other@example.test',
            'employee_name' => 'Other', 'employment_status' => 'Active', 'Role' => 'Employee']);
        $portal->write('eod', 'private', ['employee_name' => 'other', 'reporting_date' => '2026-12-01']);
        foreach (['Employee', 'Admin'] as $role) {
            $email = strtolower($role).'@example.test';
            $portal->write('employees', $role, ['email_address' => $email,
                'employee_name' => $role, 'employment_status' => 'Active', 'Role' => $role]);
            $temporary = bin2hex(random_bytes(12));
            $account = User::factory()->create(['employee_id' => $role, 'email' => $email,
                'password' => Hash::make($temporary), 'must_change_password' => true]);
            $login = ['email' => $email, 'password' => $temporary];
            $this->postJson('/api/login', $login)->assertOk()->assertJsonMissingPath('user.password');
            $this->getJson('/api/session')->assertJsonPath('user.mustChangePassword', true);
            $this->getJson('/api/snapshot')->assertForbidden();
            $this->getJson('/api/records/eod/private/files')->assertForbidden();
            $this->postJson('/api/records/employees', [])->assertForbidden();
            $this->postJson('/api/password', ['password' => $temporary, 'password_confirmation' => $temporary])->assertStatus(422);
            $new = bin2hex(random_bytes(20));
            $this->postJson('/api/password', ['password' => $new, 'password_confirmation' => $new])->assertOk();
            $this->assertTrue(Hash::check($new, $account->fresh()->password));
            $this->getJson('/api/snapshot')->assertOk()->assertJsonPath('user.mustChangePassword', false)
                ->assertJsonCount($role === 'Admin' ? 3 : 1, 'data.employees')
                ->assertJsonCount($role === 'Admin' ? 1 : 0, 'data.eod');
            $this->postJson('/api/logout')->assertOk();
            $this->postJson('/api/login', $login)->assertUnauthorized();
            $this->postJson('/api/login', ['email' => $email, 'password' => $new])->assertOk();
            $this->postJson('/api/logout')->assertOk();
        }
    }

    public function test_local_username_login_and_employee_scope(): void
    {
        $portal = app(Portal::class);
        $portal->write('employees', 'employee-one', [
            'email_address' => 'employee@example.test', 'employee_name' => 'Local Employee',
            'employment_status' => 'Active', 'Role' => 'Employee',
        ]);
        $portal->write('projects', 'assigned-project', [
            'project_name' => 'Assigned project', 'project_code' => 'ASSIGNED',
            'assigned_employees' => ['employee-one', 'employee-two'],
        ]);
        $portal->write('eod', 'submitted-eod', [
            'employee_name' => 'employee-one', 'reporting_date' => '2026-11-30', 'approval_status' => 'Approved',
        ]);
        $portal->write('activities', 'completed-activity', [
            'eod_submission' => 'submitted-eod', 'task_name' => 'Test task', 'duration' => 60,
        ]);
        $this->getJson('/api/snapshot')->assertUnauthorized();
        $password = 'local-test-password-2026';
        $user = User::factory()->create([
            'email' => 'employee@example.test', 'employee_id' => 'employee-one',
            'username' => 'localemployee', 'password' => Hash::make($password),
        ]);
        $this->assertNotSame($password, $user->password);
        $this->postJson('/api/login', ['username' => 'LocalEmployee', 'password' => 'bad-password'])->assertUnauthorized();
        $this->postJson('/api/login', ['username' => 'LocalEmployee', 'password' => $password])
            ->assertOk()->assertJsonPath('user.role', 'Employee');
        $this->getJson('/api/snapshot')->assertOk()
            ->assertJsonPath('data.activities.0.ID', 'completed-activity')
            ->assertJsonPath('data.projects.0.assigned_employees', ['employee-one'])
            ->assertJsonPath('data.settings', [])
            ->assertJsonCount(1, 'data.employees');
        $this->patchJson('/api/records/activities/completed-activity', ['record' => ['remarks' => 'Locked']])->assertConflict();
        $this->patchJson('/api/records/projects/assigned-project', ['record' => ['project_name' => 'Unauthorized']])->assertForbidden();
        $this->postJson('/api/logout')->assertOk();
        $this->getJson('/api/session')->assertUnauthorized();
    }

    public function test_provision_first_local_administrator(): void
    {
        $password = 'workspace-test-password-2026';
        $this->artisan('portal:account', [
            'email' => 'admin@example.test', '--username' => 'workspaceadmin', '--create-admin' => true,
        ])->expectsQuestion('Administrator name', 'Workspace Admin')
            ->expectsQuestion('Password (12 to 128 characters)', $password)
            ->expectsQuestion('Confirm password', $password)
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['username' => 'workspaceadmin', 'email' => 'admin@example.test']);
        $this->postJson('/api/login', ['username' => 'workspaceadmin', 'password' => $password])
            ->assertOk()->assertJsonPath('user.role', 'Admin');
    }
}
