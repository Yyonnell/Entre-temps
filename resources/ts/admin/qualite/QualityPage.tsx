import { useCallback, useEffect, useState } from 'react';
import { useOnReturn } from '../router';
import { HttpError, requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { CHARLES } from '../../shared/charles';
import { Icon } from '../../shared/Icon';
import { IaJobs, type Launch } from '../ia/IaJobs';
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
  unavailable: string | null;
  today_left: number;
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
  /** Fiches confiées à Charles, et action proposée d'emblée ; null : la liste. */
  const [acting, setActing] = useState<{ bottles: string[]; action: Action } | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // Relit la liste des demandes après une préparation ou un contrôle mécanique.
  const [turn, setTurn] = useState(0);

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

  const act = (bottles: string[], action?: Action) => {
    setNotice(null);
    setActing({ bottles, action: action ?? 'completer' });
    window.scrollTo({ top: 0 });
  };
  if (acting)
    return (
      <GroupAction
        names={acting.bottles.map((id) => report.items.find((i) => i.id === id)?.name ?? 'Fiche')}
        bottles={acting.bottles}
        initial={acting.action}
        labels={report.actions.labels}
        hints={report.actions.hints}
        onClose={(message) => {
          setActing(null);
          window.scrollTo({ top: 0 });
          if (message === undefined) return;
          setNotice(message);
          setSelected([]);
          setTurn((t) => t + 1);
          setTab('actions');
          load();
        }}
      />
    );

  return (
    <section className="plus quality" aria-labelledby="qualite-titre">
      <h1 id="qualite-titre" className="card-title">Contrôle <span>qualité</span></h1>
      <div className="quality-summary" data-testid="quality-summary">
        <dl className="ia-tiles">
          <div>
            <dt>Contrôlées</dt>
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
          <summary>
            <span className="muted">Contrôle automatique · sans IA</span>
            <span>Ce qui est contrôlé ›</span>
          </summary>
          <p>
            Règles automatiques, sans IA ni service en ligne. « Sans anomalie » veut dire qu’aucune règle ne signale de point, pas que la fiche est complète. Une anecdote absente n’est pas
            un défaut. Rien n’est modifié ici : chaque point se corrige dans la fiche, ou par une action que vous validez.
          </p>
        </details>
      </div>

      <div className="wish-tabs quality-tabs">
      <Choices
        label="Rubrique"
        value={tab}
        options={[
          { key: 'fiches', label: 'Fiches à vérifier' },
          { key: 'actions', label: 'Actions et suivi' },
          { key: 'referentiel', label: 'Référentiel' },
        ]}
        onChange={setTab}
      />
      </div>
      {notice && (
        <p role="status" className="notice" data-testid="actions-notice">
          {notice}
        </p>
      )}

      {tab === 'fiches' && (
        <>
          <label className="field">
            <span className="sr-only">Rechercher une fiche</span>
            <input type="search" placeholder="Rechercher une fiche…" value={query} onChange={(e) => setQuery(e.target.value)} autoComplete="off" />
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
            <div className="quality-select" data-testid="actions-qualite">
              <span className="muted">{count(items.length, 'fiche')} à vérifier</span>
              <button type="button" className="link-button" onClick={() => setSelected(chosen.length === items.length ? [] : items.map((i) => i.id))}>
                {chosen.length === items.length ? 'Tout désélectionner' : 'Tout sélectionner'}
              </button>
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
                    <span className="quality-line">
                      <strong className={`quality-word quality-${b.worst}`}>{SEVERITY[b.worst]}</strong> <span className="muted small">{count(b.issues.length, 'point')}</span>
                    </span>
                  </p>
                </div>
                <p className="quality-first">{b.issues[0]?.label}</p>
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
                  <p className="quality-actions">
                    <a className="btn" href={fiche(b.id)}>
                      Ouvrir la fiche
                    </a>
                    {b.actions.length > 0 && (
                      <button type="button" className="btn" disabled={busy} onClick={() => act([b.id], b.actions[0])}>
                        Avec {CHARLES}
                      </button>
                    )}
                  </p>
                </details>
              </li>
            ))}
          </ul>
          {chosen.length > 0 && (
            <div className="quality-bar" role="region" aria-label="Sélection">
              <p>
                <strong>{count(chosen.length, 'fiche sélectionnée', 'fiches sélectionnées')}</strong>
                <button type="button" className="link-button" onClick={() => setSelected([])}>
                  Désélectionner
                </button>
              </p>
              <button type="button" className="btn btn-primary" onClick={() => act(chosen)}>
                Choisir une action avec {CHARLES}
              </button>
            </div>
          )}
        </>
      )}

      {tab === 'actions' && (
        <>
          <div className="plus-block" data-testid="corrections-gratuites">
            <h2>Corrections gratuites</h2>
            <p className="muted">Espaces superflus et mentions d’âge. Aucune IA ; chaque correction reste à valider.</p>
            <button type="button" className="btn" disabled={busy} onClick={() => void mechanical()}>
              Chercher les corrections mécaniques
            </button>
          </div>
          <div data-testid="propositions">
            <IaJobs turn={turn} onChanged={load} onRetry={(bottle, kind) => act([bottle], kind in report.actions.labels ? (kind as Action) : undefined)} />
          </div>
        </>
      )}
      {tab === 'referentiel' && <ReferentialIssues />}
    </section>
  );
}

