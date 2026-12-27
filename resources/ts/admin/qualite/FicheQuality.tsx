import { useEffect, useState, type ReactNode } from 'react';
import { requestJson } from '../../shared/http';
import { navigate } from '../router';

type Severity = 'a_corriger' | 'a_verifier' | 'info';

interface Issue {
  code: string;
  severity: Severity;
  label: string;
  detail: string | null;
}

type FieldStatus = 'verified' | 'estimated' | 'unknown';

interface FieldState {
  field: string;
  label: string;
  status: FieldStatus;
  provenance: string | null;
}

interface Quality {
  id: string;
  fields?: FieldState[];
  issues: Issue[];
  worst: Severity;
}

const SEVERITY: Record<Severity, string> = { a_corriger: 'À corriger', a_verifier: 'À vérifier', info: 'Confort' };
const STATUS: Record<FieldStatus, string> = { verified: 'Vérifié', estimated: 'Estimé', unknown: 'Inconnu' };
const PROVENANCE: Record<string, string> = { verified_by_owner: 'par vous', sourced: 'd’après une source', estimated: 'estimation', unknown: 'provenance non précisée' };
/** Problèmes qui se corrigent dans la section Photo de la fiche ; les autres, dans la saisie. */
const PHOTO_CODES = ['photo_missing', 'photo_incomplete', 'photo_pending', 'photo_opaque'];

/**
 * Bandeau qualité de la fiche privée (lot 5d) : mêmes règles que Plus › Contrôle qualité (décision 0032),
 * pour une seule fiche. Relu à chaque changement de `version` (ajout, modification, photo).
 * Affiché dans la fiche privée et, juste après un enregistrement, dans la collection ou l'éditeur
 * (« ajouter la suivante »). Il signale seulement ; rien n'est corrigé automatiquement.
 */
export function FicheQuality({
  id,
  version,
  heading = 'Contrôle qualité',
  children,
  onEdit,
}: {
  id: string;
  version?: unknown;
  heading?: string;
  children?: ReactNode;
  /** Mandat ergonomie du 27.12 : chaque point se corrige d'un geste (saisie ou section Photo). */
  onEdit?: () => void;
}) {
  const [quality, setQuality] = useState<Quality | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let current = true;
    requestJson<{ quality: Quality }>('GET', `/gestion/api/collection/bottles/${encodeURIComponent(id)}/qualite`)
      .then((r) => {
        if (!current) return;
        setQuality(r.quality.id === id ? r.quality : null);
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
  }, [id, version]);

  if (failed)
    return (
      <p className="muted link-actions">
        Contrôle qualité indisponible. {children}
      </p>
    );
  if (!quality || quality.id !== id) return null;

  return (
    <section className={`fiche-section fiche-quality q-${quality.issues.length ? quality.worst : 'ok'}`} aria-labelledby={`p-qualite-${id}`} data-testid="fiche-quality">
      <h3 id={`p-qualite-${id}`}>{heading}</h3>
      {quality.issues.length === 0 ? (
        <p>Aucun point signalé.</p>
      ) : (
        <ul className="plain-list">
          {quality.issues.map((i) => (
            <li key={i.code} className={`q-${i.severity}`}>
              <strong>{SEVERITY[i.severity]}</strong> · {i.label}
              {i.detail && ` (${i.detail})`}
              {onEdit && PHOTO_CODES.includes(i.code) && (
                <button className="btn-link q-fix" type="button" onClick={() => document.getElementById('p-photo')?.scrollIntoView({ behavior: 'smooth', block: 'start' })}>
                  Voir la photo
                </button>
              )}
              {onEdit && !PHOTO_CODES.includes(i.code) && i.code !== 'duplicate' && (
                <button className="btn-link q-fix" type="button" onClick={onEdit}>
                  Corriger
                </button>
              )}
            </li>
          ))}
        </ul>
      )}
      {quality.fields && quality.fields.length > 0 && (
        <details className="q-fields" data-testid="fiabilite-identite">
          <summary>Fiabilité de l’identité : {quality.fields.filter((f) => f.status === 'verified').length} vérifié(s), {quality.fields.filter((f) => f.status === 'estimated').length} estimé(s), {quality.fields.filter((f) => f.status === 'unknown').length} inconnu(s)</summary>
          <ul className="plain-list">
            {quality.fields.map((f) => (
              <li key={f.field} className={`q-field q-field-${f.status}`}>
                <span className="q-field-label">{f.label}</span> : <strong>{STATUS[f.status]}</strong>
                {f.provenance && f.status !== 'unknown' && <span className="muted"> ({PROVENANCE[f.provenance] ?? f.provenance})</span>}
              </li>
            ))}
          </ul>
        </details>
      )}
      <p className="muted link-actions">
        {children}
        <a href="/gestion/qualite" onClick={(e) => (e.preventDefault(), navigate('/gestion/qualite'))}>
          Toutes les fiches
        </a>
      </p>
    </section>
  );
}
