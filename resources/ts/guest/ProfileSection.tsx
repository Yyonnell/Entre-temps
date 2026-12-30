import { useEffect, useState } from 'react';
import { LEVEL_LABELS, type Level } from './advisor';
import { Radar } from '../shared/Radar';
import type { RefItem } from './types';
import { isGuestChanged, notebookData, notebookError, profileCorrections, type Correction, type EnabledProfile, type GuestProfile } from './notebook';

const CONFIDENCE: Record<string, string> = {
  bonne: 'confiance bonne',
  moyenne: 'confiance moyenne',
  faible: 'confiance faible',
};

/**
 * Profil gustatif (décision 0061) : actif par défaut, déduit des appréciations et présenté comme une suggestion, avec
 * les références qui la justifient. L'invité peut corriger chaque déduction sans que ses notes changent, couper le
 * partage avec les hôtes, ou le désactiver (les corrections sont oubliées).
 */
export function ProfileSection({
  ownerRef,
  revision,
  types,
  onStale,
  onChange,
}: {
  ownerRef: string;
  revision: unknown;
  /** Types de spiritueux de la carte. */
  types: RefItem[];
  onStale: () => void;
  /** Activation, désactivation ou correction : « Me conseiller » cesse d'utiliser le profil lu avant. */
  onChange: () => void;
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

  const save = async (enabled: boolean, shared: boolean, corrections: Record<string, Correction> = {}) => {
    setBusy(true);
    setMessage(null);
    try {
      // Le conseil cesse d'utiliser l'ancien profil dès l'envoi, puis relit le nouveau.
      onChange();
      const data = await notebookData.saveProfile(ownerRef, enabled, shared, corrections);
      setProfile({ owner: ownerRef, data });
      onChange();
    } catch (e) {
      setMessage(notebookError(e));
      if (isGuestChanged(e)) onStale();
    } finally {
      setBusy(false);
    }
  };

  const correct = (key: string, value: string) => {
    if (!current?.enabled) return;
    const next = profileCorrections(current);
    if (value === '') delete next[key];
    else next[key] = value === 'ignore' ? 'ignore' : (Number(value) as Correction);
    void save(true, current.shared, next);
  };

  return (
    <div className="carnet-profile">
      {current === null ? (
        <p className="muted">{message ?? 'Chargement…'}</p>
      ) : !current.enabled ? (
        <>
          <p className="muted">
            Déduit de tes avis, il aide « Me conseiller » à te proposer des bouteilles proches de tes goûts. Une fois activé, il est visible de tes hôtes ;
            tu peux ensuite couper ce partage.
          </p>
          <button className="btn" type="button" disabled={busy} onClick={() => void save(true, true)}>
            Activer mon profil gustatif
          </button>
        </>
      ) : (
        <>
          <label className="profile-share">
            <input type="checkbox" checked={current.shared} disabled={busy} onChange={(e) => void save(true, e.target.checked, profileCorrections(current))} />
            <span>
              Partager mon profil avec mes hôtes
              <small className="muted">Sans tes souvenirs privés ni tes avis anonymes. Les autres invités ne le voient jamais.</small>
            </span>
          </label>
          <label className="field">
            <span>Type de spiritueux</span>
            <select value={type} onChange={(e) => (setMessage(null), setType(e.target.value))}>
              <option value="">Tous</option>
              {[...types, ...current.types.filter((t) => !types.some((k) => k.key === t.key))].map((t) => (
                <option key={t.key} value={t.key}>
                  {t.label}
                </option>
              ))}
            </select>
          </label>
          {type === '' ? (
            <Tastes profile={current} busy={busy} correct={correct} />
          ) : viewed ? (
            <Tastes profile={viewed} busy={busy} />
          ) : (
            message === null && <p className="muted">Chargement…</p>
          )}
          {type === '' && Object.keys(profileCorrections(current)).length > 0 && (
            <button className="btn" type="button" disabled={busy} onClick={() => void save(true, current.shared)}>
              Réinitialiser mes corrections
            </button>
          )}
          <button className="btn" type="button" disabled={busy} onClick={() => void save(false, current.shared)}>
            Désactiver mon profil gustatif
          </button>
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

/** Ce qui se déduit des avis, tous types confondus ou pour un seul ; sans `correct`, à lire seulement. */
function Tastes({ profile, busy, correct }: { profile: EnabledProfile; busy: boolean; correct?: (key: string, value: string) => void }) {
  const rated = profile.basis.liked + profile.basis.disliked;
  const few = profile.type !== undefined && rated < profile.type.min;
  return (
    <>
      <p className="muted">
        {profile.basis.tastings} dégustation{profile.basis.tastings > 1 ? 's' : ''}
        {profile.type ? ` de type ${profile.type.label}` : ''}.
        {!few && (
          <>
            {' '}
            Une suggestion, pas une vérité : déduite de {profile.basis.liked} bouteille{profile.basis.liked > 1 ? 's' : ''} appréciée{profile.basis.liked > 1 ? 's' : ''} et{' '}
            {profile.basis.disliked} moins appréciée{profile.basis.disliked > 1 ? 's' : ''}
            {profile.basis.unrated
              ? ` ; ${profile.basis.unrated} dégustée${profile.basis.unrated > 1 ? 's' : ''} sans avis, non prise${profile.basis.unrated > 1 ? 's' : ''} en compte`
              : ''}{' '}
            ({CONFIDENCE[profile.confidence] ?? profile.confidence}).
          </>
        )}
      </p>
      {few ? (
        <p className="notice" role="status" data-testid="profile-few">
          Pas encore assez d’avis pour un profil {profile.type!.label} : {rated} bouteille{rated > 1 ? 's' : ''} appréciée{rated > 1 ? 's' : ''} ou moins appréciée{rated > 1 ? 's' : ''}, il en faut {profile.type!.min}.
        </p>
      ) : profile.axes.length === 0 ? (
        <p className="muted" data-testid="profile-empty">
          Pas encore assez d’appréciations notées : donne un avis à tes prochaines dégustations.
        </p>
      ) : (
        <>
          <Radar points={profile.axes.filter((a) => a.effective !== null).map((a) => ({ key: a.key, label: a.label, value: a.effective! }))} />
          <ul className="profile-axes">
            {profile.axes.map((a) => (
              <li key={a.key} data-testid="profile-axis">
                <label htmlFor={`profil-${a.key}`}>
                  <strong>{a.label}</strong>{' '}
                  <span className="muted">
                    {a.suggested ? `déduit : ${LEVEL_LABELS[a.suggested as Level].toLowerCase()}` : 'pas de déduction'}
                    {a.trend === 'up' ? ', plus marqué dans ce que tu apprécies' : a.trend === 'down' ? ', plus discret dans ce que tu apprécies' : ''} (
                    {CONFIDENCE[a.confidence] ?? a.confidence})
                  </span>
                </label>
                {a.effective !== null && (
                  <span
                    className="scale"
                    role="meter"
                    aria-valuemin={0}
                    aria-valuemax={5}
                    aria-valuenow={a.effective}
                    aria-label={a.label}
                    aria-valuetext={LEVEL_LABELS[a.effective as Level]}
                  >
                    {[1, 2, 3, 4, 5].map((i) => (
                      <span key={i} className={i <= a.effective! ? 'on' : ''} />
                    ))}
                  </span>
                )}
                {correct ? (
                  <select
                    id={`profil-${a.key}`}
                    value={a.correction === null ? '' : String(a.correction)}
                    disabled={busy}
                    onChange={(e) => correct(a.key, e.target.value)}
                  >
                    <option value="">{a.suggested ? 'Garder la déduction' : 'Sans préférence'}</option>
                    {([1, 2, 3, 4, 5] as Level[]).map((l) => (
                      <option key={l} value={l}>
                        Corriger : {LEVEL_LABELS[l].toLowerCase()}
                      </option>
                    ))}
                    <option value="ignore">Ne pas en tenir compte</option>
                  </select>
                ) : (
                  a.correction !== null && (
                    <p className="muted profile-why">{a.correction === 'ignore' ? 'Tu as choisi de ne pas en tenir compte' : 'Ta correction'}, pour tous les types.</p>
                  )
                )}
                <p className="muted profile-why">
                  {a.liked.length > 0 && <>Appréciées : {a.liked.join(', ')}. </>}
                  {a.disliked.length > 0 && <>Moins appréciées : {a.disliked.join(', ')}.</>}
                </p>
              </li>
            ))}
          </ul>
        </>
      )}
      {!few && profile.families.liked.length > 0 && (
        <p>Arômes récurrents dans ce que tu apprécies : {profile.families.liked.map((f) => `${f.label} (${f.names.join(', ')})`).join(' ; ')}.</p>
      )}
      {!few && profile.families.disliked.length > 0 && (
        <p className="muted">Plutôt dans ce que tu apprécies moins : {profile.families.disliked.map((f) => f.label).join(', ')}.</p>
      )}
      {profile.perception.length > 0 && (
        <p className="muted" data-testid="profile-perception">
          {(['up', 'down'] as const)
            .map((side) => ({ side, labels: profile.perception.filter((p) => p.side === side).map((p) => p.label.toLowerCase()) }))
            .filter((g) => g.labels.length > 0)
            .map((g) => `Tu perçois ${g.side === 'up' ? 'plus' : 'moins'} que nos fiches : ${g.labels.join(', ')}.`)
            .join(' ')}
        </p>
      )}
      {!profile.type && profile.categories.length > 1 && <p className="muted">Types appréciés : {profile.categories.map((c) => `${c.name} (${c.count})`).join(', ')}.</p>}
    </>
  );
}
