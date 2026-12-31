import { useEffect, useState } from 'react';
import { LEVEL_LABELS, type Level } from './advisor';
import { HttpError } from '../shared/http';
import { CHARLES } from '../shared/charles';
import { InsightView, Signature, TasteFrames } from '../shared/TasteAnalysis';
import { Radar } from '../shared/Radar';
import { tasteSummary } from './profile';
import type { RefItem } from './types';
import { isGuestChanged, notebookData, notebookError, profileCorrections, type Correction, type EnabledProfile, type GuestProfile } from './notebook';

/** Ce que l'activation change, dit avant et rappelé ensuite (décision 0094). */
const SEEN = 'Ton profil gustatif actif est visible par les hôtes, jamais par les autres invités.';

/**
 * Profil gustatif (décisions 0061 et 0094) : actif par défaut, déduit des appréciations et présenté comme une suggestion.
 * D'abord l'essentiel (synthèse, radar, échelles), puis les preuves et corrections, puis les réglages, repliés. L'invité
 * peut corriger chaque déduction sans que ses notes changent, ou le désactiver (les corrections sont oubliées).
 */
export function ProfileSection({
  ownerRef,
  revision,
  types,
  axes,
  onStale,
  onChange,
  onAdvise,
}: {
  ownerRef: string;
  revision: unknown;
  /** Types de spiritueux de la carte. */
  types: RefItem[];
  /** Tous les axes de la carte : ceux sans information restent dits inconnus. */
  axes: RefItem[];
  onStale: () => void;
  /** Activation, désactivation ou correction : « Me conseiller » cesse d'utiliser le profil lu avant. */
  onChange: () => void;
  /** Conseil avec ce profil, pour ce type (vide : tous). */
  onAdvise: (type: string) => void;
}) {
  const [profile, setProfile] = useState<{
    owner: string;
    data: GuestProfile;
  } | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const current = profile && profile.owner === ownerRef ? profile.data : null;

  useEffect(() => {
    let alive = true;
    notebookData
      .profile(ownerRef)
      .then((data) => alive && setProfile({ owner: ownerRef, data }))
      .catch((e) => {
        if (!alive) return;
        setMessage(notebookError(e));
        if (isGuestChanged(e)) onStale();
      });
    return () => {
      alive = false;
    };
  }, [ownerRef, revision, onStale]); // recalculé après chaque changement du carnet

  // Vue d'un seul type (décision 0082) : lue à part, elle ne change ni les avis, ni les corrections, ni le partage.
  const [type, setType] = useState('');
  const [view, setView] = useState<{ key: string; data: GuestProfile } | null>(null);
  const viewKey = `${ownerRef}:${type}`;
  const enabled = current?.enabled ?? false;
  useEffect(() => {
    if (type === '' || !enabled) return;
    let alive = true;
    notebookData
      .profile(ownerRef, type)
      .then((data) => {
        if (!alive) return;
        setMessage(null);
        setView({ key: `${ownerRef}:${type}`, data });
      })
      .catch((e) => {
        if (!alive) return;
        setMessage(notebookError(e));
        if (isGuestChanged(e)) onStale();
      });
    return () => {
      alive = false;
    };
  }, [ownerRef, type, enabled, profile, revision, onStale]);
  const viewed = type !== '' && view?.key === viewKey && view.data.enabled ? view.data : null;

  const save = async (enabled: boolean, corrections: Record<string, Correction> = {}, validate = false) => {
    setBusy(true);
    setMessage(null);
    try {
      // Le conseil cesse d'utiliser l'ancien profil dès l'envoi, puis relit le nouveau.
      onChange();
      const data = await notebookData.saveProfile(ownerRef, enabled, corrections, validate);
      setProfile({ owner: ownerRef, data });
      onChange();
    } catch (e) {
      setMessage(notebookError(e));
      if (isGuestChanged(e)) onStale();
    } finally {
      setBusy(false);
    }
  };

  /** À la demande seulement : le serveur décide du droit, garde l'analyse et rend le profil relu avec elle. */
  const [thinking, setThinking] = useState(false);
  const deepen = async () => {
    setThinking(true);
    setMessage(null);
    try {
      const data = await notebookData.analyse(ownerRef);
      setProfile({ owner: ownerRef, data });
      onChange();
    } catch (e) {
      // Le serveur dit pourquoi (indisponible, déjà en cours, limite du jour) : ses mots, pas ceux d'un envoi d'e-mail.
      setMessage(e instanceof HttpError && e.status !== 401 && !isGuestChanged(e) && typeof e.body.message === 'string' ? e.body.message : notebookError(e));
      if (isGuestChanged(e)) onStale();
    } finally {
      setThinking(false);
    }
  };

  const correct = (key: string, value: string) => {
    if (!current?.enabled) return;
    const next = profileCorrections(current);
    if (value === '') delete next[key];
    else next[key] = value === 'ignore' ? 'ignore' : (Number(value) as Correction);
    void save(true, next);
  };

  const corrected = Object.keys(profileCorrections(current ?? { enabled: false })).length > 0;
  const viewing = type === '' ? (current?.enabled ? current : null) : viewed;

  return (
    <div className="carnet-profile">
      {current === null ? (
        <p className="muted">{message ?? 'Chargement…'}</p>
      ) : !current.enabled ? (
        <>
          <p className="muted">Déduit de tes avis, il aide « Me conseiller » à te proposer des bouteilles proches de tes goûts. {SEEN}</p>
          <button className="btn btn-primary" type="button" disabled={busy} onClick={() => void save(true)}>
            Activer mon profil gustatif
          </button>
        </>
      ) : (
        <>
          <label className="field">
            <span>Type de spiritueux</span>
            <select value={type} onChange={(e) => (setMessage(null), setType(e.target.value))}>
              <option value="">Tous les spiritueux</option>
              {[...types, ...current.types.filter((t) => !types.some((k) => k.key === t.key))].map((t) => (
                <option key={t.key} value={t.key}>
                  {t.label}
                </option>
              ))}
            </select>
          </label>
          {!current.shared && (
            <div className="notice" data-testid="profil-prive">
              <p>Ce profil est resté privé. Le valider le rend visible par les hôtes, jamais par les autres invités.</p>
              <button className="btn" type="button" disabled={busy} onClick={() => void save(true, profileCorrections(current), true)}>
                Valider mon profil
              </button>
            </div>
          )}
          {viewing ? <Tastes key={type} profile={viewing} axes={axes} /> : message === null && <p className="muted">Chargement…</p>}
          {viewing && (
            <>
              {current.can_deepen && (
                <button className="btn" type="button" disabled={thinking || busy} data-testid="approfondir" onClick={() => void deepen()}>
                  {thinking ? `${CHARLES} lit ton profil…` : `${viewing.insight ? 'Actualiser' : 'Approfondir'} avec ${CHARLES}`}
                </button>
              )}
              <button className="btn btn-primary" type="button" onClick={() => onAdvise(types.some((t) => t.key === type) ? type : '')}>
                Me conseiller selon mes goûts
              </button>
              <details className="profile-fold" data-testid="profil-ajuster">
                <summary>Ajuster mes préférences</summary>
                <Adjust key={type} profile={viewing} axes={axes} busy={busy} correct={type === '' ? correct : undefined} onAll={() => setType('')} />
                {type === '' && corrected && (
                  <button className="btn" type="button" disabled={busy} onClick={() => void save(true)}>
                    Réinitialiser mes corrections
                  </button>
                )}
              </details>
            </>
          )}
          <details className="profile-fold" data-testid="profil-parametres">
            <summary>Paramètres</summary>
            <p className="muted small">Désactivé, ton profil n’est plus montré aux hôtes ni utilisé pour te conseiller. Tes corrections sont oubliées, tes avis restent.</p>
            <button className="btn" type="button" disabled={busy} onClick={() => void save(false)}>
              Désactiver mon profil gustatif
            </button>
          </details>
          {current.shared && <p className="muted small">{SEEN}</p>}
        </>
      )}
      {message && current !== null && (
        <p className="carnet-message" role="alert">
          {message}
        </p>
      )}
    </div>
  );
}

