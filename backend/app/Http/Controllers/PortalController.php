<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Portal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class PortalController extends Controller
{
    public function __construct(private Portal $portal) {}

    public function csrf(Request $request)
    {
        return response()->json(['success' => true, 'token' => $request->session()->token()]);
    }

    public function login(Request $request)
    {
        $input = $request->validate(['username' => 'required_without:email|string|max:254', 'email' => 'required_without:username|email:rfc|max:254', 'password' => 'required|string|max:128']);
        $identifier = strtolower($input['username'] ?? $input['email']);
        $account = User::where(str_contains($identifier, '@') ? 'email' : 'username', $identifier)->first();
        $valid = password_verify($input['password'], $account?->password ?? '$argon2id$v=19$m=65536,t=4,p=1$UUNZcTJXWEdURk9pSlpmSg$imrwQiE8ioj7O+ow4LVi/gPsZ3vvN2uosuJknok3KOQ');
        $user = $valid ? $this->portal->profile($account) : null;
        abort_unless($user, 401, 'Invalid username or password.');
        if (Hash::needsRehash($account->password)) {
            $account->forceFill(['password' => Hash::make($input['password'])])->save();
        }
        Auth::login($account);
        $request->session()->put('temporary_login', $user['mustChangePassword']);
        $request->session()->regenerate();

        return response()->json(['success' => true, 'user' => $user, 'token' => $request->session()->token()]);
    }

    public function changePassword(Request $request)
    {
        $input = $request->validate(['password' => 'required|string|min:12|max:128|confirmed']);
        $account = $request->user();
        abort_unless($account->must_change_password, 403, 'No temporary password.');
        abort_if(Hash::check($input['password'], $account->password), 422, 'Choose a different password.');

        DB::transaction(function () use ($account, $input) {
            $updated = DB::table('users')->where('id', $account->id)
                ->where('must_change_password', true)->where('password', $account->password)
                ->update(['password' => Hash::make($input['password']), 'must_change_password' => false,
                    'remember_token' => null, 'updated_at' => now()]);
            abort_unless($updated, 401, 'Sign in required.');
            DB::table('sessions')->where('user_id', $account->id)->delete();
        });
        $account->refresh();
        $request->session()->forget('temporary_login');
        $request->session()->regenerate(true);

        return response()->json(['success' => true, 'token' => $request->session()->token()]);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['success' => true]);
    }

    public function session(Request $request)
    {
        return response()->json(['success' => true, 'user' => $request->attributes->get('actor')]);
    }

    public function snapshot(Request $request)
    {
        $actor = $request->attributes->get('actor');
        $data = DB::transaction(function () use ($actor) {
            $data = [];
            foreach (Portal::MODULES as $module) {
                $data[$module] = $this->portal->scoped($module, $actor)->orderByDesc('id')->get()
                    ->map(fn ($record) => $this->portal->visibleRow($record, $actor))->all();
            }

            return $data;
        });

        return response()->json(['success' => true, 'user' => $actor, 'data' => $data]);
    }

    public function index(Request $request, string $module)
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:100', 'status' => 'nullable|string|max:40',
            'employee' => 'nullable|string|max:36', 'project' => 'nullable|string|max:36',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'sort' => 'nullable|in:newest,oldest,date', 'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $actor = $request->attributes->get('actor');
        $query = $this->portal->scoped($module, $actor);
        foreach (['status' => 'status', 'employee' => 'owner', 'project' => 'project_id'] as $filter => $column) {
            if (isset($filters[$filter])) {
                $query->where($column, $filters[$filter]);
            }
        }
        foreach (['from' => '>=', 'to' => '<='] as $filter => $operator) {
            if (isset($filters[$filter])) {
                $query->where('record_date', $operator, $filters[$filter]);
            }
        }
        if (isset($filters['q'])) {
            $fields = match ($module) {
                'employees' => ['employee_name', 'email_address', 'department', 'designation', 'employee_code'],
                'projects' => ['project_name', 'project_code', 'project_description', 'project_manager'],
                'eod' => ['daily_summary', 'challenges_and_blockers', 'submission_reference'],
                'activities' => ['task_name', 'activity_type', 'activity_description', 'remarks'],
                'weekly' => ['Weekly_Status', 'Daily_Activities_Summary', 'Project_Wise_Summary'],
                'approvals' => ['approver_name', 'action_taken', 'comments', 'decision_reference'],
                'settings' => ['setting_name', 'setting_value', 'setting_type', 'configuration_code'],
            };
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($nested) use ($fields, $term) {
                foreach ($fields as $field) {
                    $nested->orWhereRaw("LOWER(JSON_EXTRACT(payload, ?)) LIKE ? ESCAPE '!'", ['$.'.$field, $term]);
                }
            });
        }
        if (($filters['sort'] ?? '') === 'date') {
            $query->orderByDesc('record_date');
        }
        $page = $query->orderBy('id', ($filters['sort'] ?? '') === 'oldest' ? 'asc' : 'desc')->paginate($filters['per_page'] ?? 25);

        return response()->json(['success' => true, 'data' => $page->getCollection()->map(fn ($record) => $this->portal->visibleRow($record, $actor)),
            'pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function show(Request $request, string $module, string $id)
    {
        $actor = $request->attributes->get('actor');
        $record = $this->portal->scoped($module, $actor)->where('external_id', $id)->firstOrFail();

        return response()->json(['success' => true, 'data' => $this->portal->visibleRow($record, $actor)]);
    }

    public function mutate(Request $request, string $module, ?string $id = null)
    {
        abort_if(strlen($request->getContent()) > 65536, 413, 'Request too large.');
        $id = $this->portal->transaction(function () use ($request, $module, $id) {
            $actor = $this->portal->profile($request->user()?->fresh());
            abort_unless($actor, 401, 'Sign in required.');

            return $this->portal->mutate($actor, $module, $id, $request->method(), $request->all());
        });

        return response()->json(['success' => true, 'data' => ['ID' => $id]], $request->isMethod('POST') ? 201 : 200);
    }
}
