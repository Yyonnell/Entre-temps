import { useCallback, useEffect, useRef, useState } from 'react';
import { api, type RatingDraftValues } from './api';

/** Délai après la dernière touche : une écriture par pause, pas par caractère. */
const PAUSE = 700;

/**
 * Saisie d'une évaluation gardée au fil de l'eau (décision 0073), sur le serveur et pour son seul auteur : retrouvée
 * après une fermeture, une coupure ou sur un autre appareil. Rien n'est publié ni compté avant « Enregistrer ».
 */
export function useRatingDraft(bottleId: string, ratingId: number | undefined, values: RatingDraftValues, restore: (v: RatingDraftValues) => void) {
  const [resumed, setResumed] = useState<string | null>(null);
  /** Dernière saisie confirmée par le serveur, et échec de la dernière écriture. */
  const [kept, setKept] = useState<string | null>(null);
  const [failed, setFailed] = useState(false);
  const json = JSON.stringify(values);
  const start = useRef(json);
  const latest = useRef(json);
  /** Dernière saisie connue du serveur ; null : aucune. */
  const known = useRef<string | null>(null);
  // Tant que le brouillon existant n'est pas lu, rien n'est écrit : il ne peut pas être écrasé par un panneau vide.
  const loaded = useRef(false);
  const closed = useRef(false);
  const queue = useRef<Promise<unknown>>(Promise.resolve());
  const apply = useRef(restore);
  useEffect(() => {
    latest.current = json;
    apply.current = restore;
  });

  const flush = useCallback(() => {
    if (!loaded.current || closed.current) return;
    const now = latest.current;
    if (now === (known.current ?? start.current)) return;
    const before = known.current;
    known.current = now;
    // Une écriture à la fois, dans l'ordre : une réponse lente ne remet jamais une saisie plus ancienne.
    queue.current = queue.current.then(async () => {
      try {
        // Revenu au point de départ : il n'y a plus rien à reprendre.
        if (now === start.current) await api.forgetDraft(bottleId, ratingId);
        else await api.saveDraft(bottleId, JSON.parse(now) as RatingDraftValues, ratingId);
        setKept(now === start.current ? null : now);
        setFailed(false);
      } catch {
        if (known.current === now) known.current = before;
        setFailed(true);
      }
    });
  }, [bottleId, ratingId]);

  useEffect(() => {
    let alive = true;
    api
      .draft(bottleId, ratingId)
      .then(({ draft }) => {
        if (!alive) return;
        // Saisie déjà commencée pendant la lecture : c'est elle qui compte.
        if (draft && latest.current === start.current) {
          known.current = JSON.stringify(draft.values);
          apply.current(draft.values);
          setResumed(draft.savedAt);
        }
      })
      .catch(() => undefined)
      .finally(() => {
        loaded.current = true;
        if (alive && latest.current !== start.current) flush();
      });
    return () => {
      alive = false;
    };
  }, [bottleId, ratingId, flush]);

  useEffect(() => {
    const timer = window.setTimeout(flush, PAUSE);
    return () => window.clearTimeout(timer);
  }, [json, flush]);

  // Panneau fermé ou application quittée : la dernière saisie part tout de suite.
  useEffect(() => {
    const hidden = () => document.visibilityState === 'hidden' && flush();
    document.addEventListener('visibilitychange', hidden);
    return () => {
      document.removeEventListener('visibilitychange', hidden);
      flush();
    };
  }, [flush]);

  return {
    resumed,
    /** Vrai seulement si ce qui est à l'écran est bien gardé. */
    kept: kept === json,
    failed,
    /** Avant d'enregistrer : plus aucune écriture de brouillon, et les précédentes sont terminées. */
    settle: async () => {
      closed.current = true;
      await queue.current;
    },
    /** L'enregistrement a échoué : la saisie est de nouveau gardée. */
    reopen: () => {
      closed.current = false;
      flush();
    },
    /** Abandon demandé. */
    discard: () => {
      closed.current = true;
      if (known.current !== null) void queue.current.then(() => api.forgetDraft(bottleId, ratingId)).catch(() => undefined);
    },
    restart: () => {
      setResumed(null);
      apply.current(JSON.parse(start.current) as RatingDraftValues);
    },
  };
}
