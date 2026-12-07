import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  contractSignatureApi,
  type PublicSignatureView,
} from '@/services/contractSignatureApi';
import { ApiError } from '@/services/apiClient';

/**
 * Public, login-free signing page reached via /sign/:token.
 * The signer reviews the contract summary + PDF, draws a signature on a
 * touch/mouse canvas, and confirms. Everything is gated by the opaque token.
 */
export const PublicSignaturePage: React.FC = () => {
  const { token = '' } = useParams();

  const [loading, setLoading] = useState(true);
  const [view, setView] = useState<PublicSignatureView | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);

  const [signerName, setSignerName] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [submitError, setSubmitError] = useState<string | null>(null);
  const [done, setDone] = useState<null | 'signed' | 'rejected'>(null);
  const [hasDrawn, setHasDrawn] = useState(false);

  // OTP step: shown when the signer has a phone/email on file. Expires 10 min.
  const [otp, setOtp] = useState('');
  const [otpSending, setOtpSending] = useState(false);
  const [otpVerifying, setOtpVerifying] = useState(false);
  const [otpError, setOtpError] = useState<string | null>(null);
  const [otpInfo, setOtpInfo] = useState<string | null>(null);

  const canvasRef = useRef<HTMLCanvasElement | null>(null);
  const drawing = useRef(false);
  const lastPt = useRef<{ x: number; y: number } | null>(null);
  // CSS dimensions last used to size the bitmap. A resize is only acted on
  // when these actually change — otherwise iOS/Safari wiped the canvas every
  // time the address bar hid itself and the user's signature disappeared
  // after the first stroke.
  const sizedTo = useRef<{ w: number; h: number } | null>(null);

  // ── Load the request ──
  const load = useCallback(async () => {
    setLoading(true);
    setLoadError(null);
    try {
      const res = await contractSignatureApi.publicView(token);
      setView(res.data);
      setSignerName(res.data.signer_name ?? '');
      if (res.data.status === 'signed') setDone('signed');
      if (res.data.status === 'rejected') setDone('rejected');
    } catch (e) {
      setLoadError(e instanceof ApiError ? e.message : 'Lien de signature invalide.');
    } finally {
      setLoading(false);
    }
  }, [token]);

  useEffect(() => {
    void load();
  }, [load]);

  const sendOtp = useCallback(async () => {
    setOtpSending(true);
    setOtpError(null);
    setOtpInfo(null);
    try {
      const res = await contractSignatureApi.publicSendOtp(token);
      setOtpInfo(
        res.data.signer_phone_hint
          ? `Code envoyé au numéro ${res.data.signer_phone_hint}. Valide 10 minutes.`
          : 'Code envoyé. Valide 10 minutes.',
      );
      // Dev/test only: the backend echoes the OTP so manual QA passes without a real SMS channel.
      if (res.data._debug_otp) {
        setOtpInfo((prev) => `${prev ?? ''} (DEBUG : ${res.data._debug_otp})`.trim());
      }
    } catch (e) {
      setOtpError(e instanceof ApiError ? e.message : 'Erreur lors de l’envoi du code.');
    } finally {
      setOtpSending(false);
    }
  }, [token]);

  const verifyOtp = useCallback(async () => {
    if (!/^\d{6}$/.test(otp)) {
      setOtpError('Entrez les 6 chiffres reçus.');
      return;
    }
    setOtpVerifying(true);
    setOtpError(null);
    try {
      await contractSignatureApi.publicVerifyOtp(token, otp);
      // Refresh state so is_signable flips the UI into the pad.
      await load();
      setOtpInfo('Code vérifié. Vous pouvez signer.');
    } catch (e) {
      setOtpError(e instanceof ApiError ? e.message : 'Code incorrect.');
    } finally {
      setOtpVerifying(false);
    }
  }, [otp, token, load]);

  // ── Canvas setup (handles HiDPI + responsive width) ──
  // Guarded so that an in-flight stroke is never wiped by a cosmetic resize
  // (mobile browsers fire resize when the address bar auto-hides).
  const setupCanvas = useCallback(() => {
    const canvas = canvasRef.current;
    if (!canvas) return;
    if (drawing.current) return; // never reset the bitmap mid-stroke
    const ratio = window.devicePixelRatio || 1;
    const cssWidth = canvas.clientWidth || 600;
    const cssHeight = 200;
    const prior = sizedTo.current;
    if (prior && prior.w === cssWidth && prior.h === cssHeight) return;
    // Preserve whatever is on screen when the CSS size really did change.
    const snapshot = prior ? canvas.toDataURL('image/png') : null;
    canvas.width = cssWidth * ratio;
    canvas.height = cssHeight * ratio;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    ctx.scale(ratio, ratio);
    ctx.lineWidth = 2.5;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.strokeStyle = '#0f172a';
    sizedTo.current = { w: cssWidth, h: cssHeight };
    if (snapshot) {
      const img = new Image();
      img.onload = () => ctx.drawImage(img, 0, 0, cssWidth, cssHeight);
      img.src = snapshot;
    }
  }, []);

  useEffect(() => {
    if (view?.is_signable) {
      // Defer so the canvas has its layout width.
      const id = window.setTimeout(setupCanvas, 0);
      window.addEventListener('resize', setupCanvas);
      return () => {
        window.clearTimeout(id);
        window.removeEventListener('resize', setupCanvas);
      };
    }
  }, [view?.is_signable, setupCanvas]);

  const pointFromEvent = (e: React.PointerEvent<HTMLCanvasElement>) => {
    const canvas = canvasRef.current!;
    const rect = canvas.getBoundingClientRect();
    return { x: e.clientX - rect.left, y: e.clientY - rect.top };
  };

  const startDraw = (e: React.PointerEvent<HTMLCanvasElement>) => {
    e.preventDefault();
    canvasRef.current?.setPointerCapture(e.pointerId);
    drawing.current = true;
    lastPt.current = pointFromEvent(e);
  };

  const moveDraw = (e: React.PointerEvent<HTMLCanvasElement>) => {
    if (!drawing.current) return;
    e.preventDefault();
    const canvas = canvasRef.current;
    const ctx = canvas?.getContext('2d');
    if (!ctx || !canvas || !lastPt.current) return;
    const rect = canvas.getBoundingClientRect();
    // On touch devices a single pointermove often carries several intermediate
    // samples. Replay them in order so fast strokes render smoothly instead of
    // as polygonal jumps.
    const native = e.nativeEvent as PointerEvent;
    const events: Array<{ clientX: number; clientY: number }> = (typeof native.getCoalescedEvents === 'function'
      ? native.getCoalescedEvents()
      : []);
    const samples = events.length > 0 ? events : [{ clientX: e.clientX, clientY: e.clientY }];
    ctx.beginPath();
    ctx.moveTo(lastPt.current.x, lastPt.current.y);
    for (const s of samples) {
      const pt = { x: s.clientX - rect.left, y: s.clientY - rect.top };
      ctx.lineTo(pt.x, pt.y);
      lastPt.current = pt;
    }
    ctx.stroke();
    setHasDrawn(true);
  };

  const endDraw = (e?: React.PointerEvent<HTMLCanvasElement>) => {
    if (e && canvasRef.current?.hasPointerCapture(e.pointerId)) {
      try { canvasRef.current.releasePointerCapture(e.pointerId); } catch { /* noop */ }
    }
    drawing.current = false;
    lastPt.current = null;
  };

  const clearCanvas = () => {
    const canvas = canvasRef.current;
    const ctx = canvas?.getContext('2d');
    if (!canvas || !ctx) return;
    // Save/restore so the HiDPI scale survives a clear — otherwise the next
    // stroke draws at 0.5x on retina screens.
    ctx.save();
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    ctx.restore();
    setHasDrawn(false);
  };

  const submit = async () => {
    if (!signerName.trim()) {
      setSubmitError('Veuillez saisir votre nom complet.');
      return;
    }
    if (!hasDrawn) {
      setSubmitError('Veuillez dessiner votre signature.');
      return;
    }
    const dataUrl = canvasRef.current?.toDataURL('image/png');
    if (!dataUrl) {
      setSubmitError('Impossible de capturer la signature.');
      return;
    }
    setSubmitting(true);
    setSubmitError(null);
    try {
      await contractSignatureApi.publicSign(token, { signer_name: signerName.trim(), signature_image: dataUrl });
      setDone('signed');
    } catch (e) {
      setSubmitError(e instanceof ApiError ? e.message : 'Échec de la signature. Réessayez.');
    } finally {
      setSubmitting(false);
    }
  };

  // ── Render states ──
  if (loading) {
    return <Shell><p className="text-slate-500">Chargement…</p></Shell>;
  }

  if (loadError) {
    return (
      <Shell>
        <div className="rounded-2xl border border-rose-200 bg-rose-50 p-5 text-rose-800">
          <div className="text-lg font-black">Lien indisponible</div>
          <p className="mt-1 text-sm">{loadError}</p>
        </div>
      </Shell>
    );
  }

  if (done === 'signed' || view?.status === 'signed') {
    return (
      <Shell>
        <div className="rounded-2xl border border-emerald-200 bg-emerald-50 p-6 text-center">
          <div className="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-full bg-emerald-100 text-3xl">✓</div>
          <div className="text-xl font-black text-emerald-800">Contrat signé</div>
          <p className="mt-1 text-sm text-emerald-700">Merci. Votre signature a bien été enregistrée.</p>
          {view?.has_signed_pdf && (
            <a
              href={contractSignatureApi.publicSignedPdfUrl(token)}
              target="_blank"
              rel="noreferrer"
              className="mt-4 inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-5 py-3 text-sm font-black text-white shadow-sm hover:bg-emerald-700"
            >
              📄 Télécharger le contrat signé (PDF)
            </a>
          )}
        </div>
      </Shell>
    );
  }

  if (done === 'rejected' || view?.status === 'rejected') {
    return (
      <Shell>
        <div className="rounded-2xl border border-slate-200 bg-slate-50 p-6 text-center">
          <div className="text-xl font-black text-slate-800">Signature refusée</div>
          <p className="mt-1 text-sm text-slate-600">Vous avez refusé de signer ce contrat.</p>
        </div>
      </Shell>
    );
  }

  if (view && (view.is_expired || !view.is_signable)) {
    return (
      <Shell>
        <div className="rounded-2xl border border-amber-200 bg-amber-50 p-6 text-center">
          <div className="text-xl font-black text-amber-800">Lien expiré</div>
          <p className="mt-1 text-sm text-amber-700">Ce lien de signature n’est plus valide. Contactez l’agence.</p>
        </div>
      </Shell>
    );
  }

  const c = view?.contract;
  const amount = (v: number | string | null | undefined) =>
    v == null || v === '' ? null : `${Number(v).toLocaleString('fr-MA')} ${c?.currency_code ?? 'MAD'}`;

  return (
    <Shell>
      {/* Contract summary */}
      <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div className="text-[11px] font-black uppercase tracking-widest text-indigo-500">Contrat à signer</div>
        <h1 className="mt-1 text-xl font-black text-slate-900">{c?.contract_number ?? 'Contrat'}</h1>
        <dl className="mt-3 grid grid-cols-2 gap-3 text-sm">
          <Field label="Type" value={c?.contract_type} />
          <Field label="Période" value={`${c?.start_date ?? '—'} → ${c?.end_date ?? '—'}`} />
          {c?.vehicle && (
            <Field
              label="Véhicule"
              value={`${[c.vehicle.brand, c.vehicle.model].filter(Boolean).join(' ') || '—'}${c.vehicle.registration ? ` · ${c.vehicle.registration}` : ''}`}
            />
          )}
          {amount(c?.base_amount) && <Field label="Montant" value={amount(c?.base_amount)} />}
          {amount(c?.monthly_payment) && <Field label="Mensualité" value={amount(c?.monthly_payment)} />}
        </dl>
        {view?.has_pdf && (
          <a
            href={contractSignatureApi.publicPdfUrl(token)}
            target="_blank"
            rel="noreferrer"
            className="mt-4 inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 px-4 py-2 text-sm font-bold text-slate-700 hover:bg-slate-100"
          >
            📄 Consulter le contrat (PDF)
          </a>
        )}
      </div>

      {/* OTP gate: when the signer has a phone/email on file, we require a
          6-digit code sent to their phone before the pad becomes available. */}
      {view?.otp_required && !view.otp_verified && (
        <div className="mt-5 rounded-2xl border border-indigo-200 bg-indigo-50 p-5 shadow-sm">
          <div className="text-[11px] font-black uppercase tracking-widest text-indigo-600">Vérification du signataire</div>
          <h2 className="mt-1 text-lg font-black text-indigo-900">Code à usage unique</h2>
          <p className="mt-1 text-sm text-indigo-800">
            Pour garantir qu'il s'agit bien de vous, un code à 6 chiffres est envoyé
            {view.signer_phone_hint ? ` au numéro ${view.signer_phone_hint}` : ''}. Il est valide 10 minutes.
          </p>
          {!view.otp_sent_at ? (
            <button
              type="button"
              onClick={sendOtp}
              disabled={otpSending}
              className="mt-3 inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-bold text-white shadow-sm transition hover:bg-indigo-700 disabled:opacity-60"
            >
              {otpSending ? 'Envoi…' : 'Recevoir le code'}
            </button>
          ) : (
            <>
              <div className="mt-3 flex flex-col gap-2 sm:flex-row">
                <input
                  value={otp}
                  onChange={(e) => setOtp(e.target.value.replace(/\D/g, '').slice(0, 6))}
                  inputMode="numeric"
                  pattern="\d{6}"
                  autoComplete="one-time-code"
                  placeholder="______"
                  className="flex-1 rounded-xl border border-indigo-200 bg-white px-4 py-3 text-center text-xl font-black tracking-[0.5em] text-indigo-900 outline-none focus:ring-4 focus:ring-indigo-500/10"
                />
                <button
                  type="button"
                  onClick={verifyOtp}
                  disabled={otpVerifying || otp.length !== 6}
                  className="rounded-xl bg-indigo-600 px-5 py-3 text-sm font-black uppercase tracking-widest text-white transition hover:bg-indigo-700 disabled:opacity-60"
                >
                  {otpVerifying ? 'Vérification…' : 'Valider'}
                </button>
              </div>
              <button
                type="button"
                onClick={sendOtp}
                disabled={otpSending}
                className="mt-2 text-xs font-bold text-indigo-700 hover:text-indigo-900 disabled:opacity-60"
              >
                {otpSending ? 'Envoi…' : 'Renvoyer un code'}
              </button>
            </>
          )}
          {otpInfo && (
            <div className="mt-3 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-800">
              {otpInfo}
            </div>
          )}
          {otpError && (
            <div className="mt-3 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-800">
              {otpError}
            </div>
          )}
        </div>
      )}

      {/* Signature pad — disabled visually until OTP is verified (or not required). */}
      <div className={`mt-5 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm ${view?.otp_required && !view.otp_verified ? 'pointer-events-none opacity-50' : ''}`}>
        <label className="text-[11px] font-black uppercase tracking-widest text-slate-400">Nom complet</label>
        <input
          className="mt-1 w-full rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 font-semibold outline-none focus:ring-4 focus:ring-indigo-500/10"
          value={signerName}
          onChange={(e) => setSignerName(e.target.value)}
          placeholder="Votre nom et prénom"
        />

        <div className="mt-4 flex items-center justify-between">
          <label className="text-[11px] font-black uppercase tracking-widest text-slate-400">Votre signature</label>
          <button type="button" onClick={clearCanvas} className="text-xs font-bold text-indigo-600 hover:text-indigo-700">
            Effacer
          </button>
        </div>
        <div className="mt-1 rounded-xl border-2 border-dashed border-slate-300 bg-slate-50">
          <canvas
            ref={canvasRef}
            className="h-[200px] w-full touch-none select-none rounded-xl"
            style={{ touchAction: 'none', userSelect: 'none', WebkitUserSelect: 'none' }}
            onPointerDown={startDraw}
            onPointerMove={moveDraw}
            onPointerUp={endDraw}
            onPointerCancel={endDraw}
            onContextMenu={(e) => e.preventDefault()}
          />
        </div>
        <p className="mt-1 text-[11px] text-slate-400">Signez avec le doigt (mobile) ou la souris.</p>

        {submitError && (
          <div className="mt-3 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-sm font-semibold text-rose-700">
            {submitError}
          </div>
        )}

        <div className="mt-4 flex flex-col gap-2 sm:flex-row">
          <button
            type="button"
            onClick={submit}
            disabled={submitting}
            className="flex-1 rounded-2xl bg-indigo-600 px-5 py-3.5 text-sm font-black uppercase tracking-widest text-white shadow-lg shadow-indigo-600/20 transition hover:bg-indigo-700 disabled:opacity-60"
          >
            {submitting ? 'Enregistrement…' : 'Confirmer la signature'}
          </button>
          <button
            type="button"
            disabled={submitting}
            onClick={async () => {
              if (!window.confirm('Refuser de signer ce contrat ?')) return;
              try {
                await contractSignatureApi.publicReject(token);
                setDone('rejected');
              } catch {
                /* ignore */
              }
            }}
            className="rounded-2xl border border-slate-200 px-5 py-3.5 text-sm font-bold text-slate-600 hover:bg-slate-50"
          >
            Refuser
          </button>
        </div>
        <p className="mt-3 text-center text-[11px] text-slate-400">
          En signant, vous acceptez les termes du contrat. Votre IP et la date sont enregistrées à des fins légales.
        </p>
      </div>
    </Shell>
  );
};

const Shell: React.FC<{ children: React.ReactNode }> = ({ children }) => (
  <div className="min-h-screen bg-gradient-to-b from-slate-100 to-slate-200 px-4 py-8">
    <div className="mx-auto w-full max-w-xl">
      <div className="mb-5 text-center">
        <div className="text-2xl font-black tracking-tight text-indigo-600">DriveFlow</div>
        <div className="text-xs font-semibold text-slate-500">Signature électronique sécurisée</div>
      </div>
      {children}
    </div>
  </div>
);

const Field: React.FC<{ label: string; value: React.ReactNode }> = ({ label, value }) => (
  <div>
    <dt className="text-[10px] font-black uppercase tracking-widest text-slate-400">{label}</dt>
    <dd className="font-semibold text-slate-800">{value ?? '—'}</dd>
  </div>
);
