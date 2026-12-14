import { useCallback, useState } from 'react';
import type { ImportRow } from '../types/import';
import { RecordDetailsDialog } from './RecordDetailsDialog';
import { Icon } from './Icon';

export const actionLabels = { create: 'Create', update: 'Update', unchanged: 'Unchanged', skip: 'Skipped', conflict: 'Conflict' };

export function PreviewTable({ rows, applied }: { rows: ImportRow[]; applied: boolean }) {
  const [selectedRow, setSelectedRow] = useState<ImportRow | null>(null);
  const closeDetails = useCallback(() => setSelectedRow(null), []);
  return <><div className="table-scroll" tabIndex={0} role="region" aria-label="Enrolment records, scroll horizontally for all columns">
    <table className="preview-table">
      <caption className="sr-only">{applied ? 'Import results' : 'Enrolment changes to review'}</caption>
      <colgroup><col className="column-record" /><col className="column-learner" /><col className="column-course" />
        <col className="column-action" /><col className="column-details" /></colgroup>
      <thead><tr><th scope="col">Record</th><th scope="col">Learner</th><th scope="col">Course / role</th>
        <th scope="col">Action</th><th scope="col">Details</th></tr></thead>
      <tbody>{rows.map((row) => <tr key={row.line}>
        <td className="row-number">{String(row.line).padStart(2, '0')}</td>
        <td><strong>{[row.first_name, row.last_name].filter(Boolean).join(' ') || 'Name missing'}</strong>
          <span className="cell-secondary">{row.email || 'Email missing'}</span></td>
        <td><span className="course-code">{row.course_code || '—'}</span><span className="cell-secondary role-label">{row.role || 'Role missing'}</span></td>
        <td><span className={`badge badge-${row.action}`}><span className="badge-dot" />{actionLabels[row.action]}</span></td>
        <td className="detail-cell"><div className="record-detail-content"><span>{row.detail}</span>
          <button className="record-details-trigger" aria-label={`View details for record ${row.line}`}
            onClick={() => setSelectedRow(row)}>View details <Icon name="arrow" size={14} /></button></div></td>
      </tr>)}</tbody>
    </table>
  </div>{selectedRow && <RecordDetailsDialog row={selectedRow} onClose={closeDetails} />}</>;
}
