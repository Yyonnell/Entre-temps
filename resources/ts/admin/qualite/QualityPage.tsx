import { useCallback, useEffect, useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { IaJobs } from '../ia/IaJobs';

type Severity = 'a_corriger' | 'a_verifier' | 'info';

interface Issue {
  code: string;
  severity: Severity;
  label: string;
  detail: string | null;
}

interface Item {
  id: string;
  name: string;
  category: string | null;
  published: boolean;
  status: string;
  state: { verified: number; uncertain: number; missing: number };
  issues: Issue[];
  worst: Severity;
  actions: Action[];
}

type Action = 'completer' | 'verifier' | 'ameliorer';

interface Estimation {
  action: Action;
  label: string;
  enabled: boolean;
  provider: string;
  billable: boolean;
  count: number;
  total_chf: number;
  month_left_chf: number;
  usage: { key: string; label: string; left_chf: number | null };
  warnings: string[];
  items: { id: string; name: string; eligible: boolean; reason: string | null; estimate_chf: number }[];
}

interface Report {
  generated_at: string;
  bottles: number;
  with_issues: number;
  counts: Record<string, number>;
  labels: Record<string, string>;
  severity: Record<string, Severity>;
  items: Item[];
  actions: { labels: Record<Action, string>; hints: Record<Action, string> };
}

/** Message lisible d'une erreur serveur (message, ou première erreur de validation). */
function errText(e: unknown, fallback: string): string {
  if (!(e instanceof HttpError)) return fallback;
  const { message, errors } = e.body as { message?: unknown; errors?: Record<string, string[]> };
  const first = errors ? Object.values(errors)[0]?.[0] : undefined;
  return first ?? (typeof message === 'string' ? message : fallback);
}

const SEVERITY: Record<Severity, string> = { a_corriger: 'À corriger', a_verifier: 'À vérifier', info: 'Confort' };
const fiche = (id: string) => `/gestion/collection?fiche=${id}`;

/**
 * Plus › Contrôle qualité (lot 5b, décision 0032) : audit de toutes les fiches, déterministe et sans IA.
 * Il signale seulement ; chaque correction se fait dans la fiche, par Lionel. Relu au retour sur la page.
 */
export function QualityPage() {
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [check, setCheck] = useState('');
  const [selected, setSelected] = useState<string[]>([]);
  const [groupAction, setGroupAction] = useState<Action>('completer');
  const [estimation, setEstimation] = useState<{ data: Estimation; bottles: string[] } | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // Relit la liste des demandes après une préparation ou un contrôle mécanique.
  const [turn, setTurn] = useState(0);

  // Estimation sans appel au moteur, puis préparation des demandes pour cette estimation précise (lot 6g).
  const estimate = async (action: Action, bottles: string[]) => {
    setBusy(true);
    setNotice(null);
    try {
      const data = await requestJson<Estimation>('POST', '/gestion/api/ia/qualite/estimation', { action, bottles });
      setEstimation({ data, bottles });
    } catch (e) {
      setNotice(errText(e, 'Estimation impossible.'));
    } finally {
      setBusy(false);
    }
  };
  const confirm = async () => {
    if (!estimation) return;
    setBusy(true);
    try {
      const r = await requestJson<{ prepared: number; skipped: number }>('POST', '/gestion/api/ia/qualite/demandes', {
        action: estimation.data.action,
        bottles: estimation.bottles,
        estimate_chf: estimation.data.total_chf,
      });
      setNotice(`${r.prepared} demande(s) préparée(s) : envoyez-les ci-dessous ; chaque proposition reste à valider.`);
      setTurn((t) => t + 1);
      setEstimation(null);
      setSelected([]);
    } catch (e) {
      setNotice(errText(e, 'Préparation impossible.'));
      // Estimation périmée (coût ou fiches changés) : la nouvelle est présentée pour validation.
      const fresh = e instanceof HttpError && e.status === 409 ? (e.body.estimation as Estimation | undefined) : undefined;
      if (fresh) setEstimation({ data: fresh, bottles: estimation.bottles });
    } finally {
      setBusy(false);
    }
  };

  /** Corrections mécaniques (espaces, mention d'âge) : règles locales et gratuites, chacune à valider. */
  const mechanical = async () => {
    setBusy(true);
    try {
      const r = await requestJson<{ audited: number; with_proposals: number }>('POST', '/gestion/api/ia/audit', {});
      setNotice(r.with_proposals === 0 ? `${r.audited} fiche(s) contrôlée(s) : aucune correction mécanique.` : `${r.with_proposals} fiche(s) avec des corrections à revoir ci-dessous.`);
      setTurn((t) => t + 1);
    } catch (e) {
      setNotice(errText(e, 'Contrôle impossible.'));
    } finally {
      setBusy(false);
    }
  };

  const load = useCallback(() => {
    requestJson<Report>('GET', '/gestion/api/qualite')
      .then((r) => {
        setReport(r);
        setError(null);
      })
      .catch(() => setError('Contrôle qualité indisponible.'));
  }, []);

  useEffect(() => {
    load();
    const onVisible = () => document.visibilityState === 'visible' && load();
    document.addEventListener('visibilitychange', onVisible);
    return () => document.removeEventListener('visibilitychange', onVisible);
  }, [load]);

  if (!report) return <section className="plus">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</section>;
  const items = check === '' ? report.items : report.items.filter((i) => i.issues.some((x) => x.code === check));

  return (
    <section className="plus quality" aria-labelledby="qualite-titre">
      <h1 id="qualite-titre">Contrôle qualité</h1>
      <p className="muted">
        Contrôle automatique par règles, sans IA ni service en ligne. Il ne modifie rien : chaque point se corrige dans la fiche, ou par une action qualité préparée ci-dessous. Une anecdote absente n’est pas un défaut.
      </p>

      <div className="plus-block">
        <h2>Bilan</h2>
        <p data-testid="quality-summary">
          {report.with_issues === 0
            ? `Les ${report.bottles} fiche(s) contrôlée(s) ne signalent aucun point.`
            : `${report.with_issues} fiche(s) sur ${report.bottles} avec au moins un point.`}
        </p>
        <label className="field">
          <span>Afficher</span>
          <select value={check} onChange={(e) => setCheck(e.target.value)}>
            <option value="">Tous les points</option>
            {Object.entries(report.labels)
              .filter(([k]) => report.counts[k] > 0)
              .map(([k, label]) => (
                <option key={k} value={k}>
                  {label} ({report.counts[k]}) — {SEVERITY[report.severity[k]].toLowerCase()}
                </option>
              ))}
          </select>
        </label>
      </div>

      <div className="plus-block" data-testid="actions-qualite">
        <h2>Actions qualité</h2>
        <p className="muted small">
          {(Object.keys(report.actions.labels) as Action[]).map((a) => `${report.actions.labels[a]} : ${report.actions.hints[a]}`).join(' ')} Le coût est estimé avant validation ; rien
          n’est envoyé ni modifié sans ton accord.
        </p>
        <div className="row">
          <label className="field">
            <span>Action groupée</span>
            <select value={groupAction} onChange={(e) => setGroupAction(e.target.value as Action)}>
              {(Object.keys(report.actions.labels) as Action[]).map((a) => (
                <option key={a} value={a}>
                  {report.actions.labels[a]}
                </option>
              ))}
            </select>
          </label>
          <button type="button" disabled={busy || selected.length === 0} onClick={() => void estimate(groupAction, selected)}>
            Estimer pour {selected.length} fiche(s)
          </button>
          <button type="button" className="link" onClick={() => setSelected(items.map((i) => i.id))}>
            Tout sélectionner
          </button>
        </div>
        <p>
          <button type="button" className="btn" disabled={busy} onClick={() => void mechanical()}>
            Chercher les corrections mécaniques
          </button>{' '}
          <span className="muted small">Gratuit, sans IA : espaces superflus et mention d’âge, sur toutes les fiches.</span>
        </p>
        {notice && (
          <p role="status" data-testid="actions-notice">
            {notice}
          </p>
        )}
        {estimation && (
          <div className="quality-estimate" data-testid="estimation">
            <p>
              <strong>{estimation.data.label}</strong> : {estimation.data.count} demande(s), coût estimé <strong>{chf(estimation.data.total_chf)}</strong> (moteur{' '}
              {estimation.data.provider}
              {estimation.data.billable ? '' : ', sans facturation'}).
            </p>
            {estimation.data.billable && (
              <p className="muted small">
                Budget restant ce mois : {chf(estimation.data.month_left_chf)}
                {estimation.data.usage.left_chf !== null ? ` ; ${estimation.data.usage.label} : ${chf(estimation.data.usage.left_chf)}` : ''}.
              </p>
            )}
            {!estimation.data.enabled && <p className="muted">La saisie assistée est désactivée (IA et budget) : aucune demande ne peut être préparée.</p>}
            {estimation.data.warnings.map((w) => (
              <p key={w} className="muted small">
                {w}
              </p>
            ))}
            {estimation.data.items
              .filter((i) => !i.eligible)
              .map((i) => (
                <p key={i.id} className="muted small">
                  {i.name} : {i.reason}
                </p>
              ))}
            <div className="row">
              <button type="button" disabled={busy || !estimation.data.enabled || estimation.data.count === 0} onClick={() => void confirm()}>
                Valider et préparer
              </button>
              <button type="button" className="link" onClick={() => setEstimation(null)}>
                Annuler
              </button>
            </div>
          </div>
        )}
      </div>

      <div className="plus-block" data-testid="propositions">
        <h2>À envoyer et à revoir</h2>
        <IaJobs turn={turn} onChanged={load} />
      </div>

      {items.length > 0 && (
        <ul className="quality-list">
          {items.map((b) => (
            <li key={b.id} className={`quality-item quality-${b.worst}`} data-testid="quality-item">
              <p>
                <input
                  type="checkbox"
                  aria-label={`Sélectionner ${b.name}`}
                  checked={selected.includes(b.id)}
                  onChange={(e) => setSelected((s) => (e.target.checked ? [...s, b.id] : s.filter((x) => x !== b.id)))}
                />{' '}
                <a href={fiche(b.id)}>{b.name}</a>
                <span className="muted">
                  {' '}
                  · {b.category ?? 'sans catégorie'} · {b.published ? 'sur la carte' : 'non publiée'}
                  {b.status === 'finished' ? ' · terminée' : ''}
                </span>
              </p>
              <p className="muted small">
                Identité : {b.state.verified} vérifié(s) ou sourcé(s), {b.state.uncertain} estimé(s), {b.state.missing} inconnu(s).
              </p>
              <ul>
                {b.issues.map((i) => (
                  <li key={i.code}>
                    <span className={`quality-tag quality-${i.severity}`}>{SEVERITY[i.severity]}</span> {i.label}
                    {i.detail ? ` : ${i.detail}` : ''}
                  </li>
                ))}
              </ul>
              {b.actions.length > 0 && (
                <p className="quality-actions">
                  {b.actions.map((a) => (
                    <button key={a} type="button" className="small" disabled={busy} onClick={() => void estimate(a, [b.id])}>
                      {report.actions.labels[a]}
                    </button>
                  ))}
                </p>
              )}
            </li>
          ))}
        </ul>
      )}
      <ReferentialIssues />
    </section>
  );
}

/** Lot 9B : incohérences du référentiel (mots-clés, synonymes, sous-catégories), signalées sans correction automatique. */
function ReferentialIssues() {
  const [issues, setIssues] = useState<{ code: string; label: string; items: string[] }[] | null>(null);
  useEffect(() => {
    requestJson<{ incoherences: { code: string; label: string; items: string[] }[] }>('GET', '/gestion/api/collection/referentiel/incoherences')
      .then((r) => setIssues(r.incoherences))
      .catch(() => setIssues(null));
  }, []);
  if (!issues) return null;
  return (
    <div className="plus-block" data-testid="referentiel-incoherences">
      <h2>Référentiel</h2>
      {issues.length === 0 ? (
        <p className="muted">Aucune incohérence signalée dans les catégories, sous-catégories, mots-clés et synonymes.</p>
      ) : (
        <>
          <p className="muted small">Signalé seulement : rien n’est fusionné ni modifié automatiquement. Corrigez au besoin dans Paramètres › Avancé (catégories, mots-clés).</p>
          <ul className="plain-list">
            {issues.map((x, n) => (
              <li key={`${x.code}-${n}`}>
                <strong>{x.label}</strong> : {x.items.join(' · ')}
              </li>
            ))}
          </ul>
        </>
      )}
    </div>
  );
}

