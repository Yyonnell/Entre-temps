import { useEffect, useState } from 'react';
import { LEVEL_LABELS, type Level } from './advisor';
import { isGuestChanged, notebookData, notebookError, profileCorrections, type Correction, type GuestProfile } from './notebook';

const CONFIDENCE: Record<string, string> = {
    bonne: 'confiance bonne',
    moyenne: 'confiance moyenne',
    faible: 'confiance faible',
};

/**
 * Profil gustatif facultatif (lot 3d, CDC §5) : désactivé par défaut. Une fois activé, il est déduit de
 * vos appréciations et présenté comme une suggestion, avec les références qui la justifient ; vous pouvez
 * corriger chaque déduction sans que vos notes changent, ou le désactiver (les corrections sont oubliées).
 */
export function ProfileSection({ ownerRef, revision, onStale }: { ownerRef: string; revision: unknown; onStale: () => void }) {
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

    const save = async (enabled: boolean, corrections: Record<string, Correction> = {}) => {
        setBusy(true);
        setMessage(null);
        try {
            setProfile({
                owner: ownerRef,
                data: await notebookData.saveProfile(ownerRef, enabled, corrections),
            });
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
        void save(true, next);
    };

    return (
        <section className="carnet-profile" aria-labelledby="carnet-profil">
            <h2 id="carnet-profil">Mon profil gustatif</h2>
            {current === null ? (
                <p className="muted">{message ?? 'Chargement…'}</p>
            ) : !current.enabled ? (
                <>
                    <p className="muted">
                        Facultatif. Déduit de vos appréciations, il peut aider « Me conseiller » à vous proposer des bouteilles proches de vos goûts. Rien n’est
                        partagé avec les autres invités.
                    </p>
                    <button className="btn" type="button" disabled={busy} onClick={() => void save(true)}>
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
                    {current.axes.length === 0 ? (
                        <p className="muted" data-testid="profile-empty">
                            Pas encore assez d’appréciations notées : donnez un avis à vos prochaines dégustations.
                        </p>
                    ) : (
                        <ul className="profile-axes">
                            {current.axes.map((a) => (
                                <li key={a.key} data-testid="profile-axis">
                                    <label htmlFor={`profil-${a.key}`}>
                                        <strong>{a.label}</strong>{' '}
                                        <span className="muted">
                                            {a.suggested ? `déduit : ${LEVEL_LABELS[a.suggested as Level].toLowerCase()}` : 'pas de déduction'}
                                            {a.trend === 'up'
                                                ? ', plus marqué dans ce que vous appréciez'
                                                : a.trend === 'down'
                                                  ? ', plus discret dans ce que vous appréciez'
                                                  : ''}{' '}
                                            ({CONFIDENCE[a.confidence] ?? a.confidence})
                                        </span>
                                    </label>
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
                    )}
                    {current.families.liked.length > 0 && (
                        <p>
                            Arômes récurrents dans ce que vous appréciez : {current.families.liked.map((f) => `${f.label} (${f.names.join(', ')})`).join(' ; ')}
                            .
                        </p>
                    )}
                    {current.families.disliked.length > 0 && (
                        <p className="muted">Plutôt dans ce que vous appréciez moins : {current.families.disliked.map((f) => f.label).join(', ')}.</p>
                    )}
                    {current.categories.length > 1 && (
                        <p className="muted">Types appréciés : {current.categories.map((c) => `${c.name} (${c.count})`).join(', ')}.</p>
                    )}
                    <button className="btn" type="button" disabled={busy} onClick={() => void save(false)}>
                        Désactiver mon profil gustatif
                    </button>
                </>
            )}
            {message && current !== null && (
                <p className="carnet-message" role="alert">
                    {message}
                </p>
            )}
        </section>
    );
}
