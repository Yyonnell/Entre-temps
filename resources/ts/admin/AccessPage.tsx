import { useEffect, useState } from 'react';
import { requestJson } from '../shared/http';
import { BarQr } from './BarQr';
import { explain } from './collection/api';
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

const fmt = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('fr-CH') : '—');

/**
 * Accès à la carte (direction artistique du 01.01, décision 0103) : un seul QR, celui du bar, et son lien. Aucun autre accès ne se
 * crée ici ; ceux qui existent encore continuent de fonctionner, sont signalés, et ne s'arrêtent que sur un geste confirmé.
 */
export function AccessPage() {
  const [links, setLinks] = useState<CardLink[] | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  // Adresse révélée après confirmation récente, seulement si la copie est refusée par le navigateur (jamais dans la liste).
  const [url, setUrl] = useState<{ id: string; url: string } | null>(null);

  useEffect(() => {
    let cancelled = false;
    requestJson<{ links: CardLink[] }>('GET', '/gestion/api/card-links')
      .then((data) => {
        if (!cancelled) setLinks(data.links);
      })
      .catch(() => {
        if (!cancelled) setError('Impossible de charger l’accès à la carte.');
      });
    return () => {
      cancelled = true;
    };
  }, [reloadKey]);

  const act = async (fn: () => Promise<unknown>, done: string | null = null) => {
    setError(null);
    setNotice(null);
    setBusy(true);
    try {
      await fn();
      if (done) setNotice(done);
    } catch (e) {
      // La confirmation d'identité se fait sur place (ConfirmIdentity), puis l'action reprend d'elle-même.
      setError(explain(e));
    } finally {
      setBusy(false);
    }
    setReloadKey((k) => k + 1);
  };

  const bar = links?.find((l) => l.active && l.bar);
  const others = links?.filter((l) => l.active && !l.bar) ?? [];
  const revoked = links?.filter((l) => !l.active) ?? [];

  const copy = (link: CardLink) =>
    act(async () => {
      const found = url?.id === link.id ? url.url : (await requestJson<{ url: string }>('GET', `/gestion/api/card-links/${link.id}/url`)).url;
      try {
        await navigator.clipboard.writeText(found);
        setNotice('Lien de la carte copié.');
      } catch {
        setUrl({ id: link.id, url: found });
        setNotice('Copie impossible ici : sélectionnez l’adresse affichée.');
      }
    });
  const renew = (link: CardLink) => {
    if (!window.confirm('Renouveler le lien et le QR ? L’ancien lien et le QR imprimé cesseront de fonctionner : il faudra réimprimer et repartager le nouveau.')) return;
    void act(() => requestJson('POST', `/gestion/api/card-links/${link.id}/renew`), 'Accès renouvelé : imprimez le nouveau QR et partagez le nouveau lien.');
  };
  const revoke = (link: CardLink) => {
    if (!window.confirm(`Révoquer « ${link.label} » ? Toutes les personnes qui l’utilisent perdront l’accès immédiatement.`)) return;
    void act(() => requestJson('POST', `/gestion/api/card-links/${link.id}/revoke`), `« ${link.label} » est révoqué.`);
  };

  return (
    <section aria-labelledby="acces-titre" className="access settings">
      <h1 id="acces-titre" className="card-title">
        Accès à la <span>carte</span>
      </h1>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {notice && (
        <p className="notice" role="status">
          {notice}
        </p>
      )}
      {links === null && !error && <p>Chargement…</p>}
      {bar && (
        <>
          <BarQr key={bar.id} onCopy={busy ? undefined : () => void copy(bar)}>
            {url?.id === bar.id && (
              <p className="url" data-testid="card-link-url">
                {url.url}
              </p>
            )}
          </BarQr>
          <section className="offer-card" aria-labelledby="renouveler-titre">
            <h2 id="renouveler-titre">Renouveler l’accès</h2>
            <p className="muted">L’ancien lien et le QR imprimé ne fonctionneront plus : il faudra les remplacer. Une confirmation de sécurité est nécessaire.</p>
            <button className="btn ia-wide" type="button" disabled={busy} onClick={() => renew(bar)}>
              Renouveler le lien et le QR
            </button>
            <details>
              <summary>Lien ou QR compromis ?</summary>
              <p className="muted">Renouveler suffit le plus souvent. Révoquer ferme la carte à tout le monde, sans la remplacer, jusqu’à la création d’un nouvel accès.</p>
              <button className="link-button danger-link" type="button" disabled={busy} onClick={() => revoke(bar)}>
                Révoquer l’accès sans le remplacer
              </button>
            </details>
          </section>
        </>
      )}
      {links !== null && !bar && (
        <section className="offer-card" data-testid="qr-bar-a-designer">
          <h2>QR code du bar</h2>
          <p className="muted">
            {others.length > 0 ? 'Aucun QR du bar n’est désigné : choisissez-le parmi vos accès existants, ci-dessous.' : 'Aucun accès actif : la carte est fermée aux invités.'}
          </p>
          {others.length === 0 && (
            <button className="btn btn-primary ia-wide" type="button" disabled={busy} onClick={() => void act(() => requestJson('POST', '/gestion/api/card-links', { label: 'QR du bar', bar: true }), 'Accès créé.')}>
              Créer l’accès à la carte
            </button>
          )}
        </section>
      )}
      {others.length > 0 && (
        <details className="offer-card advice-more" open={!bar} data-testid="autres-acces">
          <summary>
            {count(others.length, 'autre accès encore actif', 'autres accès encore actifs')}
          </summary>
          <p className="muted">Créés auparavant, ces liens fonctionnent toujours. Rien n’est coupé automatiquement : gardez-les, ou révoquez ceux qui ne servent plus.</p>
          <ul className="card-list">
            {others.map((link) => (
              <li key={link.id} data-testid="card-link">
                <strong>{link.label}</strong>
                <span className="muted small">
                  {count(link.sessions, 'session')} · créé le {fmt(link.createdAt)}
                </span>
                <div className="reference-actions">
                  {!bar && (
                    <button className="btn" type="button" disabled={busy} onClick={() => void act(() => requestJson('POST', `/gestion/api/card-links/${link.id}/bar`), `« ${link.label} » est le QR du bar.`)}>
                      Choisir comme QR du bar
                    </button>
                  )}
                  <button className="link-button danger-link" type="button" disabled={busy} aria-label={`Révoquer ${link.label}`} onClick={() => revoke(link)}>
                    Révoquer
                  </button>
                </div>
              </li>
            ))}
          </ul>
        </details>
      )}
      {revoked.length > 0 && (
        <details className="offer-card advice-more" data-testid="acces-revoques">
          <summary>Accès révoqués ({revoked.length})</summary>
          <ul className="card-list">
            {revoked.map((link) => (
              <li key={link.id} data-testid="card-link">
                <strong>{link.label}</strong>
                <span className="muted small">
                  Révoqué le {fmt(link.revokedAt)} · créé le {fmt(link.createdAt)}
                </span>
              </li>
            ))}
          </ul>
        </details>
      )}
    </section>
  );
}
