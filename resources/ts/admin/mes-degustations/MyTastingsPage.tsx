import { useCallback, useEffect, useMemo, useState, type MouseEvent } from 'react';
import { perceptionText } from '../../shared/AromaScales';
import { api, explain, type HistoryRating, type Meta, type Rating, type Row, type UnfinishedRating } from '../collection/api';
import { RatingPanel } from '../collection/RatingPanel';
import { navigate, useOnReturn } from '../router';
import { CardThumb, Choices, count, Filters, matches, Pick } from '../ListTools';
import { todayInZurich } from '../../shared/today';
import { filterHistory, groupHistory, NO_FILTER, SCORES, type HistoryFilters } from './history';

/**
 * « Mes dégustations » (mandat du 27.12, lot 7b) : mes évaluations personnelles, distinctes des
 * dégustations organisées avec des invités. Une bouteille se choisit pour l'évaluer ; l'historique se cherche à part, par
 * date ou par bouteille (décision 0090). Chaque évaluation enregistrée est une ligne : aucune n'est fusionnée ni retirée.
 */
const date = (iso: string | null) => (iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH', { day: 'numeric', month: 'long', year: 'numeric' }) : 'Sans date');

export function MyTastingsPage() {
  const [meta, setMeta] = useState<Meta | null>(null);
  const [bottles, setBottles] = useState<Row[]>([]);
  const [history, setHistory] = useState<HistoryRating[] | null>(null);
  const [picking, setPicking] = useState(false);
  const [query, setQuery] = useState('');
  const [filters, setFilters] = useState<HistoryFilters>(NO_FILTER);
  const [by, setBy] = useState<'date' | 'bouteille'>('date');
  const [truncated, setTruncated] = useState(false);
  const [rating, setRating] = useState<{ id: string; name: string; rating?: Rating } | null>(null);
  const [unfinished, setUnfinished] = useState<UnfinishedRating[]>([]);
  const [notice, setNotice] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  const loadHistory = useCallback(() => {
    api
      .drafts()
      .then((r) => setUnfinished(r.drafts))
      .catch(() => undefined);
    api
      .history()
      .then((r) => {
        setHistory(r.ratings);
        setTruncated(r.truncated);
      })
      .catch((e: unknown) => setError(explain(e)));
  }, []);

  useEffect(() => {
    Promise.all([api.meta(), api.list('available'), api.list('finished')])
      .then(([m, a, f]) => {
        setMeta(m);
        setBottles([...a.bottles, ...f.bottles]);
      })
      .catch((e: unknown) => setError(explain(e)));
    loadHistory();
  }, [loadHistory]);

  useOnReturn(loadHistory);

  const labels = useMemo(
    () => Object.fromEntries(meta ? [...meta.signals.positive, ...meta.signals.negative].map((s) => [s.key, s.label]) : []),
    [meta],
  );
  const byId = useMemo(() => new Map(bottles.map((b) => [b.id, b])), [bottles]);
  const found = query.trim().length < 2 ? [] : bottles.filter((b) => matches([b.name, b.brand, b.category].filter(Boolean).join(' '), query)).slice(0, 8);
  const set = (patch: Partial<HistoryFilters>) => setFilters((f) => ({ ...f, ...patch }));
  const shown = filterHistory(history ?? [], filters, todayInZurich(), (id) => byId.get(id)?.brand ?? null);
  const categories = [...new Set((history ?? []).map((r) => r.bottle.category))].filter((c): c is string => c !== null).sort((a, b) => a.localeCompare(b, 'fr'));
  const years = [...new Set((history ?? []).map((r) => r.ratedOn?.slice(0, 4)))].filter((y): y is string => y !== undefined);
  /** Reprise ; la modification d'un avis trop ancien pour l'historique affiché se reprend depuis sa fiche. */
  const resume = (d: UnfinishedRating) => {
    const known = history?.find((h) => h.id === d.ratingId);
    if (d.ratingId && !known) return navigate(`/gestion/collection?fiche=${d.bottle.id}`);
    setRating({ ...d.bottle, rating: known });
  };
  const open = (id: string) => (e: MouseEvent) => {
    e.preventDefault();
    navigate(`/gestion/collection?fiche=${id}`);
  };

  return (
    <section className="my-tastings" aria-labelledby="mes-degustations-titre">
      <h1 id="mes-degustations-titre" className="card-title">Mes <span>dégustations</span></h1>
      <p className="muted">Mes évaluations personnelles. Les soirées avec des invités sont dans « Dégustations organisées ».</p>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {notice && (
        <p className="notice" role="status">
          {notice}
        </p>
      )}

      <button type="button" className="btn btn-primary fiche-wide" aria-expanded={picking} onClick={() => setPicking(!picking)}>
        Évaluer une bouteille
      </button>
      {picking && (
        <label className="field">
          <span>Bouteille de la collection</span>
          <input type="search" autoFocus value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Nom, marque ou catégorie" autoComplete="off" />
        </label>
      )}
      {picking && found.length > 0 && (
        <ul className="plain-list my-tastings-found" data-testid="recherche-evaluation">
          {found.map((b) => (
            <li key={b.id}>
              <CardThumb src={b.thumb} />
              <span className="grow">
                <strong>{b.name}</strong> <span className="muted small">{[b.category, b.status === 'finished' ? 'terminée' : null].filter(Boolean).join(' · ')}</span>
              </span>
              <button className="btn btn-primary" type="button" onClick={() => setRating({ id: b.id, name: b.name })}>
                Évaluer
              </button>
            </li>
          ))}
        </ul>
      )}
      {picking && query.trim().length >= 2 && found.length === 0 && <p className="muted">Aucune bouteille ne correspond.</p>}

      {unfinished.length > 0 && (
        <>
          <h2>À terminer</h2>
          <ul className="plain-list my-tastings-found" data-testid="evaluations-inachevees">
            {unfinished.map((d) => (
              <li key={`${d.bottle.id}-${d.ratingId ?? 0}`}>
                <span>
                  <strong>{d.bottle.name}</strong>{' '}
                  <span className="muted small">
                    {d.ratingId ? 'modification' : 'évaluation'} commencée, pas encore enregistrée · {new Date(d.savedAt).toLocaleDateString('fr-CH', { timeZone: 'Europe/Zurich' })}
                  </span>
                </span>
                <button className="btn" type="button" onClick={() => resume(d)}>
                  Reprendre
                </button>
              </li>
            ))}
          </ul>
        </>
      )}

      <h2>Historique</h2>
      {history === null ? (
        <p className="muted">Chargement…</p>
      ) : history.length === 0 ? (
        <p className="muted">Aucune évaluation pour l’instant.</p>
      ) : (
        <>
          <label className="field">
            <span>Rechercher dans l’historique</span>
            <input type="search" value={filters.query} onChange={(e) => set({ query: e.target.value })} placeholder="Nom, marque ou catégorie" autoComplete="off" />
          </label>
          <div className="list-tools">
            <Choices label="Présentation" value={by} options={[{ key: 'date', label: 'Par date' }, { key: 'bouteille', label: 'Par bouteille' }]} onChange={setBy} />
            <Filters active={[filters.category, filters.period, filters.score].filter(Boolean).length} onReset={() => set({ category: '', period: '', score: '' })}>
              <Pick label="Catégorie" all="Toutes" value={filters.category} options={categories.map((c) => [c, c])} onChange={(category) => set({ category })} />
              <Pick label="Période" all="Toutes" value={filters.period} options={[['30', '30 derniers jours'], ['365', '12 derniers mois'], ...years.map((y) => [`a${y}`, y] as const)]} onChange={(period) => set({ period })} />
              <Pick label="Note" all="Toutes" value={filters.score} options={Object.entries(SCORES).map(([k, v]) => [k, v.label])} onChange={(score) => set({ score })} />
            </Filters>
          </div>
          {truncated && <p className="muted small">Seules les plus récentes sont affichées ici ; les autres restent dans la fiche de chaque bouteille.</p>}
          <div data-testid="historique-evaluations" className="card-groups">
            {shown.length === 0 && <p className="muted">Aucune évaluation ne correspond.</p>}
            {groupHistory(shown, by).map((g) => {
              const b = g.items[0]!.bottle;
              const link = (
                <a href={`/gestion/collection?fiche=${b.id}`} onClick={open(b.id)}>
                  {b.name}
                </a>
              );
              return (
                <section key={g.key} aria-label={by === 'date' ? date(g.key || null) : b.name}>
                  {by === 'date' ? (
                    <h3>{date(g.key || null)}</h3>
                  ) : (
                    <h3 className="card-group-bottle">
                      <CardThumb src={byId.get(b.id)?.thumb} />
                      <span>
                        {link} <span className="muted small">{count(g.items.length, 'évaluation')}</span>
                      </span>
                    </h3>
                  )}
                  <ol className="card-list">
                    {g.items.map((r) => (
                      <li key={r.id} className="list-card">
                        <div className="list-card-head">
                          {by === 'date' && <CardThumb src={byId.get(r.bottle.id)?.thumb} />}
                          <p className="grow">
                            {by === 'date' ? (
                              <a href={`/gestion/collection?fiche=${r.bottle.id}`} onClick={open(r.bottle.id)}>
                                {r.bottle.name}
                              </a>
                            ) : (
                              <strong>{date(r.ratedOn)}</strong>
                            )}
                            {by === 'date' && r.bottle.category && <span className="muted small">{r.bottle.category}</span>}
                            {r.valueForMoney10 !== null && <span className="muted small">Qualité-prix {r.valueForMoney10}/10</span>}
                          </p>
                          <strong className="list-card-score">{r.score100 === null ? <span className="muted small">Sans note</span> : `${r.score100}/100`}</strong>
                        </div>
                        {r.likedSignals.length > 0 && <p className="small">+ {r.likedSignals.map((k) => labels[k] ?? k).join(', ')}</p>}
                        {r.dislikedSignals.length > 0 && <p className="small">− {r.dislikedSignals.map((k) => labels[k] ?? k).join(', ')}</p>}
                        {meta && perceptionText(r.perceptions, meta.axes) && <p className="small">Perçu : {perceptionText(r.perceptions, meta.axes)}</p>}
                        {r.comment && <p className="muted">{r.comment}</p>}
                        <div className="rating-card-actions">
                        <button type="button" className="link-button" aria-label={`Modifier l’évaluation de ${r.bottle.name} du ${date(r.ratedOn)}`} onClick={() => setRating({ id: r.bottle.id, name: r.bottle.name, rating: r })}>
                          Modifier
                        </button>
                        <a className="link-button" href={`/gestion/collection?fiche=${r.bottle.id}`} onClick={open(r.bottle.id)} aria-label={`Voir la fiche de ${r.bottle.name}`}>
                          Voir la fiche ›
                        </a>
                        </div>
                      </li>
                    ))}
                  </ol>
                </section>
              );
            })}
          </div>
        </>
      )}

      {rating && meta && (
        <RatingPanel
          key={`${rating.id}-${rating.rating?.id ?? 0}`}
          bottle={{ ...rating, thumb: byId.get(rating.id)?.thumb, detail: byId.get(rating.id)?.category ?? undefined }}
          rating={rating.rating}
          signals={meta.signals}
          axes={meta.axes}
          onClose={() => {
            setRating(null);
            // La dernière saisie part à la fermeture : la liste est relue juste après.
            window.setTimeout(loadHistory, 400);
          }}
          onSaved={() => {
            setNotice(`Évaluation de « ${rating.name} » enregistrée.`);
            setRating(null);
            setQuery('');
            setPicking(false);
            loadHistory();
          }}
        />
      )}
    </section>
  );
}
