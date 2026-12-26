# REST API

The examples use `http://localhost:8000/api`. Send `Accept: application/json`. Laravel issues an HTTP-only session cookie. Send credentials with each browser request and use the CSRF token in the `X-CSRF-TOKEN` header for writes.

## Sign in and session

```http
GET /api/csrf
```

```json
{"success":true,"token":"csrf-token"}
```

```http
POST /api/login
Content-Type: application/json
X-CSRF-TOKEN: csrf-token
Cookie: dars_laravel_session=<cookie>

{"username":"localemployee","password":"<password>"}
```

```json
{"success":true,"user":{"id":"7274107000000000002","employeeId":"7274107000000000002","name":"Employee","email":"employee@example.com","role":"Employee"},"token":"rotated-csrf-token"}
```

The `username` field accepts a username or email. API clients can also send an explicit `email` field. Use the rotated session cookie and token returned by login. `GET /api/session` returns the authenticated profile, `GET /api/snapshot` returns the profile and all seven scoped module arrays, and `POST /api/logout` invalidates the session. Account creation uses the admin Employees endpoint.

## Records

| Method and endpoint | Behavior |
| --- | --- |
| `GET /api/records/{module}` | Scoped list with pagination. Accepts `q`, `status`, `employee`, `project`, `from`, `to`, `sort` and `per_page` where the record has those attributes. |
| `GET /api/records/{module}/{id}` | Scoped record by string ID |
| `POST /api/records/{module}` | Create an employee, project, EOD, or activity. Weekly creation uses the submit transition. |
| `PATCH /api/records/{module}/{id}` | Update fields or run a workflow transition |
| `PUT /api/records/{module}/{id}` | Same merge semantics as PATCH |
| `DELETE /api/records/{module}/{id}` | Delete an eligible employee, project, EOD, or activity |

Use module names `employees`, `projects`, `eod`, `activities`, `weekly`, `approvals`, and `settings`. Settings and approval history are read-only in the portal. The server derives approval history from weekly decisions, and locks daily records while their weekly report awaits review or is approved. Admins manage projects and employee accounts. Employees can change their own unlocked daily records and submit their own weekly reports.

```http
POST /api/records/activities
Content-Type: application/json
X-CSRF-TOKEN: rotated-csrf-token

{"record":{"eod_submission":"<eod-id>","project":"<assigned-project-id>","task_name":"Prepare report","start_time":"09:00","end_time":"10:30","task_status":"Completed","completion_percentage":100}}
```

```json
{"success":true,"data":{"ID":"b20ab5a4-3805-4743-8463-421b8d039988"}}
```

A subsequent `GET /api/records/activities?q=Prepare&status=Completed&sort=date&per_page=10` returns records and pagination metadata.

```json
{
  "success":true,
  "data":[{
    "ID":"b20ab5a4-3805-4743-8463-421b8d039988",
    "eod_submission":"<eod-id>",
    "project":"<assigned-project-id>",
    "task_name":"Prepare report",
    "start_time":"09:00",
    "end_time":"10:30",
    "task_status":"Completed",
    "completion_percentage":100,
    "duration":90
  }],
  "pagination":{"page":1,"per_page":10,"total":1}
}
```

Durations are in minutes and daily and weekly totals are in hours. Date filters use `YYYY-MM-DD`. Sort using `newest`, `oldest`, or `date`. Page size ranges from 1 to 100.

To create an employee, send `{"record":{"employee_name":"Taylor Lee","email_address":"taylor@example.com","Password":"<initial-password>"}}` to `POST /api/records/employees`. Passwords require 12 to 128 characters. Employee roles and password hashes are controlled server-side.

## Workflow transitions

| Request | Example JSON body |
| --- | --- |
| `PATCH /api/records/eod/{id}` | `{"transition":"submit"}` |
| `POST /api/records/weekly` | `{"transition":"submit","weekStart":"2026-11-30"}` |
| `PATCH /api/records/weekly/{id}` | `{"transition":"reject","comments":"Please add the remaining tasks."}` |
| `PATCH /api/records/weekly/{id}` | `{"transition":"submit","comments":"Added the tasks."}` |
| `PATCH /api/records/weekly/{id}` | `{"transition":"approve"}` |

Admins may pass an `employeeId` when creating a weekly report for someone else. Weekly submission requires daily submissions and recorded activities. Weekly rejection requires comments and allows edits. A rejected week requires remarks to resubmit.

## Attachments

Attachments are available for projects, EOD reports and activities.

| Method and endpoint | Behavior |
| --- | --- |
| `GET /api/records/{module}/{id}/files` | List metadata |
| `POST /api/records/{module}/{id}/files` | Upload multipart field `file` |
| `GET /api/records/{module}/{id}/files/{file}` | Get bytes using the session cookie |
| `POST /api/records/{module}/{id}/files/{file}` | Replace bytes using multipart field `file` |
| `DELETE /api/records/{module}/{id}/files/{file}` | Delete the attachment |

Allowed content types include JPEG, PNG, GIF, WebP, MP4, WebM and PDF. Files are limited to 25 MB and each record can hold 30 attachments. The same role and lock rules that govern the parent record govern attachment writes. A successful upload returns HTTP 201 and metadata.

```json
{"success":true,"data":{"id":"43d0b602-8471-41ea-a2b0-18b7e1cfcdcf","name":"report.pdf","mime":"application/pdf","size":1942}}
```

## Status codes

`200` read, update, delete or workflow success, `201` created, `401` authentication required, `403` authorization denied, `404` unavailable record, `405` unsupported operation, `409` duplicate or workflow conflict, `413` request too large, `419` expired or invalid CSRF token, `422` validation error, and `429` rate limited.

```json
{"success":false,"error":"End time must be after start time."}
```

Field validation errors also include an `errors` object keyed by field name.
