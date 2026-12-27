<?php

namespace App\Services;

use App\Http\Requests\PortalInput;
use App\Models\PortalRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class Portal
{
    public const MODULES = ['employees', 'projects', 'eod', 'activities', 'weekly', 'approvals', 'settings'];

    private const CLOSED = ['Pending Approval', 'Resubmitted', 'Approved'];

    public function records(string $module): Builder
    {
        abort_unless(in_array($module, self::MODULES, true), 404, 'Unknown module.');

        return PortalRecord::where('module', $module);
    }

    public function record(string $module, string $id): PortalRecord
    {
        return $this->records($module)->where('external_id', $id)->firstOrFail();
    }

    public function scoped(string $module, array $actor): Builder
    {
        $query = $this->records($module);
        if ($actor['role'] === 'Admin') {
            return $query;
        }

        return match ($module) {
            'settings' => $query->whereRaw('1 = 0'),
            'employees' => $query->where('external_id', $actor['id']),
            'projects' => $query->whereIn('id', DB::table('project_assignments')
                ->where('employee_id', $actor['id'])->select('project_record_id')),
            default => $query->where('owner', $actor['id']),
        };
    }

    public function visibleRow(PortalRecord $record, array $actor): array
    {
        $row = $record->row();
        if ($record->module === 'projects' && $actor['role'] !== 'Admin') {
            $row['assigned_employees'] = [$actor['id']];
        }

        return $row;
    }

    public function profile(?User $user): ?array
    {
        if (! $user?->employee_id) {
            return null;
        }
        $employee = $this->records('employees')->where('external_id', $user->employee_id)->first();
        $row = $employee?->payload;
        if (($row['employment_status'] ?? null) !== 'Active'
            || ! in_array($row['Role'] ?? null, ['Admin', 'Employee'], true)
            || strtolower((string) ($row['email_address'] ?? '')) !== strtolower($user->email)) {
            return null;
        }

        return [
            'id' => $user->employee_id, 'employeeId' => $user->employee_id,
            'name' => $user->name, 'email' => $user->email, 'role' => $row['Role'],
            'mustChangePassword' => (bool) $user->must_change_password,
        ];
    }

    public static function lookup(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = array_is_list($value) ? (count($value) === 1 ? self::lookup($value[0]) : null) : ($value['ID'] ?? $value['id'] ?? null);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function write(string $module, string $id, array $row): PortalRecord
    {
        $parent = self::lookup($row['eod_submission'] ?? $row['Weekly_Report'] ?? null);
        $linked = in_array($module, ['activities', 'approvals'], true) && $parent
            ? $this->record(! empty($row['eod_submission']) ? 'eod' : 'weekly', $parent) : null;
        $owner = match ($module) {
            'eod' => self::lookup($row['employee_name'] ?? null),
            'weekly' => self::lookup($row['Employee'] ?? null),
            'activities', 'approvals' => $linked?->owner,
            default => null,
        };
        $record = $this->records($module)->updateOrCreate(['module' => $module, 'external_id' => $id], [
            'owner' => $owner, 'parent_id' => $parent,
            'project_id' => self::lookup($row['project'] ?? $row['project_lookup'] ?? null),
            'record_date' => $row['reporting_date'] ?? $row['Week_Start_Date'] ?? $row['start_date'] ?? $row['joining_date']
                ?? (preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($row['approval_timestamp'] ?? '')) ? substr($row['approval_timestamp'], 0, 10) : null)
                ?? $linked?->record_date,
            'status' => $row['approval_status'] ?? $row['Weekly_Status'] ?? $row['task_status'] ?? $row['project_status']
                ?? $row['employment_status'] ?? $row['action_taken'] ?? $row['setting_type'] ?? null,
            'unique_key' => match ($module) {
                'employees' => strtolower($row['email_address']),
                'projects' => strtolower($row['project_code']),
                'weekly', 'eod' => $owner.'|'.($row['reporting_date'] ?? $row['Week_Start_Date']),
                default => null,
            },
            'payload' => $row,
        ]);
        if ($module === 'projects') {
            DB::table('project_assignments')->where('project_record_id', $record->id)->delete();
            $assigned = $row['assigned_employees'] ?? [];
            if (! is_array($assigned) || ! array_is_list($assigned)) {
                $assigned = [$assigned];
            }
            $assignments = [];
            foreach (array_unique(array_filter(array_map(self::lookup(...), $assigned))) as $employee) {
                $assignments[] = ['project_record_id' => $record->id, 'employee_id' => $employee];
            }
            DB::table('project_assignments')->insert($assignments);
        }

        return $record;
    }

    public function transaction(callable $callback): mixed
    {
        return DB::transaction(function () use ($callback) {
            DB::table('portal_write_lock')->where('id', 1)->lockForUpdate()->first();

            return $callback();
        }, 3);
    }

    public function own(array $actor, ?string $employee): void
    {
        abort_unless($actor['role'] === 'Admin' || $actor['id'] === $employee, 403, 'Access denied.');
    }

    private function locked(mixed $value): bool
    {
        return in_array($value, [true, 'true', 1, '1'], true);
    }

    public function unlocked(string $owner, string $date, array ...$rows): void
    {
        $links = [];
        foreach ($rows as $row) {
            abort_if($this->locked($row['Is_Locked'] ?? null) || ($row['approval_status'] ?? null) === 'Approved', 409, 'Record is locked.');
            $links[] = self::lookup($row['Weekly_Report'] ?? null);
        }
        $weeks = $this->records('weekly')->where(function (Builder $query) use ($owner, $date, $links) {
            $query->where(fn (Builder $week) => $week->where('owner', $owner)->whereBetween('record_date', [
                CarbonImmutable::parse($date)->subDays(6)->toDateString(), $date,
            ]))->orWhereIn('external_id', array_filter($links));
        })->get();
        foreach ($weeks as $week) {
            abort_if(in_array($week->status, self::CLOSED, true) || $this->locked($week->payload['Is_Locked'] ?? null), 409, 'Reporting week is locked.');
        }
    }

    private function assigned(?string $project, string $owner): void
    {
        if ($project) {
            $record = $this->record('projects', $project);
            abort_unless(DB::table('project_assignments')->where('project_record_id', $record->id)
                ->where('employee_id', $owner)->exists(), 422, 'Project must be assigned to the employee.');
        }
    }

    // Allocate under the portal write lock, including during bulk provisioning.
    public function nextEmployeeCode(): string
    {
        $used = [];
        foreach ($this->records('employees')->select('payload')->cursor() as $employee) {
            $used[trim((string) ($employee->payload['employee_code'] ?? ''))] = true;
        }
        $number = 1;
        do {
            $code = sprintf('%03d', $number++);
        } while (isset($used[$code]));

        return $code;
    }

    public function mutate(array $actor, string $module, ?string $id, string $method, array $input, bool $batch = false): string
    {
        abort_unless(in_array($module, ['employees', 'projects', 'eod', 'activities', 'weekly'], true), 405, 'Module is read-only.');
        if (in_array($module, ['employees', 'projects'], true)) {
            abort_unless($actor['role'] === 'Admin', 403, 'Admin access required.');
        }
        $old = $id ? $this->record($module, $id) : null;
        $id ??= (string) Str::uuid();
        $before = $old?->payload ?? [];
        abort_if(($before['Role'] ?? '') === 'Admin', 403, 'Admin accounts cannot be modified here.');
        $parent = $old && $module === 'activities' ? $this->record('eod', $old->parent_id) : null;
        if ($old && in_array($module, ['activities', 'eod'], true)) {
            $eod = $parent ?? $old;
            $this->own($actor, $eod->owner);
            $this->unlocked($eod->owner, $eod->record_date, $eod->payload, $before);
        }
        if ($method === 'DELETE') {
            $this->remove($module, $old);
            if ($parent && ! $batch) {
                $this->recount($parent);
            }

            return $id;
        }
        $transition = $input['transition'] ?? null;
        if ($module === 'weekly') {
            return $this->weekly($actor, $id, $old, $input);
        }
        if ($transition !== null) {
            abort_unless($module === 'eod' && $old && $transition === 'submit', 422, 'Invalid transition.');
            abort_unless(in_array($old->status, ['Draft', 'Rejected', 'Submitted', 'Resubmitted'], true), 409, 'EOD cannot be submitted.');
            abort_unless($this->records('activities')->where('parent_id', $id)->exists(), 422, 'Add an activity before submitting EOD.');
            $this->write('eod', $id, array_replace($before, ['approval_status' => 'Submitted', 'submission_date_time' => now()->toISOString()]));

            return $id;
        }
        $raw = $input['record'] ?? null;
        abort_unless(is_array($raw) && $raw, 422, 'Record fields required.');
        $data = PortalInput::validate($module, $raw, ! $old);
        $row = array_replace($before, $data);

        switch ($module) {
            case 'employees':
                if (! $old) {
                    $row['employee_code'] = $this->nextEmployeeCode();
                    $row['joining_date'] ??= today()->toDateString();
                    $row['working_hours_per_day'] ??= 8;
                } else {
                    abort_if(array_key_exists('employee_code', $data)
                        && $data['employee_code'] !== ($before['employee_code'] ?? null), 422, 'Employee codes are read-only.');
                }
                $row['Role'] = 'Employee';
                $row['employment_status'] ??= 'Active';
                $row['email_address'] = strtolower($row['email_address']);
                $this->unique($module, $id, $row['email_address']);
                $credentials = ['email' => $row['email_address'], 'name' => $row['employee_name']];
                if (isset($data['Password'])) {
                    $credentials['password'] = Hash::make($data['Password']);
                    $credentials['must_change_password'] = true;
                }
                unset($row['Password']);
                $account = User::where('employee_id', $id)->first() ?? new User;
                if ($account->exists || isset($credentials['password'])) {
                    if ($account->exists && (isset($credentials['password']) || $row['employment_status'] !== 'Active' || $account->email !== $credentials['email'])) {
                        DB::table('sessions')->where('user_id', $account->id)->delete();
                    }
                    $account->forceFill($credentials + ['employee_id' => $id])->save();
                }
                break;
            case 'projects':
                $this->unique($module, $id, strtolower($row['project_code']));
                abort_if(! empty($row['start_date']) && ! empty($row['end_date']) && $row['start_date'] > $row['end_date'], 422, 'End date must follow start date.');
                foreach ($data['assigned_employees'] ?? [] as $employee) {
                    $this->record('employees', $employee);
                }
                break;
            case 'eod':
                $employee = self::lookup($row['employee_name'] ?? $actor['id']);
                $this->own($actor, $employee);
                $person = $this->record('employees', $employee)->payload;
                abort_unless($person['employment_status'] === 'Active', 422, 'Active employee required.');
                $date = $row['reporting_date'];
                abort_if($old && ($employee !== $old->owner || $date !== $old->record_date), 409, 'Employee and reporting date are immutable.');
                $this->unique($module, $id, "$employee|$date");
                $this->unlocked($employee, $date);
                $this->assigned(self::lookup($row['project_lookup'] ?? null), $employee);
                if (! $old) {
                    $row += ['employee_name' => $employee, 'department' => $person['department'] ?? '',
                        'reporting_manager' => $person['reporting_manager'] ?? '', 'approval_status' => 'Draft',
                        'submission_reference' => 'EOD-'.$id, 'total_working_hours' => 0];
                }
                break;
            case 'activities':
                $eodId = self::lookup($row['eod_submission']);
                abort_if($old && $old->parent_id !== $eodId, 409, 'Activity EOD cannot change.');
                $parent ??= $this->record('eod', $eodId);
                $this->own($actor, $parent->owner);
                $this->unlocked($parent->owner, $parent->record_date, $parent->payload);
                $this->assigned(self::lookup($row['project']), $parent->owner);
                abort_if(blank($row['activity_description'] ?? null), 422, 'Task description is required.');
                $row['duration'] = self::duration($row);
                unset($row['start_time'], $row['end_time']);
                break;
        }

        $saved = $this->write($module, $id, $row);
        if ($module === 'eod' && ! $old) {
            $this->write($module, $id, $row + ['eod_id' => $saved->id]);
        }
        if ($module === 'eod' && array_key_exists('tasks', $input)) {
            $this->saveTasks($actor, $id, $input);
        }
        if ($parent && ! $batch) {
            $this->recount($parent);
        }

        return $id;
    }

    private function unique(string $module, string $id, string $key): void
    {
        abort_if($this->records($module)->where('unique_key', $key)->where('external_id', '!=', $id)->exists(), 409, 'A record with these identifying fields already exists.');
    }

    private function remove(string $module, PortalRecord $record): void
    {
        $id = $record->external_id;
        $linked = match ($module) {
            'employees' => $this->records('eod')->where('owner', $id)->exists()
                || $this->records('weekly')->where('owner', $id)->exists()
                || DB::table('project_assignments')->where('employee_id', $id)->exists(),
            'projects' => PortalRecord::where('project_id', $id)->exists(),
            'eod' => PortalRecord::whereIn('module', ['activities', 'approvals'])->where('parent_id', $id)->exists(),
            'activities' => false,
            default => abort(405, 'Record cannot be deleted.'),
        };
        abort_if($linked || $record->files()->exists(), 409, 'Record has linked records or attachments.');
        if ($module === 'employees') {
            $user = User::where('employee_id', $id)->first();
            if ($user) {
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $user->delete();
            }
        }
        $record->delete();
    }

    public static function minutes(string $time): float
    {
        [$h, $m, $s] = array_pad(explode(':', $time), 3, 0);

        return (int) $h * 60 + (int) $m + (int) $s / 60;
    }

    private static function duration(array $row): float
    {
        return isset($row['duration']) ? (float) $row['duration']
            : max(0, self::minutes($row['end_time']) - self::minutes($row['start_time']));
    }

    private function saveTasks(array $actor, string $day, array $input): void
    {
        $data = validator($input, [
            'tasks' => 'required|array|list|min:1',
            'tasks.*' => 'array:id,project,task_name,activity_description,duration',
            'tasks.*.id' => 'sometimes|required|string|distinct:strict',
            'tasks.*.task_name' => 'required|string|max:255',
            'tasks.*.activity_description' => 'required|string|max:16000',
            'tasks.*.project' => 'required|string',
            'tasks.*.duration' => 'required|numeric|gt:0|max:1440',
            'removed' => 'sometimes|array|list',
            'removed.*' => 'required|string|distinct:strict',
            'submit' => 'sometimes|boolean',
        ])->validate();
        $existing = $this->records('activities')->where('parent_id', $day)->pluck('external_id')->all();
        $expected = array_merge(array_column($data['tasks'], 'id'), $data['removed'] ?? []);
        sort($existing);
        sort($expected);
        abort_if($existing !== $expected, 409, 'Tasks changed. Refresh the day and try again.');
        foreach ($data['removed'] ?? [] as $id) {
            $this->mutate($actor, 'activities', $id, 'DELETE', [], true);
        }
        foreach ($data['tasks'] as $task) {
            $id = $task['id'] ?? null;
            unset($task['id']);
            $task['eod_submission'] = $day;
            if (! $id) {
                $task += ['task_status' => 'Completed', 'completion_percentage' => 100,
                    'activity_type' => 'Other', 'billable_status' => 'Non-Billable', 'priority' => 'Medium'];
            }
            $this->mutate($actor, 'activities', $id, $id ? 'PATCH' : 'POST', ['record' => $task], true);
        }
        $this->recount($this->record('eod', $day));
        if ($data['submit'] ?? false) {
            $this->mutate($actor, 'eod', $day, 'PATCH', ['transition' => 'submit']);
        }
    }

    public function recount(PortalRecord $eod): void
    {
        $minutes = $this->records('activities')->where('parent_id', $eod->external_id)->get()
            ->sum(fn ($activity) => self::duration($activity->payload));
        abort_if(round($minutes, 8) > 1440, 422, 'Daily hours cannot exceed 24.');
        $this->write('eod', $eod->external_id, array_replace($eod->payload, ['total_working_hours' => round($minutes / 60, 2)]));
    }

    private function weekly(array $actor, string $id, ?PortalRecord $old, array $input): string
    {
        $data = validator($input, [
            'transition' => 'required|in:submit,approve,reject', 'comments' => 'nullable|string|max:16000',
            'weekStart' => 'nullable|date_format:Y-m-d', 'employeeId' => 'nullable|string|max:36',
        ])->validate();
        $action = $data['transition'];
        $note = $data['comments'] ?? '';
        $event = null;
        $row = $old?->payload ?? [];
        if ($action !== 'submit') {
            abort_unless($actor['role'] === 'Admin', 403, 'Admin review required.');
            abort_unless($old && in_array($old->status, ['Pending Approval', 'Resubmitted'], true), 409, 'Report is not awaiting approval.');
            abort_if($action === 'reject' && $note === '', 422, 'Rejection comments required.');
            $event = $action === 'approve' ? 'Approved' : 'Rejected';
            $changes = ['Weekly_Status' => $event, 'Is_Locked' => $action === 'approve',
                'Decision_On' => now()->toISOString(), 'Manager_Comments' => $note];
        } else {
            $owner = $old?->owner ?? $data['employeeId'] ?? $actor['id'];
            $this->own($actor, $owner);
            $employee = $this->record('employees', $owner)->payload;
            $date = $old?->record_date ?? $data['weekStart'] ?? null;
            abort_unless($date && CarbonImmutable::parse($date)->dayOfWeek === config('portal.week_start'), 422, 'Choose the configured week start day.');
            $end = CarbonImmutable::parse($date)->addDays(6)->toDateString();
            abort_if($this->records('weekly')->where('owner', $owner)->where('external_id', '!=', $id)->whereBetween('record_date', [
                CarbonImmutable::parse($date)->subDays(6)->toDateString(), $end,
            ])->exists(), 409, 'Overlapping weekly report exists.');
            abort_if($old && (! in_array($old->status, ['Draft', 'Rejected'], true) || $this->locked($row['Is_Locked'] ?? null)), 409, 'Weekly report is locked.');
            $event = $old?->status === 'Rejected' ? 'Resubmitted' : null;
            abort_if($event && $note === '', 422, 'Resubmission remarks required.');
            $daily = $this->records('eod')->where('owner', $owner)->whereBetween('record_date', [$date, $end])->orderBy('record_date')->get();
            abort_if($daily->isEmpty() || $daily->contains(fn ($eod) => ! in_array($eod->status, ['Submitted', 'Resubmitted'], true)), 409, 'Submit all daily EODs before weekly submission.');
            $activities = $this->records('activities')->whereIn('parent_id', $daily->pluck('external_id'))->get();
            abort_if($activities->isEmpty(), 422, 'No activities in reporting week.');
            $projects = $this->records('projects')->whereIn('external_id', $activities->pluck('project_id'))->get()->keyBy('external_id');
            $groups = [];
            $minutes = 0;
            foreach ($activities as $activity) {
                $entry = $activity->payload;
                $duration = self::duration($entry);
                abort_if($duration <= 0, 409, 'Invalid activity time.');
                $minutes += $duration;
                $label = $projects->get($activity->project_id)?->payload['project_name'] ?? 'Unassigned';
                $groups[$label] = ($groups[$label] ?? 0) + $duration;
            }
            $byDay = $activities->groupBy('parent_id');
            $completed = $activities->where('status', 'Completed')->count();
            $changes = [
                'Employee' => $owner, 'Week_Start_Date' => $date, 'Week_End_Date' => $end,
                'Reporting_Manager' => $employee['reporting_manager'] ?? '',
                'Weekly_Status' => $event ?? 'Pending Approval', 'Is_Locked' => true,
                'Submitted_On' => now()->toISOString(), 'Total_Working_Hours' => round($minutes / 60, 2),
                'Completed_Tasks' => $completed, 'Pending_Tasks' => $activities->count() - $completed,
                'Daily_Activities_Summary' => $daily->map(fn ($day) => $day->record_date.': '."\n".
                    collect($byDay->get($day->external_id))->map(fn ($entry) => $entry->payload['task_name'].' ('.round(self::duration($entry->payload) / 60, 2).' h)')->implode('; '))->implode("\n"),
                'Project_Wise_Summary' => collect($groups)->map(fn ($value, $label) => $label.': '.number_format($value / 60, 2, '.', '').' h')->implode("\n"),
                'Blockers_Summary' => '',
                'Resubmission_Remarks' => $note,
            ];
        }
        $this->write('weekly', $id, array_replace($row, $changes));
        if ($event) {
            $reference = (string) Str::uuid();
            $this->write('approvals', $reference, ['Weekly_Report' => $id, 'approver_name' => $actor['name'],
                'action_taken' => $event, 'comments' => $note, 'approval_timestamp' => now()->toISOString(),
                'decision_reference' => $reference]);
        }

        return $id;
    }
}
