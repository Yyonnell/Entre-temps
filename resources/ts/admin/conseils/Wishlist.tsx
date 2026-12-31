import { useCallback, useEffect, useState } from 'react';
import { useOnReturn } from '../router';
import { HttpError, requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { type Analysis, AnalysisDetails } from './AnalysisView';
import { LiveAiNote, useLiveAi } from '../ia/live';
import { OfferOpinion } from './OfferOpinion';
import { PricePanel, type Prices } from './PricePanel';
import { WishForm } from './WishForm';
import { ActionMenu } from '../collection/ActionMenu';
import { CardThumb } from '../ListTools';
import { Icon } from '../../shared/Icon';

interface Idea {
  id: string;
  name: string;
  criteria: { category: string | null; price_chf: number | null };
  analysis: Analysis;
  analysedAt: string;
  note: string | null;
  referenceUrl: string | null;
  status: 'envie' | 'achetee' | 'abandonnee';
  bottle: { id: string; name: string; thumb: string | null } | null;
  prices: Prices;
}

const base = '/gestion/api/conseils/envies';
const STATUS: Record<Idea['status'], string> = { envie: 'Envie', achetee: 'Achetée', abandonnee: 'Abandonnée' };
const when = (iso: string) => new Date(iso).toLocaleDateString('fr-CH');
const fail = (e: unknown) => {
  if (e instanceof HttpError && e.status === 422) {
    const errors = e.body.errors as Record<string, string[]> | undefined;
    return errors ? (Object.values(errors)[0]?.[0] ?? 'Valeur invalide.') : 'Valeur invalide.';
  }
  if (e instanceof HttpError && e.status === 409) return 'Une fiche existe déjà pour cette envie.';
  return 'L’action a échoué. Réessayez.';
};
const ficheUrl = (id: string) => `/gestion/collection?fiche=${id}`;

/**
 * Liste d'envies (lot 4b) : bouteilles envisagées avec l'analyse conservée et datée, refaisable avec le
 * profil du moment. Privée, sans recherche externe ni IA ; rien n'est visible des invités.
 */
export function Wishlist({ version, categories }: { version: number; categories: { slug: string; name: string }[] }) {
  const { state: live, active: ai, refresh } = useLiveAi();
  const [ideas, setIdeas] = useState<Idea[] | null>(null);
  const [adding, setAdding] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const [filter, setFilter] = useState<'envie' | 'toutes'>('envie');
  const [editing, setEditing] = useState<{ id: string; note: string; link: string } | null>(null);
  const [converting, setConverting] = useState<{ id: string; category: string; publishLink: boolean } | null>(null);
  const [created, setCreated] = useState<{ idea: string; bottle: string } | null>(null);

  const load = useCallback(() => {
    requestJson<{ ideas: Idea[] }>('GET', base)
      .then((r) => setIdeas(r.ideas))
      .catch(() => setMessage('Liste indisponible.'));
  }, []);
  useEffect(load, [load, version]);
  useOnReturn(load);

  const [busy, setBusy] = useState(false);
  const act = async (fn: () => Promise<unknown>, done: string) => {
    if (busy) return;
    setBusy(true);
    setMessage(null);
    try {
      await fn();
      setMessage(done);
      load();
    } catch (e) {
      setMessage(fail(e));
    } finally {
      setBusy(false);
    }
  };

  const shown = (ideas ?? []).filter((i) => filter === 'toutes' || i.status === 'envie');

  return (
    <section className="wishlist" aria-labelledby="envies-titre">
      {adding ? (
        <WishForm
          categories={categories}
          onClose={() => setAdding(false)}
          onAdded={(name) => {
            setAdding(false);
            setMessage(`« ${name} » ajoutée à votre liste.`);
            load();
          }}
        />
      ) : (
        <button type="button" className="btn btn-primary" onClick={() => (setMessage(null), setAdding(true))}>
          Ajouter une bouteille
        </button>
      )}
      <div className="wishlist-filter" role="group" aria-label="Afficher">
        <button type="button" className="btn" aria-pressed={filter === 'envie'} onClick={() => setFilter('envie')}>
          Envies en cours
        </button>
        <button type="button" className="btn" aria-pressed={filter === 'toutes'} onClick={() => setFilter('toutes')}>
          Toutes
        </button>
      </div>
      {message && <p role="status">{message}</p>}
      {shown.length > 0 && <LiveAiNote state={live} />}
      {ideas === null ? (
        <p className="muted">Chargement…</p>
      ) : shown.length === 0 ? (
        <p className="muted">Aucune envie pour l’instant : ajoutez une bouteille, ou gardez-en une après une analyse.</p>
      ) : (
        <ul className="card-list">
          {shown.map((i) => (
            <li key={i.id} className="list-card" data-testid="wish">
              <div className="list-card-head">
                {i.bottle?.thumb ? <CardThumb src={i.bottle.thumb} /> : <span className="card-thumb wish-icon"><Icon name="bottle" className="settings-icon" /></span>}
                <p className="grow">
                  <strong>{i.name}</strong>
                  <span className="muted small">
                    {[STATUS[i.status], categories.find((c) => c.slug === i.criteria.category)?.name].filter(Boolean).join(' · ')}
                  </span>
                  <span className="small">{i.criteria.price_chf !== null ? `Prix vu ${chf(i.criteria.price_chf)} (non vérifié)` : 'Prix inconnu'}</span>
                </p>
                <ActionMenu
                  label={`Autres actions : ${i.name}`}
                  actions={[
                    { label: 'Refaire l’analyse', disabled: busy, onClick: () => void act(() => requestJson('POST', `${base}/${i.id}/analyse`), `« ${i.name} » réanalysée avec votre profil actuel.`) },
                    { label: 'Modifier', disabled: busy, onClick: () => setEditing({ id: i.id, note: i.note ?? '', link: i.referenceUrl ?? '' }) },
                    {
                      label: 'Retirer',
                      disabled: busy,
                      onClick: () => {
                        if (window.confirm(`Retirer « ${i.name} » de la liste ? L’analyse conservée sera supprimée.`)) void act(() => requestJson('DELETE', `${base}/${i.id}`), `« ${i.name} » retirée.`);
                      },
                    },
                  ]}
                />
              </div>
              <p>{i.analysis.verdict}</p>
              <details>
                <summary>Voir l’analyse du {when(i.analysedAt)}</summary>
                <AnalysisDetails analysis={i.analysis} />
              </details>
              <details>
                <summary>
                  Prix en Suisse{i.prices.observations.length > 0 ? ` (${i.prices.observations.length} relevé${i.prices.observations.length > 1 ? 's' : ''})` : ''}
                </summary>
                <PricePanel ideaId={i.id} name={i.name} prices={i.prices} onChange={load} />
              </details>
              <OfferOpinion ideaId={i.id} name={i.name} available={ai} onAsked={refresh} />
              {i.note && <p className="muted">Note : {i.note}</p>}
              {i.referenceUrl && (
                <p className="muted">
                  Lien :{' '}
                  <a href={i.referenceUrl} target="_blank" rel="noopener noreferrer nofollow">
                    {i.referenceUrl.replace(/^https?:\/\//, '').slice(0, 60)}
                  </a>
                </p>
              )}
              {i.bottle && (
                <p>
                  Fiche créée : <a href={ficheUrl(i.bottle.id)}>{i.bottle.name}</a>
                  {created?.idea === i.id && ' (non publiée : complétez-la avant de la mettre à la carte)'}
                </p>
              )}
              {editing?.id === i.id && (
                <form
                  className="wishlist-edit"
                  onSubmit={(e) => {
                    e.preventDefault();
                    void act(async () => {
                      await requestJson('PUT', `${base}/${i.id}`, { note: editing.note.trim() || null, reference_url: editing.link.trim() || null });
                      setEditing(null);
                    }, 'Envie mise à jour.');
                  }}
                >
                  <label className="field">
                    <span>Note</span>
                    <input value={editing.note} maxLength={2000} onChange={(e) => setEditing({ ...editing, note: e.target.value })} />
                  </label>
                  <label className="field">
                    <span>Lien de référence</span>
                    <input type="url" inputMode="url" value={editing.link} maxLength={500} onChange={(e) => setEditing({ ...editing, link: e.target.value })} />
                  </label>
                  <button type="submit" className="btn btn-primary" disabled={busy}>
                    Enregistrer
                  </button>
                  <button type="button" className="btn" onClick={() => setEditing(null)}>
                    Annuler
                  </button>
                </form>
              )}
              {converting?.id === i.id && (
                <form
                  className="wishlist-edit"
                  onSubmit={(e) => {
                    e.preventDefault();
                    void act(async () => {
                      const r = await requestJson<{ bottle: { id: string } }>('POST', `${base}/${i.id}/fiche`, { category: converting.category || null, publish_link: converting.publishLink });
                      setConverting(null);
                      setCreated({ idea: i.id, bottle: r.bottle.id });
                      setFilter('toutes'); // l'envie passe à « Achetée » : elle reste visible avec le lien vers sa fiche
                    }, `Fiche « ${i.name} » créée dans votre collection, non publiée.`);
                  }}
                >
                  <p className="muted">
                    Une fiche non publiée est créée avec le nom, la catégorie, les familles et les intensités estimées de l’envie. Le prix vu n’est pas recopié
                    comme prix d’achat. L’envie passe à « Achetée » et garde son lien.
                  </p>
                  <label className="field">
                    <span>Catégorie de la fiche</span>
                    <select value={converting.category} required onChange={(e) => setConverting({ ...converting, category: e.target.value })}>
                      <option value="">Choisir…</option>
                      {categories.map((c) => (
                        <option key={c.slug} value={c.slug}>
                          {c.name}
                        </option>
                      ))}
                    </select>
                  </label>
                  {i.referenceUrl && (
                    <label>
                      <input type="checkbox" checked={converting.publishLink} onChange={(e) => setConverting({ ...converting, publishLink: e.target.checked })} /> Ajouter
                      le lien aux sources de la fiche (visible des invités une fois la fiche publiée)
                    </label>
                  )}
                  <button type="submit" className="btn btn-primary" disabled={busy}>
                    Créer la fiche
                  </button>
                  <button type="button" className="btn" onClick={() => setConverting(null)}>
                    Annuler
                  </button>
                </form>
              )}
              <div className="wishlist-actions">
                <label>
                  <span className="sr-only">Statut de {i.name}</span>
                  <select
                    value={i.status}
                    onChange={(e) => void act(() => requestJson('PUT', `${base}/${i.id}`, { status: e.target.value }), 'Statut mis à jour.')}
                  >
                    {(Object.keys(STATUS) as Idea['status'][]).map((s) => (
                      <option key={s} value={s}>
                        {STATUS[s]}
                      </option>
                    ))}
                  </select>
                </label>
                {!i.bottle && (
                  <button type="button" className="btn btn-primary" onClick={() => setConverting({ id: i.id, category: i.criteria.category ?? '', publishLink: false })}>
                    Ajouter à ma collection
                  </button>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
