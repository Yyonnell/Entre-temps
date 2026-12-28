import { useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';

/** Moteur réel utilisable maintenant (décision 0065) ; sinon, les écrans gardent leurs propositions locales. */
export function useLiveAi(): boolean {
  const [active, setActive] = useState(false);
  useEffect(() => {
    let alive = true;
    requestJson<{ active: boolean }>('GET', '/gestion/api/ia-directe')
      .then((r) => alive && setActive(r.active))
      .catch(() => undefined);
    return () => {
      alive = false;
    };
  }, []);
  return active;
}
