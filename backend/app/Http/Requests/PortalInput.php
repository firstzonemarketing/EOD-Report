<?php

namespace App\Http\Requests;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PortalInput
{
    public static function validate(string $module, array $data, bool $create): array
    {
        $required = $create ? 'required' : 'sometimes|required';
        $text = 'nullable|string|max:255';
        $long = 'nullable|string|max:16000';
        $date = 'nullable|date_format:Y-m-d';
        $id = 'string|regex:/^[a-zA-Z0-9-]{1,36}$/';
        $rules = match ($module) {
            'employees' => [
                'employee_name' => "$required|string|max:255", 'email_address' => "$required|email:rfc|max:254",
                'department' => $text, 'designation' => $text, 'reporting_manager' => $text,
                'joining_date' => $date, 'working_hours_per_day' => 'nullable|integer|min:1|max:24',
                'employment_status' => Rule::in(['Active', 'Inactive']), 'employee_code' => $text,
                'Password' => "$required|string|min:12|max:128",
            ],
            'projects' => [
                'project_name' => "$required|string|max:255", 'project_code' => "$required|string|regex:/^[A-Za-z0-9_-]{1,80}$/",
                'project_description' => $long, 'project_manager' => $text, 'start_date' => $date, 'end_date' => $date,
                'project_status' => Rule::in(['Not Started', 'In Progress', 'On Hold', 'Completed']),
                'assigned_employees' => 'array|list|max:200', 'assigned_employees.*' => "required|distinct|$id",
            ],
            'eod' => [
                'employee_name' => "sometimes|required|$id", 'project_lookup' => "nullable|$id",
                'reporting_date' => "$required|date_format:Y-m-d", 'daily_summary' => $long,
                'challenges_and_blockers' => $long, 'support_required' => $long, 'plan_for_tomorrow' => $long,
            ],
            'activities' => [
                'eod_submission' => "$required|$id", 'project' => "$required|$id",
                'task_name' => "$required|string|max:255", 'activity_description' => $long,
                'activity_type' => Rule::in(['Training', 'Support', 'Meeting', 'Documentation', 'Development', 'Research', 'Testing', 'Other']),
                'start_time' => "$required|date_format:H:i,H:i:s", 'end_time' => "$required|date_format:H:i,H:i:s",
                'priority' => Rule::in(['High', 'Low', 'Medium']),
                'task_status' => Rule::in(['Not Started', 'In Progress', 'Completed', 'Blocked']),
                'completion_percentage' => 'nullable|numeric|min:0|max:100',
                'billable_status' => Rule::in(['Billable', 'Non-Billable']), 'remarks' => $long,
            ],
            default => abort(405, 'Module is read-only.'),
        };

        abort_if(array_diff_key($data, $rules), 422, 'Unsupported record field.');

        return Validator::make($data, $rules)->validate();
    }
}

