import {Data, Module, Rec, User, dateKey, lookupId, scoped, shift, sumHours, today, weekStart} from './schema';
import {demoUsers, seed} from '../tests/domain-fixture';

const DATA_KEY = 'dars-gh-pages-data-v1';
const USER_KEY = 'dars-gh-pages-user-v1';

function buildInitialData(): Data {
  const base = seed();
  const wStart = weekStart(today(), 1);
  const wEnd = shift(wStart, 6);
  const emp1Eods = base.eod.filter(e => lookupId(e.employee_name) === 'emp-1');
  const emp1Acts = base.activities.filter(a => emp1Eods.some(e => e.ID === lookupId(a.eod_submission)));
  return {
    ...base,
    weekly: [
      {
        ID: 'w-demo-1',
        Employee: 'emp-1',
        Week_Start_Date: wStart,
        Week_End_Date: wEnd,
        Weekly_Status: 'Pending Approval',
        Total_Working_Hours: Number(sumHours(emp1Acts, 'minutes').toFixed(2)),
        Completed_Tasks: emp1Acts.filter(a => a.task_status === 'Completed').length,
        Pending_Tasks: emp1Acts.filter(a => a.task_status !== 'Completed').length,
        Daily_Activities_Summary: emp1Acts.map(a => `${a.task_name} (${a.task_status})`).join('; '),
        Project_Wise_Summary: 'Customer Portal, Operations Automation',
        Blockers_Summary: 'None reported in static preview',
        Manager_Comments: '',
        Is_Locked: true,
      },
    ],
  };
}

function readData(): Data {
  try {
    const raw = localStorage.getItem(DATA_KEY);
    if (raw) return JSON.parse(raw) as Data;
  } catch {}
  const initial = buildInitialData();
  try {
    localStorage.setItem(DATA_KEY, JSON.stringify(initial));
  } catch {}
  return initial;
}

function writeData(next: Data) {
  localStorage.setItem(DATA_KEY, JSON.stringify(next));
}

function readUser(): User | null {
  try {
    const raw = localStorage.getItem(USER_KEY);
    if (!raw) return null;
    return JSON.parse(raw) as User;
  } catch {
    return null;
  }
}

function recalculateEods(data: Data): Data {
  return {
    ...data,
    eod: data.eod.map(e => ({
      ...e,
      total_working_hours: Number(
        sumHours(
          data.activities.filter(a => lookupId(a.eod_submission) === e.ID),
          'minutes',
        ).toFixed(2),
      ),
    })),
  };
}

