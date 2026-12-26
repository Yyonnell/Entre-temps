import { useEffect, useState, type FormEvent } from 'react';
import { HttpError, requestJson } from '../../shared/http';
import { explain } from '../collection/api';

export interface ExportChoice {
  name: string;
  createdAt: string;
  complete: boolean;
}

interface Preview {
  created_at: string;
  complete: boolean;
  missing: number;
  files: number;
  skipped: number;
  currentMissing: number;
  aiPurge?: { jobs: number; proposals: number };
  token: string;
  tables: { table: string; label: string; current: number; restored: number }[];
}

interface Drill {
  at: string | null;
  ok: boolean;
  error: string | null;
  tables: number;
  rows: number;
  files: number;
  seconds: number;
}

interface LastRestore {
  at: string | null;
  source: string | null;
  restoredFrom: string | null;
  snapshot: string;
  snapshotAvailable: boolean;
}

type Source = { source: 'export'; id: string; label: string } | { source: 'upload'; id: string; label: string };

const base = '/gestion/api/restaurations';
const when = (iso: string) => new Date(iso).toLocaleString('fr-CH', { dateStyle: 'long', timeStyle: 'short' });

function csrf(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

/**
 * Plus › Sauvegarde › Restaurer une sauvegarde : remplace TOUTE la collection par une
 * sauvegarde (≠ import ETIF, qui ajoute des fiches). Étapes : choisir, contrôler (intégrité,
 * conséquences), confirmer (renforcée + « RESTAURER »). Sauvegarde préalable automatique et
 * retour arrière proposé ensuite.
 */
export function RestorePanel({ exports, onDone }: { exports: ExportChoice[]; onDone: () => void }) {
  const [strong, setStrong] = useState<boolean | null>(null);
  const [phrase, setPhrase] = useState('RESTAURER');
  const [last, setLast] = useState<LastRestore | null>(null);
  const [drill, setDrill] = useState<Drill | null | undefined>(undefined);
  const [source, setSource] = useState<Source | null>(null);
  const [password, setPassword] = useState('');
  const [preview, setPreview] = useState<Preview | null>(null);
  const [typed, setTyped] = useState('');
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);

  useEffect(() => {
    requestJson<{ last: LastRestore | null; drill: Drill | null; confirmation: string; strong: boolean }>('GET', `${base}/derniere`)
      .then((d) => {
        setStrong(d.strong);
        setPhrase(d.confirmation);
        setLast(d.last);
        setDrill(d.drill);
      })
      .catch((e: unknown) => setError(explain(e)));
  }, []);

  const confirmUrl = `/gestion/confirmer?retour=${encodeURIComponent('/gestion/sauvegarde')}&fort=1`;
  const reset = () => {
    setPreview(null);
    setTyped('');
    setError(null);
  };
  const choose = (s: Source | null) => {
    setSource(s);
    setDone(null);
    reset();
  };

  const upload = async (file: File | undefined) => {
    if (!file) return;
    choose(null);
    setBusy('Envoi de l’archive…');
    try {
      const body = new FormData();
      body.append('archive', file);
      const response = await fetch(`${base}/televersement`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf() },
        body,
      });
      const data = (await response.json().catch(() => ({}))) as Record<string, unknown>;
      if (!response.ok) throw new HttpError(response.status, typeof data.error === 'string' ? data.error : null, data);
      choose({ source: 'upload', id: String(data.token), label: file.name });
    } catch (e) {
      setError(e instanceof HttpError && e.status === 413 ? 'Archive trop volumineuse pour l’hébergement : utilisez un export présent sur l’hébergement.' : explain(e));
    } finally {
      setBusy(null);
    }
  };

  const check = async (e: FormEvent) => {
    e.preventDefault();
    if (!source) return;
    reset();
    setBusy('Contrôle de chaque table et de chaque fichier…');
    try {
      const r = await requestJson<{ preview: Preview }>('POST', `${base}/analyse`, { source: source.source, id: source.id, password });
      setPreview(r.preview);
    } catch (err) {
      setError(explain(err));
    } finally {
      setBusy(null);
    }
  };

  const apply = async () => {
    if (!source || !preview) return;
    setError(null);
    setBusy('Sauvegarde préalable, puis restauration et contrôle final… Ne fermez pas la page.');
    try {
      const r = await requestJson<{ snapshot: string; last: LastRestore }>('POST', base, {
        source: source.source,
        id: source.id,
        password,
        confirmation: typed,
        preview: preview.token,
      });
      setLast(r.last);
      setDone(`Sauvegarde du ${when(preview.created_at)} restaurée et contrôlée. L’état précédent est conservé dans une sauvegarde préalable (même mot de passe).`);
      setSource(null);
      setPassword('');
      reset();
      onDone();
    } catch (err) {
      if (err instanceof HttpError && err.status === 423) {
        window.location.assign(confirmUrl);
        return;
      }
      if (err instanceof HttpError && (err.status === 409 || err.status === 503) && typeof err.body.message === 'string') {
        // Aperçu périmé ou opération concurrente : rien n'a été modifié, il faut contrôler à nouveau.
        setPreview(null);
        setTyped('');
        setError(err.body.message);
        return;
      }
      setError(explain(err));
    } finally {
      setBusy(null);
    }
  };

  return (
    <section className="plus-block restore" aria-labelledby="restaurer-titre">
      <h2 id="restaurer-titre">Restaurer une sauvegarde</h2>
      <p className="muted">
        Remplace <strong>toute la collection</strong> (fiches, photos, notes, évaluations, achats, imports, réglages) par celle d’une sauvegarde.
        Votre compte, vos passkeys et les liens des invités sont conservés. Pour <em>ajouter</em> des fiches préparées par ChatGPT, utilisez
        plutôt <a href="/gestion/imports">Paramètres › Avancé › Imports (ETIF)</a>.
      </p>

      {done && (
        <p className="success" role="status">
          {done}
        </p>
      )}
      {drill !== undefined && (
        <p className="restore-drill" role="note">
          {drill === null ? (
            <>Aucun essai de restauration à blanc enregistré (commande <code>php artisan app:restore-drill</code>, prérequis de la mise en production).</>
          ) : drill.ok ? (
            <>
              Dernier essai de restauration à blanc réussi le {drill.at ? when(drill.at) : '—'} : {drill.tables} tables, {drill.rows} lignes et {drill.files} fichier(s)
              identiques, en {drill.seconds.toLocaleString('fr-CH')} s.
            </>
          ) : (
            <>
              Dernier essai de restauration à blanc en échec le {drill.at ? when(drill.at) : '—'} : {drill.error}
            </>
          )}
        </p>
      )}
      {last && (
        <div className="restore-last">
          <p>
            Dernière restauration : {last.at ? when(last.at) : '—'}
            {last.restoredFrom && <> (sauvegarde du {when(last.restoredFrom)})</>}.
          </p>
          {last.snapshotAvailable ? (
            <button
              className="btn"
              type="button"
              disabled={busy !== null}
              onClick={() => choose({ source: 'export', id: last.snapshot, label: 'Sauvegarde préalable (état d’avant la restauration)' })}
            >
              Revenir à l’état d’avant cette restauration…
            </button>
          ) : (
            <p className="muted small">La sauvegarde préalable n’est plus sur l’hébergement.</p>
          )}
        </div>
      )}

      {strong === false ? (
        <p>
          La restauration exige une confirmation renforcée (mot de passe et code de l’application d’authentification).{' '}
          <a className="btn" href={confirmUrl}>
            Confirmer mon identité
          </a>
        </p>
      ) : strong ? (
        <>
          <ol className="restore-steps">
            <li>
              <strong>Choisir la sauvegarde</strong>
              {exports.length > 0 && (
                <label className="field">
                  <span>Export présent sur l’hébergement</span>
                  <select
                    value={source?.source === 'export' ? source.id : ''}
                    onChange={(e) => {
                      const f = exports.find((x) => x.name === e.target.value);
                      choose(f ? { source: 'export', id: f.name, label: `Export du ${when(f.createdAt)}` } : null);
                    }}
                  >
                    <option value="">— Choisir —</option>
                    {exports.map((f) => (
                      <option key={f.name} value={f.name}>
                        {when(f.createdAt)}
                        {f.complete ? '' : ' (incomplet)'}
                      </option>
                    ))}
                  </select>
                </label>
              )}
              <label className="btn upload">
                <input type="file" accept=".zip,application/zip" hidden disabled={busy !== null} onChange={(e) => void upload(e.target.files?.[0])} />
                Ou envoyer une sauvegarde (.zip) depuis cet appareil
              </label>
              {source && <p className="muted small">Choisie : {source.label}</p>}
            </li>
            {source && (
              <li>
                <form onSubmit={(e) => void check(e)}>
                  <strong>Contrôler</strong>
                  <label className="field">
                    <span>Mot de passe de la sauvegarde</span>
                    <input type="password" autoComplete="off" required value={password} onChange={(e) => (setPassword(e.target.value), reset())} />
                  </label>
                  <button className="btn btn-primary" type="submit" disabled={busy !== null}>
                    Contrôler la sauvegarde
                  </button>
                </form>
              </li>
            )}
            {preview && (
              <li data-testid="restore-preview">
                <strong>Conséquences</strong>
                <p className="success">
                  Intégrité vérifiée : chaque table et chaque fichier correspondent aux empreintes de la sauvegarde du {when(preview.created_at)}.
                </p>
                {!preview.complete && (
                  <p className="warnings" role="alert">
                    Sauvegarde INCOMPLÈTE : {preview.missing} photo(s) manquaient déjà lors de l’export. Elle ne peut pas remplacer la collection.
                  </p>
                )}
                {preview.currentMissing > 0 && (
                  <p className="warnings" role="alert">
                    {preview.currentMissing} photo(s) de la collection actuelle sont absentes de l’hébergement : la sauvegarde préalable serait
                    incomplète et le retour arrière ne serait pas garanti. Restauration impossible.
                  </p>
                )}
                {preview.aiPurge && (preview.aiPurge.jobs > 0 || preview.aiPurge.proposals > 0) && (
                  <p className="warnings">
                    Saisie assistée : {preview.aiPurge.jobs} demande(s) en cours et {preview.aiPurge.proposals} proposition(s) non appliquée(s) seront supprimées,
                    car elles concernent la collection remplacée. Le registre des coûts est conservé.
                  </p>
                )}
                <div className="restore-table-wrap">
                <table className="restore-table">
                  <thead>
                    <tr>
                      <th scope="col">Données</th>
                      <th scope="col">Actuel</th>
                      <th scope="col">Après</th>
                    </tr>
                  </thead>
                  <tbody>
                    {preview.tables.map((t) => (
                      <tr key={t.table} className={t.current !== t.restored ? 'differs' : undefined}>
                        <th scope="row">{t.label}</th>
                        <td>{t.current}</td>
                        <td>{t.restored}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
                </div>
                <ul className="muted small">
                  <li>Les données actuelles seront remplacées ; celles créées depuis la sauvegarde seront retirées de la collection.</li>
                  <li>Avant tout changement : sauvegarde de la base, puis sauvegarde préalable complète (même mot de passe) pour revenir en arrière.</li>
                  <li>{preview.files} fichier(s) à replacer, {preview.skipped} déjà présents et identiques ; aucun fichier existant n’est supprimé.</li>
                  <li>Le journal d’activité reprend celui de la sauvegarde ; le journal actuel reste dans la sauvegarde préalable.</li>
                </ul>
                <label className="field">
                  <span>Pour confirmer, saisissez « {phrase} »</span>
                  <input value={typed} onChange={(e) => setTyped(e.target.value)} autoComplete="off" autoCapitalize="characters" />
                </label>
                <button className="btn btn-danger" type="button" disabled={busy !== null || typed !== phrase || !preview.complete || preview.currentMissing > 0} onClick={() => void apply()}>
                  Remplacer la collection par cette sauvegarde
                </button>
              </li>
            )}
          </ol>
        </>
      ) : null}

      {busy && (
        <p className="muted" role="status">
          {busy}
        </p>
      )}
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
    </section>
  );
}
