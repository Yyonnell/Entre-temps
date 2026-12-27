import { useEffect, useRef, useState } from 'react';
import type { Framing } from './api';

const FULL: Framing = { rotate: 0, crop: { x: 0, y: 0, w: 1, h: 1 } };
/** Une zone garde au moins 20 % de la photo dans chaque sens (borne du serveur). */
const MAX_MARGIN = 40;

interface Margins {
  left: number;
  right: number;
  top: number;
  bottom: number;
}

function toMargins(f: Framing): Margins {
  const pc = (v: number) => Math.round(v * 100);
  return { left: pc(f.crop.x), top: pc(f.crop.y), right: pc(1 - f.crop.x - f.crop.w), bottom: pc(1 - f.crop.y - f.crop.h) };
}

/**
 * Mandat ergonomie du 27.12 : correction manuelle du cadrage. L'aperçu est calculé sur cet appareil à
 * partir de l'original privé ; le serveur recalcule l'image publiable sans toucher à l'original, ni
 * déformer la bouteille (cadrage 4:5 « contain » de la zone retenue).
 */
export function FramingEditor({
  src,
  initial,
  busy,
  onApply,
  onCancel,
}: {
  src: string;
  initial: Framing | null;
  busy: boolean;
  onApply: (f: Framing) => void | Promise<void>;
  onCancel: () => void;
}) {
  const [rotate, setRotate] = useState<Framing['rotate']>(initial?.rotate ?? 0);
  const [m, setM] = useState<Margins>(toMargins(initial ?? FULL));
  const canvas = useRef<HTMLCanvasElement>(null);
  const [image, setImage] = useState<HTMLImageElement | null>(null);

  useEffect(() => {
    const img = new Image();
    img.onload = () => setImage(img);
    img.src = src;
  }, [src]);

  useEffect(() => {
    const c = canvas.current;
    const ctx = c?.getContext('2d');
    if (!c || !ctx || !image) return;
    const quarter = rotate % 180 !== 0;
    const side = 480;
    const [w, h] = quarter ? [image.naturalHeight, image.naturalWidth] : [image.naturalWidth, image.naturalHeight];
    const scale = side / Math.max(w, h);
    c.width = Math.round(w * scale);
    c.height = Math.round(h * scale);
    ctx.save();
    ctx.translate(c.width / 2, c.height / 2);
    ctx.rotate((rotate * Math.PI) / 180);
    ctx.drawImage(image, (-image.naturalWidth * scale) / 2, (-image.naturalHeight * scale) / 2, image.naturalWidth * scale, image.naturalHeight * scale);
    ctx.restore();
    // Parties écartées assombries ; la zone retenue reste nette.
    ctx.fillStyle = 'rgba(0, 0, 0, 0.6)';
    const [l, r, t, b] = [m.left, m.right, m.top, m.bottom].map((v) => v / 100);
    ctx.fillRect(0, 0, c.width, c.height * t);
    ctx.fillRect(0, c.height * (1 - b), c.width, c.height * b);
    ctx.fillRect(0, c.height * t, c.width * l, c.height * (1 - t - b));
    ctx.fillRect(c.width * (1 - r), c.height * t, c.width * r, c.height * (1 - t - b));
  }, [image, rotate, m]);

  const turn = (d: 90 | -90) => setRotate((((rotate + d + 360) % 360) as Framing['rotate']));
  const slider = (key: keyof Margins, label: string) => (
    <label className="framing-slider">
      <span>
        {label} : {m[key]} %
      </span>
      <input type="range" min={0} max={MAX_MARGIN} value={m[key]} onChange={(e) => setM({ ...m, [key]: Number(e.target.value) })} />
    </label>
  );
  const framing: Framing = {
    rotate,
    crop: { x: m.left / 100, y: m.top / 100, w: (100 - m.left - m.right) / 100, h: (100 - m.top - m.bottom) / 100 },
  };

  return (
    <div className="framing" role="group" aria-label="Correction du cadrage" data-testid="cadrage">
      <canvas ref={canvas} className="framing-preview" aria-label="Aperçu de la zone retenue" />
      <p className="muted small">
        L’original reste privé et intact. La zone retenue est placée entière dans le format 4:5 de la carte, sans déformation.
      </p>
      <div className="link-actions">
        <button className="btn" type="button" onClick={() => turn(-90)}>
          ↺ Tourner à gauche
        </button>
        <button className="btn" type="button" onClick={() => turn(90)}>
          ↻ Tourner à droite
        </button>
      </div>
      <div className="framing-sliders">
        {slider('left', 'Marge à gauche')}
        {slider('right', 'Marge à droite')}
        {slider('top', 'Marge en haut')}
        {slider('bottom', 'Marge en bas')}
      </div>
      <div className="link-actions">
        <button className="btn btn-primary" type="button" disabled={busy} onClick={() => void onApply(framing)}>
          Appliquer le cadrage
        </button>
        <button
          className="btn"
          type="button"
          disabled={busy}
          onClick={() => {
            setRotate(0);
            setM(toMargins(FULL));
            void onApply(FULL);
          }}
        >
          Rétablir le cadrage automatique
        </button>
        <button className="btn" type="button" onClick={onCancel}>
          Annuler
        </button>
      </div>
    </div>
  );
}