const count = (n: number, one: string, many = `${one}s`) => `${n} ${n > 1 ? many : one}`;
const list = (words: string[]) => (words.length < 2 ? words.join('') : `${words.slice(0, -1).join(', ')} et ${words.at(-1)}`);

const cap = (t: string) => t.charAt(0).toUpperCase() + t.slice(1);

/** Radar et huit échelles, puis « L'analyse de Charles » : signature, deux cadres, synthèse calculée, analyse gardée. */
function Tastes({ profile, axes }: { profile: EnabledProfile; axes: RefItem[] }) {
  const s = tasteSummary(profile);
  const known = new Map(profile.axes.map((a) => [a.key, a]));
  const typed = profile.type ? ` en ${profile.type.label}` : '';
  const names = (bottles: { name: string }[]) => (
    <span className="muted small">
      {bottles.slice(0, 3).map((b) => b.name).join(', ')}
      {bottles.length > 3 && ` et ${count(bottles.length - 3, 'autre')}`}
    </span>
  );
  // Sous le nombre d'avis nécessaire, rien n'est présenté comme un goût.
  const frame = (words: string[], aromas: { label: string }[], bottles: { name: string }[], title: string) =>
    s.building
      ? []
      : [
          words.length > 0 && <li key="axes">{cap(list(words))}</li>,
          aromas.length > 0 && <li key="aromes">Arômes : {aromas.map((f) => f.label.toLowerCase()).join(', ')}</li>,
          bottles.length > 0 && (
            <li key="bouteilles">
              {title} : {names(bottles)}
            </li>
          ),
        ].filter((x) => x !== false);
  return (
    <>
      {!s.hidden && (
        <>
          <Radar points={profile.axes.filter((a) => a.effective !== null).map((a) => ({ key: a.key, label: a.label, value: a.effective! }))} />
          <ul className="profile-scales" aria-label="Mes goûts par axe">
            {axes.map((axis) => {
              const a = known.get(axis.key);
              const level = a?.effective ?? null;
              return (
                <li key={axis.key} data-testid="profil-echelle">
                  <span>{axis.label}</span>
                  {level === null ? (
                    <span className="scale unknown" aria-hidden="true" />
                  ) : (
                    <span className="scale" role="meter" aria-valuemin={0} aria-valuemax={5} aria-valuenow={level} aria-label={axis.label} aria-valuetext={LEVEL_LABELS[level as Level]}>
                      {[1, 2, 3, 4, 5].map((i) => (
                        <span key={i} className={i <= level ? 'on' : ''} />
                      ))}
                    </span>
                  )}
                  <span className="muted small">{level !== null ? `${level} / 5` : a?.correction === 'ignore' ? 'Ignoré' : 'Inconnu'}</span>
                </li>
              );
            })}
          </ul>
        </>
      )}
      <section className="taste-analysis" aria-labelledby="analyse-titre">
        <h2 id="analyse-titre">L’analyse de {CHARLES}</h2>
        {!s.building && <Signature families={profile.families.liked} />}
        {!s.building && (
          <TasteFrames
            seek={frame(s.high, profile.families.liked, profile.liked, 'Tu as aimé')}
            watch={frame(s.low.map((w) => `${w} trop marqué`), profile.families.disliked, profile.disliked, 'Tu as moins aimé')}
          />
        )}
      <div className="profile-summary" data-testid={s.building ? 'profile-few' : 'profil-synthese'}>
        <strong>{s.building ? 'Profil en construction' : s.high.length > 0 ? `Tu vas vers ${list(s.high)}` : s.low.length > 0 ? `Tu préfères sans excès : ${list(s.low)} en retrait` : 'Des goûts équilibrés, sans dominante nette'}</strong>
        <p>
          {!s.building && s.high.length > 0 && s.low.length > 0 && `Plutôt en retrait : ${list(s.low)}. `}
          {s.mixed.length > 0 && `Avis partagés sur ${list(s.mixed)}. `}
          {s.judged === 0
            ? `Aucun avis marqué${typed} pour l’instant : donne une appréciation à tes prochaines dégustations.`
            : `${count(s.judged, 'avis ou favori pris', 'avis et favoris pris')} en compte${typed}${s.building && profile.type ? `, il en faut ${profile.type.min}` : ''}.`}
        </p>
        {s.judged > 0 && !s.building && <p className="muted small">Confiance {profile.confidence} : calculé à partir de tes avis, sans IA.</p>}
      </div>
        {profile.insight && <InsightView insight={profile.insight} tu />}
      </section>
    </>
  );
}

