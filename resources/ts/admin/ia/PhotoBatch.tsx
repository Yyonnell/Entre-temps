import { useEffect, useMemo, useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';
import { explain } from '../collection/api';
import { launchText, type Launch } from './IaJobs';

const MAX = 10;

/**
 * Série par photos (décision 0077, ancien formulaire de la page IA) : une fiche-brouillon privée par photo, puis la lecture
 * de chaque étiquette. La suite se fait dans chaque fiche. Absent quand l'IA ne peut pas répondre : la série manuelle reste.
 */
export function PhotoBatch({ category, onCreated }: { category: string; onCreated: () => void }) {
  const [ready, setReady] = useState(false);
  const [files, setFiles] = useState<File[]>([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [created, setCreated] = useState<{ ids: string[]; message: string } | null>(null);

  useEffect(() => {
    let alive = true;
    requestJson<{ engine: { enabled: boolean; unavailable: string | null } }>('GET', '/gestion/api/ia/demandes')
      .then((s) => alive && setReady(s.engine.enabled && !s.engine.unavailable))
      .catch(() => undefined);
    return () => {
      alive = false;
    };
  }, []);

  const shots = useMemo(() => files.map((f) => ({ file: f, url: URL.createObjectURL(f) })), [files]);
  useEffect(() => () => shots.forEach((s) => URL.revokeObjectURL(s.url)), [shots]);

  const send = async () => {
    setBusy(true);
    setError(null);
    try {
      const body = new FormData();
      files.forEach((f) => body.append('photos[]', f));
      body.append('category', category);
      const response = await fetch('/gestion/api/ia/photos', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' },
        body,
      });
      const data = (await response.json().catch(() => ({}))) as { created?: { bottle: string; job: string }[]; errors?: string[] } & Record<string, unknown>;
      const made = data.created ?? [];
      if (!response.ok && made.length === 0) throw new HttpError(response.status, null, data);
      // Les brouillons existent : un échec de l'envoi ne doit pas inviter à recréer les fiches.
      setFiles([]);
      onCreated();
      const sent = await requestJson<Launch>('POST', '/gestion/api/ia/envois', { jobs: made.map((c) => c.job) })
        .then(launchText)
        .catch((e: unknown) => `Lecture non lancée : ${explain(e)}`);
      setCreated({ ids: made.map((c) => c.bottle), message: `${made.length} brouillon(s) créé(s), non publié(s). ${sent} ${(data.errors ?? []).join(' ')}`.trim() });
    } catch (e) {
      setError(explain(e));
    } finally {
      setBusy(false);
    }
  };

  if (!ready) return null;
  return (
    <fieldset className="editor-block" data-testid="serie-photos">
      <legend>Plusieurs photos d’un coup</legend>
      {files.length > 0 && (
        <p className="muted small" role="status">
          {files.length} photo{files.length > 1 ? 's' : ''} sélectionnée{files.length > 1 ? 's' : ''} · maximum {MAX}
        </p>
      )}
      {files.length > 0 && (
        <ul className="batch-shots">
          {shots.map((s, i) => (
            <li key={s.url}>
              <img src={s.url} alt={`Photo ${i + 1}`} />
              <button type="button" aria-label={`Retirer la photo ${i + 1}`} disabled={busy} onClick={() => setFiles((l) => l.filter((f) => f !== s.file))}>
                ×
              </button>
            </li>
          ))}
        </ul>
      )}
      <p className="muted small">Une photo par bouteille ({MAX} au plus). Un brouillon privé par photo, dans la catégorie choisie ci-dessous. Chaque fiche reste à vérifier et à publier séparément.</p>
      <label className="btn">
        {files.length > 0 ? 'Changer les photos…' : 'Choisir les photos…'}
        <input className="sr-only" type="file" accept="image/jpeg,image/png,image/webp" multiple onChange={(e) => setFiles(Array.from(e.target.files ?? []).slice(0, MAX))} />
      </label>{' '}
      <button className="btn btn-primary" type="button" disabled={busy || files.length === 0} onClick={() => void send()}>
        Créer et lire les étiquettes
      </button>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {created && (
        <div role="status" data-testid="serie-photos-suite">
          <p>{created.message}</p>
          <ul className="plain-list batch-drafts">
            {created.ids.map((id, i) => (
              <li key={id}>
                <a href={`/gestion/collection?fiche=${id}`}>Revoir le brouillon {i + 1} ›</a>
              </li>
            ))}
          </ul>
        </div>
      )}
    </fieldset>
  );
}
