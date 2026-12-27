import { useEffect, useState } from 'react';
import { Fiche } from '../../guest/Fiche';
import { api, explain, type AdminBottle, type Meta, type Rating } from './api';
import { PrivatePanel } from './PrivatePanel';
import { RatingPanel } from './RatingPanel';

interface Props {
  id: string;
  ids: string[];
  meta: Meta;
  focus?: 'rating';
  onNavigate: (id: string) => void;
  onEdit: (id: string) => void;
  onArchived: (row: { id: string; name: string }) => void;
  onChanged: () => void;
  onClose: () => void;
  /** Fiche ouverte depuis la comparaison : bouton de retour. */
  compare?: { label: string; onClick: () => void };
}

/** La fiche de l'invité, enrichie en bas des données privées de Lionel. */
export function AdminFiche({ id, ids, meta, focus, onNavigate, onEdit, onArchived, onChanged, onClose, compare }: Props) {
  const [loaded, setLoaded] = useState<AdminBottle | null>(null);
  const [error, setError] = useState<string | null>(null);
  // Évaluation rapide (lot 7b) : panneau dédié ; « focus: rating » l'ouvre dès l'arrivée.
  const [rating, setRating] = useState<{ edit: Rating | null } | null>(focus === 'rating' ? { edit: null } : null);

  useEffect(() => {
    let cancelled = false;
    api
      .get(id)
      .then((d) => !cancelled && setLoaded(d.bottle))
      .catch((e: unknown) => !cancelled && setError(explain(e)));
    return () => {
      cancelled = true;
    };
  }, [id]);

  const bottle = loaded?.id === id ? loaded : null;

  if (error) {
    return (
      <div className="fiche-backdrop" role="dialog" aria-modal="true" aria-label="Erreur">
        <div className="fiche">
          <p className="error">{error}</p>
          <button className="btn" type="button" onClick={onClose}>
            Fermer
          </button>
        </div>
      </div>
    );
  }
  if (!bottle) return null;

  return (
    <>
    <Fiche
      bottle={bottle.card}
      ids={ids}
      axes={meta.axes}
      families={meta.families}
      onNavigate={onNavigate}
      onClose={onClose}
      compare={compare}
      titleAction={
        <button className="btn btn-primary fiche-rate" type="button" onClick={() => setRating({ edit: null })}>
          ★ Évaluer
        </button>
      }
      extra={
        <PrivatePanel
          bottle={bottle}
          onRate={(r) => setRating({ edit: r ?? null })}
          signalLabels={Object.fromEntries([...meta.signals.positive, ...meta.signals.negative].map((s) => [s.key, s.label]))}
          onUpdate={(b) => {
            setLoaded(b);
            onChanged();
          }}
          onEdit={() => onEdit(bottle.id)}
          onArchive={() => onArchived({ id: bottle.id, name: bottle.card.name })}
          onDeleted={() => {
            onChanged();
            onClose();
          }}
        />
      }
    />
    {rating && (
      <RatingPanel
        bottle={{ id: bottle.id, name: bottle.card.name, repurchaseIntent: bottle.private.repurchaseIntent }}
        signals={meta.signals}
        rating={rating.edit}
        onClose={() => setRating(null)}
        onSaved={(b) => {
          setLoaded(b);
          setRating(null);
          onChanged();
        }}
      />
    )}
    </>
  );
}
