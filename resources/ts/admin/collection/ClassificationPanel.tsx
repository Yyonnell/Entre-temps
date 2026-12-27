import { useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';

interface Match {
  status: 'exact' | 'synonym' | 'associated' | 'homonym' | 'new' | 'incompatible' | 'uncertain';
  label: string;
  reason?: string;
  match: { slug?: string; name?: string; id?: number; label?: string } | null;
  candidates: { slug?: string; name?: string; id?: number; label?: string; parent?: string | null }[];
}
interface Suggestions {
  source: string;
  subcategories: Match[];
  tags: Match[];
}
type Kind = 'subcategory' | 'tag';

const nameOf = (x: { name?: string; label?: string } | null | undefined) => x?.label ?? x?.name ?? '';
const STATUS: Record<Match['status'], string> = {
  exact: 'Existe déjà',
  synonym: 'Synonyme déclaré de',
  associated: 'Notion voisine, pas un synonyme',
  homonym: 'Même nom dans un autre type',
  new: 'Notion nouvelle',
  incompatible: 'Type de spiritueux, pas une classification',
  uncertain: 'Incertain',
};

/**
 * Classement contrôlé d'une fiche (lot 9B, décision 0049) : propositions du moteur simulé, réutilisation d'une
 * notion existante seulement si elle correspond exactement, création explicite et justifiée sinon. Le serveur
 * refait la correspondance ; rien n'est appliqué sans geste de l'hôte.
 */
export function ClassificationPanel({ bottleId, onApplied }: { bottleId: string; onApplied: () => void }) {
  const [data, setData] = useState<Suggestions | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const [creating, setCreating] = useState<{ kind: Kind; label: string; why: string; distinct: boolean } | null>(null);
  const [done, setDone] = useState<string[]>([]);

  const load = async () => {
    setBusy(true);
    setMessage(null);
    try {
      setData((await requestJson<{ classement: Suggestions }>('GET', `/gestion/api/collection/bottles/${bottleId}/classement`)).classement);
      setDone([]);
    } catch {
      setMessage('Propositions indisponibles.');
    } finally {
      setBusy(false);
    }
  };
  const apply = async (kind: Kind, label: string, action: 'reuse' | 'create', justification?: string, distinct = false) => {
    setBusy(true);
    setMessage(null);
    try {
      const r = await requestJson<{ applied: { name?: string; label?: string } }>('POST', `/gestion/api/collection/bottles/${bottleId}/classement`, {
        kind,
        label,
        action,
        justification,
        confirm_distinct: distinct,
      });
      setDone((d) => [...d, `${kind}:${label}`]);
      setCreating(null);
      setMessage(`${action === 'create' ? 'Créé et appliqué' : 'Appliqué'} : ${nameOf(r.applied)}.`);
      onApplied();
    } catch (e) {
      setMessage(e instanceof HttpError ? e.message : 'Action impossible.');
    } finally {
      setBusy(false);
    }
  };

  const row = (kind: Kind, m: Match) => {
    const key = `${kind}:${m.label}`;
    if (done.includes(key)) return null;
    const reusable = (m.status === 'exact' || m.status === 'synonym') && m.match;
    const creatable = m.status === 'new' || m.status === 'homonym' || m.status === 'associated';
    const open = creating?.kind === kind && creating.label === m.label;
    return (
      <li key={key} className="classif-item" data-testid="classement-proposition">
        <span>
          <strong>{m.label}</strong>{' '}
          <span className={`classif-status classif-${m.status}`}>
            {STATUS[m.status]}
            {reusable && ` « ${nameOf(m.match)} »`}
            {!reusable && m.candidates.length > 0 && ` : ${m.candidates.map((c) => `${nameOf(c)}${c.parent ? ` (${c.parent})` : ''}`).join(', ')}`}
          </span>
          {m.reason && <span className="muted small"> · {m.reason}</span>}
        </span>
        <span className="link-actions">
          {reusable && (
            <button className="btn" type="button" disabled={busy} onClick={() => void apply(kind, m.label, 'reuse')}>
              Utiliser « {nameOf(m.match)} »
            </button>
          )}
          {creatable && !open && (
            <button className="btn" type="button" disabled={busy} onClick={() => setCreating({ kind, label: m.label, why: '', distinct: false })}>
              Créer « {m.label} »…
            </button>
          )}
          <button className="btn-link" type="button" onClick={() => setDone((d) => [...d, key])}>
            Ignorer
          </button>
        </span>
        {open && (
          <form
            className="classif-create"
            onSubmit={(e) => {
              e.preventDefault();
              void apply(kind, m.label, 'create', creating.why, creating.distinct);
            }}
          >
            <label className="field">
              <span>Pourquoi cette notion nouvelle ? (obligatoire)</span>
              <input value={creating.why} minLength={10} maxLength={300} required onChange={(e) => setCreating({ ...creating, why: e.target.value })} />
            </label>
            {m.status === 'associated' && (
              <label className="check">
                <input type="checkbox" checked={creating.distinct} onChange={(e) => setCreating({ ...creating, distinct: e.target.checked })} />
                C’est une notion distincte de {m.candidates.map(nameOf).join(', ')} (pas un synonyme)
              </label>
            )}
            <button className="btn btn-primary" type="submit" disabled={busy || creating.why.trim().length < 10 || (m.status === 'associated' && !creating.distinct)}>
              Créer et appliquer
            </button>
            <button className="btn" type="button" onClick={() => setCreating(null)}>
              Annuler
            </button>
          </form>
        )}
      </li>
    );
  };

  return (
    <section className="fiche-section" aria-labelledby="p-classement" data-testid="classement">
      <h3 id="p-classement">Classement et mots-clés</h3>
      <p className="muted small">
        Catégorie = type de spiritueux ; sous-catégorie = classification dans ce type. Une notion existante n’est réutilisée que si elle correspond exactement ;
        une notion voisine reste distincte ; une création demande une justification.
      </p>
      <button className="btn" type="button" disabled={busy} onClick={() => void load()}>
        Proposer un classement
      </button>
      {data && (
        <>
          <p className="muted small">{data.source}</p>
          {data.subcategories.length + data.tags.length === 0 ? (
            <p className="muted">Aucune proposition pour cette fiche.</p>
          ) : (
            <ul className="plain-list">
              {data.subcategories.map((m) => row('subcategory', m))}
              {data.tags.map((m) => row('tag', m))}
            </ul>
          )}
        </>
      )}
      {message && <p role="status">{message}</p>}
    </section>
  );
}
