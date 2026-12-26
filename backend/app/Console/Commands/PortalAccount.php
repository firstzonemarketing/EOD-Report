<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Portal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PortalAccount extends Command
{
    protected $signature = 'portal:account {email} {--username= : Optional username for sign-in} {--create-admin : Create the first employee record for a new workspace}';

    protected $description = 'Provision or reset a Laravel login for an existing active employee';

    public function handle(Portal $portal): int
    {
        $email = strtolower(trim($this->argument('email')));
        $name = $this->option('create-admin') ? $this->ask('Administrator name') : null;
        $username = $this->option('username');
        $password = $this->secret('Password (12 to 128 characters)');
        $confirm = $this->secret('Confirm password');
        $validator = Validator::make(compact('email', 'password', 'name', 'username'), [
            'email' => 'required|email:rfc|max:254', 'password' => 'required|string|min:12|max:128',
            'username' => 'nullable|string|alpha_dash:ascii|max:80',
            'name' => $this->option('create-admin') ? 'required|string|max:255' : 'nullable',
        ]);
        if ($validator->fails() || $password !== $confirm) {
            $this->error($validator->errors()->first() ?: 'Passwords did not match.');

            return self::FAILURE;
        }

        $created = $portal->transaction(function () use ($portal, $email, $name, $password, $username) {
            if ($username && User::where('username', strtolower($username))->where('email', '!=', $email)->exists()) {
                return false;
            }
            $employee = $portal->records('employees')->where('unique_key', $email)->first();
            if (! $employee && $name && ! $portal->records('employees')->exists()) {
                $employee = $portal->write('employees', (string) Str::uuid(), [
                    'employee_name' => $name, 'email_address' => $email, 'Role' => 'Admin', 'employment_status' => 'Active',
                ]);
            }
            if (! $employee || ($employee->payload['employment_status'] ?? '') !== 'Active'
                || ! in_array($employee->payload['Role'] ?? '', ['Admin', 'Employee'], true)) {
                return false;
            }
            $label = $employee->payload['employee_name'];
            if (is_array($label)) {
                $label = $label['zc_display_value'] ?? trim(($label['first_name'] ?? '').' '.($label['last_name'] ?? ''));
            }
            $user = User::where('employee_id', $employee->external_id)->first() ?? new User;
            $user->forceFill(['employee_id' => $employee->external_id, 'name' => $label ?: $email,
                'email' => $email, 'password' => Hash::make($password)])->save();
            if ($username) {
                $user->forceFill(['username' => strtolower($username)])->save();
            }
            DB::table('sessions')->where('user_id', $user->id)->delete();

            return true;
        });
        if (! $created) {
            $this->error('The employee is unavailable or the username is already in use.');

            return self::FAILURE;
        }
        $this->info('Account provisioned.');

        return self::SUCCESS;
    }
}