export async function previewCall(action: string, params: Record<string, unknown> = {}) {
  if (action === 'logout') {
    localStorage.removeItem(USER_KEY);
    return {success: true};
  }

  if (action === 'login') {
    const input = String(params.username || '').trim().toLowerCase();
    const password = String(params.password || '');
    if (!input || !password) throw new Error('Username and password are required.');
    const data = readData();
    let matched: User | undefined = demoUsers.find(
      u => u.email.toLowerCase() === input || u.role.toLowerCase() === input || u.name.toLowerCase() === input,
    );
    if (!matched) {
      const emp = data.employees.find(
        e =>
          String(e.email_address || '').toLowerCase() === input ||
          String(e.employee_code || '').toLowerCase() === input,
      );
      if (emp && emp.employment_status === 'Active') {
        matched = {
          id: `preview-${emp.ID}`,
          employeeId: emp.ID,
          name: String(emp.employee_name),
          email: String(emp.email_address),
          role: 'Employee',
        };
      }
    }
    if (!matched) throw new Error('Use admin@example.test or alex@example.test for GitHub Pages preview.');
    localStorage.setItem(USER_KEY, JSON.stringify(matched));
    return {success: true, user: matched};
  }

  const user = readUser();
  if (!user) throw new Error('Sign in required.');

  if (action === 'session') {
    return {success: true, user};
  }

  if (action === 'snapshot') {
    const data = readData();
    return {success: true, user, data: scoped(data, user)};
  }

  if (action === 'password') {
    return {success: true};
  }

  if (action === 'mutate') {
    let data = readData();
    const mod = String(params.module || '');

    if (mod === 'eod' && params.transition === 'submit') {
      const id = String(params.id || '');
      data = {
        ...data,
        eod: data.eod.map(e =>
          e.ID === id ? {...e, approval_status: 'Submitted', submission_date_time: today()} : e,
        ),
      };
      writeData(data);
      return {success: true, data: {warning: 'Daily EOD submitted in browser preview.'}};
    }

    if (mod === 'weekly') {
      const transition = String(params.transition || '');
      const id = params.id ? String(params.id) : '';
      const comments = String(params.comments || '');
      if (transition === 'approve' || transition === 'reject') {
        if (user.role !== 'Admin') throw new Error('Admin only.');
        const status = transition === 'approve' ? 'Approved' : 'Rejected';
        const target = data.weekly.find(w => w.ID === id);
        if (!target) throw new Error('Weekly report not found.');
        data = {
          ...data,
          weekly: data.weekly.map(w =>
            w.ID === id
              ? {...w, Weekly_Status: status, Is_Locked: transition === 'approve', Manager_Comments: comments}
              : w,
          ),
          approvals: [
            {
              ID: `h-${Date.now()}`,
              Weekly_Report: id,
              eod_submission: '',
              approver_name: user.name,
              action_taken: status,
              comments: comments || (status === 'Approved' ? 'Approved in static preview' : ''),
              approval_timestamp: today(),
              decision_reference: `PREV-${Date.now().toString().slice(-4)}`,
            },
            ...data.approvals,
          ],
        };
        writeData(data);
        return {success: true, data: {warning: `Weekly report ${status.toLowerCase()} in browser preview.`}};
      }

      if (transition === 'submit') {
        const empId = String(params.employeeId || user.employeeId);
        const wStart = String(params.weekStart || weekStart(today(), 1));
        const wEnd = shift(wStart, 6);
        const existing = id
          ? data.weekly.find(w => w.ID === id)
          : data.weekly.find(w => lookupId(w.Employee) === empId && dateKey(w.Week_Start_Date) === wStart);
        const weekEods = data.eod.filter(
          e =>
            lookupId(e.employee_name) === empId &&
            dateKey(e.reporting_date) >= wStart &&
            dateKey(e.reporting_date) <= wEnd,
        );
        const weekActs = data.activities.filter(a => weekEods.some(e => e.ID === lookupId(a.eod_submission)));
        const nextStatus = existing?.Weekly_Status === 'Rejected' ? 'Resubmitted' : 'Pending Approval';
        const nextWeekly: Rec = {
          ID: existing?.ID || `w-${Date.now()}`,
          Employee: empId,
          Week_Start_Date: wStart,
          Week_End_Date: wEnd,
          Weekly_Status: nextStatus,
          Total_Working_Hours: Number(sumHours(weekActs, 'minutes').toFixed(2)),
          Completed_Tasks: weekActs.filter(a => a.task_status === 'Completed').length,
          Pending_Tasks: weekActs.filter(a => a.task_status !== 'Completed').length,
          Daily_Activities_Summary: weekActs.map(a => `${a.task_name} (${a.task_status})`).join('; ') || 'No activities',
          Project_Wise_Summary: 'Calculated in browser preview',
          Blockers_Summary: weekEods.map(e => e.challenges_and_blockers).filter(Boolean).join('; ') || 'None',
          Manager_Comments: comments || existing?.Manager_Comments || '',
          Is_Locked: true,
        };
        data = {
          ...data,
          weekly: existing
            ? data.weekly.map(w => (w.ID === existing.ID ? nextWeekly : w))
            : [nextWeekly, ...data.weekly],
        };
        writeData(data);
        return {success: true, data: {warning: 'Weekly report submitted in browser preview.'}};
      }
    }

    const m = mod as Module;
    const op = String(params.operation || '');
    const id = params.id ? String(params.id) : '';
    const record = (params.record || {}) as Record<string, any>;

    function applyTasks(day:string) {
      if (m !== 'eod' || !Array.isArray(params.tasks)) return;
      const tasks = params.tasks.map((t,index)=>{
        const old = data.activities.find(a=>a.ID===t.id && lookupId(a.eod_submission)===day);
        return {task_status:'Completed',completion_percentage:100,activity_type:'Other',
          billable_status:'Non-Billable',...old,ID:old?.ID??'task-'+Date.now()+'-'+index,
          eod_submission:day,project:t.project,task_name:t.task_name,activity_description:t.activity_description,duration:t.duration};
      });
      data.activities = [...tasks,...data.activities.filter(a=>lookupId(a.eod_submission)!==day)];
      if (params.submit) data.eod = data.eod.map(e=>e.ID===day?{...e,approval_status:'Submitted'}:e);
      data = recalculateEods(data);
    }

    if (op === 'delete') {
      data = {...data, [m]: data[m].filter(r => r.ID !== id)};
      if (m === 'activities') data = recalculateEods(data);
      writeData(data);
      return {success: true};
    }

    if (op === 'create') {
      const nextId = `${m}-${Date.now()}`;
      let created: Rec = {ID: nextId, ...record};
      if (m === 'eod') {
        const emp = data.employees.find(e => e.ID === lookupId(record.employee_name));
        created = {
          ...created,
          eod_id: Math.max(0, ...data.eod.map(x => Number(x.eod_id) || 0)) + 1,
          department: emp?.department || '',
          reporting_manager: emp?.reporting_manager || '',
          approval_status: 'Draft',
          total_working_hours: 0,
          submission_reference: `PREV-${nextId.slice(-4)}`,
        };
      }
      if (m === 'employees') {
        created = {
          ...created,
          employee_code: `EMP-${String(data.employees.length + 1).padStart(3, '0')}`,
          Role: 'Employee',
        };
        delete created.Password;
      }
      data = {...data, [m]: [created, ...data[m]]};
      applyTasks(nextId);
      if (m === 'activities') data = recalculateEods(data);
      writeData(data);
      return {success: true, data: created};
    }

    if (op === 'update') {
      data = {
        ...data,
        [m]: data[m].map(r => {
          if (r.ID !== id) return r;
          const updated = {...r, ...record};
          delete updated.Password;
          return updated;
        }),
      };
      applyTasks(id);
      if (m === 'activities') data = recalculateEods(data);
      writeData(data);
      return {success: true};
    }
  }

  throw new Error('Workspace action unavailable in static preview.');
}
