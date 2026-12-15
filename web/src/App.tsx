import { useState, type SubmitEvent } from 'react';
import './App.css';

const API_BASE = import.meta.env.VITE_API_URL ?? 'http://localhost:8000';

type ActionType = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';
type FilterType = 'all' | ActionType;

interface SummaryCounts {
  total: number;
  create: number;
  update: number;
  unchanged: number;
  skip: number;
  conflict: number;
}

interface PreviewRow {
  line: number;
  action: ActionType;
  reason: string;
  email: string;
  first_name: string;
  last_name: string;
  course_code: string;
  role: string;
  starts_at: string;
  ends_at: string;
  status: string;
}

interface PreviewResponse {
  upload_id: string;
  summary: SummaryCounts;
  matching_count: number;
  truncated: boolean;
  rows: PreviewRow[];
}

export function App() {
  const [file, setFile] = useState<File | null>(null);
  const [preview, setPreview] = useState<PreviewResponse | null>(null);
  const [activeFilter, setActiveFilter] = useState<FilterType>('all');
  const [appliedSummary, setAppliedSummary] = useState<SummaryCounts | null>(null);
  const [loading, setLoading] = useState(false);
  const [applying, setApplying] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const handleUpload = async (e: SubmitEvent<HTMLFormElement>) => {
    e.preventDefault();
    if (!file) {
      setError('Please select a CSV file first.');
      return;
    }

    setLoading(true);
    setError(null);
    setAppliedSummary(null);
    setActiveFilter('all');

    try {
      const formData = new FormData();
      formData.append('file', file);

      const res = await fetch(`${API_BASE}/api/preview`, {
        method: 'POST',
        body: formData,
      });
      const data = await res.json();

      if (!res.ok) {
        throw new Error(data.error || 'Failed to preview CSV.');
      }

      setPreview(data);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Unexpected upload error.');
    } finally {
      setLoading(false);
    }
  };

  const handleFilterChange = async (filter: FilterType) => {
    if (!preview) return;
    setActiveFilter(filter);
    setLoading(true);
    setError(null);

    try {
      const res = await fetch(`${API_BASE}/api/preview/${preview.upload_id}?action=${filter}`);
      const data = await res.json();
      if (!res.ok) {
        throw new Error(data.error || 'Failed to filter rows.');
      }
      setPreview(data);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to load filtered rows.');
    } finally {
      setLoading(false);
    }
  };

  const handleApply = async () => {
    if (!preview) return;
    setApplying(true);
    setError(null);

    try {
      const res = await fetch(`${API_BASE}/api/apply`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ upload_id: preview.upload_id }),
      });
      const data = await res.json();
      if (!res.ok) {
        throw new Error(data.error || 'Failed to apply import.');
      }
      setAppliedSummary(data.summary);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Unexpected error applying import.');
    } finally {
      setApplying(false);
    }
  };

  const rejectCount = preview ? preview.summary.skip + preview.summary.conflict : 0;

  return (
    <div className="container">
      <header className="header">
        <h1>Enrolment Sync</h1>
        <p>Upload a student/staff CSV to preview diffs, resolve rejects, and sync to PostgreSQL.</p>
      </header>

      <form className="upload-box" onSubmit={handleUpload}>
        <input
          type="file"
          accept=".csv,text/csv"
          onChange={(e) => setFile(e.target.files?.[0] ?? null)}
        />
        <button type="submit" className="btn btn-primary" disabled={loading || !file}>
          {loading ? 'Processing...' : 'Preview Diff'}
        </button>
      </form>

      {error && <div className="alert alert-error">{error}</div>}

      {appliedSummary && (
        <div className="alert alert-success">
          <strong>Import Applied:</strong> {appliedSummary.create} created, {appliedSummary.update} updated,{' '}
          {appliedSummary.unchanged} unchanged, {appliedSummary.skip} skipped, {appliedSummary.conflict} conflicts.
        </div>
      )}

      {preview && (
        <>
          <div className="summary-grid">
            <div className="card">
              <span>Total Rows</span>
              <strong>{preview.summary.total}</strong>
            </div>
            <div className="card card-create">
              <span>Create</span>
              <strong>{preview.summary.create}</strong>
            </div>
            <div className="card card-update">
              <span>Update</span>
              <strong>{preview.summary.update}</strong>
            </div>
            <div className="card">
              <span>Unchanged</span>
              <strong>{preview.summary.unchanged}</strong>
            </div>
            <div className="card card-skip">
              <span>Skip</span>
              <strong>{preview.summary.skip}</strong>
            </div>
            <div className="card card-conflict">
              <span>Conflict</span>
              <strong>{preview.summary.conflict}</strong>
            </div>
          </div>

          <div className="toolbar">
            <div className="filters">
              {(['all', 'create', 'update', 'unchanged', 'skip', 'conflict'] as FilterType[]).map((tab) => (
                <button
                  key={tab}
                  type="button"
                  className={`tab ${activeFilter === tab ? 'active' : ''}`}
                  onClick={() => handleFilterChange(tab)}
                >
                  {tab.toUpperCase()}
                </button>
              ))}
            </div>

            <div className="actions">
              {rejectCount > 0 && (
                <a
                  className="btn btn-secondary"
                  href={`${API_BASE}/api/rejects/${preview.upload_id}`}
                  download="rejects.csv"
                >
                  Download rejects.csv ({rejectCount})
                </a>
              )}
              <button
                type="button"
                className="btn btn-success"
                onClick={handleApply}
                disabled={applying || Boolean(appliedSummary)}
              >
                {applying ? 'Applying...' : appliedSummary ? 'Applied' : 'Confirm & Apply'}
              </button>
            </div>
          </div>

          {preview.truncated && (
            <p className="hint">
              Showing first {preview.rows.length} of {preview.matching_count} matching rows.
            </p>
          )}

          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Line</th>
                  <th>Action</th>
                  <th>Reason</th>
                  <th>Email</th>
                  <th>Name</th>
                  <th>Course</th>
                  <th>Role</th>
                  <th>Status</th>
                  <th>Starts (UTC)</th>
                  <th>Ends (UTC)</th>
                </tr>
              </thead>
              <tbody>
                {preview.rows.length === 0 ? (
                  <tr>
                    <td colSpan={10} className="empty">
                      No rows match this filter.
                    </td>
                  </tr>
                ) : (
                  preview.rows.map((row) => (
                    <tr key={row.line}>
                      <td>{row.line}</td>
                      <td>
                        <span className={`badge badge-${row.action}`}>{row.action}</span>
                      </td>
                      <td>
                        <code>{row.reason}</code>
                      </td>
                      <td>{row.email}</td>
                      <td>{`${row.first_name} ${row.last_name}`.trim() || '—'}</td>
                      <td>{row.course_code}</td>
                      <td>{row.role}</td>
                      <td>{row.status}</td>
                      <td>{row.starts_at || '—'}</td>
                      <td>{row.ends_at || '—'}</td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </>
      )}
    </div>
  );
}

export default App;