/** Corrections et preuves, axe par axe ; sans `correct`, à lire seulement : une correction vaut pour tous les types. */
function Adjust({ profile, axes, busy, correct, onAll }: { profile: EnabledProfile; axes: RefItem[]; busy: boolean; correct?: (key: string, value: string) => void; onAll: () => void }) {
  const missing = axes.filter((x) => !profile.axes.some((a) => a.key === x.key));
  return (
    <>
      <p className="muted small">
        {correct ? 'Une correction vaut pour tous les spiritueux et ne change aucun de tes avis.' : 'Les corrections valent pour tous les spiritueux.'}{' '}
        {!correct && (
          <button type="button" className="link" onClick={onAll}>
            Corriger pour tous les spiritueux
          </button>
        )}
      </p>
      {profile.axes.length === 0 ? (
        <p className="muted" data-testid="profile-empty">
          Rien à ajuster pour l’instant : aucune appréciation marquée sur une bouteille décrite.
        </p>
      ) : (
        <ul className="profile-axes">
          {profile.axes.map((a) => (
            <li key={a.key} data-testid="profile-axis">
              <label htmlFor={`profil-${a.key}`}>
                <strong>{a.label}</strong>{' '}
                <span className="muted small">
                  {a.suggested ? `déduit : ${LEVEL_LABELS[a.suggested as Level].toLowerCase()}, confiance ${a.confidence}` : 'pas de déduction'}
                  {a.refined != null && a.correction === null ? `, précisé par ${CHARLES} : ${LEVEL_LABELS[a.refined as Level].toLowerCase()}` : ''}
                  {a.trend === 'up' ? ', plus marqué dans ce que tu apprécies' : a.trend === 'down' ? ', plus discret dans ce que tu apprécies' : ''}
                </span>
              </label>
              {correct ? (
                <select id={`profil-${a.key}`} value={a.correction === null ? '' : String(a.correction)} disabled={busy} onChange={(e) => correct(a.key, e.target.value)}>
                  <option value="">{a.suggested ? 'Garder la déduction' : 'Sans préférence'}</option>
                  {([1, 2, 3, 4, 5] as Level[]).map((l) => (
                    <option key={l} value={l}>
                      Corriger : {LEVEL_LABELS[l].toLowerCase()}
                    </option>
                  ))}
                  <option value="ignore">Ne pas en tenir compte</option>
                </select>
              ) : (
                a.correction !== null && <p className="muted profile-why">{a.correction === 'ignore' ? 'Tu as choisi de ne pas en tenir compte' : 'Ta correction'}, pour tous les types.</p>
              )}
              <p className="muted profile-why">
                {a.liked.length > 0 && <>Appréciées : {a.liked.join(', ')}. </>}
                {a.disliked.length > 0 && <>Moins appréciées : {a.disliked.join(', ')}.</>}
              </p>
            </li>
          ))}
        </ul>
      )}
      {missing.length > 0 && profile.axes.length > 0 && <p className="muted small">Pas encore d’information : {missing.map((x) => x.label.toLowerCase()).join(', ')}.</p>}
      {profile.basis.unrated > 0 && <p className="muted small">{count(profile.basis.unrated, 'bouteille dégustée sans note, non prise', 'bouteilles dégustées sans note, non prises')} en compte.</p>}
      {profile.perception.length > 0 && (
        <p className="muted small" data-testid="profile-perception">
          {(['up', 'down'] as const)
            .map((side) => ({ side, labels: profile.perception.filter((p) => p.side === side).map((p) => p.label.toLowerCase()) }))
            .filter((g) => g.labels.length > 0)
            .map((g) => `Tu perçois ${g.side === 'up' ? 'plus' : 'moins'} que nos fiches : ${g.labels.join(', ')}.`)
            .join(' ')}
        </p>
      )}
      {!profile.type && profile.categories.length > 1 && <p className="muted small">Types appréciés : {profile.categories.map((c) => `${c.name} (${c.count})`).join(', ')}.</p>}
    </>
  );
}
