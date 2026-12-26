const assert = require('node:assert/strict');
const {randomUUID} = require('node:crypto');
const {readFileSync} = require('node:fs');

const base = process.env.PORTAL_TEST_API || 'http://localhost:8000/api';
const origin = process.env.PORTAL_TEST_ORIGIN || 'http://localhost:3000';
const credentials = process.argv[2];
if (!credentials || process.env.PORTAL_TEST_DISPOSABLE !== '1') {
  throw new Error('Supply a disposable test database and a JSON file with its admin email and password.');
}
const adminLogin = JSON.parse(readFileSync(credentials, 'utf8'));

function session() {
  const cookies = new Map();
  let csrf;
  return {
    async send(path, {method = 'GET', body, status = 200, token = true, raw = false, source = origin} = {}) {
      const headers = {Accept: 'application/json', Origin: source, Cookie: [...cookies.values()].join('; ')};
      if (token && csrf && method !== 'GET') headers['X-CSRF-TOKEN'] = csrf;
      if (body && !(body instanceof FormData)) headers['Content-Type'] = 'application/json';
      const response = await fetch(base + path, {method, headers, body: body instanceof FormData ? body : body ? JSON.stringify(body) : undefined});
      for (const header of response.headers.getSetCookie()) {
        const cookie = header.split(';')[0];
        cookies.set(cookie.split('=')[0], cookie);
      }
      assert.equal(response.status, status, method + ' ' + path + (response.status !== status ? ' ' + await response.text() : ''));
      if (raw) return response;
      const data = await response.json();
      assert.equal(data.success, status < 400);
      csrf = data.token || csrf;
      return data;
    },
  };
}

