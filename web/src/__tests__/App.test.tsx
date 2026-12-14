import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { App } from '../App';
import type { ImportRow, Preview } from '../types/import';

const row = (line: number, action: ImportRow['action'], name: string): ImportRow => ({
  line, action, first_name: name, last_name: "O'Brien", email: `${name.toLowerCase()}@example.com`,
  course_code: 'CS101', role: 'student', status: 'active', starts_at: '2026-03-10T20:00:00.000000Z',
  ends_at: '2026-11-10T04:00:00.000000Z', source_updated_at: '2026-02-10T19:00:00.000000Z',
  reason: action === 'skip' ? 'invalid_email' : action === 'conflict' ? 'role_conflict_in_file' : 'ok',
  detail: action === 'create' ? 'New enrolment.' : 'This row needs attention.',
  changes: action === 'create' ? { first_name: { before: null, after: name } } : {},
});
const rows = [row(1, 'create', 'Tāne'), row(5, 'skip', 'Invalid'), row(15, 'conflict', 'Wiremu')];
const preview = (): Preview => ({
  preview_id: '12345678-1234-1234-1234-123456789abc', preview_token: 'test-token', file_name: 'enrolments.csv',
  file_sha256: 'abc', db_revision: 0, expires_at: 9999999999, summary: { total: 3, create: 1, update: 0, unchanged: 0, skip: 1, conflict: 1 },
  rows, applied: false, stale: false, pagination: { page: 1, per_page: 25, total_items: 3, total_pages: 1 },
});
const response = (data: unknown, status = 200): Response => ({ ok: status >= 200 && status < 300, status, json: async () => data }) as Response;
let fetchMock: ReturnType<typeof vi.fn<(url: string, options?: RequestInit) => Promise<Response>>>;
let failApply = false;
let failUpload = false;
let holdApply: ((value: Response) => void) | null = null;
let deferApply = false;
let deferPreview = false;
let holdPreview: ((value: Response) => void) | null = null;
let deferRows = false;
let holdRows: ((value: Response) => void) | null = null;
let sequence = 0;

beforeEach(() => {
  failApply = false; failUpload = false; deferApply = false; holdApply = null; sequence = 0;
  deferPreview = false; holdPreview = null; deferRows = false; holdRows = null;
  fetchMock = vi.fn(async (url: string, options?: RequestInit): Promise<Response> => {
    if (url.endsWith('/api/health')) return response({ status: 'ok', db: 'connected' });
    if (url.endsWith('/api/sample.csv')) return { ok: true, blob: async () => new Blob(['email,first_name\na@example.com,Tāne']) } as Response;
    if (url.endsWith('/preview')) {
      if (failUpload) return response({ error: { code: 'INVALID_CSV', message: 'CSV is missing required headers: email.' } }, 422);
      sequence++;
      if (deferPreview) return new Promise((resolve) => { holdPreview = resolve; });
      return response({ ...preview(), preview_id: `${preview().preview_id.slice(0, -1)}${sequence}` }, 201);
    }
    if (url.includes('/rows?')) {
      const query = new URL(url, 'http://localhost').searchParams;
      const filtered = rows.filter((item) => (!query.get('action') || item.action === query.get('action'))
        && (!query.get('q') || `${item.first_name} ${item.email}`.includes(query.get('q') ?? '')));
      if (deferRows) return new Promise((resolve) => { holdRows = resolve; });
      return response({ ...preview(), preview_id: `${preview().preview_id.slice(0, -1)}${sequence}`, rows: filtered,
        pagination: { page: 1, per_page: 25, total_items: filtered.length, total_pages: 1 } });
    }
    if (url.endsWith('/apply') && options?.method === 'POST') {
      if (failApply) return response({ error: { code: 'STALE_PREVIEW', message: 'Database state changed. Preview again.' } }, 409);
      if (deferApply) return new Promise((resolve) => { holdApply = resolve; });
      return response({ status: 'applied', already_applied: false, summary: preview().summary, db_revision: 1 });
    }
    throw new Error(`Unexpected request: ${url}`);
  });
  vi.stubGlobal('fetch', fetchMock);
});
afterEach(() => { vi.useRealTimers(); vi.restoreAllMocks(); vi.unstubAllGlobals(); });

async function upload() {
  fireEvent.change(screen.getByLabelText('Choose CSV file'), { target: { files: [new File(['csv data'], 'enrolments.csv', { type: 'text/csv' })] } });
  await screen.findByRole('heading', { name: 'Review your changes' });
  await waitFor(() => expect(screen.getByRole('button', { name: 'Apply 1 change' })).toBeEnabled());
}

