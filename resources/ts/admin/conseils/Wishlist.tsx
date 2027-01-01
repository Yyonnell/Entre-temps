import { useCallback, useEffect, useState } from 'react';
import { HttpError, httpMessage, requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { ActionMenu } from '../collection/ActionMenu';
import { Choices, count, matches } from '../ListTools';
import { navigate, useOnReturn } from '../router';
import { BottlePicture } from './IdeaCard';
import { type Idea, WISHES, base, verdict } from './wish';
import { WishDetail } from './WishDetail';

type Filter = Idea['status'] | 'toutes';
const FILTERS: { key: Filter; label: string }[] = [
  { key: 'envie', label: 'En cours' },
  { key: 'achetee', label: 'Achetées' },
  { key: 'abandonnee', label: 'Abandonnées' },
  { key: 'toutes', label: 'Toutes' },
];
const NOUN: Record<Filter, [string, string]> = {
  envie: ['envie en cours', 'envies en cours'],
  achetee: ['bouteille achetée', 'bouteilles achetées'],
  abandonnee: ['envie abandonnée', 'envies abandonnées'],
  toutes: ['envie', 'envies'],
};

/** Liste d'envies privée : cartes compactes, puis un seul détail (décision 0098). Rien n'est visible des invités. */
export function Wishlist({ categories, view, message, setMessage }: { categories: { slug: string; name: string }[]; view: string | null; message: string | null; setMessage: (m: string | null) => void }) {
  const [ideas, setIdeas] = useState<Idea[] | null>(null);
  const [filter, setFilter] = useState<Filter>('envie');
  const [type, setType] = useState('');
  const [query, setQuery] = useState('');
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => {
    requestJson<{ ideas: Idea[] }>('GET', base)
      .then((r) => setIdeas(r.ideas))
      .catch(() => setMessage('Liste indisponible.'));
  }, [setMessage]);
  useEffect(load, [load]);
  useOnReturn(load);

  const act = async (fn: () => Promise<unknown>, done: string): Promise<boolean> => {
    if (busy) return false;
    setBusy(true);
    setMessage(null);
    try {
      await fn();
      setMessage(done);
      load();
      return true;
    } catch (e) {
      const errors = e instanceof HttpError ? (e.body.errors as Record<string, string[]> | undefined) : undefined;
      setMessage(errors ? (Object.values(errors)[0]?.[0] ?? 'Valeur invalide.') : httpMessage(e, 'L’action a échoué. Réessayez.'));
      return false;
    } finally {
      setBusy(false);
    }
  };
  const remove = (i: Idea) => {
    if (!window.confirm(`Retirer « ${i.name} » de la liste ? Son analyse et sa photo seront supprimées.`)) return;
    void act(() => requestJson('DELETE', `${base}/${i.id}`), `« ${i.name} » retirée.`).then((ok) => ok && view && navigate(WISHES));
  };
  const again = (i: Idea) => void act(() => requestJson('POST', `${base}/${i.id}/analyse`), `« ${i.name} » réanalysée avec vos goûts du moment.`);
  const typeOf = (i: Idea) => categories.find((c) => c.slug === i.criteria.category)?.name ?? null;

  const said = message && <p role="status">{message}</p>;
  if (ideas === null) return said || <p className="muted">Chargement…</p>;
  if (view) {
    const idea = ideas.find((i) => i.id === view);
    return (
      <div className="wishlist">
        {said}
        {idea ? <WishDetail key={idea.id} idea={idea} type={typeOf(idea)} categories={categories} busy={busy} act={act} onRemove={() => remove(idea)} onAgain={() => again(idea)} reload={load} /> : <p>Cette envie n’est plus dans votre liste.</p>}
      </div>
    );
  }

  const types = categories.filter((c) => ideas.some((i) => i.criteria.category === c.slug));
  const shown = ideas.filter((i) => (filter === 'toutes' || i.status === filter) && (type === '' || i.criteria.category === type) && matches(i.name, query));
  return (
    <div className="wishlist">
      <button type="button" className="btn btn-primary fiche-wide" onClick={() => (setMessage(null), navigate(`${WISHES}/ajouter`))}>
        + Ajouter une envie
      </button>
      {said}
      {ideas.length > 0 && (
        <>
          <label className="field">
            <span className="sr-only">Rechercher une bouteille</span>
            <input type="search" placeholder="Rechercher une bouteille" value={query} onChange={(e) => setQuery(e.target.value)} />
          </label>
          <label className="field">
          <span className="sr-only">Type</span>
          <select value={type} onChange={(e) => setType(e.target.value)}>
            <option value="">Tous les types</option>
            {types.map((c) => (
              <option key={c.slug} value={c.slug}>
                {c.name}
              </option>
            ))}
          </select>
          </label>
          <div className="wish-tabs">
            <Choices label="Afficher" value={filter} options={FILTERS} onChange={setFilter} />
          </div>
          <p className="muted small">{count(shown.length, ...NOUN[filter])}</p>
        </>
      )}
      {shown.length === 0 ? (
        <p className="muted">{ideas.length === 0 ? 'Aucune envie pour l’instant : ajoutez une bouteille, ou gardez-en une après une analyse.' : 'Aucune envie ici.'}</p>
      ) : (
        <ul className="card-list">
          {shown.map((i) => (
            <li key={i.id} className="list-card wish-card" data-testid="wish">
              <BottlePicture own={i.photo ?? i.bottle?.thumb ?? i.analysis.own_thumb} />
              <div className="wish-text">
                <strong className="wish-name">{i.name}</strong>
                <span className="muted small">{[typeOf(i) ?? 'Type non précisé', i.status !== 'envie' && (i.status === 'achetee' ? 'Achetée' : 'Abandonnée')].filter(Boolean).join(' · ')}</span>
                <span className="wish-verdict">{verdict(i.analysis)}</span>
                <span>{i.criteria.price_chf !== null ? `${chf(i.criteria.price_chf)} · prix vu` : 'Prix inconnu'}</span>
                <span className="wish-foot">
                  <span className="muted small">{i.enrichedAt ? 'Enrichie avec Charles' : 'Ajout simple'}</span>
                  <a href={`${WISHES}/${i.id}`} aria-label={`Ouvrir ${i.name}`} onClick={(e) => (e.preventDefault(), setMessage(null), navigate(`${WISHES}/${i.id}`))}>
                    Ouvrir ›
                  </a>
                </span>
              </div>
              <ActionMenu
                label={`Autres actions : ${i.name}`}
                actions={[
                  { label: 'Refaire l’analyse', disabled: busy, onClick: () => again(i) },
                  ...(i.status !== 'envie' ? [{ label: 'Remettre en cours', disabled: busy, onClick: () => void act(() => requestJson('PUT', `${base}/${i.id}`, { status: 'envie' }), 'Statut mis à jour.') }] : [{ label: 'Marquer abandonnée', disabled: busy, onClick: () => void act(() => requestJson('PUT', `${base}/${i.id}`, { status: 'abandonnee' }), 'Statut mis à jour.') }]),
                  { label: 'Retirer', disabled: busy, onClick: () => remove(i) },
                ]}
              />
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
