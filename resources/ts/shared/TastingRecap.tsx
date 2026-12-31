import { differences, groupAromas, plural, ranking, tally, type RecapRow } from './tasting';

/** Bilan du groupe : classement, coups de cœur et arômes perçus, sur les seules données renseignées. Une bouteille sans note garde ses arômes et ses réponses. */
export function TastingRecap({ rows, axes, apart = false }: {
  rows: RecapRow[];
  axes: { key: string; label: string }[];
  /** Côté invité : le classement ne montre que les bouteilles notées, les avis sans note sont dits à part. */
  apart?: boolean;
}) {
  const ranked = ranking(rows);
  const without = rows.filter((r) => r.results.average === null).map((r) => ({ ...r, rank: null }));
  const unrated = without.filter((r) => r.results.unrated > 0);
  const line = (r: (typeof ranked)[number] | (typeof without)[number]) => {
    const { average } = r.results;
    const group = groupAromas(r, axes);
    const gaps = differences(r, axes);
    return (
      <li key={r.position}>
        <span className="recap-rank">{r.rank ?? '–'}</span>
        <div>
          <p>
            <strong>{r.name}</strong>
            <span className={average === null ? 'recap-score muted' : 'recap-score'}>
              {average === null ? 'Sans note' : `${average.toLocaleString('fr-CH', { minimumFractionDigits: 1 })} / 5`}
            </span>
          </p>
          {average !== null && (
            <span className="recap-bar" aria-hidden="true">
              <span style={{ width: `${(average / 5) * 100}%` }} />
            </span>
          )}
          <p className="muted small">{tally(r.results) || 'Aucun avis'}</p>
          {group && <p className="small">Perçu par le groupe : {group}</p>}
          {gaps.length > 0 && <p className="small recap-gap">{gaps.join(' · ')}</p>}
        </div>
      </li>
    );
  };
  if (apart)
    return (
      <div className="tasting-recap" data-testid="bilan-groupe">
        {ranked.length > 0 ? <ol>{ranked.map(line)}</ol> : <p className="muted">Pas encore de notes chiffrées.</p>}
        {unrated.length > 0 && (
          <details>
            <summary>Avis sans note ({plural(unrated.length, 'bouteille')})</summary>
            <ol>{unrated.map(line)}</ol>
          </details>
        )}
      </div>
    );
  return (
    <div className="tasting-recap" data-testid="bilan-groupe">
      {ranked.length === 0 && <p className="muted">Aucune bouteille notée.</p>}
      <ol>{[...ranked, ...without].map(line)}</ol>
    </div>
  );
}
