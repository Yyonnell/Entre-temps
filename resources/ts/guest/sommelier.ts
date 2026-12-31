import { useCallback, useRef, useState } from 'react';
import { CHARLES } from '../shared/charles';
import { HttpError, requestJson } from '../shared/http';
import type { Level } from './advisor';

export interface SommelierAnswer {
  /** Le moteur réel a répondu ; faux : seul le calcul de l'appareil s'affiche, et l'écran le dit. */
  live: boolean;
  source: string;
  recommendations: { id: string; reasons: string[] }[];
  /** Motif du repli, envoyé à un hôte seulement. */
  engine_note: string | null;
}

/** Ce qui part sur le geste « Demander conseil à Charles » (décision 0081) : jamais un nom, une adresse, un avis ni une date. */
export interface SommelierWish {
  text: string;
  category: string | null;
  axes: Partial<Record<string, Level>>;
  /** Se servir du profil : le serveur relit lui-même les goûts du carnet ouvert, s'il est partagé. */
  profile?: boolean;
  /** Axes du profil que la personne a réglés ou écartés pour cette recherche. */
  skip?: string[];
  /** S'écarter volontairement de ces goûts. */
  explore?: boolean;
}

type Done = { key: string; answer?: SommelierAnswer; error?: string };

/**
 * « Demander au sommelier IA » (décisions 0051, 0070 et 0075). `key` résume tout ce dont dépend l'affichage (critères,
 * profil, invité, droits) : dès qu'il change, la réponse disparaît, et une réponse tardive ne s'affiche pas. Critères
 * inchangés : aucune nouvelle demande.
 */
export function useSommelier(key: string) {
  const [done, setDone] = useState<Done | null>(null);
  const [busy, setBusy] = useState(false);
  const running = useRef(false);
  const ask = useCallback(
    async (wish: SommelierWish, notebookRef: string | null = null) => {
      if (running.current) return;
      running.current = true;
      setBusy(true);
      let next: Done;
      try {
        next = { key, answer: await requestJson<SommelierAnswer>('POST', '/api/card/conseil/sommelier', { ...wish, text: wish.text.trim().slice(0, 1000) }, notebookRef === null ? {} : { 'X-Carnet-Ref': notebookRef }) };
      } catch (e) {
        next = { key, error: e instanceof HttpError && e.status < 500 && typeof e.body.message === 'string' ? e.body.message : `Je n’arrive pas à joindre ${CHARLES} pour l’instant.` };
      }
      running.current = false;
      setBusy(false);
      setDone(next);
    },
    [key],
  );
  const current = done?.key === key ? done : null;
  return { ask, busy, answer: current?.answer ?? null, error: current?.error ?? null };
}