async function main() {
  const admin = session(), employee = session(), guest = session();
  assert.notEqual((await guest.send('/csrf', {raw: true, source: 'https://untrusted.example'})).headers.get('access-control-allow-origin'), 'https://untrusted.example');
  assert.equal((await guest.send('/csrf', {raw: true})).headers.get('access-control-allow-origin'), origin);
  await guest.send('/snapshot', {status: 401});
  await guest.send('/login', {method: 'POST', body: adminLogin, token: false, status: 419});
  await admin.send('/csrf');
  await admin.send('/login', {method: 'POST', body: {email: 'missing@example.test', password: 'unrecognized-password'}, status: 401});
  const signed = await admin.send('/login', {method: 'POST', body: adminLogin});
  assert.equal(signed.user.role, 'Admin');
  assert.equal((await admin.send('/session')).user.role, 'Admin');
  await admin.send('/snapshot');

  const write = (client, path, method, body, status = 200) => client.send('/records/'+path, {method, body, status});
  const create = async (client, module, record) => (await write(client, module, 'POST', {record}, 201)).data.ID;
  const suffix = randomUUID().slice(0, 8);
  const email = 'employee-' + suffix + '@example.test', password = randomUUID();
  const person = await create(admin, 'employees', {employee_name: 'Employee ' + suffix, email_address: email, working_hours_per_day: 8, department: 'Operations', Password: password});
  await write(admin, 'employees/'+person, 'PATCH', {record: {designation: 'Analyst'}});
  const temporaryPerson = await create(admin, 'employees', {employee_name: 'Temporary', email_address: 'temp-'+email, Password: password});
  await write(admin, 'employees/'+temporaryPerson, 'DELETE');
  await write(admin, 'employees/'+person, 'PATCH', {record: {Password: password}});
  await employee.send('/csrf');
  await employee.send('/login', {method: 'POST', body: {email, password}});
  await employee.send('/snapshot', {status: 403});
  const replacement = randomUUID();
  await employee.send('/password', {method: 'POST', body: {password: replacement, password_confirmation: replacement}});
  const project = await create(admin, 'projects', {project_name: 'API workflow ' + suffix, project_code: 'API-'+suffix, assigned_employees: [person]});
  await write(admin, 'projects/'+project, 'PUT', {record: {project_status: 'In Progress'}});
  const tempProject = await create(admin, 'projects', {project_name: 'Temporary', project_code: 'TEMP-'+suffix});
  await write(admin, 'projects/'+tempProject, 'DELETE');
  await write(employee, 'projects/'+project, 'PATCH', {record: {project_name: 'Unauthorized'}}, 403);
  await employee.send('/records/settings/unavailable', {status: 404});
  await employee.send('/records/eod/unavailable', {status: 404});
  assert.equal((await employee.send('/records/projects/'+project)).data.assigned_employees[0], person);

  const temporary = await create(employee, 'eod', {reporting_date: '2026-11-29'});
  await write(employee, 'eod/'+temporary, 'DELETE');
  const eod = await create(employee, 'eod', {reporting_date: '2026-11-30', project_lookup: project, daily_summary: 'Finished workflow'});
  await write(employee, 'eod/'+eod, 'PATCH', {record: {challenges_and_blockers: 'None'}});
  await write(employee, 'eod/'+eod, 'PATCH', {transition: 'submit'}, 422);
  const details = {eod_submission: eod, project, task_name: 'Report implementation', start_time: '09:00', end_time: '10:00', task_status: 'Completed'};
  const activity = await create(employee, 'activities', details);
  const tempActivity = await create(employee, 'activities', {...details, start_time: '10:30', end_time: '11:30'});
  await write(employee, 'activities/'+tempActivity, 'DELETE');
  await write(employee, 'activities', 'POST', {record: {...details, start_time: '09:30'}}, 409);
  await write(employee, 'activities/'+activity, 'PATCH', {record: {end_time: '10:30'}});
  await write(employee, 'eod/'+eod, 'DELETE', undefined, 409);
  await write(admin, 'employees/'+person, 'DELETE', undefined, 409);
  await write(admin, 'projects/'+project, 'DELETE', undefined, 409);
  const result = await employee.send('/records/activities?q=implementation&status=Completed&from=2026-11-30&sort=date&per_page=1');
  assert.equal(result.pagination.total, 1);
  assert.equal(result.data[0].duration, 90);
  assert.equal((await employee.send('/records/eod/'+eod)).data.total_working_hours, 1.5);

  const path = '/records/activities/'+activity+'/files';
  const upload = (contents, mime, name) => {
    const form = new FormData();
    form.append('file', new Blob([contents], {type: mime}), name);
    return form;
  };
  const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jPrsAAAAASUVORK5CYII=', 'base64');
  await employee.send(path, {method: 'POST', body: upload('<html/>', 'text/html', 'fake.png'), status: 422});
  const attachment = (await employee.send(path, {method: 'POST', body: upload(png, 'image/png', 'pixel.png'), status: 201})).data;
  assert.equal(attachment.mime, 'image/png');
  const media = await employee.send(path+'/'+attachment.id, {raw: true});
  assert.deepEqual(Buffer.from(await media.arrayBuffer()), png);
  await guest.send(path+'/'+attachment.id, {status: 401});
  assert.equal((await employee.send(path)).data.length, 1);
  if (process.env.PORTAL_TEST_VIDEO) {
    const video = readFileSync(process.env.PORTAL_TEST_VIDEO);
    const replacement = await employee.send(path+'/'+attachment.id, {method: 'POST', body: upload(video, 'video/webm', 'sample.webm')});
    assert.equal(replacement.data.id, attachment.id);
    assert.equal(replacement.data.mime, 'video/webm');
    assert.deepEqual(Buffer.from(await (await employee.send(path+'/'+attachment.id, {raw: true})).arrayBuffer()), video);
  }
  await employee.send(path+'/'+attachment.id, {method: 'DELETE'});
  assert.equal((await employee.send(path)).data.length, 0);

  await write(employee, 'eod/'+eod, 'PATCH', {transition: 'submit'});
  const week = (await write(employee, 'weekly', 'POST', {transition: 'submit', weekStart: '2026-11-30'}, 201)).data.ID;
  await write(employee, 'activities/'+activity, 'DELETE', undefined, 409);
  await write(employee, 'weekly/'+week, 'PATCH', {transition: 'approve'}, 403);
  await write(admin, 'weekly/'+week, 'PATCH', {transition: 'reject'}, 422);
  await write(admin, 'weekly/'+week, 'PATCH', {transition: 'reject', comments: 'Add final notes.'});
  await write(employee, 'activities/'+activity, 'PATCH', {record: {remarks: 'Finished'}});
  await write(employee, 'weekly/'+week, 'PATCH', {transition: 'submit'}, 422);
  await write(employee, 'weekly/'+week, 'PATCH', {transition: 'submit', comments: 'Added notes.'});
  await write(admin, 'weekly/'+week, 'PATCH', {transition: 'approve'});
  const workspace = (await employee.send('/snapshot')).data;
  assert.deepEqual(workspace.settings, []);
  assert.equal(workspace.weekly[0].Weekly_Status, 'Approved');
  assert.equal(workspace.weekly[0].Total_Working_Hours, 1.5);
  assert.deepEqual(workspace.approvals.map(item => item.action_taken), ['Approved', 'Resubmitted', 'Rejected']);
  assert.equal(workspace.employees.length, 1);
  await write(admin, 'employees/'+person, 'PATCH', {record: {employment_status: 'Inactive'}});
  await employee.send('/session', {status: 401});
  await admin.send('/logout', {method: 'POST'});
  await admin.send('/session', {status: 401});
  console.log('HTTP workflow passed: sessions, CSRF, CORS, role scoping, CRUD, filters, attachments, weekly decisions and lock enforcement.');
}

main().catch(error => { console.error(error); process.exitCode = 1; });



