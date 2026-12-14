import { useEffect, useId, useRef } from 'react';
import type { ImportRow } from '../types/import';
import { Icon } from './Icon';

function fieldLabel(field: string): string {
  return field.replace(/_/g, ' ').replace(/^./, (letter) => letter.toUpperCase());
}

export function RecordDetailsDialog({ row, onClose }: { row: ImportRow; onClose: () => void }) {
  const dialog = useRef<HTMLDialogElement>(null);
  const closeButton = useRef<HTMLButtonElement>(null);
  const headingId = useId();
  const descriptionId = useId();

  useEffect(() => {
    const element = dialog.current;
    if (!element) return;
    const trigger = document.activeElement;
    const previousOverflow = document.body.style.overflow;
    element.showModal();
    document.body.style.overflow = 'hidden';
    closeButton.current?.focus();
    return () => {
      element.close();
      document.body.style.overflow = previousOverflow;
      if (trigger instanceof HTMLElement && trigger.isConnected) trigger.focus();
    };
  }, []);

  const groups = [
    { title: 'Learner', fields: [['First name', row.first_name], ['Last name', row.last_name], ['Email address', row.email]] },
    { title: 'Enrolment', fields: [['Course', row.course_code], ['Role', row.role], ['Status', row.status]] },
    { title: 'Schedule · UTC', fields: [['Starts', row.starts_at], ['Ends', row.ends_at], ['Source updated', row.source_updated_at]] },
  ];
  const changes = Object.entries(row.changes);

  return <dialog ref={dialog} className="record-dialog" aria-labelledby={headingId} aria-describedby={descriptionId}
    onCancel={(event) => { event.preventDefault(); onClose(); }}
    onClick={(event) => { if (event.target === event.currentTarget) onClose(); }}>
    <div className="dialog-header">
      <div><p className="section-kicker">RECORD {String(row.line).padStart(2, '0')}</p>
        <h2 id={headingId}>Enrolment details</h2><p id={descriptionId}>{row.email || 'Email missing'} · {row.course_code || 'Course missing'}</p></div>
      <button ref={closeButton} className="dialog-close" aria-label="Close details" onClick={onClose}><Icon name="close" /></button>
    </div>
    <div className="dialog-body">
      <div className="record-detail-grid">
        {groups.map((group) => <section className="detail-group" key={group.title}>
          <h3>{group.title}</h3><dl>{group.fields.map(([name, value]) => <div key={name}>
            <dt>{name}</dt><dd>{value || <span className="missing-value">Missing</span>}</dd>
          </div>)}</dl>
        </section>)}
        <section className={`detail-group decision-group decision-${row.action}`}>
          <h3>Decision</h3><span className={`badge badge-${row.action}`}>{row.action === 'skip' ? 'Skipped' : fieldLabel(row.action)}</span>
          <p>{row.detail}</p><dl><div><dt>Reason code</dt><dd className="reason-code">{row.reason}</dd></div></dl>
        </section>
      </div>
      {changes.length > 0 && <section className="changes-section" aria-labelledby={`${headingId}-changes`}>
        <div className="changes-heading"><h3 id={`${headingId}-changes`}>Field changes</h3><span>{changes.length} {changes.length === 1 ? 'field' : 'fields'}</span></div>
        <div className="change-grid">{changes.map(([field, change]) => <article className="change-card" key={field}>
          <h4>{fieldLabel(field)}</h4><dl className="value-comparison">
            <div><dt>Stored value</dt><dd>{change.before ?? <span className="missing-value">Not stored</span>}</dd></div>
            <div><dt>Incoming value</dt><dd>{change.after || <span className="missing-value">Empty</span>}</dd></div>
          </dl>
        </article>)}</div>
      </section>}
    </div>
    <div className="dialog-footer"><span>Record {row.line} · {changes.length} {changes.length === 1 ? 'field change' : 'field changes'}</span>
      <button className="button button-primary" onClick={onClose}>Done</button></div>
  </dialog>;
}
