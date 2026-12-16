'use client';

import { useCallback, useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { api } from '@/lib/api';

type PrivacyRequest = { id: string; request_type: string; status: string; customer_note?: string | null; created_at: string; resolution_summary?: string | null };

export function PrivacyRequestsSection({ emailVerified }: { emailVerified: boolean }) {
  const [items, setItems] = useState<PrivacyRequest[]>([]);
  const [kind, setKind] = useState<'access_export' | 'account_deletion'>('access_export');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');
  const load = useCallback(async () => {
    try { const result = await api.getPrivacyRequests(); setItems(result.data || []); } catch (error) { setMessage(error instanceof Error ? error.message : 'Could not load privacy requests.'); }
  }, []);
  useEffect(() => {
    let active = true;
    void api.getPrivacyRequests()
      .then((result) => {
        if (active) setItems(result.data || []);
      })
      .catch((error) => {
        if (active) setMessage(error instanceof Error ? error.message : 'Could not load privacy requests.');
      });
    return () => {
      active = false;
    };
  }, []);

  const submit = async (event: FormEvent) => {
    event.preventDefault(); setBusy(true); setMessage('');
    try { await api.createPrivacyRequest({ request_type: kind, ...(note.trim() ? { customer_note: note.trim() } : {}) }); setNote(''); setMessage('Your request was submitted for review.'); await load(); }
    catch (error) { setMessage(error instanceof Error ? error.message : 'Could not submit the request.'); }
    finally { setBusy(false); }
  };

  return <section className="rounded-xl border border-white/[0.08] bg-[#101318] p-5 sm:p-7 text-[#F5F5F5]">
    <h2 className="text-xl font-bold">Privacy requests</h2>
    <p className="mt-2 text-sm text-[#A7ADB8]">Request a copy of your account data or ask for account deletion. Staff review eligibility and record completion evidence; submitting this form does not automatically export or delete information.</p>
    {!emailVerified && <p className="mt-4 rounded-lg border border-[#E5B45F]/30 bg-[#E5B45F]/10 p-3 text-sm text-[#E5B45F]">Verify your account email before submitting a request.</p>}
    <form onSubmit={submit} className="mt-5 grid gap-4">
      <label className="grid gap-2 text-sm">Request type<select value={kind} onChange={(event) => setKind(event.target.value as typeof kind)} className="rounded-lg border border-white/[0.08] bg-[#090B0D] px-3 py-3 text-[#F5F5F5]"><option value="access_export">Access / data export</option><option value="account_deletion">Account deletion</option></select></label>
      <label className="grid gap-2 text-sm">Optional details<textarea value={note} onChange={(event) => setNote(event.target.value)} maxLength={2000} rows={3} className="rounded-lg border border-white/[0.08] bg-[#090B0D] px-3 py-3 text-[#F5F5F5]" /></label>
      <button disabled={!emailVerified || busy} className="w-fit min-h-[44px] rounded-lg bg-[#E5B45F] hover:bg-[#F2C778] px-4 py-2.5 font-semibold text-[#090B0D] disabled:opacity-50">{busy ? 'Submitting…' : 'Submit request'}</button>
    </form>
    {message && <p role="status" className="mt-4 text-sm text-[#A7ADB8]">{message}</p>}
    <div className="mt-7 space-y-3">{items.map((item) => <article key={item.id} className="rounded-xl border border-white/[0.08] bg-[#171B20] p-4"><div className="flex flex-wrap items-center justify-between gap-2"><strong className="text-sm">{item.request_type === 'access_export' ? 'Access / data export' : 'Account deletion'}</strong><span className="rounded-full bg-[#20252C] px-3 py-1 text-xs capitalize text-[#F5F5F5]">{item.status.replace('_', ' ')}</span></div><p className="mt-2 text-xs text-[#777F89]">Submitted {new Date(item.created_at).toLocaleDateString()}</p>{item.resolution_summary && <p className="mt-2 text-sm text-[#A7ADB8]">{item.resolution_summary}</p>}</article>)}</div>
  </section>;
}
