import React, { useRef, useEffect, useState, useCallback } from 'react';

interface SignaturePadProps {
  onCapture: (dataUrl: string) => void;
  disabled?: boolean;
  width?: number;
  height?: number;
}

/**
 * HTML5 Canvas-based signature pad.
 * Outputs a PNG data URL via `onCapture` when the user taps "Valider".
 *
 * Pointer events (not mouse + touch separately) so React's passive-touch
 * listener policy can't silently drop preventDefault and let the page
 * scroll underneath the stroke. A resize is only acted on when the CSS
 * size actually changed — otherwise mobile browsers wiped the canvas
 * every time the URL bar auto-hid and the signature vanished.
 */
export const SignaturePad: React.FC<SignaturePadProps> = ({ onCapture, disabled, width, height = 200 }) => {
  const canvasRef = useRef<HTMLCanvasElement | null>(null);
  const drawing = useRef(false);
  const lastPt = useRef<{ x: number; y: number } | null>(null);
  const sizedTo = useRef<{ w: number; h: number } | null>(null);
  const [hasContent, setHasContent] = useState(false);

  const setupCanvas = useCallback(() => {
    const canvas = canvasRef.current;
    if (!canvas) return;
    if (drawing.current) return;
    const dpr = window.devicePixelRatio || 1;
    const cssWidth = width ?? canvas.clientWidth ?? 0;
    const cssHeight = height;
    if (!cssWidth) return;
    const prior = sizedTo.current;
    if (prior && prior.w === cssWidth && prior.h === cssHeight) return;
    const snapshot = prior ? canvas.toDataURL('image/png') : null;
    canvas.width = cssWidth * dpr;
    canvas.height = cssHeight * dpr;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    ctx.scale(dpr, dpr);
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.lineWidth = 2;
    ctx.strokeStyle = '#1e293b';
    sizedTo.current = { w: cssWidth, h: cssHeight };
    if (snapshot) {
      const img = new Image();
      img.onload = () => ctx.drawImage(img, 0, 0, cssWidth, cssHeight);
      img.src = snapshot;
    }
  }, [width, height]);

  useEffect(() => {
    const id = window.setTimeout(setupCanvas, 0);
    window.addEventListener('resize', setupCanvas);
    return () => {
      window.clearTimeout(id);
      window.removeEventListener('resize', setupCanvas);
    };
  }, [setupCanvas]);

  const pointFromEvent = (e: React.PointerEvent<HTMLCanvasElement>) => {
    const canvas = canvasRef.current!;
    const rect = canvas.getBoundingClientRect();
    return { x: e.clientX - rect.left, y: e.clientY - rect.top };
  };

  const startDraw = (e: React.PointerEvent<HTMLCanvasElement>) => {
    if (disabled) return;
    e.preventDefault();
    try { canvasRef.current?.setPointerCapture(e.pointerId); } catch { /* noop */ }
    drawing.current = true;
    lastPt.current = pointFromEvent(e);
  };

  const moveDraw = (e: React.PointerEvent<HTMLCanvasElement>) => {
    if (!drawing.current || disabled) return;
    e.preventDefault();
    const canvas = canvasRef.current;
    const ctx = canvas?.getContext('2d');
    if (!ctx || !canvas || !lastPt.current) return;
    const rect = canvas.getBoundingClientRect();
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
    setHasContent(true);
  };

  const endDraw = (e?: React.PointerEvent<HTMLCanvasElement>) => {
    if (e && canvasRef.current?.hasPointerCapture(e.pointerId)) {
      try { canvasRef.current.releasePointerCapture(e.pointerId); } catch { /* noop */ }
    }
    drawing.current = false;
    lastPt.current = null;
  };

  const clear = () => {
    const canvas = canvasRef.current;
    const ctx = canvas?.getContext('2d');
    if (!canvas || !ctx) return;
    ctx.save();
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    ctx.restore();
    setHasContent(false);
  };

  const confirm = () => {
    if (!hasContent || !canvasRef.current) return;
    const dataUrl = canvasRef.current.toDataURL('image/png');
    onCapture(dataUrl);
  };

  return (
    <div className="space-y-2">
      <div className="relative rounded-xl border-2 border-dashed border-slate-300 bg-white">
        <canvas
          ref={canvasRef}
          style={{ width: '100%', height: `${height}px`, touchAction: 'none', userSelect: 'none', WebkitUserSelect: 'none' }}
          className="cursor-crosshair touch-none select-none rounded-xl"
          onPointerDown={startDraw}
          onPointerMove={moveDraw}
          onPointerUp={endDraw}
          onPointerCancel={endDraw}
          onContextMenu={(e) => e.preventDefault()}
        />
        {!hasContent && (
          <div className="pointer-events-none absolute inset-0 flex items-center justify-center text-sm text-slate-400">
            Signez ici
          </div>
        )}
      </div>
      <div className="flex gap-2">
        <button type="button" onClick={clear} className="df-btn df-btn--ghost text-xs" disabled={disabled || !hasContent}>
          Effacer
        </button>
        <button type="button" onClick={confirm} className="df-btn df-btn--primary text-xs" disabled={disabled || !hasContent}>
          Valider la signature
        </button>
      </div>
    </div>
  );
};
