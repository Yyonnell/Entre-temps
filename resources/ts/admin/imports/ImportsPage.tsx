import { useEffect, useState } from 'react';
import { explain } from '../collection/api';
import { navigate } from '../router';
import { api, upload, type BatchRow } from './api';
import { ImportReview } from './ImportReview';

const STATUS: Record<BatchRow['status'], string> = {
  ready_for_review: 'À revoir',
  partially_applied: 'En partie importé',
  applied: 'Importé',
  reverted: 'Annulé',
  rejected: 'Refusé (format)',
};

const date = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('fr-CH', { day: 'numeric', month: 'short', year: 'numeric' }) : '');

/** Imports : liste des dossiers reçus, envoi d'une archive, revue d'un dossier. */
export function ImportsPage({ lot }: { lot: string | null }) {
  if (lot) return <ImportReview id={lot} onBack={() => navigate('/gestion/imports')} />;
  return <ImportList />;
}

function ImportList() {
  const [batches, setBatches] = useState<BatchRow[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api
      .list()
      .then((d) => setBatches(d.batches))
      .catch((e: unknown) => setError(explain(e)));
  }, []);

  const send = async (file: File | undefined) => {
    if (!file) return;
    setBusy(true);
    setError(null);
    try {
      const batch = await upload(file);
      navigate(`/gestion/imports/${batch.id}`);
    } catch (e) {
      setError(explain(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="imports" aria-labelledby="imports-title">
      <p>
        <a href="/gestion/parametres" onClick={(e) => (e.preventDefault(), navigate('/gestion/parametres'))}>
          ‹ Paramètres
        </a>
      </p>
      <h1 id="imports-title" className="card-title">Mes <span>imports</span></h1>
      <p className="muted">
        Dossiers préparés par ChatGPT (format ETIF) : ils <strong>ajoutent</strong> des fiches. Importer d’abord le catalogue, puis les notes
        personnelles. Rien n’est écrit dans la collection avant votre validation. Pour remettre une sauvegarde complète, utilisez{' '}
        <a href="/gestion/sauvegarde">Paramètres › Avancé › Sauvegarde › Restaurer</a>.
      </p>
      <label className="btn btn-primary upload">
        <input type="file" accept=".zip,application/zip" hidden disabled={busy} onChange={(e) => void send(e.target.files?.[0])} />
        {busy ? 'Analyse en cours…' : 'Envoyer un dossier (.zip)'}
      </label>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {batches && batches.length === 0 && <p className="muted">Aucun dossier reçu pour l’instant.</p>}
      <ul className="plain-list import-batches">
        {batches?.map((b) => (
          <li key={b.id}>
            <a
              href={`/gestion/imports/${b.id}`}
              onClick={(e) => {
                e.preventDefault();
                navigate(`/gestion/imports/${b.id}`);
              }}
            >
              <strong>{b.title}</strong>
            </a>
            <span className="muted">
              {' '}
              · {b.kind === 'notes' ? 'notes personnelles' : 'catalogue'} · {STATUS[b.status]} · reçu le {date(b.createdAt)}
              {b.revertible && b.revertibleUntil && ` · annulable jusqu’au ${date(b.revertibleUntil)}`}
            </span>
          </li>
        ))}
      </ul>
    </section>
  );
}
