import { useCallback, useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';

interface Stats {
  references: { active: number; finished: number; published: number; drafts: number; simulations: number };
  byCategory: { name: string; active: number; finished: number }[];
  byCountry: { country: string | null; count: number }[];
  purchases: {
    activeTotalChf: number;
    activePricedBottles: number;
    activeUnpricedBottles: number;
    allTotalChf: number;
    count: number;
    byYear: { year: number; count: number; totalChf: number | null; unpriced: number }[];
    history: { bottle: { id: string; name: string; active: boolean }; acquiredOn: string | null; priceChf: number | null; supplier: string | null }[];
    historyLimit: number;
  };
  ratings: {
    rated: number;
    scored: number;
    mean: number | null;
    buckets: { label: string; count: number }[];
    favorites: number;
    repurchaseYes: number;
    repurchaseMaybe: number;
  };
  toComplete: { labels: Record<string, string>; counts: Record<string, number>; total: number; items: { id: string; name: string; missing: string[] }[] };
  tastes: { category: string | null; liked: number; rated: number; mean_score: number | null }[];
}

const chf = (n: number) => new Intl.NumberFormat('fr-CH', { style: 'currency', currency: 'CHF' }).format(n);
const day = (iso: string) => new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('fr-CH');
const fiche = (id: string) => `/gestion/collection?fiche=${id}`;

/**
 * Plus › Statistiques (lot 4d, décision 0027) : tableau de bord privé, en lecture seule, relu à chaque retour
 * sur la page. La valeur d'achat est la somme des prix saisis, jamais une valeur de marché.
 */
export function StatisticsPage() {
  const [stats, setStats] = useState<Stats | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    requestJson<Stats>('GET', '/gestion/api/statistiques')
      .then((s) => {
        setStats(s);
        setError(null);
      })
      .catch(() => setError('Statistiques indisponibles.'));
  }, []);

  useEffect(() => {
    load();
    const onVisible = () => document.visibilityState === 'visible' && load();
    document.addEventListener('visibilitychange', onVisible);
    return () => document.removeEventListener('visibilitychange', onVisible);
  }, [load]);

  if (!stats) return <section className="plus">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</section>;
  const { references: r, purchases: p, ratings: n, toComplete: t } = stats;

  return (
    <section className="plus stats" aria-labelledby="stats-titre">
      <h1 id="stats-titre">Statistiques</h1>
      <p className="muted">Privé : rien de cette page n’apparaît sur la carte des invités.</p>

      <div className="plus-block">
        <h2>Références</h2>
        <ul className="stats-figures">
          <li>
            <strong>{r.active}</strong> disponible(s), dont {r.published} sur la carte et {r.drafts} non publiée(s)
          </li>
          <li>
            <strong>{r.finished}</strong> terminée(s)
          </li>
          {r.simulations > 0 && (
            <li>
              <strong>{r.simulations}</strong> simulation(s) IA non comptée(s), à traiter dans Paramètres › IA et budget
            </li>
          )}
        </ul>
        <table className="stats-table">
          <caption>Par catégorie</caption>
          <thead>
            <tr>
              <th scope="col">Catégorie</th>
              <th scope="col">Disponibles</th>
              <th scope="col">Terminées</th>
            </tr>
          </thead>
          <tbody>
            {stats.byCategory.map((c) => (
              <tr key={c.name}>
                <th scope="row">{c.name}</th>
                <td>{c.active}</td>
                <td>{c.finished}</td>
              </tr>
            ))}
          </tbody>
        </table>
        <table className="stats-table">
          <caption>Par origine (disponibles)</caption>
          <tbody>
            {stats.byCountry.map((c) => (
              <tr key={c.country ?? ''}>
                <th scope="row">{c.country ?? 'Non renseignée'}</th>
                <td>{c.count}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <div className="plus-block">
        <h2>Achats</h2>
        <p>
          Valeur d’achat des références disponibles : <strong>{chf(p.activeTotalChf)}</strong>, pour {p.activePricedBottles} référence(s) dont le prix
          est renseigné. {p.activeUnpricedBottles > 0 && `${p.activeUnpricedBottles} référence(s) sans prix d’achat ne sont pas comptées.`}
        </p>
        <p className="muted">
          Somme des prix d’achat que vous avez saisis, et non une valeur de marché actuelle. Tous achats confondus, terminées comprises :{' '}
          {chf(p.allTotalChf)} ({p.count} achat(s) enregistré(s)).
        </p>
        {p.byYear.length > 0 && (
          <table className="stats-table">
            <caption>Par année d’achat</caption>
            <thead>
              <tr>
                <th scope="col">Année</th>
                <th scope="col">Achats</th>
                <th scope="col">Total saisi</th>
              </tr>
            </thead>
            <tbody>
              {p.byYear.map((y) => (
                <tr key={y.year}>
                  <th scope="row">{y.year}</th>
                  <td>{y.count}</td>
                  <td>
                    {y.totalChf === null ? '—' : chf(y.totalChf)}
                    {y.unpriced > 0 && ` (${y.unpriced} sans prix)`}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
        <h3>Historique des achats</h3>
        {p.history.length === 0 ? (
          <p className="muted">Aucun achat enregistré. Ajoutez-en depuis la fiche d’une référence.</p>
        ) : (
          <ul className="stats-history">
            {p.history.map((h, i) => (
              <li key={`${h.bottle.id}-${i}`}>
                <span>{h.acquiredOn ? day(h.acquiredOn) : 'Date inconnue'}</span> · <a href={fiche(h.bottle.id)}>{h.bottle.name}</a>
                {!h.bottle.active && ' (terminée)'}
                {h.priceChf !== null && ` · ${chf(h.priceChf)}`}
                {h.supplier && ` · ${h.supplier}`}
              </li>
            ))}
          </ul>
        )}
        {p.history.length >= p.historyLimit && <p className="muted">Les {p.historyLimit} achats les plus récents sont affichés.</p>}
      </div>

      <div className="plus-block">
        <h2>Notes et favoris</h2>
        <ul className="stats-figures">
          <li>
            {n.rated} référence(s) évaluée(s)
            {n.mean !== null && `, moyenne de la dernière note : ${n.mean}/100 (${n.scored} notée(s))`}
          </li>
          <li>
            {n.favorites} favori(s) · rachat souhaité : {n.repurchaseYes} oui, {n.repurchaseMaybe} peut-être
          </li>
        </ul>
        {n.scored > 0 && (
          <table className="stats-table">
            <caption>Répartition de la dernière note</caption>
            <tbody>
              {n.buckets.map((b) => (
                <tr key={b.label}>
                  <th scope="row">{b.label}</th>
                  <td>{b.count}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
        {stats.tastes.length > 0 && (
          <table className="stats-table">
            <caption>Tendances par type (références appréciées ou moins appréciées)</caption>
            <thead>
              <tr>
                <th scope="col">Catégorie</th>
                <th scope="col">Appréciées</th>
                <th scope="col">Avis tranchés</th>
                <th scope="col">Note moyenne</th>
              </tr>
            </thead>
            <tbody>
              {stats.tastes.map((c) => (
                <tr key={c.category ?? ''}>
                  <th scope="row">{c.category ?? 'Sans catégorie'}</th>
                  <td>{c.liked}</td>
                  <td>{c.rated}</td>
                  <td>{c.mean_score === null ? '—' : `${c.mean_score}/100`}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>

      <div className="plus-block">
        <h2>Fiches à compléter</h2>
        {t.total === 0 ? (
          <p className="muted">Toutes les références disponibles sont complètes.</p>
        ) : (
          <>
            <p>
              {t.total} référence(s) disponible(s) à compléter :{' '}
              {Object.entries(t.counts)
                .filter(([, c]) => c > 0)
                .map(([k, c]) => `${t.labels[k].toLowerCase()} (${c})`)
                .join(', ')}
              .
            </p>
            <ul className="stats-todo">
              {t.items.map((b) => (
                <li key={b.id} data-testid="stats-todo">
                  <a href={fiche(b.id)}>{b.name}</a> : {b.missing.map((k) => t.labels[k]).join(', ')}
                </li>
              ))}
            </ul>
            {t.items.length < t.total && <p className="muted">Les {t.items.length} premières sont listées.</p>}
          </>
        )}
      </div>
    </section>
  );
}
