import { useMemo } from 'react';
import { Photo } from './CardView';
import { longestWord } from './names';
import type { NotebookData } from './notebook';
import { STATE_LABEL, useNotebookRun, type NotebookOps } from './notebookOps';
import type { PublicBottle } from './types';

/** Mes favoris, en galerie comme la carte (décision 0057). Une référence sortie de la carte garde son nom. */
export function Favorites({
  ops,
  data,
  bottles,
  onOpen,
  onStale,
  onNotice,
}: {
  ops: NotebookOps;
  data: NotebookData;
  bottles: PublicBottle[];
  onOpen: (id: string, ids: string[]) => void;
  onStale: () => void;
  onNotice: (text: string) => void;
}) {
  const { busy, error, run } = useNotebookRun(ops, onStale, onNotice);
  const byId = useMemo(() => new Map(bottles.map((b) => [b.id, b])), [bottles]);
  const ids = data.favorites.map((f) => f.bottle.id).filter((id): id is string => id !== null && byId.has(id));

  if (data.favorites.length === 0) return <p className="muted">Aucun favori pour l’instant. Le cœur se trouve sur chaque fiche.</p>;
  return (
    <>
      <ul className="card-grid carnet-gallery">
        {data.favorites.map((f) => {
          const live = f.bottle.id ? byId.get(f.bottle.id) : undefined;
          const meta = live && [live.category, live.country].filter(Boolean).join(' · ');
          const name = (
            <span className="bottle-name fit-name" style={longestWord(f.bottle.name)}>
              {f.bottle.name}
            </span>
          );
          return (
            <li key={f.id} className="bottle" data-testid="carnet-favorite">
              {live ? (
                <button type="button" className="bottle-open" onClick={() => onOpen(live.id, ids)}>
                  <Photo bottle={live} size="thumb" />
                  <span className="bottle-body">
                    {meta && <span className="bottle-meta">{meta}</span>}
                    {name}
                  </span>
                </button>
              ) : (
                <div className="bottle-open">
                  <span className="bottle-photo">
                    <span aria-hidden="true">◈</span>
                  </span>
                  <span className="bottle-body">
                    {name}
                    {f.bottle.state !== 'available' && <span className="muted">{STATE_LABEL[f.bottle.state]}</span>}
                  </span>
                </div>
              )}
              <button
                type="button"
                className="round small favorite-remove"
                disabled={busy}
                aria-label={`Retirer ${f.bottle.name} de mes favoris`}
                onClick={() =>
                  void run(async () => {
                    await ops.removeFavorite(f.id);
                    return 'Retiré de tes favoris.';
                  })
                }
              >
                ♥
              </button>
            </li>
          );
        })}
      </ul>
      {error && (
        <p className="carnet-error" role="alert">
          {error}
        </p>
      )}
    </>
  );
}
