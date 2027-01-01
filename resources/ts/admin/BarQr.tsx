import { useState, type ReactNode } from 'react';

const SIDE = 1080;

/** Image PNG du QR, fabriquée sur cet appareil : les messageries la partagent mieux qu'un SVG. */
async function qrPng(src: string): Promise<Blob> {
  const img = new Image();
  img.src = src;
  await img.decode();
  const canvas = document.createElement('canvas');
  canvas.width = SIDE;
  canvas.height = SIDE;
  const ctx = canvas.getContext('2d');
  if (!ctx) throw new Error('canvas');
  ctx.fillStyle = '#fff';
  ctx.fillRect(0, 0, SIDE, SIDE);
  ctx.drawImage(img, 0, 0, SIDE, SIDE);
  return new Promise((resolve, reject) => canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('png'))), 'image/png'));
}

/**
 * QR code du bar, masqué à l'ouverture de la page : il ne s'affiche que d'un geste (direction artistique du 01.01), sans confirmation
 * récente (décision de Lionel du 28.12, écart 0055). L'adresse en clair garde sa confirmation.
 */
export function BarQr({ onCopy, children }: {
  /** Absent pendant une action en cours. */
  onCopy?: () => void;
  children?: ReactNode;
}) {
  const [open, setOpen] = useState(false);
  const src = '/gestion/api/card-links/bar/qr.svg';
  const [message, setMessage] = useState<string | null>(null);
  const canShare = typeof navigator.share === 'function' && typeof navigator.canShare === 'function';

  const share = async () => {
    setMessage(null);
    try {
      const file = new File([await qrPng(src)], 'qr-carte.png', { type: 'image/png' });
      if (!navigator.canShare({ files: [file] })) throw new Error('unsupported');
      await navigator.share({ files: [file] });
    } catch (e) {
      // Partage refermé par la personne : rien à signaler.
      if (e instanceof DOMException && e.name === 'AbortError') return;
      setMessage('Partage impossible sur cet appareil : téléchargez le QR.');
    }
  };

  return (
    <section className="bar-qr" aria-labelledby="bar-qr-titre" data-testid="qr-bar">
      <h2 id="bar-qr-titre">QR code du bar</h2>
      <p className="access-state">Actif</p>
      {open && <img src={src} alt="QR code du bar" onError={() => setMessage('QR indisponible : rechargez la page.')} />}
      <p className="muted">Toute personne disposant de ce QR ou du lien peut consulter la carte.</p>
      {children}
      <button className="btn btn-primary" type="button" disabled={!onCopy} onClick={onCopy}>
        Copier le lien
      </button>
      <div className="bar-qr-pair">
        {canShare && (
          <button className="btn" type="button" onClick={() => void share()}>
            Partager le QR
          </button>
        )}
        <a className="btn" href={src} download>
          Télécharger
        </a>
      </div>
      <button type="button" className="btn" aria-expanded={open} onClick={() => setOpen(!open)}>
        {open ? 'Masquer le QR code' : 'Afficher le QR code'}
      </button>
      {message && <p role="status">{message}</p>}
    </section>
  );
}
