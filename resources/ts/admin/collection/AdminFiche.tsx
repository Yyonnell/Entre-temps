import { useEffect, useState } from 'react';
import { Fiche } from '../../guest/Fiche';
import { api, explain, type AdminBottle, type Meta, type Rating } from './api';
import { affinity, similar } from '../../guest/affinity';
import { AffinitySection, SimilarSection } from '../../guest/FicheLinks';
import type { PublicBottle } from '../../guest/types';
import { GuestOpinions } from './GuestOpinions';
import { HostRatings, PrivatePanel } from './PrivatePanel';
import { targetsFor, type HostTastes } from './tastes';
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
  /** Ouvre la comparaison à partir de cette bouteille. */
  onCompare: (card: PublicBottle) => void;
  /** Toutes les références de la collection, pour les bouteilles similaires. */
  pool: PublicBottle[];
  tastes: HostTastes | null;
}

const snapshot = (b: AdminBottle) => ({ id: b.id, name: b.card.name, repurchaseIntent: b.private.repurchaseIntent, thumb: b.card.photo.thumb, detail: [b.card.category, b.card.country].filter(Boolean).join(' · ') });

/** La fiche de l'invité, enrichie en bas des données privées de Lionel. */
export function AdminFiche({ id, ids, meta, focus, onNavigate, onEdit, onArchived, onChanged, onClose, compare, onCompare, pool, tastes }: Props) {
  const [loaded, setLoaded] = useState<AdminBottle | null>(null);
  const [error, setError] = useState<string | null>(null);
  // Évaluation rapide (lot 7b) : panneau dédié ; « focus: rating » l'ouvre dès l'arrivée.
  // L'évaluation reste attachée à la bouteille d'origine, même si la fiche change derrière (revue ChatGPT de la PR 62).
  const [rating, setRating] = useState<{ edit: Rating | null; bottle?: ReturnType<typeof snapshot> } | null>(
    focus === 'rating' ? { edit: null } : null,
  );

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
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState<string | null>(null);

  // Actions de la fiche : une erreur s'affiche sous les boutons, la fiche reste ouverte.
  const act = async (fn: () => Promise<{ bottle: AdminBottle } | AdminBottle>) => {
    setActionError(null);
    setBusy(true);
    try {
      const r = await fn();
      setLoaded('bottle' in r ? r.bottle : r);
      onChanged();
    } catch (e) {
      setActionError(explain(e));
    } finally {
      setBusy(false);
    }
  };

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
  const targets = tastes && targetsFor(tastes, bottle.card.categoryKey);

  return (
    <>
    <Fiche
      bottle={bottle.card}
      ids={ids}
      axes={meta.axes}
      families={meta.families}
      onNavigate={onNavigate}
      onClose={onClose}
      compare={compare ?? { label: 'Comparer', onClick: () => onCompare(bottle.card) }}
      suspended={!!rating}
      titleAction={
        <button
          className={`fiche-favorite${bottle.private.favorite ? ' on' : ''}`}
          type="button"
          aria-pressed={bottle.private.favorite}
          aria-label={bottle.private.favorite ? 'Retirer de mes favoris' : 'Ajouter à mes favoris'}
          title={bottle.private.favorite ? 'Favori' : 'Ajouter aux favoris'}
          disabled={busy}
          onClick={() => void act(() => api.ownerNote(bottle.id, { favorite: !bottle.private.favorite }))}
        >
          {bottle.private.favorite ? '♥' : '♡'}
        </button>
      }
      identityActions={
        <div className="fiche-actions" data-testid="fiche-actions">
          <p className="fiche-states" data-testid="fiche-etat">
            <span className={bottle.status === 'available' ? 'state on' : 'state'}>{bottle.status === 'available' ? 'Disponible' : 'Terminée'}</span>
            <span className={bottle.onCard ? 'state on' : 'state'}>{bottle.onCard ? 'Visible sur la carte' : 'Absente de la carte'}</span>
          </p>
          <div className="fiche-actions-row">
            <button className="btn btn-primary" type="button" onClick={() => setRating({ edit: null, bottle: snapshot(bottle) })}>
              ★ Évaluer
            </button>
            <button className="btn" type="button" onClick={() => onEdit(bottle.id)}>
              Modifier
            </button>
            {bottle.status === 'available' ? (
              <button className="btn" type="button" title="Marquer terminée" onClick={() => onArchived({ id: bottle.id, name: bottle.card.name })}>
                Terminé
              </button>
            ) : (
              <button className="btn" type="button" title="Remettre disponible" disabled={busy} onClick={() => void act(async () => (await api.restore(bottle.id), api.get(bottle.id)))}>
                Disponible
              </button>
            )}
          </div>
          {actionError && (
            <p className="error" role="alert">
              {actionError}
            </p>
          )}
        </div>
      }
      afterProfile={
        <>
          {targets && <AffinitySection affinity={affinity(bottle.card, targets.axes, meta.axes)} voice="vous" basis={`${targets.basis} Calcul de l’application, sans IA.`} />}
          <SimilarSection list={similar(bottle.card, pool, meta.families)} onOpen={onNavigate} />
        </>
      }
      opinions={
        <>
          <HostRatings
            bottle={bottle}
            onNew={() => setRating({ edit: null, bottle: snapshot(bottle) })}
            onRate={(r) => setRating({ edit: r, bottle: snapshot(bottle) })}
            axes={meta.axes}
            signalLabels={Object.fromEntries([...meta.signals.positive, ...meta.signals.negative].map((s) => [s.key, s.label]))}
            onUpdate={(b) => {
              setLoaded(b);
              onChanged();
            }}
          />
          <GuestOpinions id={bottle.id} families={meta.families} />
        </>
      }
      extra={
        <PrivatePanel
          bottle={bottle}
          onEdit={() => onEdit(bottle.id)}
          onUpdate={(b) => {
            setLoaded(b);
            onChanged();
          }}
          onDeleted={() => {
            onChanged();
            onClose();
          }}
        />
      }
    />
    {rating && (
      <RatingPanel
        bottle={rating.bottle ?? snapshot(bottle)}
        signals={meta.signals}
        axes={meta.axes}
        rating={rating.edit}
        onClose={() => setRating(null)}
        onSaved={(b) => {
          if (b.id === id) setLoaded(b);
          setRating(null);
          onChanged();
        }}
      />
    )}
    </>
  );
}
