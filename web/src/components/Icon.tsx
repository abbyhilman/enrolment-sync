type Name = 'sync' | 'upload' | 'file' | 'arrow' | 'check' | 'download' | 'search' | 'alert' | 'close';
const paths: Record<Name, string> = {
  close: 'm6 6 12 12M18 6 6 18',
  sync: 'M4 8h13m0 0-4-4m4 4-4 4M20 16H7m0 0 4 4m-4-4 4-4',
  upload: 'M12 16V4m0 0-4 4m4-4 4 4M4 15v5h16v-5',
  file: 'M14 3H5v18h14V8l-5-5Zm0 0v5h5M8 13h8M8 17h5',
  arrow: 'M4 12h16m0 0-6-6m6 6-6 6',
  check: 'm5 12 4 4L19 6',
  download: 'M12 3v13m0 0-4-4m4 4 4-4M4 17v4h16v-4',
  search: 'm21 21-5-5m2-6a8 8 0 1 1-16 0 8 8 0 0 1 16 0',
  alert: 'm12 3 10 18H2L12 3Zm0 6v5m0 3v.1',
};
export function Icon({ name, size = 20 }: { name: Name; size?: number }) {
  return <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor"
    strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d={paths[name]} /></svg>;
}
