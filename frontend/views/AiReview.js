'use client';

import { useState } from 'react';
import { api, fmt } from '@/lib/api';
import { CheckCircle2, Search, ShieldCheck, Star, ThumbsDown, XCircle } from 'lucide-react';
import { Badge, Button, CardHead, Empty, ErrorBox, Loading, PageHead, Stat, useAction, useApi } from '@/components/ui';

const SOURCE_LABELS = {
  ai: ['blue', 'AI'],
  faq: ['green', 'FAQ'],
  polite_boundary: ['orange', 'Polite handling'],
  identity: ['gray', 'Identity'],
  language_switch: ['gray', 'Language switch'],
  clarify: ['gray', 'Clarify'],
  ai_clarify: ['blue', 'Clarify'],
};

const FILTERS = [
  { key: 'all', label: 'All' },
  { key: 'only_incorrect', label: 'Flagged wrong' },
  { key: 'ai', label: 'AI' },
  { key: 'faq', label: 'FAQ' },
  { key: 'polite_boundary', label: 'Polite handling' },
  { key: 'identity', label: 'Identity' },
  { key: 'clarify', label: 'Clarify' },
];

/** Admin-only: review any bot reply, flag wrong ones, propose a correction and approve it into knowledge. */
function AnswerCard({ row, onChanged }) {
  const [run, busy] = useAction();
  const r = row.review;
  const [rating, setRating] = useState(r?.rating || 0);
  const [incorrect, setIncorrect] = useState(!!r?.is_incorrect);
  const [correction, setCorrection] = useState(r?.correction_text || '');
  const [srcTone, srcLabel] = SOURCE_LABELS[row.source] || ['gray', fmt.label(row.source || 'ai')];

  const save = () => run(async () => {
    await api(`/ai/answers/${row.message_id}/review`, { method: 'POST', body: { rating: rating || undefined, is_incorrect: incorrect, correction: correction || undefined } });
    onChanged();
  }, 'Review saved');

  const decide = (verb) => run(async () => {
    await api(`/ai/reviews/${r.id}/${verb}`, { method: 'POST', body: verb === 'approve' ? { correction } : {} });
    onChanged();
  }, verb === 'approve' ? 'Correction approved and added to knowledge' : 'Correction rejected');

  const markWrongAndTrain = () => run(async () => {
    const saved = await api(`/ai/answers/${row.message_id}/review`, {
      method: 'POST',
      body: { rating: rating || 1, is_incorrect: true, correction: correction.trim() },
    });
    const reviewId = saved?.data?.id || r?.id;
    if (reviewId) {
      await api(`/ai/reviews/${reviewId}/approve`, { method: 'POST', body: { correction: correction.trim() } });
    }
    onChanged();
  }, 'Marked wrong & trained into knowledge');

  return (
    <section className="card">
      <div className="row" style={{ justifyContent: 'space-between', alignItems: 'center', marginBottom: 6 }}>
        <div className="row" style={{ gap: 6, alignItems: 'center', flexWrap: 'wrap' }}>
          <Badge tone={srcTone}>{srcLabel}</Badge>
          {row.property_name && <Badge tone="gray">{row.property_name}</Badge>}
          {row.customer_email && <span className="small muted">{row.customer_email}</span>}
        </div>
        <span className="small muted">{fmt.date(row.created_at)}</span>
      </div>
      <p><strong>Customer:</strong> {row.question || '—'}</p>
      <p><strong>Answer sent:</strong> {row.answer}</p>
      <div className="row" role="group" aria-label="Rating">
        {[1, 2, 3, 4, 5].map((n) => (
          <button key={n} type="button" className="btn btn-sm" aria-label={`${n} star${n > 1 ? 's' : ''}`} onClick={() => setRating(n)}>
            <Star size={16} fill={n <= rating ? 'currentColor' : 'none'} />
          </button>
        ))}
        <button type="button" className={`btn btn-sm ${incorrect ? 'btn-danger' : ''}`} onClick={() => setIncorrect(!incorrect)}><ThumbsDown size={15} /> Incorrect</button>
        {r?.correction_status && r.correction_status !== 'none' && <Badge tone={r.correction_status === 'approved' ? 'green' : r.correction_status === 'rejected' ? 'red' : 'orange'}>{fmt.label(r.correction_status)}</Badge>}
      </div>
      <label className="field">
        <span className="small">Correct answer (written by you — approved answers get top priority in assistant memory)</span>
        <textarea className="input" rows={3} maxLength={4000} value={correction} onChange={(e) => setCorrection(e.target.value)} disabled={r?.correction_status === 'approved'} />
      </label>
      <div className="row" style={{ flexWrap: 'wrap', gap: 8 }}>
        <Button variant="primary" disabled={busy || (!rating && !incorrect && !correction.trim())} onClick={save}>Save review</Button>
        {r?.correction_status !== 'approved' && (
          <Button disabled={busy || !correction.trim()} onClick={markWrongAndTrain}><CheckCircle2 size={15} /> Mark wrong &amp; Train this answer</Button>
        )}
        {r?.correction_status === 'pending' && (
          <>
            <Button disabled={busy} onClick={() => decide('approve')}><CheckCircle2 size={15} /> Approve into knowledge</Button>
            <Button disabled={busy} onClick={() => decide('reject')}><XCircle size={15} /> Reject</Button>
          </>
        )}
      </div>
    </section>
  );
}

