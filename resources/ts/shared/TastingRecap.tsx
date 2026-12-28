import { differences, groupAromas, plural, ranking, type RecapRow } from './tasting';

/** Bilan du groupe : classement, coups de cœur et arômes perçus, sur les seules données renseignées. */
export function TastingRecap({ rows, axes }: { rows: RecapRow[]; axes: { key: string; label: string }[] }) {
  const ranked = ranking(rows);
  const without = rows.filter((r) => r.results.average === null);
  if (ranked.length === 0) return <p className="muted">Aucune bouteille notée.</p>;
  return (
    <div className="tasting-recap" data-testid="bilan-groupe">
      <ol>
        {ranked.map((r) => {
          const group = groupAromas(r, axes);
          const gaps = differences(r, axes);
          return (
            <li key={r.position}>
              <span className="recap-rank">{r.rank}</span>
              <div>
                <p>
                  <strong>{r.name}</strong>
                  <span className="recap-score">{r.results.average!.toLocaleString('fr-CH', { minimumFractionDigits: 1 })} / 5</span>
                </p>
                <span className="recap-bar" aria-hidden="true">
                  <span style={{ width: `${(r.results.average! / 5) * 100}%` }} />
                </span>
                <p className="muted small">
                  {[
                    `${r.results.count} avis`,
                    r.results.favourites > 0 && plural(r.results.favourites, 'coup').replace(/coups?/, (w) => `${w} de cœur`),
                    r.results.skipped > 0 && `${r.results.skipped} pas goûté`,
                    r.results.missing > 0 && `${r.results.missing} sans avis`,
                  ]
                    .filter(Boolean)
                    .join(' · ')}
                </p>
                {group && <p className="small">Perçu par le groupe : {group}</p>}
                {gaps.length > 0 && <p className="small recap-gap">{gaps.join(' · ')}</p>}
              </div>
            </li>
          );
        })}
      </ol>
      {without.length > 0 && <p className="muted small">Sans note : {without.map((r) => r.name).join(', ')}</p>}
    </div>
  );
}
