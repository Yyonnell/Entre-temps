import { useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';
import { navigate } from '../router';

type Severity = 'a_corriger' | 'a_verifier' | 'info';

interface Issue {
  code: string;
  severity: Severity;
  label: string;
  detail: string | null;
}

interface Quality {
  id: string;
  issues: Issue[];
  worst: Severity;
}

const SEVERITY: Record<Severity, string> = { a_corriger: 'À corriger', a_verifier: 'À vérifier', info: 'Confort' };

/**
 * Bandeau qualité de la fiche privée (lot 5d) : mêmes règles que Plus › Contrôle qualité (décision 0032),
 * pour la seule fiche ouverte. Relu à chaque changement de la fiche (ajout, modification, photo).
 * Il signale seulement ; rien n'est corrigé automatiquement.
 */
export function FicheQuality({ bottle }: { bottle: { id: string } }) {
  const [quality, setQuality] = useState<Quality | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let current = true;
    requestJson<{ quality: Quality }>('GET', `/gestion/api/collection/bottles/${encodeURIComponent(bottle.id)}/qualite`)
      .then((r) => {
        if (!current) return;
        setQuality(r.quality.id === bottle.id ? r.quality : null);
        setFailed(false);
      })
      .catch(() => {
        if (!current) return;
        setQuality(null);
        setFailed(true);
      });
    return () => {
      current = false;
    };
  }, [bottle]);

  if (failed) return <p className="muted">Contrôle qualité indisponible.</p>;
  if (!quality || quality.id !== bottle.id) return null;

  return (
    <section className={`fiche-section fiche-quality q-${quality.issues.length ? quality.worst : 'ok'}`} aria-labelledby="p-qualite" data-testid="fiche-quality">
      <h3 id="p-qualite">Contrôle qualité</h3>
      {quality.issues.length === 0 ? (
        <p>Aucun point signalé.</p>
      ) : (
        <ul className="plain-list">
          {quality.issues.map((i) => (
            <li key={i.code} className={`q-${i.severity}`}>
              <strong>{SEVERITY[i.severity]}</strong> · {i.label}
              {i.detail && ` (${i.detail})`}
            </li>
          ))}
        </ul>
      )}
      <p className="muted">
        <a href="/gestion/qualite" onClick={(e) => (e.preventDefault(), navigate('/gestion/qualite'))}>
          Toutes les fiches
        </a>
      </p>
    </section>
  );
}