export default function AiReview() {
  const [filter, setFilter] = useState('all');
  const [search, setSearch] = useState('');

  const query = {};
  if (filter === 'only_incorrect') query.only_incorrect = '1';
  else if (filter !== 'all') query.source = filter;
  if (search.trim()) query.search = search.trim();

  const answers = useApi('/ai/answers', { query });
  const quality = useApi('/ai/quality');
  const [run, busy] = useAction();
  const [regression, setRegression] = useState(null);
  const q = quality.data?.data;

  if (answers.error) return <ErrorBox error={answers.error} onRetry={answers.reload} />;
  const reload = () => { answers.reload(); quality.reload(); };
  const runRegression = () => run(async () => { const r = await api('/ai/regression/run', { method: 'POST', body: {} }); setRegression(r.data); quality.reload(); }, 'Regression check finished');

  return (
    <>
      <PageHead title="Bot chat history & training" subtitle="Every assistant reply is logged here. Flag wrong replies, write the right answer, and approve it into high-priority memory." />
      {q && (
        <div className="stats-grid">
          <Stat icon={Star} label="Average rating (30 days)" value={q.average_rating ?? '—'} sub={`${q.reviewed} reviewed${q.total_bot_replies ? ` · ${q.total_bot_replies} replies` : ''}`} />
          <Stat icon={ThumbsDown} label="Flagged incorrect" value={q.incorrect_flagged} sub={q.incorrect_rate_of_answered != null ? `${(q.incorrect_rate_of_answered * 100).toFixed(1)}% of AI answers` : 'no AI answers yet'} tone={q.incorrect_flagged ? 'warn' : undefined} />
          <Stat icon={ShieldCheck} label="Regression cases" value={q.regression_cases} sub={`${q.regression_failing} failing`} tone={q.regression_failing ? 'warn' : undefined} />
        </div>
      )}
      <section className="card">
        <CardHead icon={ShieldCheck} title="Regression check">
          <Button disabled={busy} onClick={runRegression}>Run check</Button>
        </CardHead>
        <p className="muted small">Confirms that every approved correction is still found for its customer question. It makes no AI calls and costs nothing.</p>
        {regression && <p>{regression.passed} of {regression.total} passed{regression.failed ? ` — ${regression.failed} failing` : ''}.</p>}
      </section>

      <section className="card">
        <div className="row" style={{ justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: 10 }}>
          <div className="row" style={{ flexWrap: 'wrap', gap: 6 }}>
            {FILTERS.map((f) => (
              <button key={f.key} type="button" className={`btn btn-sm ${filter === f.key ? 'btn-primary' : ''}`} onClick={() => setFilter(f.key)}>
                {f.label}
              </button>
            ))}
          </div>
          <div className="row" style={{ alignItems: 'center', gap: 6 }}>
            <Search size={15} className="muted" />
            <input className="input" style={{ minWidth: 220 }} placeholder="Search question, reply or email..." value={search} onChange={(e) => setSearch(e.target.value)} aria-label="Search bot replies" />
          </div>
        </div>
      </section>

      {!answers.data ? <Loading /> : answers.data.data.length === 0
        ? <Empty title="No matching bot replies">Assistant replies appear here automatically as customers chat.</Empty>
        : answers.data.data.map((row) => <AnswerCard key={row.message_id} row={row} onChanged={reload} />)}
    </>
  );
}
