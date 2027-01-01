import { useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';

interface Match {
  status: 'exact' | 'synonym' | 'associated' | 'homonym' | 'new' | 'incompatible' | 'uncertain';
  label: string;
  reason?: string;
  /** Raison fournie avec la proposition, modifiable : l'hôte n'a pas à la réécrire. */
  justification?: string;
  match: { slug?: string; name?: string; id?: number; label?: string } | null;
  candidates: { slug?: string; name?: string; id?: number; label?: string; parent?: string | null }[];
}
interface Suggestions {
  source: string;
  types?: Match[];
  subcategories: Match[];
  tags: Match[];
}
type Kind = 'category' | 'subcategory' | 'tag';
interface Pending {
  kind: Kind;
  label: string;
  action: 'reuse' | 'create';
  justification?: string;
  distinct: boolean;
  current: string;
}

const nameOf = (x: { name?: string; label?: string } | null | undefined) => x?.label ?? x?.name ?? '';
const STATUS: Record<Match['status'], string> = {
  exact: 'Existe déjà',
  synonym: 'Synonyme déclaré de',
  associated: 'Notion voisine, pas un synonyme',
  homonym: 'Même nom dans un autre type',
  new: 'Notion nouvelle, absente du référentiel',
  incompatible: 'Type de spiritueux, pas une classification',
  uncertain: 'Incertain',
};

/**
 * Classement contrôlé d'une fiche (lot 9B, décision 0049) : propositions du moteur simulé, réutilisation d'une
 * notion existante seulement si elle correspond exactement, création explicite et justifiée sinon. Le serveur
 * refait la correspondance ; rien n'est appliqué sans geste de l'hôte.
 */
export function ClassificationPanel({
  bottleId,
  disabled = false,
  onStart,
  onRefused,
  onApplied,
  title = 'Classement et mots-clés',
}: {
  bottleId: string;
  /** Fiche en cours d'enregistrement ou de relecture : aucun autre classement en même temps. */
  disabled?: boolean;
  onStart?: () => void;
  /** Refus net du serveur : rien n'a changé. */
  onRefused?: () => void;
  /** Appliqué, ou réponse perdue : la fiche est relue avant tout enregistrement. */
  onApplied: () => Promise<void> | void;
  title?: string;
}) {
  const [data, setData] = useState<Suggestions | null>(null);
  const [working, setBusy] = useState(false);
  const busy = working || disabled;
  const [message, setMessage] = useState<string | null>(null);
  const [creating, setCreating] = useState<{ kind: Kind; label: string; why: string; distinct: boolean } | null>(null);
  const [done, setDone] = useState<string[]>([]);
  const [replace, setReplace] = useState<Pending | null>(null);

  /** Recalcul : l'ancien jeu de propositions est retiré d'abord ; en cas d'échec, plus rien n'est actionnable. */
  const load = async (): Promise<boolean> => {
    setBusy(true);
    setMessage(null);
    // Confirmations en cours devenues obsolètes : effacées avec les anciennes propositions.
    setCreating(null);
    setReplace(null);
    setData(null);
    setDone([]);
    try {
      setData((await requestJson<{ classement: Suggestions }>('GET', `/gestion/api/collection/bottles/${bottleId}/classement`)).classement);
      return true;
    } catch {
      setMessage('Propositions indisponibles : réessayez avec « Proposer un classement ».');
      return false;
    } finally {
      setBusy(false);
    }
  };
  const apply = async (kind: Kind, label: string, action: 'reuse' | 'create', justification?: string, distinct = false, replaceIt = false) => {
    setBusy(true);
    setMessage(null);
    setReplace(null);
    onStart?.();
    try {
      const r = await requestJson<{ applied: { name?: string; label?: string } }>('POST', `/gestion/api/collection/bottles/${bottleId}/classement`, {
        kind,
        label,
        action,
        justification,
        confirm_distinct: distinct,
        replace: replaceIt,
      });
      setCreating(null);
      await onApplied();
      const appliedText = `${action === 'create' ? 'Créé et appliqué' : 'Appliqué'} : ${nameOf(r.applied)}.`;
      if (kind === 'category') {
        // Le type a changé : les sous-catégories proposées pour l'ancien type sont obsolètes, tout est recalculé.
        // Si le recalcul échoue, l'échec reste affiché et aucune ancienne proposition ne redevient actionnable.
        const ok = await load();
        setMessage(ok ? appliedText : `${appliedText} Les propositions n’ont pas pu être recalculées pour le nouveau type : réessayez avec « Proposer un classement ».`);
      } else {
        setDone((d) => [...d, `${kind}:${label}`]);
        setMessage(appliedText);
      }
    } catch (e) {
      if (e instanceof HttpError && e.status < 500) onRefused?.();
      else await onApplied();
      // Une valeur déjà présente n'est remplacée que sur choix explicite.
      if (e instanceof HttpError && e.status === 409 && e.body.code === 'replace_required') {
        setReplace({ kind, label, action, justification, distinct, current: String(e.body.current ?? '') });
        return;
      }
      setMessage(e instanceof HttpError && typeof e.body.message === 'string' ? e.body.message : 'Action impossible.');
    } finally {
      setBusy(false);
    }
  };

  const ready = (m: Match) => !busy && creating !== null && creating.why.trim().length >= 10 && (m.status !== 'associated' || creating.distinct);

  const row = (kind: Kind, m: Match) => {
    const key = `${kind}:${m.label}`;
    if (done.includes(key)) return null;
    const reusable = (m.status === 'exact' || m.status === 'synonym') && m.match;
    const creatable = m.status === 'new' || (kind !== 'category' && (m.status === 'homonym' || m.status === 'associated'));
    const open = creating?.kind === kind && creating.label === m.label;
    return (
      <li key={key} className="classif-item" data-testid="classement-proposition" data-kind={kind}>
        <span>
          {kind === 'category' && <span className="muted small">Type : </span>}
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
            <button className="btn" type="button" disabled={busy} onClick={() => setCreating({ kind, label: m.label, why: m.justification ?? '', distinct: false })}>
              Créer « {m.label} »…
            </button>
          )}
          <button className="btn-link" type="button" onClick={() => setDone((d) => [...d, key])}>
            Ignorer
          </button>
        </span>
        {open && (
          <div className="classif-create">
            <label className="field">
              <span>Pourquoi cette notion nouvelle ? (à relire, obligatoire)</span>
              <textarea
                rows={2}
                value={creating.why}
                maxLength={300}
                onChange={(e) => setCreating({ ...creating, why: e.target.value })}
                // Affiché aussi dans le formulaire « Modifier » : Entrée valide la création, jamais la fiche entière.
                onKeyDown={(e) => {
                  if (e.key !== 'Enter') return;
                  e.preventDefault();
                  if (ready(m)) void apply(kind, m.label, 'create', creating.why, creating.distinct);
                }}
              />
            </label>
            {m.status === 'associated' && (
              <label className="check">
                <input type="checkbox" checked={creating.distinct} onChange={(e) => setCreating({ ...creating, distinct: e.target.checked })} />
                C’est une notion distincte de {m.candidates.map(nameOf).join(', ')} (pas un synonyme)
              </label>
            )}
            <button className="btn btn-primary" type="button" disabled={!ready(m)} onClick={() => void apply(kind, m.label, 'create', creating.why, creating.distinct)}>
              Créer et appliquer
            </button>
            <button className="btn" type="button" onClick={() => setCreating(null)}>
              Annuler
            </button>
          </div>
        )}
      </li>
    );
  };

  return (
    <section className="fiche-section" aria-labelledby="p-classement" data-testid="classement">
      <h3 id="p-classement">{title}</h3>
      <p className="muted small">
        Catégorie = type de spiritueux ; sous-catégorie = classification dans ce type. Une notion existante n’est réutilisée que si elle correspond exactement ;
        une notion voisine reste distincte ; une création demande votre accord et une justification.
      </p>
      <button className="btn" type="button" disabled={busy} onClick={() => void load()}>
        Proposer un classement
      </button>
      {data && (
        <>
          <p className="muted small">{data.source}</p>
          {(data.types ?? []).length + data.subcategories.length + data.tags.length === 0 ? (
            <p className="muted">Aucune proposition pour cette fiche.</p>
          ) : (
            <ul className="plain-list">
              {(data.types ?? []).map((m) => row('category', m))}
              {data.subcategories.map((m) => row('subcategory', m))}
              {data.tags.map((m) => row('tag', m))}
            </ul>
          )}
        </>
      )}
      {replace && (
        <p className="classif-replace" data-testid="classement-remplacer">
          La fiche a déjà « {replace.current} ».{' '}
          <button
            className="btn"
            type="button"
            disabled={busy}
            onClick={() => void apply(replace.kind, replace.label, replace.action, replace.justification, replace.distinct, true)}
          >
            Remplacer par « {replace.label} »
          </button>{' '}
          <button className="btn-link" type="button" onClick={() => setReplace(null)}>
            Garder « {replace.current} »
          </button>
        </p>
      )}
      {message && <p role="status">{message}</p>}
    </section>
  );
}
