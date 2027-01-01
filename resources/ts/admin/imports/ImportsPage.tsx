import { useEffect, useState } from 'react';
import { explain } from '../collection/api';
import { Icon } from '../../shared/Icon';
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

const date = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('fr-CH', { day: '2-digit', month: '2-digit', year: 'numeric' }) : '');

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
    <section className="imports settings" aria-labelledby="imports-title">
      <p className="back-link">
        <a href="/gestion/parametres/avance" onClick={(e) => (e.preventDefault(), navigate('/gestion/parametres/avance'))}>
          ‹ Paramètres avancés
        </a>
      </p>
      <h1 id="imports-title" className="card-title">Mes <span>imports</span></h1>
      <section className="offer-card backup-main" aria-labelledby="envoi-titre">
        <div className="backup-head">
          <Icon name="import" className="settings-icon" />
          <h2 id="envoi-titre">Importer un dossier ETIF</h2>
        </div>
        <p className="muted">D’abord le catalogue, puis les notes personnelles. Rien n’est ajouté avant votre validation.</p>
        <label className="btn btn-primary upload ia-wide">
          <input type="file" accept=".zip,application/zip" hidden disabled={busy} onChange={(e) => void send(e.target.files?.[0])} />
          {busy ? 'Analyse en cours…' : 'Envoyer un dossier (.zip)'}
        </label>
        {error && (
          <p className="error" role="alert">
            {error}
          </p>
        )}
        <details>
          <summary>Format et contenu du dossier</summary>
          <p className="muted">
            Archive ZIP au format ETIF préparée par ChatGPT : fiches, photos et visuels, ou notes personnelles à rattacher. Un import <strong>ajoute</strong> des fiches ; il ne
            remplace pas la collection.
          </p>
        </details>
      </section>
      <h2>Dossiers reçus</h2>
      {batches === null && !error && <p className="muted">Chargement…</p>}
      {batches && batches.length === 0 && <p className="muted">Aucun dossier reçu pour l’instant.</p>}
      <ul className="card-list import-batches">
        {batches?.map((b) => (
          <li key={b.id}>
            <a
              className="offer-card"
              href={`/gestion/imports/${b.id}`}
              onClick={(e) => {
                e.preventDefault();
                navigate(`/gestion/imports/${b.id}`);
              }}
            >
              <span className="backup-head">
                <Icon name="import" className="settings-icon" />
                <span>
                  <strong>{b.title}</strong>
                  <span className="muted small">
                    {b.kind === 'notes' ? 'Notes personnelles' : 'Catalogue'} · {date(b.createdAt)}
                  </span>
                </span>
              </span>
              <span className="reference-line">
                <span className={`import-state import-${b.status}`}>{STATUS[b.status]}</span>
                <span className="import-open" aria-hidden="true">
                  Ouvrir ›
                </span>
              </span>
              {b.revertible && b.revertibleUntil && <span className="muted small">Annulable jusqu’au {date(b.revertibleUntil)}</span>}
            </a>
          </li>
        ))}
      </ul>
      <p className="muted">
        Pour rétablir la collection complète, utilisez <a href="/gestion/sauvegarde?onglet=restaurer">Mes sauvegardes › Restaurer</a>.
      </p>
    </section>
  );
}
