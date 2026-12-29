import { useCallback, useEffect, useMemo, useState, type MouseEvent } from 'react';
import { perceptionText } from '../../shared/AromaScales';
import { api, explain, type HistoryRating, type Meta, type Rating, type Row, type UnfinishedRating } from '../collection/api';
import { RatingPanel } from '../collection/RatingPanel';
import { navigate } from '../router';

/**
 * « Mes dégustations » (mandat du 27.12, lot 7b) : mes évaluations personnelles, distinctes des
 * dégustations organisées avec des invités. Recherche d'une bouteille pour l'évaluer, puis historique
 * daté (plusieurs évaluations d'une même bouteille conservées).
 */
const fold = (s: string) => s.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
const date = (iso: string | null) => (iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH') : '—');

export function MyTastingsPage() {
  const [meta, setMeta] = useState<Meta | null>(null);
  const [bottles, setBottles] = useState<Row[]>([]);
  const [history, setHistory] = useState<HistoryRating[] | null>(null);
  const [query, setQuery] = useState('');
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
      .then((r) => setHistory(r.ratings))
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

  const labels = useMemo(
    () => Object.fromEntries(meta ? [...meta.signals.positive, ...meta.signals.negative].map((s) => [s.key, s.label]) : []),
    [meta],
  );
  const found = useMemo(() => {
    const q = fold(query.trim());
    if (q.length < 2) return [];
    return bottles.filter((b) => fold([b.name, b.brand, b.category].filter(Boolean).join(' ')).includes(q)).slice(0, 8);
  }, [bottles, query]);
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
      <h1 id="mes-degustations-titre">Mes dégustations</h1>
      <p className="muted">Mes évaluations personnelles. Les soirées avec des invités sont dans « Dégustations invitées ».</p>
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

      <label className="field">
        <span>Évaluer une bouteille</span>
        <input type="search" value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Nom, marque ou catégorie" autoComplete="off" />
      </label>
      {found.length > 0 && (
        <ul className="plain-list my-tastings-found" data-testid="recherche-evaluation">
          {found.map((b) => (
            <li key={b.id}>
              <span>
                <strong>{b.name}</strong> <span className="muted small">{[b.category, b.status === 'finished' ? 'terminée' : null].filter(Boolean).join(' · ')}</span>
              </span>
              <button className="btn btn-primary" type="button" onClick={() => setRating({ id: b.id, name: b.name })}>
                ★ Évaluer
              </button>
            </li>
          ))}
        </ul>
      )}
      {query.trim().length >= 2 && found.length === 0 && <p className="muted">Aucune bouteille ne correspond.</p>}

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
        <ol className="plain-list my-tastings-history" data-testid="historique-evaluations">
          {history.map((r) => (
            <li key={r.id}>
              <p>
                <strong>{r.score100 ?? '—'}/100</strong> · {date(r.ratedOn)} ·{' '}
                <a href={`/gestion/collection?fiche=${r.bottle.id}`} onClick={open(r.bottle.id)}>
                  {r.bottle.name}
                </a>
                {r.valueForMoney10 !== null && <span className="muted"> · qualité-prix {r.valueForMoney10}/10</span>}
              </p>
              {(r.likedSignals.length > 0 || r.dislikedSignals.length > 0) && (
                <p className="small">
                  {r.likedSignals.length > 0 && <span>+ {r.likedSignals.map((k) => labels[k] ?? k).join(', ')}</span>}
                  {r.likedSignals.length > 0 && r.dislikedSignals.length > 0 && ' · '}
                  {r.dislikedSignals.length > 0 && <span>− {r.dislikedSignals.map((k) => labels[k] ?? k).join(', ')}</span>}
                </p>
              )}
              {meta && perceptionText(r.perceptions, meta.axes) && <p className="small">Perçu : {perceptionText(r.perceptions, meta.axes)}</p>}
              {r.comment && <p className="muted">{r.comment}</p>}
            </li>
          ))}
        </ol>
      )}

      {rating && meta && (
        <RatingPanel
          key={`${rating.id}-${rating.rating?.id ?? 0}`}
          bottle={rating}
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
            loadHistory();
          }}
        />
      )}
    </section>
  );
}
