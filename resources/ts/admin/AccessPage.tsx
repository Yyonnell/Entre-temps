import { useEffect, useState } from 'react';
import { HttpError, requestJson } from '../shared/http';
import { BarQr } from './BarQr';
import { ActionMenu } from './collection/ActionMenu';
import { count } from './ListTools';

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
  const [creating, setCreating] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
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
    setNotice(null);
    setBusy(true);
    try {
      await fn();
    } catch (e) {
      // 423 : confirmation récente (mot de passe + code) requise pour cette action.
      if (e instanceof HttpError && e.status === 423) {
        window.location.assign('/gestion/confirmer?retour=acces');
        return;
      }
      setError('L’action a échoué. Rechargez la page et réessayez.');
    } finally {
      setBusy(false);
    }
    setReloadKey((k) => k + 1);
  };

  /** Adresse révélée sous confirmation récente, puis copiée ; si le navigateur refuse la copie, elle reste affichée. */
  const copy = (link: CardLink) =>
    act(async () => {
      const url = urls[link.id] ?? (await requestJson<{ url: string }>('GET', `/gestion/api/card-links/${link.id}/url`)).url;
      try {
        await navigator.clipboard.writeText(url);
        setNotice(`Lien de « ${link.label} » copié.`);
      } catch {
        setUrls((current) => ({ ...current, [link.id]: url }));
        setNotice('Copie impossible ici : sélectionnez l’adresse affichée.');
      }
    });
  const reveal = (link: CardLink) =>
    act(async () => {
      const data = await requestJson<{ url: string }>('GET', `/gestion/api/card-links/${link.id}/url`);
      setUrls((current) => ({ ...current, [link.id]: data.url }));
    });

  const create = () =>
    act(async () => {
      await requestJson('POST', '/gestion/api/card-links', { label, bar: asBar });
      setCreating(false);
      setNotice(`Accès « ${label} » créé.`);
    });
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
  const active = links.filter((l) => l.active && l.id !== shown?.id);
  const revoked = links.filter((l) => !l.active);
  const menu = (link: CardLink) => (
    <ActionMenu
      label={`Autres actions : ${link.label}`}
      actions={[
        { label: 'Afficher l’adresse', disabled: busy, onClick: () => void reveal(link) },
        ...(link.bar ? [] : [{ label: 'Choisir comme QR du bar', disabled: busy, onClick: () => void designate(link) }]),
        { label: 'Renouveler', disabled: busy, onClick: () => renew(link) },
        { label: 'Révoquer', disabled: busy, onClick: () => revoke(link) },
      ]}
    />
  );
  const address = (link: CardLink) =>
    link.active &&
    urls[link.id] && (
      <p className="url" data-testid="card-link-url">
        {urls[link.id]}
      </p>
    );

  return (
    <section aria-labelledby="acces-titre" className="access">
      <h1 id="acces-titre">Accès à la carte invités</h1>
      {shown ? (
        <BarQr
          key={shown.id}
          id={shown.bar ? 'bar' : shown.id}
          label={shown.label}
          initial={!shown.bar}
          meta={
            <p className="muted small">
              <span className="badge">Actif</span> {shown.bar ? 'Accès principal' : 'Autre accès'} · {count(shown.sessions, 'session')} · créé le {fmt(shown.createdAt)}
            </p>
          }
          menu={menu(shown)}
          onCopy={busy ? undefined : () => void copy(shown)}
          onClose={shown.bar ? undefined : () => setChosen(null)}
        >
          {address(shown)}
        </BarQr>
      ) : (
        links.length > 0 && (
          <p className="notice" data-testid="qr-bar-a-designer">
            {active.length > 0 ? 'Aucun QR du bar désigné : choisissez-le dans le menu « … » d’un accès actif.' : 'Aucun accès actif : créez-en un pour ouvrir la carte.'}
          </p>
        )
      )}
      <p className="warning">Renouveler ou révoquer un accès coupe aussitôt toutes les personnes qui l’utilisent. Un QR renouvelé doit être réimprimé.</p>

      {error && <p className="error" role="alert">{error}</p>}
      {notice && <p className="notice" role="status">{notice}</p>}

      <button
        type="button"
        className="btn"
        aria-expanded={creating}
        onClick={() => {
          setCreating(!creating);
          setAsBar(!barLink);
          setLabel(barLink ? '' : 'QR du bar');
        }}
      >
        + Créer un nouvel accès
      </button>
      {creating && (
        <form
          className="list-card"
          onSubmit={(e) => {
            e.preventDefault();
            void create();
          }}
        >
          <div className="field">
            <label htmlFor="label">Nom du nouvel accès</label>
            <input id="label" value={label} maxLength={120} required onChange={(e) => setLabel(e.target.value)} />
          </div>
          <label className="check">
            <input type="checkbox" checked={asBar} onChange={(e) => setAsBar(e.target.checked)} />
            <span>
              En faire le QR du bar <span className="muted small">(affiché ici sans nouvelle confirmation{barLink && ', à la place de l’actuel, qui reste actif'})</span>
            </span>
          </label>
          <div>
            <button className="btn btn-primary" type="submit" disabled={busy}>
              Créer l’accès
            </button>
          </div>
        </form>
      )}

      {active.length > 0 && <h2>Autres accès actifs</h2>}
      <ul className="card-list">
        {active.map((link) => (
          <li key={link.id} className="list-card" data-testid="card-link">
            <div className="list-card-head">
              <p className="grow">
                <strong>{link.label}</strong>
                <span className="muted small">
                  Actif{link.bar && ' · QR du bar'} · {count(link.sessions, 'session')} · créé le {fmt(link.createdAt)}
                </span>
              </p>
              {menu(link)}
            </div>
            {address(link)}
            <div className="link-actions">
              <button
                className="btn"
                type="button"
                disabled={busy}
                onClick={() => {
                  if (!link.bar) return void showQr(link);
                  setChosen(null);
                  window.scrollTo({ top: 0 });
                }}
              >
                Afficher le QR
              </button>
              <button className="btn" type="button" disabled={busy} onClick={() => void copy(link)}>
                Copier le lien
              </button>
            </div>
          </li>
        ))}
      </ul>

      {revoked.length > 0 && (
        <details className="list-filters" data-testid="acces-revoques">
          <summary>Accès révoqués ({revoked.length})</summary>
          <ul className="card-list">
            {revoked.map((link) => (
              <li key={link.id} data-testid="card-link">
                <strong>{link.label}</strong>
                <p className="muted small">
                  Révoqué le {fmt(link.revokedAt)} · créé le {fmt(link.createdAt)}
                </p>
              </li>
            ))}
          </ul>
        </details>
      )}
    </section>
  );
}
