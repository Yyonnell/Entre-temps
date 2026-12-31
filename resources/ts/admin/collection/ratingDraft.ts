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
  /** Dernière saisie envoyée, puis dernière confirmée par le serveur ; null : aucune. */
  const known = useRef<string | null>(null);
  const saved = useRef<string | null>(null);
  /** Un brouillon peut exister sur le serveur : vrai tant que la lecture n'a pas dit le contraire. */
  const maybe = useRef(true);
  /** Une écriture est partie, même en échec : une lecture demandée avant elle ne prouve plus l'absence de brouillon. */
  const sent = useRef(false);
  const closed = useRef(false);
  const queue = useRef<Promise<unknown>>(Promise.resolve());
  const apply = useRef(restore);
  useEffect(() => {
    latest.current = json;
    apply.current = restore;
  });

  const flush = useCallback(() => {
    if (closed.current) return;
    const now = latest.current;
    // Un panneau vide n'écrit rien : il n'écrase pas un brouillon encore en lecture. Une saisie, elle, n'attend pas.
    if (now === (known.current ?? start.current)) return;
    known.current = now;
    maybe.current = true;
    sent.current = true;
    // Une écriture à la fois, dans l'ordre : une réponse lente ne remet jamais une saisie plus ancienne.
    queue.current = queue.current.then(async () => {
      try {
        // Revenu au point de départ : il n'y a plus rien à reprendre.
        if (now === start.current) await api.forgetDraft(bottleId, ratingId);
        else await api.saveDraft(bottleId, JSON.parse(now) as RatingDraftValues, ratingId);
        saved.current = now;
        setKept(now === start.current ? null : now);
        setFailed(false);
      } catch {
        if (known.current === now) known.current = saved.current;
        setFailed(true);
      }
    });
  }, [bottleId, ratingId]);

  useEffect(() => {
    let alive = true;
    api
      .draft(bottleId, ratingId)
      .then(({ draft }) => {
        // Saisie, écriture ou abandon déjà commencés pendant la lecture : ce sont eux qui comptent.
        if (!alive || closed.current || known.current !== null) return;
        if (!draft) maybe.current = sent.current;
        else if (latest.current === start.current) {
          known.current = saved.current = JSON.stringify(draft.values);
          apply.current(draft.values);
          setResumed(draft.savedAt);
        }
      })
      .catch(() => undefined);
    return () => {
      alive = false;
    };
  }, [bottleId, ratingId]);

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
    /** Avant de fermer : vrai si la saisie est gardée, ou s'il n'y a rien à garder. */
    leave: async () => {
      flush();
      await queue.current;
      return latest.current === (saved.current ?? start.current);
    },
    /** Abandon demandé : vrai une fois le brouillon supprimé, ou s'il n'y en a pas. */
    discard: async () => {
      closed.current = true;
      await queue.current;
      if (!maybe.current) return true;
      try {
        await api.forgetDraft(bottleId, ratingId);
        return true;
      } catch {
        closed.current = false;
        return false;
      }
    },
    restart: () => {
      setResumed(null);
      apply.current(JSON.parse(start.current) as RatingDraftValues);
    },
  };
}
