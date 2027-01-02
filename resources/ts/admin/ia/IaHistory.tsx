import { useEffect, useRef, useState } from 'react';
import { requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { explain } from '../collection/api';
import { calls, Cost, fine, measuredText, monthName, type Month, type Usage } from './IaDashboard';

const shift = (key: string, by: number) => {
  const [y, m] = key.split('-').map(Number);
  const i = y * 12 + m - 1 + by;
  return `${Math.floor(i / 12)}-${String((i % 12) + 1).padStart(2, '0')}`;
};
/** Six mois affichés au plus dans le graphique. */
const SHOWN = 6;

/**
 * Historique des coûts (décision 0100) : lecture du registre seul, mois par mois. Le mesuré et l'engagé restent deux montants
 * distincts ; un mois sans écriture ou sans mesure est dit comme tel, jamais montré comme un coût nul.
 */
export function IaHistory({ usage }: { usage: Usage }) {
  const [months, setMonths] = useState<Month[]>(usage.history);
  const [chosen, setChosen] = useState(usage.history[usage.history.length - 1]?.month ?? '');
  const [end, setEnd] = useState(chosen);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const alive = useRef(true);
  useEffect(() => {
    alive.current = true;
    return () => {
      alive.current = false;
    };
  }, []);

  const first = months[0]?.month ?? chosen;
  const last = months[months.length - 1]?.month ?? chosen;
  const oldest = usage.first_month;
  const older = oldest !== null && oldest < first;
  /** Lit les six mois d'avant ; rien ne part au moteur. */
  const more = async (then?: string) => {
    if (!older || busy) return;
    setBusy(true);
    setError(null);
    try {
      const r = await requestJson<{ history: Month[] }>('GET', `/gestion/api/ia/historique?jusque=${shift(first, -1)}`);
      if (!alive.current) return;
      setMonths((m) => [...r.history.filter((h) => h.month < m[0].month), ...m]);
      if (then) go(then);
      else {
        setEnd(shift(first, -1));
        setChosen(shift(first, -1));
      }
    } catch (e) {
      if (alive.current) setError(explain(e));
    } finally {
      if (alive.current) setBusy(false);
    }
  };
  const go = (key: string) => {
    setChosen(key);
    setEnd((e) => (key > e ? key : key <= shift(e, -SHOWN) ? shift(key, SHOWN - 1) : e));
  };
  const back = () => (chosen > first ? go(shift(chosen, -1)) : void more(shift(chosen, -1)));

  const window6 = months.filter((m) => m.month <= end && m.month > shift(end, -SHOWN));
  const current = months.find((m) => m.month === chosen);
  const peak = Math.max(0, ...window6.flatMap((m) => [m.reserved_chf, m.measured_chf]));
  const height = (n: number) => `${peak > 0 && n > 0 ? Math.max(2, (n / peak) * 100) : 0}%`;
  const say = (m: Month) => (m.recorded ? `${calls(m.calls)}, mesuré : ${measuredText(m)}, engagé : ${fine(m.reserved_chf)}` : 'aucun appel enregistré');
  const before = months.filter((m) => m.month < chosen && m.recorded).slice(-3).reverse();
  const partial = current && current.measured_calls < current.calls;
  const noun = monthName(chosen).split(' ')[0].toLowerCase();

  return (
    <div data-testid="ia-historique">
      {error && <p className="error" role="alert">{error}</p>}
      <div className="plus-block">
        <h2>Historique des coûts</h2>
        <p className="muted small ia-budget-head">
          <span>{end === last ? 'Six derniers mois' : `Jusqu’à ${monthName(end).toLowerCase()}`}</span>
          <span>En CHF{peak > 0 && <>, maximum <Cost text={fine(peak)} /></>}</span>
        </p>
        <ol className="ia-months" data-testid="ia-mois">
          {window6.map((m) => (
            <li key={m.month}>
              <button type="button" aria-pressed={m.month === chosen} aria-label={`${monthName(m.month)} : ${say(m)}`} title={say(m)} onClick={() => setChosen(m.month)}>
                <span className="ia-col" aria-hidden="true">
                  <span className="engaged" style={{ height: height(m.reserved_chf) }} />
                  <span className="measured" style={{ height: height(m.measured_chf) }} />
                </span>
                <span className="small" aria-hidden="true">
                  {monthName(m.month, false)}
                </span>
              </button>
            </li>
          ))}
        </ol>
        <p className="ia-legend small">
          <span className="measured">Mesuré</span>
          <span className="engaged">Engagé</span>
        </p>
      </div>

      <div className="plus-block ia-month-nav">
        <button type="button" aria-label="Mois précédent" disabled={busy || (chosen <= first && !older)} onClick={back}>
          ‹
        </button>
        <b aria-live="polite">{monthName(chosen)}</b>
        <button type="button" aria-label="Mois suivant" disabled={busy || chosen >= last} onClick={() => go(shift(chosen, 1))}>
          ›
        </button>
      </div>

      {current && !current.recorded && (
        <div className="plus-block" data-testid="ia-mois-detail">
          <p>Aucun appel enregistré en {monthName(chosen).toLowerCase()}.</p>
          <p className="muted small">{oldest === null || chosen < oldest ? 'Le registre ne couvre pas cette période.' : 'Le registre existait déjà : aucune demande facturable n’y est inscrite.'}</p>
        </div>
      )}
      {current?.recorded && (
        <>
          <div className="plus-block ia-budget" data-testid="ia-mois-detail">
            <p className="ia-budget-head">
              <span>Coût mesuré indicatif</span>
              <span>{calls(current.calls)}</span>
            </p>
            <p className="ia-left">
              <strong><Cost text={measuredText(current)} /></strong>
              <span className="ia-engaged"><Cost text={fine(current.reserved_chf)} /> engagés</span>
            </p>
            <p className="muted small">
              {partial ? `${current.calls - current.measured_calls} appel(s) sans mesure : le coût mesuré est partiel. ` : ''}Mesure indicative, pas une facture. Le plafond d’aujourd’hui (
              {chf(usage.monthly_cap_chf)}) n’était pas forcément celui de ce mois.
            </p>
          </div>
          <h2 className="stats-section">Répartition {/^[aâeéèioôuh]/.test(noun) ? 'd’' : 'de '}{noun}</h2>
          <ul className="plus-block ia-usages">
            {current.usages.map((u) => (
              <li key={u.key}>
                <b>{u.label}</b>
                <span className="muted small">{calls(u.calls)}</span>
                <span className="ia-measured"><Cost text={measuredText(u)} />{u.measured_calls > 0 && ' mesurés'}</span>
                <span className="muted small">{u.calls > 0 || u.reserved_chf !== 0 ? <><Cost text={fine(u.reserved_chf)} /> engagés</> : ''}</span>
              </li>
            ))}
          </ul>
        </>
      )}

      {before.length > 0 && (
        <>
          <h2 className="stats-section">Mois précédents</h2>
          <ul className="plus-block ia-before">
            {before.map((m) => (
              <li key={m.month}>
                <button type="button" onClick={() => go(m.month)}>
                  <span>
                    <b>{monthName(m.month)}</b>
                    <span className="muted small"><Cost text={fine(m.reserved_chf)} /> engagés</span>
                  </span>
                  <span className="ia-measured"><Cost text={measuredText(m)} /> ›</span>
                </button>
              </li>
            ))}
          </ul>
        </>
      )}
      {older ? (
        <button type="button" className="btn ia-wide" disabled={busy} onClick={() => void more()}>
          Voir les mois plus anciens
        </button>
      ) : (
        <p className="muted small">{oldest === null ? 'Aucun appel facturable n’a encore été enregistré.' : `Registre ouvert en ${monthName(oldest).toLowerCase()}.`}</p>
      )}
    </div>
  );
}
