import { useRef, useState } from 'react';
import { CHARLES } from '../../shared/charles';
import { httpMessage, requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { Icon } from '../../shared/Icon';
import { LiveAiNote, useLiveAi } from '../ia/live';
import { navigate } from '../router';
import { number } from './offerForm';
import { IdeaCard, type Prefill, type Suggested } from './IdeaCard';
import type { PricedOffer } from './offerResult';

type Approach = 'gouts' | 'decouvrir' | 'completer';
const APPROACHES: { key: Approach; label: string; help: string }[] = [
  { key: 'gouts', label: 'Selon mes goûts', help: 'Des bouteilles qui vous correspondent' },
  { key: 'decouvrir', label: 'Découvrir autre chose', help: 'De nouveaux styles' },
  { key: 'completer', label: 'Compléter ma collection', help: 'Des styles ou origines peu présents' },
];

interface Suggestion {
  request: string;
  approach: Approach;
  budget_chf: number | null;
  scope: string;
  basis_note: string;
  confidence: string;
  seek: string[];
  avoid: string[];
  references: { id: string; name: string; score: number | null }[];
  wishes: { id: string; name: string; price_chf: number | null }[];
  limits: string;
}

interface Ideas {
  source: string;
  /** Profil qui a servi, et sa limite. */
  basis_note: string | null;
  ideas: Suggested[];
  /** Bouteilles proposées puis retirées : déjà dans la collection. */
  owned?: number;
  message: string | null;
  /** Des goûts ont servi : sinon, rien n'est dit « dans mes goûts ». */
  basis?: boolean;
}

/** Prix vérifiés face au budget (décision 0085). */
interface Budget {
  within: { name: string; offer: PricedOffer }[];
  over: { name: string; offer: PricedOffer }[];
  unverified: { name: string; why: string }[];
  message: string | null;
}

/** Pourquoi ces bouteilles : l'approche demandée, dite sur chaque carte. */
const BADGES: Record<Approach, string> = { gouts: 'Dans mes goûts', decouvrir: 'À découvrir', completer: 'Pour ma collection' };
const TITLES: Record<Approach, string> = { gouts: 'Goûts à rechercher', decouvrir: 'À explorer', completer: 'Peu présents dans votre collection' };
const fiche = (id: string) => `/gestion/collection?fiche=${id}`;

/**
 * « Demander une suggestion » (décisions 0071, 0085 et 0087) : un seul geste. Avec l'IA, des bouteilles précises hors de la
 * collection, puis leurs prix ; toujours, les pistes locales du profil, sans référence extérieure.
 */
export function SuggestionPanel({ categories, type = '', onAnalyse }: { categories: { slug: string; name: string }[]; type?: string; onAnalyse: (p: Prefill) => void }) {
  const [request, setRequest] = useState('');
  const [category, setCategory] = useState(type);
  const [budget, setBudget] = useState('');
  const [approach, setApproach] = useState<Approach>('gouts');
  const [result, setResult] = useState<Suggestion | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const [ideas, setIdeas] = useState<Ideas | null>(null);
  const [check, setCheck] = useState<Budget | 'loading' | null>(null);
  /** Réponse affichée : la demande se résume, et se rouvre sans rien relancer. */
  const [folded, setFolded] = useState(false);
  const live = useLiveAi();
  const turn = useRef(0);
  /** Idées déjà montrées pour ces critères : redemander en propose d'autres. */
  const shown = useRef<string[]>([]);
  const criteria = () => ({ request: request.trim() || null, category: category || null, budget_chf: number(budget), approche: approach });
  /** Un critère changé rend la réponse affichée caduque ; aucun appel ne part tout seul. */
  const change = (apply: () => void) => {
    apply();
    turn.current++;
    shown.current = [];
    setIdeas(null);
    setCheck(null);
    setResult(null);
    setError(null);
  };
  /** Un budget illisible n'est jamais ignoré en silence. */
  const budgetError = () => {
    const b = number(budget);
    if (b === null || (Number.isFinite(b) && b > 0)) return false;
    setError('Budget illisible : indiquez un montant en francs, par exemple 80.');
    return true;
  };
  const prices = async (list: Suggested[], limit: number | null, mine: number) => {
    setCheck('loading');
    const verified = await requestJson<Budget>('POST', '/gestion/api/conseils/offre/budget', { names: list.map((i) => i.name), budget_chf: limit, category: category || null }).catch(
      (e: unknown): Budget => ({
        within: [],
        over: [],
        unverified: list.map((i) => ({ name: i.name, why: 'prix non vérifié' })),
        message: httpMessage(e, limit === null ? 'Les prix n’ont pas pu être cherchés.' : 'Les prix n’ont pas pu être vérifiés : aucune bouteille n’est proposée pour ce budget.'),
      }),
    );
    if (mine === turn.current) setCheck(verified);
  };
  /** Bouteilles précises : un appel d'IA, sur ce geste seulement. */
  const askAi = async (mine: number) => {
    const limit = number(budget);
    try {
      const r = await requestJson<Ideas>('POST', '/gestion/api/ia-directe/suggestion', { ...criteria(), ...(shown.current.length > 0 ? { deja: shown.current.slice(-12) } : {}) });
      if (mine !== turn.current) return;
      setIdeas(r);
      shown.current = [...shown.current, ...r.ideas.map((i) => i.name)];
      // Avec un budget, une bouteille n'est montrée qu'une fois son prix trouvé chez un marchand.
      if (limit !== null && r.ideas.length > 0) await prices(r.ideas, limit, mine);
    } catch (e) {
      if (mine === turn.current) setError(httpMessage(e, 'L’IA n’a pas pu proposer de bouteilles : voici les pistes de votre profil.'));
    } finally {
      live.refresh();
    }
  };
  const askLocal = async (mine: number) => {
    try {
      const r = await requestJson<{ suggestion: Suggestion }>('POST', '/gestion/api/conseils/suggestion', criteria());
      if (mine === turn.current) setResult(r.suggestion);
    } catch (e) {
      if (mine === turn.current) setError(httpMessage(e, 'Suggestion impossible.'));
    }
  };
  const submit = async () => {
    if (budgetError()) return;
    setBusy(true);
    setError(null);
    setResult(null);
    setIdeas(null);
    setCheck(null);
    const mine = ++turn.current;
    await Promise.all([askLocal(mine), live.active ? askAi(mine) : undefined]);
    setBusy(false);
    if (mine === turn.current) setFolded(true);
  };
  const limit = number(budget);
  const usable = ideas !== null && ideas.ideas.length > 0 && (limit === null || check === 'loading' || (check !== null && check.within.length > 0));
  const known = (name: string): Suggested => ideas?.ideas.find((x) => x.name === name) ?? { name, why: null, check: null };
  const card = (name: string, offer: PricedOffer | null = null, reason?: string) => {
    const i = known(name);
    return (
      <IdeaCard key={name} idea={i} badge={ideas?.basis === false && approach === 'gouts' ? undefined : BADGES[approach]} offer={offer} reason={reason} onAnalyse={() => onAnalyse({ name, category: categories.find((c) => c.name === i.type)?.slug ?? (category || null), offer })} />
    );
  };
  const link = (to: string, label: string) => (
    <a href={to} onClick={(e) => (e.preventDefault(), navigate(to))}>
      {label}
    </a>
  );

  return (
    <div className="plus-block" data-testid="suggestion">
      {folded && (
        <div className="offer-card offer-asked" data-testid="suggestion-resume">
          <p>
            <strong>{[APPROACHES.find((a) => a.key === approach)!.label, categories.find((c) => c.slug === category)?.name].filter(Boolean).join(' · ')}</strong>
            <span className="muted small">{[request.trim() && `« ${request.trim()} »`, limit !== null && `budget ${chf(limit)}`].filter(Boolean).join(' · ') || 'Sans autre précision'}</span>
          </p>
          <button type="button" className="link-button" onClick={() => setFolded(false)}>
            Modifier ma demande
          </button>
        </div>
      )}
      <h2 className="with-bow">
        <Icon name="bow" className="charles-bow" />
        Les suggestions de {CHARLES}
      </h2>
      <form
        hidden={folded}
        onSubmit={(e) => {
          e.preventDefault();
          void submit();
        }}
      >
        <fieldset className="advisor-modes approach-modes">
          <legend>Votre objectif</legend>
          {APPROACHES.map((a) => (
            <label key={a.key} className={`advisor-mode${approach === a.key ? ' on' : ''}`}>
              <input type="radio" name="approche" value={a.key} checked={approach === a.key} onChange={() => change(() => setApproach(a.key))} />
              <span>
                <span className="advisor-mode-name">{a.label}</span>
                <span className="muted small">{a.help}</span>
              </span>
            </label>
          ))}
        </fieldset>
        <label className="field">
          <span>Ce que vous cherchez (facultatif)</span>
          <textarea rows={2} maxLength={500} value={request} onChange={(e) => change(() => setRequest(e.target.value))} placeholder="Un cadeau, un rhum pour l’apéritif…" />
        </label>
        <div className="idea-criteria">
        <label className="field">
          <span>Type de spiritueux</span>
          <select value={category} onChange={(e) => change(() => setCategory(e.target.value))}>
            <option value="">Tous</option>
            {categories.map((c) => (
              <option key={c.slug} value={c.slug}>
                {c.name}
              </option>
            ))}
          </select>
        </label>
        <label className="field">
          <span>Budget (CHF, facultatif)</span>
          <input inputMode="decimal" value={budget} onChange={(e) => change(() => setBudget(e.target.value))} />
        </label>
        </div>
        <button className="btn btn-primary" type="submit" disabled={busy}>
          {ideas?.ideas.length ? 'Proposer d’autres bouteilles' : 'Trouver des bouteilles'}
        </button>
        <p className="muted small">Le budget est un plafond : seuls les prix trouvés et compatibles sont retenus.</p>
        {live.active && <p className="muted small">Un appel d’IA au plus. Vos bouteilles ne lui sont pas transmises : celles que vous avez déjà sont écartées ici.</p>}
        <LiveAiNote state={live.state} />
      </form>
      {error && <p role="alert">{error}</p>}
      {busy && ideas === null && <p className="muted" role="status">{live.active ? 'Recherche de bouteilles…' : 'Un instant…'}</p>}
      {ideas && (
        <div className="advice-result" role="status" data-testid="idees-ia">
          {ideas.message ? (
            <p className="muted">{ideas.message}</p>
          ) : (
            <>
              <p className="muted small">{ideas.source}</p>
              {ideas.basis_note && <p className="muted small">{ideas.basis_note}</p>}
              {!!ideas.owned && (
                <p className="muted small" data-testid="idees-possedees">
                  {ideas.owned > 1 ? `${ideas.owned} autres bouteilles écartées : vous les avez déjà.` : 'Une autre bouteille écartée : vous l’avez déjà.'}
                </p>
              )}
              {check === null && <ul className="idea-cards">{ideas.ideas.map((i) => card(i.name))}</ul>}
              {check === null && live.state?.web && (
                <button type="button" className="btn" disabled={busy} onClick={() => void prices(ideas.ideas, null, turn.current)}>
                  Chercher les prix
                </button>
              )}
              {check === 'loading' && <p className="muted">Recherche des prix chez les marchands…</p>}
              {check !== null && check !== 'loading' && number(budget) === null && (
                <>
                  {check.message && <p className="muted small">{check.message}</p>}
                  <ul className="idea-cards">
                    {ideas.ideas.map((i) => card(i.name, check.within.find((w) => w.name === i.name)?.offer, check.unverified.find((u) => u.name === i.name)?.why))}
                  </ul>
                </>
              )}
              {check !== null && check !== 'loading' && number(budget) !== null && (
                <>
                  <p data-testid="idees-compte">
                    <strong>
                      {check.within.length} sur {check.within.length + check.over.length + check.unverified.length}
                    </strong>{' '}
                    dans votre budget de <span className="amount">{chf(number(budget)!)}</span>
                    {check.within.some((w) => w.offer.delivery_chf === null) && ', livraison à vérifier'}.
                  </p>
                  {check.message && <p className={check.within.length > 0 ? 'muted small' : undefined}>{check.message}</p>}
                  {check.within.length > 0 && (
                    <ul className="idea-cards" data-testid="idees-budget">
                      {check.within.map((w) => card(w.name, w.offer))}
                    </ul>
                  )}
                  {check.within.length === 0 && (
                    <p>
                      Aucune bouteille trouvée avec un prix vérifié dans ce budget. Changez le budget, le type ou l’objectif.
                    </p>
                  )}
                </>
              )}
            </>
          )}
        </div>
      )}
      {folded && usable && check !== 'loading' && (
        <button type="button" className="btn fiche-wide" disabled={busy} onClick={() => void submit()}>
          Proposer d’autres bouteilles
        </button>
      )}
      {/* Repli seulement : sans IA, sans bouteille proposée, ou sans prix compatible (décision 0097). */}
      {result && !busy && !usable && (
        <section className="advice-result offer-card" aria-labelledby="pistes-titre" data-testid="pistes">
          <h3 id="pistes-titre">Pistes de votre profil, sans IA</h3>
          <p className="muted small">
            {result.basis_note} Fiabilité : {result.confidence}.
          </p>
          <h4>{TITLES[result.approach]}</h4>
          {result.seek.length ? (
            <ul>
              {result.seek.map((x) => (
                <li key={x}>{x}</li>
              ))}
            </ul>
          ) : (
            <p className="muted">{result.approach === 'completer' ? 'Rien à compléter avec certitude : précisez un type ou essayez une autre approche.' : result.approach === 'decouvrir' ? 'Votre collection couvre déjà tous les styles connus ici.' : 'Pas encore de tendance nette dans ce que vous appréciez : précisez votre demande ou essayez « Découvrir autre chose ».'}</p>
          )}
          {result.avoid.length > 0 && (
            <>
              <h4>Plutôt à éviter</h4>
              <ul>
                {result.avoid.map((x) => (
                  <li key={x}>{x}</li>
                ))}
              </ul>
            </>
          )}
          {result.references.length > 0 && (
            <p>
              <strong>Vos repères :</strong>{' '}
              {result.references.map((r, i) => (
                <span key={r.id}>
                  {i > 0 && ', '}
                  {link(fiche(r.id), `${r.name}${r.score !== null ? ` (${r.score}/100)` : ''}`)}
                </span>
              ))}
            </p>
          )}
          <h4>Déjà dans votre liste d’envies</h4>
          {result.wishes.length ? (
            <ul>
              {result.wishes.map((w) => (
                <li key={w.id}>
                  {w.name}
                  {w.price_chf !== null && <> · <span className="amount">{chf(w.price_chf)}</span> vus</>}
                  {w.price_chf === null && result.budget_chf !== null && <span className="muted small"> · prix non noté, budget non vérifié</span>}
                </li>
              ))}
            </ul>
          ) : (
            <p className="muted">Aucune envie notée ne correspond.</p>
          )}
          <p className="muted small">{result.limits}</p>
          <p className="muted small">{link('/gestion/sommelier/envies', 'Voir ma liste d’envies')}</p>
        </section>
      )}
    </div>
  );
}
