import { useEffect, useState } from 'react';
import { HttpError, requestJson } from '../shared/http';
import { BarQr } from './BarQr';

interface CardLink {
  id: string;
  label: string;
  active: boolean;
  bar: boolean;
  createdAt: string | null;
  revokedAt: string | null;
  sessions: number;
}

const dateFormat = new Intl.DateTimeFormat('fr-CH', { dateStyle: 'medium', timeStyle: 'short' });
const fmt = (iso: string | null) => (iso ? dateFormat.format(new Date(iso)) : '—');

export function AccessPage() {
  const [links, setLinks] = useState<CardLink[]>([]);
  const [label, setLabel] = useState('QR du bar');
  const [error, setError] = useState<string | null>(null);

  const [reloadKey, setReloadKey] = useState(0);
  // Autre QR demandé explicitement (confirmation récente) ; sinon seul le QR du bar désigné s'affiche.
  const [chosen, setChosen] = useState<string | null>(null);
  const [asBar, setAsBar] = useState(true);
  // URL complètes révélées après confirmation récente (jamais présentes dans la liste).
  const [urls, setUrls] = useState<Record<string, string>>({});

  useEffect(() => {
    let cancelled = false;
    requestJson<{ links: CardLink[] }>('GET', '/gestion/api/card-links')
      .then((data) => {
        if (!cancelled) setLinks(data.links);
      })
      .catch(() => {
        if (!cancelled) setError('Impossible de charger les liens.');
      });
    return () => {
      cancelled = true;
    };
  }, [reloadKey]);

  const barLink = links.find((l) => l.active && l.bar);

  const act = async (fn: () => Promise<unknown>) => {
    setError(null);
    try {
      await fn();
    } catch (e) {
      // 423 : confirmation récente (mot de passe + code) requise pour cette action.
      if (e instanceof HttpError && e.status === 423) {
        window.location.assign('/gestion/confirmer?retour=acces');
        return;
      }
      setError('L’action a échoué. Rechargez la page et réessayez.');
    }
    setReloadKey((k) => k + 1);
  };

  const reveal = (link: CardLink) =>
    act(async () => {
      const data = await requestJson<{ url: string }>('GET', `/gestion/api/card-links/${link.id}/url`);
      setUrls((current) => ({ ...current, [link.id]: data.url }));
    });

  const copy = (url: string) => {
    void navigator.clipboard?.writeText(url).catch(() => setError('Copie impossible : sélectionnez l’adresse à la main.'));
  };

  const create = () => act(() => requestJson('POST', '/gestion/api/card-links', { label, bar: !barLink && asBar }));
  const designate = (link: CardLink) => act(() => requestJson('POST', `/gestion/api/card-links/${link.id}/bar`));

  const showQr = (link: CardLink) =>
    act(async () => {
      // Vérifie d'abord la confirmation récente : une image refusée ne dirait pas quoi faire.
      const r = await fetch(`/gestion/api/card-links/${link.id}/qr.svg`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
      if (!r.ok) throw new HttpError(r.status, 'qr');
      setChosen(link.id);
      window.scrollTo({ top: 0 });
    });

  const revoke = (link: CardLink) => {
    if (!window.confirm(`Révoquer « ${link.label} » ? Toutes les personnes qui l’utilisent perdront l’accès immédiatement.`)) return;
    void act(() => requestJson('POST', `/gestion/api/card-links/${link.id}/revoke`));
  };

  const renew = (link: CardLink) => {
    if (!window.confirm(`Renouveler « ${link.label} » ? L’ancien lien et l’ancien QR cesseront de fonctionner : il faudra réimprimer ou repartager le nouveau.`)) return;
    void act(() => requestJson('POST', `/gestion/api/card-links/${link.id}/renew`));
  };

  const other = links.find((l) => l.active && l.id === chosen && !l.bar);
  const shown = other ?? barLink;

  return (
    <section aria-labelledby="acces-titre">
      <h1 id="acces-titre">Carte invités</h1>
      {shown ? (
        <BarQr key={shown.id} id={shown.bar ? 'bar' : shown.id} label={shown.label} />
      ) : (
        links.some((l) => l.active) && <p data-testid="qr-bar-a-designer">Choisissez le QR du bar dans la liste : il s’affichera ici d’un geste, en grand.</p>
      )}
      <p className="warning">
        Un lien reste valable tant que vous ne le révoquez pas : le QR imprimé peut rester au bar. Révoquer ou renouveler coupe
        immédiatement l’accès de tous ceux qui l’utilisent ; un QR renouvelé doit être réimprimé.
      </p>

      <form
        className="link-row"
        onSubmit={(e) => {
          e.preventDefault();
          void create();
        }}
      >
        <div className="field">
          <label htmlFor="label">Nom du nouveau lien</label>
          <input id="label" value={label} maxLength={120} required onChange={(e) => setLabel(e.target.value)} />
        </div>
        {!barLink && (
          <label className="check">
            <input type="checkbox" checked={asBar} onChange={(e) => setAsBar(e.target.checked)} />
            C’est le QR du bar (affiché ici sans nouvelle confirmation)
          </label>
        )}
        <div>
          <button className="btn btn-primary" type="submit">Créer un lien</button>
        </div>
      </form>

      {error && <p className="error" role="alert">{error}</p>}

      {links.map((link) => (
        <article key={link.id} className={`link-row${link.active ? '' : ' revoked'}`} data-testid="card-link">
          <h2>
            {link.label} {link.bar && <span className="badge">QR du bar</span>}
          </h2>
          <p className="muted">
            {link.active ? 'Actif' : `Révoqué le ${fmt(link.revokedAt)}`} · créé le {fmt(link.createdAt)} · {link.sessions} session(s)
          </p>
          {link.active && urls[link.id] && (
            <p className="url" data-testid="card-link-url">
              {urls[link.id]}
            </p>
          )}
          {link.active && (
            <div className="link-actions">
              {urls[link.id] ? (
                <button className="btn" type="button" onClick={() => copy(urls[link.id])}>Copier l’adresse</button>
              ) : (
                <button className="btn" type="button" onClick={() => void reveal(link)}>Afficher l’adresse</button>
              )}
              {link.id !== shown?.id && (
                <button
                  className="btn"
                  type="button"
                  onClick={() => {
                    if (!link.bar) return void showQr(link);
                    setChosen(null);
                    window.scrollTo({ top: 0 });
                  }}
                >
                  Afficher le QR
                </button>
              )}
              {!link.bar && (
                <button className="btn" type="button" onClick={() => void designate(link)}>
                  Choisir comme QR du bar
                </button>
              )}
              <button className="btn" type="button" onClick={() => renew(link)}>Renouveler</button>
              <button className="btn btn-danger" type="button" onClick={() => revoke(link)}>Révoquer</button>
            </div>
          )}
        </article>
      ))}
    </section>
  );
}
