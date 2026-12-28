import { useEffect, useRef, useState } from 'react';

type Problem = 'absente' | 'refusee' | 'occupee';

const PROBLEMS: Record<Problem, string> = {
  absente: 'La caméra n’est pas disponible ici.',
  refusee: 'La caméra n’est pas autorisée. Tu peux la permettre dans les réglages du navigateur.',
  occupee: 'La caméra ne répond pas. Ferme les autres applications qui l’utilisent, puis réessaie.',
};

/** Absente en http, sur un ancien navigateur ou dans certaines vues intégrées. */
const hasCamera = () => typeof navigator.mediaDevices?.getUserMedia === 'function';

/** Pause entre deux lectures : fluide sans vider la batterie. */
const EVERY_MS = 180;
/** Côté le plus long de l'image analysée : assez pour un QR tenu à bout de bras. */
const MAX_SIDE = 720;

function problemOf(e: unknown): Problem {
  const name = e instanceof DOMException ? e.name : '';
  if (name === 'NotAllowedError' || name === 'SecurityError') return 'refusee';
  return name === 'NotFoundError' || name === 'OverconstrainedError' ? 'absente' : 'occupee';
}

/**
 * Lecture d'un QR par la caméra (décision 0059), ouverte par un geste. L'image est analysée sur l'appareil, jamais
 * envoyée ni gardée ; la caméra s'arrête dès la lecture ou la fermeture. `read` rend le jeton attendu, ou null.
 */
export function Scanner({ title, wrong, read, onToken, onClose }: { title: string; wrong: string; read: (text: string) => string | null; onToken: (token: string) => void; onClose: () => void }) {
  const dialog = useRef<HTMLDivElement>(null);
  const video = useRef<HTMLVideoElement>(null);
  const [problem, setProblem] = useState<Problem | null>(() => (hasCamera() ? null : 'absente'));
  const [hint, setHint] = useState<string | null>(null);
  const [attempt, setAttempt] = useState(0);
  // Rappels de la page lus au moment de la lecture, sans relancer la caméra.
  const latest = useRef({ read, onToken, wrong });
  useEffect(() => {
    latest.current = { read, onToken, wrong };
  });

  useEffect(() => {
    const back = document.activeElement;
    const previous = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    dialog.current?.focus();
    return () => {
      document.body.style.overflow = previous;
      if (back instanceof HTMLElement) back.focus({ preventScroll: true });
    };
  }, []);

  useEffect(() => {
    if (!hasCamera()) return;
    let alive = true;
    let ended = false;
    let stream: MediaStream | null = null;
    let timer = 0;
    const stop = () => {
      ended = true;
      window.clearTimeout(timer);
      stream?.getTracks().forEach((t) => t.stop());
    };
    const start = async () => {
      try {
        const [media, { default: jsQR }] = await Promise.all([
          navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false }).then((m) => {
            stream = m;
            // Caméra accordée après une fermeture ou un échec de chargement : éteinte aussitôt.
            if (ended) stop();
            return m;
          }),
          import('jsqr'),
        ]);
        const el = video.current;
        if (!alive || !el) return stop();
        el.srcObject = media;
        await el.play();
        const canvas = document.createElement('canvas');
        const context = canvas.getContext('2d', { willReadFrequently: true });
        const look = () => {
          if (!alive || !context) return;
          if (el.videoWidth > 0) {
            const scale = Math.min(1, MAX_SIDE / Math.max(el.videoWidth, el.videoHeight));
            canvas.width = Math.round(el.videoWidth * scale);
            canvas.height = Math.round(el.videoHeight * scale);
            context.drawImage(el, 0, 0, canvas.width, canvas.height);
            const found = jsQR(context.getImageData(0, 0, canvas.width, canvas.height).data, canvas.width, canvas.height, { inversionAttempts: 'dontInvert' });
            if (found?.data) {
              const token = latest.current.read(found.data);
              if (token) {
                alive = false;
                stop();
                return latest.current.onToken(token);
              }
              setHint(latest.current.wrong);
            }
          }
          timer = window.setTimeout(look, EVERY_MS);
        };
        look();
      } catch (e) {
        stop();
        if (alive) setProblem(problemOf(e));
      }
    };
    void start();
    return () => {
      alive = false;
      stop();
    };
  }, [attempt]);

  return (
    <div className="scanner" role="dialog" aria-modal="true" aria-labelledby="scanner-titre" tabIndex={-1} ref={dialog} onKeyDown={(e) => e.key === 'Escape' && onClose()}>
      <header>
        <h2 id="scanner-titre">{title}</h2>
        <button type="button" className="round" aria-label="Fermer la caméra" onClick={onClose}>
          ×
        </button>
      </header>
      {problem ? (
        <div className="scanner-problem" role="alert">
          <p>{PROBLEMS[problem]}</p>
          <p>Autre solution : ouvre l’appareil photo de ton téléphone et vise le QR code.</p>
          {problem !== 'absente' && (
            <button
              type="button"
              className="btn btn-primary"
              onClick={() => {
                setProblem(null);
                setAttempt((a) => a + 1);
              }}
            >
              Réessayer
            </button>
          )}
        </div>
      ) : (
        <>
          <div className="scanner-view">
            <video ref={video} playsInline muted aria-label="Image de la caméra" />
          </div>
          <p role="status">{hint ?? 'Place le QR code dans le cadre.'}</p>
        </>
      )}
    </div>
  );
}
