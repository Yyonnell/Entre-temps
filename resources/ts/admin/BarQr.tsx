import { useState } from 'react';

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
 * QR d'un lien actif, affiché en grand. Celui du bar s'affiche sans confirmation récente (décision de Lionel du
 * 28.12, écart 0055) ; tout autre QR la demande. Télécharger ou partager reste un geste volontaire ; l'adresse en clair garde sa confirmation.
 */
export function BarQr({ id, label }: { id: string; label: string }) {
  const src = `/gestion/api/card-links/${id}/qr.svg`;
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
      <h2 id="bar-qr-titre">{label}</h2>
      <img src={src} alt={`QR de la carte : ${label}`} onError={() => setMessage('QR indisponible : rechargez la page.')} />
      <p className="muted small">À scanner pour ouvrir la carte. Toute personne qui voit ce QR peut y accéder.</p>
      <div className="link-actions">
        <a className="btn" href={src} download>
          Télécharger
        </a>
        {canShare && (
          <button className="btn" type="button" onClick={() => void share()}>
            Partager
          </button>
        )}
      </div>
      {message && <p role="status">{message}</p>}
    </section>
  );
}
