import {Data, User} from './schema';
import {previewCall} from './preview';

const api = (process.env.NEXT_PUBLIC_API_BASE_URL || '/api').replace(/\/$/, '');
export const staticPreview = process.env.NEXT_PUBLIC_STATIC_PREVIEW === 'true';
export const unit = 'minutes';
let csrfToken = '';

export async function request(path: string, method = 'GET', body?: Record<string, unknown> | FormData) {
  if (staticPreview) {
    throw new Error('Backend attachments and server API requests are unavailable in static GitHub Pages preview.');
  }
  if (method !== 'GET' && !csrfToken) {
    csrfToken = (await request('/csrf')).token;
  }
  let response: Response;
  try {
    response = await fetch(api + path, {
      method,
      credentials: 'include',
      headers: {
        Accept: 'application/json',
        ...(method !== 'GET' ? {'X-CSRF-TOKEN': csrfToken} : {}),
        ...(body && !(body instanceof FormData) ? {'Content-Type': 'application/json'} : {}),
      },
      body: body instanceof FormData ? body : body ? JSON.stringify(body) : undefined,
      cache: 'no-store',
    });
  } catch {
    throw new Error('Cannot reach the workspace. Check your connection and try again.');
  }
  if (response.status === 419) {
    csrfToken = '';
    throw new Error('Session expired. Try again or sign in.');
  }
  const result = await response.json().catch(() => null);
  if (!response.ok || !result || result.success === false) {
    throw new Error(result?.error || 'Workspace request failed.');
  }
  if (result.token) csrfToken = result.token;
  if (path === '/logout') csrfToken = '';
  return result;
}

export async function call(action: string, params: Record<string, unknown> = {}) {
  if (staticPreview) {
    return previewCall(action, params);
  }
  switch (action) {
    case 'login':
    case 'password':
    case 'logout':
      return request('/' + action, 'POST', params);
    case 'session':
    case 'snapshot':
      return request('/' + action);
    case 'mutate': {
      const {module, operation, id, ...data} = params;
      const path = '/records/' + encodeURIComponent(String(module)) + (id ? '/' + encodeURIComponent(String(id)) : '');
      if (operation === 'delete') return request(path, 'DELETE');
      return request(path, operation === 'create' ? 'POST' : 'PATCH', data);
    }
    default:
      throw new Error('Workspace action unavailable.');
  }
}

export async function fetchData(): Promise<{data: Data; user: User}> {
  const result = await call('snapshot');
  if (!result.user || !result.data) throw new Error('Invalid workspace response.');
  return {data: result.data, user: result.user};
}

export function filesPath(module: string, id: string, file?: string) {
  return '/records/' + encodeURIComponent(module) + '/' + encodeURIComponent(id) + '/files' +
    (file ? '/' + encodeURIComponent(file) : '');
}

export const fileUrl = (path: string) => api + path;