describe('Enrolment import workflow', () => {
  it('shows the upload entry point and real connection status', async () => {
    render(<App />);
    expect(screen.getByRole('heading', { name: 'Import enrolments' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Choose CSV file' })).toBeEnabled();
    await screen.findByText('Services connected');
    fireEvent.click(screen.getByRole('button', { name: 'Check API health' }));
    await waitFor(() => expect(fetchMock.mock.calls.filter(([url]) => url.endsWith('/health'))).toHaveLength(2));
  });

  it('uploads, filters records, opens field details, applies, and offers the rejects download', async () => {
    render(<App />);
    await upload();
    expect(screen.getByText("Tāne O'Brien")).toBeInTheDocument();
    fireEvent.click(screen.getByLabelText('View details for record 1'));
    const dialog = screen.getByRole('dialog', { name: 'Enrolment details' });
    expect(within(dialog).getByRole('heading', { name: 'Field changes' })).toBeInTheDocument();
    expect(within(dialog).getByRole('heading', { name: 'Learner' })).toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Done' }));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Filter by action'), { target: { value: 'conflict' } });
    await waitFor(() => expect(screen.queryByText("Tāne O'Brien")).not.toBeInTheDocument());
    await screen.findByText("Wiremu O'Brien");
    fireEvent.click(screen.getByRole('button', { name: 'Clear filters' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Apply 1 change' })).toBeEnabled());
    expect(screen.getByRole('link', { name: 'Download rejects' })).toHaveAttribute('href', expect.stringContaining('/rejects.csv'));
    fireEvent.click(screen.getByRole('button', { name: 'Apply 1 change' }));
    await screen.findByRole('heading', { name: 'Your import results' });
    expect(screen.getByText('Import complete')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Apply 1 change' })).not.toBeInTheDocument();
  });

  it('does not submit empty files and preserves a useful error state', async () => {
    render(<App />);
    await screen.findByText('Services connected');
    fireEvent.change(screen.getByLabelText('Choose CSV file'), { target: { files: [new File([], 'empty.csv')] } });
    expect(screen.getByRole('alert')).toHaveTextContent('Choose a non-empty .csv file');
    expect(fetchMock.mock.calls.filter(([url]) => url.endsWith('/preview'))).toHaveLength(0);
  });

  it('retains the selected file so a failed upload can be retried', async () => {
    failUpload = true;
    render(<App />);
    fireEvent.change(screen.getByLabelText('Choose CSV file'), { target: { files: [new File(['bad'], 'input.csv')] } });
    await screen.findByText('CSV is missing required headers: email.');
    failUpload = false;
    fireEvent.click(screen.getByRole('button', { name: 'Try upload again' }));
    await screen.findByRole('heading', { name: 'Review your changes' });
  });

  it('blocks stale apply and lets the operator refresh the same file', async () => {
    failApply = true;
    render(<App />);
    await upload();
    fireEvent.click(screen.getByRole('button', { name: 'Apply 1 change' }));
    await screen.findByText('This preview needs a refresh');
    expect(screen.getByRole('button', { name: 'Apply 1 change' })).toBeDisabled();
    failApply = false;
    fireEvent.click(screen.getByRole('button', { name: 'Refresh preview' }));
    await waitFor(() => expect(fetchMock.mock.calls.filter(([url]) => url.endsWith('/preview'))).toHaveLength(2));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Apply 1 change' })).toBeEnabled());
    expect(screen.queryByText('This preview needs a refresh')).not.toBeInTheDocument();
  });

  it('prevents duplicate apply requests while a result is pending', async () => {
    deferApply = true;
    render(<App />);
    await upload();
    const button = screen.getByRole('button', { name: 'Apply 1 change' });
    fireEvent.click(button); fireEvent.click(button);
    expect(fetchMock.mock.calls.filter(([url]) => url.endsWith('/apply'))).toHaveLength(1);
    expect(screen.getByRole('button', { name: 'Applying changes…' })).toBeDisabled();
    expect(screen.getByRole('status', { name: 'Applying your import…' })).toBeInTheDocument();
    if (!holdApply) throw new Error('Expected pending apply request');
    holdApply(response({ status: 'applied', already_applied: false, summary: preview().summary }));
    await screen.findByText('Import complete');
  });

  it('supports an empty search result without losing the preview', async () => {
    render(<App />);
    await upload();
    fireEvent.change(screen.getByLabelText('Search records'), { target: { value: 'not-a-learner' } });
    await screen.findByText('No records to show');
    expect(screen.getByText('Try a different search or clear your filters.')).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Review your changes' })).toBeInTheDocument();
  });

  it('keeps apply pending when a debounced search settles during the request', async () => {
    deferApply = true;
    render(<App />);
    await upload();
    vi.useFakeTimers();
    fireEvent.change(screen.getByLabelText('Search records'), { target: { value: 'Tāne' } });
    fireEvent.click(screen.getByRole('button', { name: 'Apply 1 change' }));
    const queriesBefore = fetchMock.mock.calls.filter(([url]) => url.includes('/rows?')).length;
    await act(async () => { await vi.advanceTimersByTimeAsync(300); });
    vi.useRealTimers();
    expect(screen.getByRole('button', { name: 'Applying changes…' })).toBeDisabled();
    expect(fetchMock.mock.calls.filter(([url]) => url.includes('/rows?'))).toHaveLength(queriesBefore);
    if (!holdApply) throw new Error('Expected pending apply');
    holdApply(response({ status: 'applied', already_applied: false, summary: preview().summary }));
    await screen.findByText('Import complete');
  });

  it('previews the sample through the real upload API boundary', async () => {
    render(<App />);
    fireEvent.click(screen.getByRole('button', { name: 'Try sample CSV' }));
    await screen.findByRole('heading', { name: 'Review your changes' });
    const call = fetchMock.mock.calls.find(([url]) => url.endsWith('/preview'));
    expect(call?.[1]?.body).toBeInstanceOf(FormData);
  });

  it('allows safe retry when the apply response cannot be confirmed', async () => {
    render(<App />);
    await upload();
    fetchMock.mockRejectedValueOnce(new Error('Network interruption'));
    fireEvent.click(screen.getByRole('button', { name: 'Apply 1 change' }));
    await screen.findByText('The apply result could not be confirmed. Retry apply safely.');
    expect(screen.getByRole('button', { name: 'Apply 1 change' })).toBeEnabled();
    fireEvent.click(screen.getByRole('button', { name: 'Apply 1 change' }));
    await screen.findByText('Import complete');
    const applies = fetchMock.mock.calls.filter(([url]) => url.endsWith('/apply'));
    expect(applies).toHaveLength(2);
    const [first, second] = applies;
    if (!first || !second) throw new Error('Expected the initial apply and its retry');
    expect(first[0]).toBe(second[0]);
    expect(first[1]?.body).toBe(second[1]?.body);
  });

  it('opens record details as a named modal and restores focus when cancelled', async () => {
    render(<App />);
    await upload();
    const trigger = screen.getByRole('button', { name: 'View details for record 1' });
    trigger.focus();
    fireEvent.click(trigger);
    const dialog = screen.getByRole('dialog', { name: 'Enrolment details' });
    expect(within(dialog).getByRole('button', { name: 'Close details' })).toHaveFocus();
    expect(document.body.style.overflow).toBe('hidden');
    expect(within(dialog).getByText('tāne@example.com')).toBeInTheDocument();
    fireEvent(dialog, new Event('cancel', { cancelable: true }));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(document.body.style.overflow).toBe('');
    expect(trigger).toHaveFocus();
  });

  it('shows a workspace skeleton while the file preview is pending', async () => {
    deferPreview = true;
    render(<App />);
    fireEvent.change(screen.getByLabelText('Choose CSV file'), { target: { files: [new File(['csv'], 'enrolments.csv')] } });
    expect(screen.getByRole('status', { name: 'Preparing your preview…' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Choose CSV file' })).not.toBeInTheDocument();
    if (!holdPreview) throw new Error('Expected pending preview');
    holdPreview(response({ ...preview(), preview_id: `${preview().preview_id.slice(0, -1)}1` }, 201));
    await screen.findByRole('heading', { name: 'Review your changes' });
    await waitFor(() => expect(screen.queryByRole('status', { name: 'Preparing your preview…' })).not.toBeInTheDocument());
  });

  it('replaces stale rows with skeletons while filters fetch fresh records', async () => {
    render(<App />);
    await upload();
    deferRows = true;
    fireEvent.change(screen.getByLabelText('Filter by action'), { target: { value: 'conflict' } });
    expect(screen.getByRole('status', { name: 'Loading enrolment records…' })).toBeInTheDocument();
    expect(screen.queryByText("Tāne O'Brien")).not.toBeInTheDocument();
    if (!holdRows) throw new Error('Expected pending filter request');
    holdRows(response({ ...preview(), rows: [rows[2]], preview_id: `${preview().preview_id.slice(0, -1)}1` }));
    await screen.findByText("Wiremu O'Brien");
    expect(screen.queryByRole('status', { name: 'Loading enrolment records…' })).not.toBeInTheDocument();
  });
});
