import { useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';

export interface LiveState {
  active: boolean;
  status: 'disponible' | 'coupee' | 'simule' | 'verrouille' | 'recette' | 'budget' | 'jour';
  message: string;
  remaining_chf: number;
  /** Recherche de pages sur une bouteille ouverte (décision 0079). */
  web?: boolean;
  /** Pourquoi la recherche sur Internet ne sert pas. */
  web_message?: string | null;
}

/**
 * État du moteur réel (décisions 0065 et 0070) : les boutons d'IA n'existent que s'il peut répondre ; sinon, les écrans
 * gardent leurs propositions locales et disent pourquoi. Relu après chaque demande et au retour sur la page : la recette
 * se referme seule. `null` tant que l'état n'est pas connu.
 */
export function useLiveAi(): { state: LiveState | null; active: boolean; refresh: () => void } {
  const [state, setState] = useState<LiveState | null>(null);
  const [turn, setTurn] = useState(0);
  useEffect(() => {
    let alive = true;
    requestJson<LiveState>('GET', '/gestion/api/ia-directe')
      .then((r) => alive && setState(r))
      .catch(() => undefined);
    return () => {
      alive = false;
    };
  }, [turn]);
  useEffect(() => {
    const back = () => document.visibilityState === 'visible' && setTurn((t) => t + 1);
    document.addEventListener('visibilitychange', back);
    return () => document.removeEventListener('visibilitychange', back);
  }, []);
  return { state, active: state?.active ?? false, refresh: () => setTurn((t) => t + 1) };
}

/** Motif discret quand l'IA ne peut pas servir, avec le chemin vers le bon réglage. */
export function LiveAiNote({ state }: { state: LiveState | null }) {
  if (!state || state.active) return null;
  return (
    <p className="muted small ia-note" data-testid="ia-etat-note">
      Sans IA pour l’instant : {state.message} <a href="/gestion/ia">Réglages de l’IA</a>
    </p>
  );
}
