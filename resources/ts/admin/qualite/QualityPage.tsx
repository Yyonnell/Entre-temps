import { useCallback, useEffect, useState } from 'react';
import { useOnReturn } from '../router';
import { HttpError, requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { IaJobs } from '../ia/IaJobs';
import { CardThumb, Choices, count, Filters, matches, Pick } from '../ListTools';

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
  thumb: string | null;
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
type Tab = 'fiches' | 'actions' | 'referentiel';
const fiche = (id: string) => `/gestion/collection?fiche=${id}`;

/**
 * Contrôle qualité (lot 5b, décisions 0032 et 0090), en trois onglets : fiches à vérifier, actions et suivi, référentiel. Audit de toutes les fiches, déterministe et sans IA.
 * Il signale seulement ; chaque correction se fait dans la fiche, par Lionel. Relu au retour sur la page.
 */
export function QualityPage() {
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [tab, setTab] = useState<Tab>('fiches');
  const [query, setQuery] = useState('');
  const [category, setCategory] = useState('');
  const [severity, setSeverity] = useState('');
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
      setNotice(`${count(r.prepared, 'demande préparée', 'demandes préparées')} : à envoyer dans « Actions et suivi » ; chaque proposition reste à valider.`);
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
      setNotice(r.with_proposals === 0 ? `${count(r.audited, 'fiche contrôlée', 'fiches contrôlées')} : aucune correction mécanique.` : `${count(r.with_proposals, 'fiche')} avec des corrections à revoir ci-dessous.`);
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
  useOnReturn(load);

  if (!report) return <section className="plus">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</section>;
  const items = report.items.filter(
    (i) => matches(i.name, query) && (category === '' || i.category === category) && (severity === '' || i.worst === severity) && (check === '' || i.issues.some((x) => x.code === check)),
  );
  const clean = report.bottles - report.with_issues;
  // Seules les références montrées comptent : un filtre changé ne laisse rien de sélectionné hors de vue.
  const chosen = items.filter((i) => selected.includes(i.id)).map((i) => i.id);
  const categories = [...new Set(report.items.map((i) => i.category))].filter((c): c is string => c !== null).sort((a, b) => a.localeCompare(b, 'fr'));

  const estimateBox = estimation && (
    <div className="quality-estimate" data-testid="estimation" role="group" aria-label="Estimation avant validation">
      <p>
        <strong>{estimation.data.label}</strong> : {count(estimation.data.count, 'demande')}, coût estimé <strong>{chf(estimation.data.total_chf)}</strong> (moteur {estimation.data.provider}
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
        <button type="button" className="btn btn-primary" disabled={busy || !estimation.data.enabled || estimation.data.count === 0} onClick={() => void confirm()}>
          Valider et préparer
        </button>
        <button type="button" className="link-button" onClick={() => setEstimation(null)}>
          Annuler
        </button>
      </div>
    </div>
  );

  return (
    <section className="plus quality" aria-labelledby="qualite-titre">
      <h1 id="qualite-titre" className="card-title">Contrôle <span>qualité</span></h1>
      <div className="quality-summary" data-testid="quality-summary">
        <dl className="ia-tiles">
          <div>
            <dt>Fiches contrôlées</dt>
            <dd>{report.bottles}</dd>
          </div>
          <div>
            <dt>Sans anomalie</dt>
            <dd>{clean}</dd>
          </div>
          <div>
            <dt>À vérifier</dt>
            <dd>{report.with_issues}</dd>
          </div>
        </dl>
        {report.bottles > 0 && <progress max={report.bottles} value={clean} aria-label={`${clean} sans anomalie sur ${report.bottles}`} />}
        <details className="help-fold">
          <summary>Ce qui est contrôlé</summary>
          <p>
            Règles automatiques, sans IA ni service en ligne. « Sans anomalie » veut dire qu’aucune règle ne signale de point, pas que la fiche est complète. Une anecdote absente n’est pas
            un défaut. Rien n’est modifié ici : chaque point se corrige dans la fiche, ou par une action que vous validez.
          </p>
        </details>
      </div>

      <Choices
        label="Rubrique"
        value={tab}
        options={[
          { key: 'fiches', label: 'Fiches à vérifier', count: report.with_issues },
          { key: 'actions', label: 'Actions et suivi' },
          { key: 'referentiel', label: 'Référentiel' },
        ]}
        onChange={setTab}
      />
      {notice && (
        <p role="status" className="notice" data-testid="actions-notice">
          {notice}
        </p>
      )}

      {tab === 'fiches' && (
        <>
          <label className="field">
            <span>Rechercher une fiche</span>
            <input type="search" value={query} onChange={(e) => setQuery(e.target.value)} autoComplete="off" />
          </label>
          <Filters
            active={[category, check, severity].filter(Boolean).length}
            onReset={() => {
              setCategory('');
              setCheck('');
              setSeverity('');
            }}
          >
            <Pick label="Catégorie" all="Toutes" value={category} options={categories.map((c) => [c, c])} onChange={setCategory} />
            <Pick
              label="Point signalé"
              all="Tous"
              value={check}
              options={Object.entries(report.labels)
                .filter(([k]) => (report.counts[k] ?? 0) > 0)
                .map(([k, label]) => [k, `${label} (${report.counts[k]})`])}
              onChange={setCheck}
            />
            <Pick label="Gravité la plus élevée" all="Toutes" value={severity} options={Object.entries(SEVERITY)} onChange={setSeverity} />
          </Filters>

          {items.length === 0 ? (
            <p className="muted">{report.items.length === 0 ? 'Aucune fiche ne signale de point.' : 'Aucune fiche ne correspond.'}</p>
          ) : (
            <div className="plus-block" data-testid="actions-qualite">
              <div className="quality-select">
                <button type="button" className="link-button" onClick={() => setSelected(chosen.length === items.length ? [] : items.map((i) => i.id))}>
                  {chosen.length === items.length ? 'Tout désélectionner' : `Tout sélectionner (${count(items.length, 'fiche affichée', 'fiches affichées')})`}
                </button>
                <span className="muted small">{count(chosen.length, 'sélectionnée')}</span>
              </div>
              <div className="row">
                <label className="field">
                  <span>Action groupée (IA)</span>
                  <select value={groupAction} onChange={(e) => setGroupAction(e.target.value as Action)}>
                    {(Object.keys(report.actions.labels) as Action[]).map((a) => (
                      <option key={a} value={a}>
                        {report.actions.labels[a]}
                      </option>
                    ))}
                  </select>
                </label>
                <button type="button" className="btn" disabled={busy || chosen.length === 0} onClick={() => void estimate(groupAction, chosen)}>
                  Estimer pour {count(chosen.length, 'fiche')}
                </button>
              </div>
              <p className="muted small">{report.actions.hints[groupAction]} Le coût est estimé avant validation ; rien n’est envoyé ni modifié sans votre accord.</p>
              {estimateBox}
            </div>
          )}

          <ul className="card-list">
            {items.map((b) => (
              <li key={b.id} className={`list-card quality-item quality-${b.worst}`} data-testid="quality-item">
                <div className="list-card-head">
                  <input
                    type="checkbox"
                    aria-label={`Sélectionner ${b.name}`}
                    checked={selected.includes(b.id)}
                    onChange={(e) => setSelected((l) => (e.target.checked ? [...l, b.id] : l.filter((x) => x !== b.id)))}
                  />
                  <CardThumb src={b.thumb} />
                  <p className="grow">
                    <a href={fiche(b.id)}>{b.name}</a>
                    <span className="muted small">
                      {b.category ?? 'Sans catégorie'}
                      {b.published ? '' : ' · non publiée'}
                      {b.status === 'finished' ? ' · terminée' : ''}
                    </span>
                    <span className="small">
                      <span className={`quality-tag quality-${b.worst}`}>{SEVERITY[b.worst]}</span> {count(b.issues.length, 'point')}
                    </span>
                  </p>
                </div>
                <details>
                  <summary>Détails et actions</summary>
                  <ul>
                    {b.issues.map((i) => (
                      <li key={i.code}>
                        <span className={`quality-tag quality-${i.severity}`}>{SEVERITY[i.severity]}</span> {i.label}
                        {i.detail ? ` : ${i.detail}` : ''}
                      </li>
                    ))}
                  </ul>
                  <p className="muted small">
                    Identité : {b.state.verified} vérifié{b.state.verified > 1 ? 's' : ''} ou sourcé{b.state.verified > 1 ? 's' : ''}, {count(b.state.uncertain, 'estimé')}, {count(b.state.missing, 'inconnu')}.
                  </p>
                  {b.actions.length > 0 && (
                    <p className="quality-actions">
                      {b.actions.map((a) => (
                        <button
                          key={a}
                          type="button"
                          className="btn"
                          disabled={busy}
                          onClick={() => {
                            void estimate(a, [b.id]);
                            document.querySelector('[data-testid="actions-qualite"]')?.scrollIntoView({ block: 'start' });
                          }}
                        >
                          {report.actions.labels[a]}
                        </button>
                      ))}
                    </p>
                  )}
                </details>
              </li>
            ))}
          </ul>
        </>
      )}

      {tab === 'actions' && (
        <>
          <div className="plus-block" data-testid="corrections-gratuites">
            <h2>Corrections gratuites, sans IA</h2>
            <p className="muted small">Espaces superflus et mention d’âge, sur toutes les fiches. Chaque correction reste à valider.</p>
            <button type="button" className="btn" disabled={busy} onClick={() => void mechanical()}>
              Chercher les corrections mécaniques
            </button>
          </div>
          <div className="plus-block" data-testid="propositions">
            <h2>À envoyer et à revoir</h2>
            <p className="muted small">Demandes préparées depuis les fiches, et propositions reçues. Rien ne part sans votre geste.</p>
            <IaJobs turn={turn} onChanged={load} />
          </div>
        </>
      )}
      {tab === 'referentiel' && <ReferentialIssues />}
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
          <p className="muted small">Signalé seulement : rien n’est fusionné ni modifié automatiquement. Corrigez au besoin dans Paramètres › Paramètres avancés (catégories, mots-clés).</p>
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

