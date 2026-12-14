export type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';
export type Summary = Record<Action, number> & { total: number };
export interface ImportRow {
  line: number;
  action: Action;
  reason: string;
  detail: string;
  email: string;
  first_name: string;
  last_name: string;
  course_code: string;
  role: string;
  status: string;
  starts_at: string;
  ends_at: string;
  source_updated_at: string;
  changes: Record<string, { before: string | null; after: string }>;
}
export interface Preview {
  preview_id: string;
  preview_token?: string;
  file_name: string;
  file_sha256: string;
  db_revision: number;
  expires_at: number;
  summary: Summary;
  rows: ImportRow[];
  applied: boolean;
  stale: boolean;
  pagination: { page: number; per_page: number; total_items: number; total_pages: number };
}
export interface ApplyResult {
  preview_id: string;
  status: 'applied';
  already_applied: boolean;
  summary: Summary;
  db_revision: number;
}
