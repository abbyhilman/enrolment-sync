import type { ApplyResult, Preview } from '../types/import';

export function apiUrl(path: string): string {
  const base = (import.meta.env.VITE_API_BASE_URL ?? '').trim().replace(/\/+$/, '');
  return `${base}${path}`;
}

export class ApiError extends Error {
  constructor(message: string, public status: number, public code: string) {
    super(message);
  }
}

async function request<T>(path: string, options?: RequestInit): Promise<T> {
  const response = await fetch(apiUrl(path), options);
  if (!response.ok) {
    const body: unknown = await response.json().catch(() => null);
    const error = typeof body === 'object' && body !== null && 'error' in body ? body.error : null;
    const message = typeof error === 'object' && error !== null && 'message' in error
      && typeof error.message === 'string' ? error.message : `Request failed (HTTP ${response.status}).`;
    const code = typeof error === 'object' && error !== null && 'code' in error
      && typeof error.code === 'string' ? error.code : 'REQUEST_FAILED';
    throw new ApiError(message, response.status, code);
  }
  return response.json() as Promise<T>;
}

export const enrolmentApi = {
  health: () => request<{ status: string; db: string }>('/api/health'),
  async sample(): Promise<File> {
    const response = await fetch(apiUrl('/api/sample.csv'));
    if (!response.ok) throw new Error('The sample file is unavailable. Please try again.');
    return new File([await response.blob()], 'enrolments_sample.csv', { type: 'text/csv' });
  },
  preview(file: File): Promise<Preview> {
    const body = new FormData();
    body.append('file', file);
    return request<Preview>('/api/imports/preview', { method: 'POST', body });
  },
  rows(id: string, query: URLSearchParams, signal: AbortSignal): Promise<Preview> {
    return request<Preview>(`/api/imports/${id}/rows?${query}`, { signal });
  },
  apply(id: string, token: string): Promise<ApplyResult> {
    return request<ApplyResult>(`/api/imports/${id}/apply`, {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ preview_token: token }),
    });
  },
};
