import { useState } from 'react';
import { CardView } from '../../guest/CardView';
import { Fiche } from '../../guest/Fiche';
import type { Catalog } from '../../guest/types';

/** Aperçu : la réponse exacte de la carte (même liste blanche), affichée avec les composants de la carte. */
export function CardPreview({ catalog, onClose }: { catalog: Catalog; onClose: () => void }) {
  const [open, setOpen] = useState<{ id: string; ids: string[] } | null>(null);
  const bottle = open ? catalog.bottles.find((b) => b.id === open.id) : undefined;
  return (
    <div className="preview" role="dialog" aria-modal="true" aria-label="Aperçu de la carte">
      <div className="preview-bar">
        <strong>Aperçu invité</strong>
        <button className="btn" type="button" onClick={onClose}>
          Fermer l’aperçu
        </button>
      </div>
      <div className="card-wrap">
        <CardView catalog={catalog} recentVersion={0} onOpen={(id, ids) => setOpen({ id, ids })} />
      </div>
      {bottle && open && (
        <Fiche
          bottle={bottle}
          ids={open.ids}
          axes={catalog.axes}
          families={catalog.families}
          onNavigate={(id) => setOpen({ ...open, id })}
          onClose={() => setOpen(null)}
        />
      )}
    </div>
  );
}
