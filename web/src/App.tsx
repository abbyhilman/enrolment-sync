import { useEffect, useRef, useState } from 'react';
import { ApiError, apiUrl, enrolmentApi } from './api/enrolmentApi';
import { Icon } from './components/Icon';
import { actionLabels, PreviewTable } from './components/PreviewTable';
import { LoadingSkeleton } from './components/LoadingSkeleton';
import type { Action, Preview } from './types/import';
import './App.css';

type Phase = 'idle' | 'uploading' | 'loading' | 'applying';
const actions: Action[] = ['create', 'update', 'unchanged', 'skip', 'conflict'];
const reasons = ['invalid_email', 'missing_field', 'bad_date', 'ends_before_start', 'role_conflict_in_file', 'stale_source', 'duplicate_in_file'];

export function App() {
  const [preview, setPreview] = useState<Preview | null>(null);
  const [file, setFile] = useState<File | null>(null);
  const [token, setToken] = useState('');
  const [phase, setPhase] = useState<Phase>('idle');
  const [error, setError] = useState('');
  const [health, setHealth] = useState<'checking' | 'connected' | 'error'>('checking');
  const [action, setAction] = useState('');
  const [reason, setReason] = useState('');
  const [search, setSearch] = useState('');
  const [queryText, setQueryText] = useState('');
  const [page, setPage] = useState(1);
  const [refresh, setRefresh] = useState(0);
  const [dragging, setDragging] = useState(false);
  const busy = useRef(false);
  const picker = useRef<HTMLInputElement>(null);
  const previewHeading = useRef<HTMLHeadingElement>(null);
  const previewId = preview?.preview_id;

  async function checkHealth() {
    setHealth('checking');
    try {
      const result = await enrolmentApi.health();
      setHealth(result.status === 'ok' && result.db === 'connected' ? 'connected' : 'error');
    } catch { setHealth('error'); }
  }
  useEffect(() => { void checkHealth(); }, []);
  useEffect(() => {
    if (busy.current) return;
    const timer = window.setTimeout(() => { setQueryText(search); setPage(1); }, 250);
    return () => window.clearTimeout(timer);
  }, [search, phase]);
  useEffect(() => {
    if (!previewId) return;
    const controller = new AbortController();
    const query = new URLSearchParams({ page: String(page), per_page: '25' });
    if (action) query.set('action', action);
    if (reason) query.set('reason', reason);
    if (queryText) query.set('q', queryText);
    setPhase('loading');
    void enrolmentApi.rows(previewId, query, controller.signal).then((data) => {
      if (!controller.signal.aborted) { setPreview(data); setError(''); setPhase('idle'); }
    }).catch((cause: unknown) => {
      if (controller.signal.aborted) return;
      setError(cause instanceof Error ? cause.message : 'Could not load records. Please try again.');
      if (cause instanceof ApiError && cause.status === 404) setPreview((old) => old ? { ...old, stale: true } : old);
      setPhase('idle');
    });
    return () => controller.abort();
  }, [previewId, action, reason, queryText, page, refresh]);

  async function upload(selected: File) {
    if (busy.current) return;
    if (selected.size === 0 || selected.size > 100 * 1024 * 1024 || !selected.name.toLowerCase().endsWith('.csv')) {
      setError('Choose a non-empty .csv file smaller than 100 MB.');
      return;
    }
    setFile(selected);
    busy.current = true;
    setPhase('uploading'); setError(''); setPreview(null); setToken('');
    setAction(''); setReason(''); setSearch(''); setQueryText(''); setPage(1);
    try {
      const data = await enrolmentApi.preview(selected);
      setToken(data.preview_token ?? ''); setPreview(data);
      window.setTimeout(() => previewHeading.current?.focus(), 0);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'Upload failed. Please try again.');
    } finally { busy.current = false; setPhase('idle'); }
  }
  async function sample() {
    if (busy.current) return;
    busy.current = true; setPhase('uploading'); setError('');
    try {
      const sampleFile = await enrolmentApi.sample();
      busy.current = false;
      await upload(sampleFile);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'Sample file is unavailable.');
    } finally { busy.current = false; setPhase('idle'); }
  }
  async function apply() {
    if (!preview || !token || busy.current || phase !== 'idle' || preview.stale || preview.applied) return;
    busy.current = true; setPhase('applying'); setError('');
    try {
      const result = await enrolmentApi.apply(preview.preview_id, token);
      setPreview((current) => current ? { ...current, applied: true, summary: result.summary } : current);
      previewHeading.current?.focus();
    } catch (cause) {
      if (cause instanceof ApiError && ['STALE_PREVIEW', 'INVALID_PREVIEW_TOKEN', 'PREVIEW_EXPIRED'].includes(cause.code)) setPreview((current) => current ? { ...current, stale: true } : current);
      setError(cause instanceof ApiError ? cause.message : 'The apply result could not be confirmed. Retry apply safely.');
    } finally { busy.current = false; setPhase('idle'); }
  }

  const busyUi = phase === 'uploading' || phase === 'applying';
  const changes = preview ? preview.summary.create + preview.summary.update : 0;
  const changeWord = changes === 1 ? 'change' : 'changes';
  const rejects = preview ? preview.summary.skip + preview.summary.conflict : 0;
  const step = preview?.applied || phase === 'applying' ? 3 : preview ? 2 : 1;
  const stepDescriptions = ['Choose your SIS export', 'Inspect changes and issues', 'Save eligible changes'];

  return <>
    <a className="skip-link" href="#workspace">Skip to workspace</a>
    <header className="site-header"><div className="header-inner">
      <a href="#workspace" className="brand"><span className="brand-mark"><Icon name="sync" size={23} /></span>Enrolment<span className="brand-light">Sync</span></a>
      <span className="header-divider" /><span className="workspace-label">Import workspace</span>
      <button className={`connection connection-${health}`} onClick={() => void checkHealth()} aria-label="Check API health" disabled={health === 'checking'}>
        <span className="connection-dot" />{health === 'connected' ? 'Services connected' : health === 'checking' ? 'Checking services' : 'Check connection'}
      </button>
    </div></header>
    <main id="workspace" className="workspace">
      <div className="page-intro"><div><p className="eyebrow">DATA OPERATIONS</p><h1>Import enrolments</h1>
        <p className="intro-copy">Turn your SIS export into a clear set of changes. Review every record before you apply.</p></div></div>
      <ol className="workflow-steps" aria-label="Import progress">{['Upload', 'Review', 'Apply'].map((name, i) => <li key={name}
        className={preview?.applied || step > i + 1 ? 'complete' : step === i + 1 ? 'current' : ''}
        aria-current={step === i + 1 ? 'step' : undefined}>
        <span className="step-number">{preview?.applied || step > i + 1 ? <Icon name="check" size={17} /> : String(i + 1).padStart(2, '0')}</span>
        <div className="step-copy"><strong>{name}</strong><span>{stepDescriptions[i]}</span></div>
      </li>)}</ol>
      {error && <div className="notice notice-error" role="alert"><Icon name="alert" /><div><strong>Something needs your attention</strong><p>{error}</p>
        {!preview && file && <button className="text-button" disabled={busyUi} onClick={() => void upload(file)}>Try upload again</button>}
        {preview && !preview.stale && <button className="text-button" disabled={busyUi} onClick={() => setRefresh((value) => value + 1)}>Reload records</button>}</div></div>}
      <input ref={picker} hidden type="file" accept=".csv,text/csv" aria-label="Choose CSV file" tabIndex={-1}
        onChange={(event) => { const selected = event.target.files?.[0]; if (selected) void upload(selected); event.target.value = ''; }} />
      {phase === 'uploading' ? <LoadingSkeleton variant="workspace" label="Preparing your preview…" /> : !preview ? <div className="onboarding-grid">
        <section className="panel upload-panel" aria-labelledby="upload-title"><div className="section-heading"><span className="section-kicker">01 / UPLOAD</span><h2 id="upload-title">Start with your CSV</h2><p>We’ll validate your records and show exactly what will change.</p></div>
          <div className={`dropzone ${dragging ? 'dragging' : ''}`}
            onDragOver={(event) => { event.preventDefault(); setDragging(true); }} onDragLeave={() => setDragging(false)}
            onDrop={(event) => { event.preventDefault(); setDragging(false); const dropped = event.dataTransfer.files[0]; if (dropped) void upload(dropped); }}>
            <span className="upload-icon"><Icon name="upload" size={28} /></span>
            <h3>Drop your CSV file here</h3>
            <p>or choose a file from your computer</p>
            <button className="button button-primary" disabled={busyUi} onClick={() => picker.current?.click()}><Icon name="file" size={17} />Choose CSV file</button>
            <span className="file-limit">CSV files up to 100 MB</span>
          </div>
          <div className="sample-row"><span>Want to see how it works?</span><button className="text-button" disabled={busyUi} onClick={() => void sample()}>Try sample CSV <Icon name="arrow" size={16} /></button></div>
        </section>
        <aside className="import-guide"><p className="section-kicker">BEFORE YOU BEGIN</p><h2>A clear path to<br />a clean import.</h2>
          <ol className="guide-list"><li><span>1</span><div><h3>Upload your export</h3><p>One enrolment per row. Extra columns are safely ignored.</p></div></li>
            <li><span>2</span><div><h3>Review the differences</h3><p>See new records, updates, and any rows that need fixing.</p></div></li>
            <li><span>3</span><div><h3>Apply with confidence</h3><p>Only eligible changes are saved. Existing records absent from the file are kept.</p></div></li></ol>
          <details className="requirements"><summary>CSV format & required columns</summary><p>Include a header row with these nine columns:</p><code>email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at</code>
            <p>Use student, teacher, or assistant roles; active or suspended status. Dates use Pacific/Auckland local time without an offset.</p><a href={apiUrl('/api/sample.csv')} download>Download the sample CSV</a></details>
        </aside>
      </div> : <div className="preview-workspace">
        <div className="file-bar"><span className="file-icon"><Icon name="file" size={23} /></span><div><strong>{preview.file_name}</strong><span>{preview.summary.total.toLocaleString()} records · {preview.applied ? 'Import applied' : 'Preview ready'}</span></div>
          <button className="button button-secondary file-change" disabled={busyUi} onClick={() => picker.current?.click()}>Change file</button></div>
        {preview.applied && <div className="notice notice-success" role="status"><Icon name="check" /><div><strong>Import complete</strong><p>{changes.toLocaleString()} {changeWord} saved. {preview.summary.unchanged.toLocaleString()} records already up to date.{rejects > 0 ? ` Download ${rejects} rejected records to review and fix.` : ' Your enrolments are up to date.'}</p></div></div>}
        {preview.stale && !preview.applied && <div className="notice notice-warning" role="alert"><Icon name="alert" /><div><strong>This preview needs a refresh</strong><p>The database changed or the preview expired. Review a fresh preview before applying.</p>{file && <button className="text-button" disabled={busyUi} onClick={() => void upload(file)}>Refresh preview</button>}</div></div>}
        <div className="preview-heading"><div><p className="section-kicker">{preview.applied ? '03 / RESULT' : '02 / REVIEW'}</p><h2 ref={previewHeading} tabIndex={-1}>{preview.applied ? 'Your import results' : 'Review your changes'}</h2></div><p>{preview.applied ? 'The results of this import are shown below.' : 'Nothing is saved until you apply.'}</p></div>
        <div className="summary-strip" aria-label="Import summary">{actions.map((key) => <button key={key} disabled={busyUi} className={`summary-item ${action === key ? 'selected' : ''}`} onClick={() => { setAction(action === key ? '' : key); setPage(1); }} aria-pressed={action === key}>
          <span className={`summary-label status-${key}`}><span className="badge-dot" />{actionLabels[key]}</span><strong>{preview.summary[key].toLocaleString()}</strong></button>)}</div>
        <section className="panel records-panel" aria-label="Record preview">
          <div className="table-toolbar"><label className="search-field"><Icon name="search" size={18} /><input type="search" aria-label="Search records" placeholder="Search learner or course…" value={search} onChange={(event) => setSearch(event.target.value)} disabled={busyUi} maxLength={200} /></label>
            <div className="filter-controls"><select aria-label="Filter by action" value={action} disabled={busyUi} onChange={(event) => { setAction(event.target.value); setPage(1); }}><option value="">All actions</option>{actions.map((key) => <option key={key} value={key}>{actionLabels[key]}</option>)}</select>
              <select aria-label="Filter by reason" value={reason} disabled={busyUi} onChange={(event) => { setReason(event.target.value); setPage(1); }}><option value="">All reasons</option>{reasons.map((item) => <option key={item} value={item}>{item.replace(/_/g, ' ')}</option>)}</select>
              {(action || reason || search) && <button className="text-button" disabled={busyUi} onClick={() => { setAction(''); setReason(''); setSearch(''); setPage(1); }}>Clear filters</button>}</div></div>
          <div aria-busy={phase === 'loading' || phase === 'applying'}>
            {phase === 'loading' || phase === 'applying'
              ? <LoadingSkeleton label={phase === 'applying' ? 'Applying your import…' : 'Loading enrolment records…'} rows={preview.rows.length || 6} />
              : preview.rows.length ? <PreviewTable rows={preview.rows} applied={preview.applied} /> : <div className="empty-results"><Icon name="search" size={26} /><h3>No records to show</h3><p>{preview.summary.total === 0 ? 'This file contains headers but no data records.' : 'Try a different search or clear your filters.'}</p></div>}
          </div>
          <div className="pagination"><span aria-live="polite">{phase === 'loading' ? 'Loading records…' : `${preview.pagination.total_items.toLocaleString()} ${preview.pagination.total_items === 1 ? 'record' : 'records'}`}</span><div><button className="button button-small" disabled={phase !== 'idle' || preview.pagination.page <= 1} onClick={() => setPage(preview.pagination.page - 1)}>Previous</button><span>Page {preview.pagination.page} of {preview.pagination.total_pages}</span><button className="button button-small" disabled={phase !== 'idle' || preview.pagination.page >= preview.pagination.total_pages} onClick={() => setPage(preview.pagination.page + 1)}>Next</button></div></div>
        </section>
        <div className="apply-bar"><div><span className={`apply-symbol ${preview.applied ? 'saved' : ''}`}><Icon name={preview.applied ? 'check' : 'sync'} size={21} /></span><div><strong>{preview.applied ? 'Changes saved successfully' : `${changes.toLocaleString()} ${changeWord} ready to apply`}</strong><p>{preview.applied ? 'You can review the results or start another import.' : rejects > 0 ? `${rejects} rejected records will be excluded. Existing records absent from the file are kept.` : 'All eligible changes will be saved together.'}</p></div></div>
          <div className="apply-actions">{rejects > 0 && <a className="button button-secondary" href={apiUrl(`/api/imports/${preview.preview_id}/rejects.csv`)} download><Icon name="download" size={17} />Download rejects</a>}
            {!preview.applied && <button className="button button-primary" disabled={phase !== 'idle' || preview.stale || !token || preview.summary.total === 0} onClick={() => void apply()}>{phase === 'applying' ? 'Applying changes…' : changes > 0 ? `Apply ${changes.toLocaleString()} ${changeWord}` : 'Complete import'}<Icon name="arrow" size={17} /></button>}</div></div>
      </div>}
      <footer className="workspace-footer"><span><Icon name="check" size={14} />Preview first. Apply when you’re ready.</span><span>Enrolment Sync · SIS import tool</span></footer>
    </main>
  </>;
}
