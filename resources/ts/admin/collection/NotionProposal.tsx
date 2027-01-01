import { useState } from 'react';
import { Icon } from '../../shared/Icon';
import { api, explain, type Meta } from './api';
import type { Proposal } from './labels';

/**
 * Type d'alcool ou sous-catégorie absents du référentiel, proposés par la lecture des photos (décision 0102). Rien n'existe
 * tant que l'hôte n'a pas validé ; la raison est fournie et reste modifiable. Le serveur refait tous les contrôles.
 */
export function NotionProposal({
  proposal: p,
  parent,
  busy,
  onCreated,
  onIgnore,
}: {
  proposal: Proposal;
  parent: string | null;
  busy: boolean;
  onCreated: (meta: Meta, key: string) => void;
  onIgnore: () => void;
}) {
  const [why, setWhy] = useState(p.why);
  const [working, setWorking] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const create = async () => {
    setWorking(true);
    setError(null);
    try {
      const { created, ...meta } = await api.addCategory(p.label, p.parent, why.trim());
      onCreated(meta, created);
    } catch (e) {
      setError(explain(e));
      setWorking(false);
    }
  };
  return (
    <section className="offer-card notion-proposal" aria-labelledby="notion-titre" data-testid="notion-proposee">
      <h3 id="notion-titre" className="with-bow">
        <Icon name="bow" className="charles-bow" /> Charles propose {p.kind === 'category' ? 'un nouveau type d’alcool' : 'une sous-catégorie'}
      </h3>
      <p>
        <strong>{p.label}</strong>
        {parent && <span className="muted"> dans {parent}</span>}
      </p>
      <p className="muted small">Absent de votre référentiel, estimé d’après les photos et la page lue. Rien n’est créé sans votre accord.</p>
      <label className="field">
        <span>Justification, à relire</span>
        <textarea rows={2} maxLength={300} value={why} onChange={(e) => setWhy(e.target.value)} />
      </label>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      <div className="reference-actions">
        <button className="btn btn-primary" type="button" disabled={busy || working || why.trim().length < 10} onClick={() => void create()}>
          Créer et utiliser « {p.label} »
        </button>
        <button className="btn" type="button" disabled={working} onClick={onIgnore}>
          Ne pas créer
        </button>
      </div>
    </section>
  );
}
