function Skeleton({ className = '' }: { className?: string }) {
  return <span className={`skeleton ${className}`} />;
}

export function LoadingSkeleton({ label, variant = 'records', rows = 6 }: {
  label: string; variant?: 'records' | 'workspace'; rows?: number;
}) {
  return <section className={`loading-skeleton loading-${variant}`} role="status" aria-label={label} aria-live="polite" aria-busy="true">
    <p className="loading-caption"><span className="loading-dot" aria-hidden="true" />{label}</p>
    <div aria-hidden="true">
      {variant === 'workspace' && <>
        <div className="panel skeleton-file"><Skeleton className="skeleton-icon" /><div><Skeleton className="skeleton-title" /><Skeleton className="skeleton-short" /></div></div>
        <div className="skeleton-summary">{Array.from({ length: 5 }, (_, index) => <div key={index}><Skeleton className="skeleton-short" /><Skeleton className="skeleton-number" /></div>)}</div>
      </>}
      <div className={variant === 'workspace' ? 'panel skeleton-records' : 'skeleton-records'}>
        {variant === 'workspace' && <div className="skeleton-toolbar"><Skeleton className="skeleton-search" /><Skeleton className="skeleton-filter" /></div>}
        <div className="skeleton-table-heading">{Array.from({ length: 5 }, (_, index) => <Skeleton key={index} />)}</div>
        {Array.from({ length: Math.min(25, Math.max(1, rows)) }, (_, index) => <div className="skeleton-record" key={index}>
          <Skeleton className="skeleton-row-number" /><div><Skeleton className="skeleton-name" /><Skeleton className="skeleton-email" /></div>
          <Skeleton className="skeleton-course" /><Skeleton className="skeleton-badge" /><div><Skeleton /><Skeleton className="skeleton-short" /></div>
        </div>)}
      </div>
    </div>
  </section>;
}
