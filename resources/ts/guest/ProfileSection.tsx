import { useEffect, useState } from 'react';
import { LEVEL_LABELS, type Level } from './advisor';
import { Radar } from '../shared/Radar';
import { isGuestChanged, notebookData, notebookError, profileCorrections, type Correction, type GuestProfile } from './notebook';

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
  onStale,
  onChange,
}: {
  ownerRef: string;
  revision: unknown;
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
          <p className="muted">
            Une suggestion, pas une vérité : déduite de {current.basis.liked} bouteille
            {current.basis.liked > 1 ? 's' : ''} appréciée
            {current.basis.liked > 1 ? 's' : ''} et {current.basis.disliked} moins appréciée
            {current.basis.disliked > 1 ? 's' : ''}
            {current.basis.unrated
              ? ` ; ${current.basis.unrated} dégustée${current.basis.unrated > 1 ? 's' : ''} sans avis, non prise${current.basis.unrated > 1 ? 's' : ''} en compte`
              : ''}{' '}
            ({CONFIDENCE[current.confidence] ?? current.confidence}
            ).
          </p>
          <label className="profile-share">
            <input type="checkbox" checked={current.shared} disabled={busy} onChange={(e) => void save(true, e.target.checked, profileCorrections(current))} />
            <span>
              Partager mon profil avec mes hôtes
              <small className="muted">Sans tes souvenirs privés ni tes avis anonymes. Les autres invités ne le voient jamais.</small>
            </span>
          </label>
          {current.axes.length === 0 ? (
            <p className="muted" data-testid="profile-empty">
              Pas encore assez d’appréciations notées : donne un avis à tes prochaines dégustations.
            </p>
          ) : (
            <>
              <Radar points={current.axes.filter((a) => a.effective !== null).map((a) => ({ key: a.key, label: a.label, value: a.effective! }))} />
              <ul className="profile-axes">
              {current.axes.map((a) => (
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
                  <p className="muted profile-why">
                    {a.liked.length > 0 && <>Appréciées : {a.liked.join(', ')}. </>}
                    {a.disliked.length > 0 && <>Moins appréciées : {a.disliked.join(', ')}.</>}
                  </p>
                </li>
              ))}
              </ul>
            </>
          )}
          {current.families.liked.length > 0 && (
            <p>Arômes récurrents dans ce que tu apprécies : {current.families.liked.map((f) => `${f.label} (${f.names.join(', ')})`).join(' ; ')}.</p>
          )}
          {current.families.disliked.length > 0 && (
            <p className="muted">Plutôt dans ce que tu apprécies moins : {current.families.disliked.map((f) => f.label).join(', ')}.</p>
          )}
          {current.perception.length > 0 && (
            <p className="muted" data-testid="profile-perception">
              {(['up', 'down'] as const)
                .map((side) => ({ side, labels: current.perception.filter((p) => p.side === side).map((p) => p.label.toLowerCase()) }))
                .filter((g) => g.labels.length > 0)
                .map((g) => `Tu perçois ${g.side === 'up' ? 'plus' : 'moins'} que nos fiches : ${g.labels.join(', ')}.`)
                .join(' ')}
            </p>
          )}
          {current.categories.length > 1 && <p className="muted">Types appréciés : {current.categories.map((c) => `${c.name} (${c.count})`).join(', ')}.</p>}
          {Object.keys(profileCorrections(current)).length > 0 && (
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