/** Envoi par lots des demandes nées de ce geste, et d'elles seules : s'arrête au premier refus, limite ou plafond. */
async function launchAll(jobs: string[]): Promise<{ sent: number; message: string | null }> {
  let sent = 0;
  for (let i = 0; i < jobs.length; i += 10) {
    const group = jobs.slice(i, i + 10);
    for (let left = group.length; left > 0; ) {
      const r = await requestJson<Launch>('POST', '/gestion/api/ia/envois', { jobs: group });
      sent += r.sent;
      if (r.sent === 0 || r.message) return { sent, message: r.message };
      left = r.left;
    }
  }
  return { sent, message: null };
}

/**
 * Action sur une ou plusieurs fiches (décision 0101) : l'estimation se calcule seule, sans appel au moteur ; un seul geste
 * explicite prépare et envoie ces demandes-là. Une estimation périmée est remplacée et redemande l'accord.
 */
function GroupAction({ names, bottles, initial, labels, hints, onClose }: { names: string[]; bottles: string[]; initial: Action; labels: Record<Action, string>; hints: Record<Action, string>; onClose: (message?: string) => void }) {
  const [action, setAction] = useState(initial);
  const [data, setData] = useState<Estimation | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const key = bottles.join();
  useEffect(() => {
    let alive = true;
    requestJson<Estimation>('POST', '/gestion/api/ia/qualite/estimation', { action, bottles: key.split(',') })
      .then((d) => alive && setData(d))
      .catch((e: unknown) => alive && setError(errText(e, 'Estimation impossible.')));
    return () => {
      alive = false;
    };
  }, [action, key]);
  // L'estimation affichée est toujours celle de l'action choisie.
  const shown = data?.action === action ? data : null;
  const excluded = shown?.items.filter((i) => !i.eligible) ?? [];
  const blocked = shown && (!shown.enabled ? `${CHARLES} est désactivé (Paramètres, IA et budget).` : (shown.unavailable ?? (shown.count === 0 ? 'Aucune fiche à analyser pour cette action.' : shown.today_left === 0 ? 'Limite du jour atteinte.' : null)));

  const launch = async () => {
    if (!shown || busy) return;
    setBusy(true);
    setError(null);
    let jobs: string[];
    try {
      const r = await requestJson<{ jobs: string[] }>('POST', '/gestion/api/ia/qualite/demandes', {
        action,
        bottles,
        estimate_chf: shown.total_chf,
        eligible: shown.items.filter((i) => i.eligible).map((i) => i.id),
      });
      jobs = r.jobs;
    } catch (e) {
      const fresh = e instanceof HttpError && e.status === 409 ? (e.body.estimation as Estimation | undefined) : undefined;
      if (fresh) setData(fresh);
      setError(errText(e, 'Lancement impossible.'));
      setBusy(false);
      return;
    }
    // Les demandes existent : quoi qu'il arrive à l'envoi, elles restent visibles avec leur motif, sans relance automatique.
    const end = await launchAll(jobs).catch((e: unknown) => ({ sent: 0, message: errText(e, 'Envoi interrompu.') }));
    const rest = jobs.length - end.sent;
    onClose(`${count(end.sent, 'analyse lancée', 'analyses lancées')}${rest > 0 ? `, ${rest} non lancée${rest > 1 ? 's' : ''}` : ''}.${end.message ? ` ${end.message}` : ''} Chaque proposition reste à valider.`);
  };

  return (
    <section className="plus quality quality-act" aria-labelledby="action-titre">
      <button type="button" className="link carnet-back" onClick={() => onClose()}>
        ‹ Contrôle qualité
      </button>
      <h1 id="action-titre" className="card-title">
        Action <span>{bottles.length > 1 ? 'groupée' : `avec ${CHARLES}`}</span>
      </h1>
      <div className="plus-block">
        <h2>{count(bottles.length, 'fiche sélectionnée', 'fiches sélectionnées')}</h2>
        <p className="muted">
          {names.slice(0, 6).join(' · ')}
          {names.length > 6 && ` et ${names.length - 6} autres`}
        </p>
      </div>
      <fieldset className="quality-choices">
        <legend>Choisir une action</legend>
        {(Object.keys(labels) as Action[]).map((a) => (
          <label key={a} className="quality-choice">
            <input
              type="radio"
              name="action"
              checked={action === a}
              disabled={busy}
              onChange={() => {
                setError(null);
                setAction(a);
              }}
            />
            <span>
              <b>{labels[a]}</b>
              <small className="muted">{hints[a]}</small>
            </span>
          </label>
        ))}
      </fieldset>
      <div className="assist-charles quality-estimate" data-testid="estimation" role="group" aria-label="Estimation avant lancement" aria-busy={!shown}>
        <Icon name="bow" className="charles-bow" />
        <h2>Avec {CHARLES}</h2>
        {!shown && !error && <p className="muted">Calcul de l’estimation…</p>}
        {shown && (
          <>
            <p className="quality-cost">
              <span>Coût estimé · {count(shown.count, 'fiche')}</span>
              <strong>{chf(shown.total_chf)}</strong>
            </p>
            {shown.billable && (
              <p className="quality-cost">
                <span>Budget mensuel restant</span>
                <b>{chf(shown.month_left_chf)}</b>
              </p>
            )}
            {excluded.length > 0 && (
              <ul className="plain-list small" data-testid="exclusions">
                {excluded.map((i) => (
                  <li key={i.id}>
                    {i.name} : {i.reason}
                  </li>
                ))}
              </ul>
            )}
            {shown.warnings
              .filter((w) => w !== blocked)
              .map((w) => (
                <p key={w} className="small">
                  {w}
                </p>
              ))}
            <details className="small">
              <summary>Détail du coût et des limites</summary>
              <p>
                Moteur : {shown.provider}
                {shown.billable ? '' : ', sans facturation'}. {shown.usage.left_chf !== null && `${shown.usage.label} : ${chf(shown.usage.left_chf)} restants. `}
                Encore {count(shown.today_left, 'demande')} aujourd’hui. Le calcul ne coûte rien et n’appelle pas le moteur.
              </p>
            </details>
          </>
        )}
      </div>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {blocked && (
        <p role="status" data-testid="action-bloquee">
          {blocked} {(!shown?.enabled || shown?.unavailable) && <a href="/gestion/ia">IA et budget</a>}
        </p>
      )}
      <button type="button" className="btn btn-primary ia-wide" disabled={busy || !shown || blocked !== null} onClick={() => void launch()}>
        {busy ? 'Lancement…' : `Lancer l’analyse avec ${CHARLES}`}
      </button>
      <p className="muted">Les propositions resteront à valider avant toute modification des fiches.</p>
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
    <div data-testid="referentiel-incoherences">
      <div className="plus-block">
        <h2>Référentiel</h2>
        <p className="muted">Incohérences des catégories, mots-clés et synonymes. Aucun changement automatique.</p>
      </div>
      {issues.length === 0 ? (
        <p className="muted">Aucune incohérence signalée dans les catégories, sous-catégories, mots-clés et synonymes.</p>
      ) : (
        <>
          <h2 className="stats-section">Points signalés</h2>
          <ul className="card-list">
            {issues.map((x, n) => (
              <li key={`${x.code}-${n}`} className="list-card">
                <strong>{x.label}</strong>
                <span className="muted">{x.items.join(' · ')}</span>
                <span className="small quality-word">À vérifier dans les paramètres</span>
              </li>
            ))}
          </ul>
        </>
      )}
      <a className="btn btn-primary ia-wide" href="/gestion/parametres?section=avance">
        Ouvrir les paramètres avancés
      </a>
    </div>
  );
}

