import { useState } from 'react';
import { AROMA_ICONS } from '../../guest/aromas';
import { CHARLES } from '../../shared/charles';
import { HttpError, requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { Icon } from '../../shared/Icon';
import { ActionMenu } from '../collection/ActionMenu';
import { LiveAiNote, useLiveAi } from '../ia/live';
import { cap } from './AnalysisView';
import { BottlePicture } from './IdeaCard';
import { OfferOpinion } from './OfferOpinion';
import { BottleNotes } from './OfferResult';
import type { Opinion } from './offerResult';
import { PricePanel } from './PricePanel';
import { TasteScales } from './TasteScales';
import { type Idea, STATUS, base, body, enrich, sendPhoto, verdict, when } from './wish';

interface Props {
  idea: Idea;
  type: string | null;
  categories: { slug: string; name: string }[];
  busy: boolean;
  act: (fn: () => Promise<unknown>, done: string) => Promise<boolean>;
  onRemove: () => void;
  onAgain: () => void;
  reload: () => void;
}

/** Détail unique d'une envie : la bouteille, l'avis gardé, les goûts, les prix, puis le reste replié (décision 0098). */
export function WishDetail({ idea: i, type, categories, busy, act, onRemove, onAgain, reload }: Props) {
  const live = useLiveAi();
  const [editing, setEditing] = useState<{ note: string; link: string } | null>(null);
  const [converting, setConverting] = useState<{ category: string; publishLink: boolean } | null>(null);
  const [duplicate, setDuplicate] = useState<string | null>(null);
  const [asking, setAsking] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const a = i.analysis;
  const e = i.enrichment;
  const d = a.dimensions.affinite;
  const fact = (label: string) => e?.facts?.find((f) => f.label === label)?.value;
  const axes = (a.scales ?? []).filter((s) => s.bottle !== null && s.bottle >= 3).sort((x, y) => (y.bottle ?? 0) - (x.bottle ?? 0)).slice(0, 3);
  const abv = (e?.fields?.abv?.value as number | undefined) ?? i.criteria.abv ?? null;
  const volume = e?.fields?.volume_ml ? Number(e.fields.volume_ml.value) / 10 : i.criteria.price_volume_cl;
  const opinion: Opinion | null = e?.source ? { name: i.name, auto: false, read: Boolean(e.read), source: e.source, about: e.about ?? null, qualities: e.qualities ?? [], cautions: e.cautions ?? [], facts: e.facts ?? [], sources: e.sources ?? [], passages: e.passages ?? [], absent: e.absent ?? [], aside: e.aside ?? [] } : null;
  const [reason] = a.verdict.startsWith('Peu d’intérêt') ? [...a.counter, ...a.reasons] : [...a.reasons, ...a.counter];

  const ask = async () => {
    setAsking(true);
    setProblem(null);
    const r = await enrich({ name: i.name, category: i.criteria.category, link: i.referenceUrl, abv: i.criteria.abv ?? null }, Boolean(live.state?.web), 2);
    live.refresh();
    if ('done' in r) await act(() => requestJson('PUT', `${base}/${i.id}/enrichissement`, body(r.done)), `« ${r.done.name} » enrichie.`);
    else setProblem('failed' in r ? r.failed : `Plusieurs bouteilles possibles (${r.choose.map((c) => c.name).join(' ; ')}) : ajoutez l’envie avec son nom exact.`);
    setAsking(false);
  };
  const convert = async (check: boolean) => {
    if (!converting) return;
    setDuplicate(null);
    await act(async () => {
      try {
        await requestJson('POST', `${base}/${i.id}/fiche`, { category: converting.category || null, publish_link: converting.publishLink, verifier: check });
        setConverting(null);
      } catch (x) {
        if (x instanceof HttpError && x.status === 409 && x.body.error === 'duplicate') setDuplicate(String(x.body.message));
        throw x instanceof HttpError && x.status === 409 ? new HttpError(x.status, null, { message: x.body.error === 'duplicate' ? 'Bouteille déjà connue : rien n’a été créé.' : 'Une fiche existe déjà pour cette envie.' }) : x;
      }
    }, `Fiche « ${i.name} » créée dans votre collection, non publiée.`);
  };

  return (
    <div className="advice-result" data-testid="envie-detail">
      <header className="offer-card offer-id wish-id">
        <BottlePicture own={i.photo ?? i.bottle?.thumb ?? a.own_thumb} zoom={i.name} />
        <div>
          <h1>{i.name}</h1>
          <p>{[type, fact('Origine'), abv !== null && `${String(abv).replace('.', ',')} %`].filter(Boolean).join(' · ') || 'Type non précisé'}</p>
          <p className="wish-status">
            {volume ? `${String(volume).replace('.', ',')} cl · ` : ''}
            <label>
              <span className="sr-only">Statut de {i.name}</span>
              <select value={i.status} disabled={busy} onChange={(x) => void act(() => requestJson('PUT', `${base}/${i.id}`, { status: x.target.value }), 'Statut mis à jour.')}>
                {(Object.keys(STATUS) as Idea['status'][]).map((s) => (
                  <option key={s} value={s}>
                    {STATUS[s]}
                  </option>
                ))}
              </select>
            </label>
          </p>
          <p className="muted small">{i.enrichedAt ? `Enrichie le ${when(i.enrichedAt)}` : 'Ajout simple'}</p>
          <label className="link-button">
            {i.photo ? 'Remplacer la photo' : 'Ajouter une photo'}
            <input
              type="file"
              className="sr-only"
              accept="image/jpeg,image/png,image/webp"
              disabled={busy}
              onChange={(x) => {
                const file = x.target.files?.[0];
                x.target.value = '';
                if (!file) return;
                void act(async () => {
                  const at = URL.createObjectURL(file);
                  try {
                    const made = await import('../detourage/preview').then(({ previewCutout }) => previewCutout(file, at)).catch(() => null);
                    await sendPhoto(i.id, file, made?.mask ?? null);
                  } finally {
                    URL.revokeObjectURL(at);
                  }
                }, 'Photo enregistrée.');
              }}
            />
          </label>
        </div>
        <ActionMenu
          label={`Autres actions : ${i.name}`}
          actions={[
            { label: 'Modifier la note et le lien', disabled: busy, onClick: () => setEditing({ note: i.note ?? '', link: i.referenceUrl ?? '' }) },
            ...(i.photo ? [{ label: 'Retirer la photo', disabled: busy, onClick: () => void act(() => requestJson('DELETE', `${base}/${i.id}/photo`), 'Photo retirée.') }] : []),
            { label: 'Retirer', disabled: busy, onClick: onRemove },
          ]}
        />
      </header>

      {i.bottle && (
        <p className="notice">
          Fiche créée : <a href={`/gestion/collection?fiche=${i.bottle.id}`}>{i.bottle.name}</a>
        </p>
      )}

      <section className="offer-card offer-verdict" aria-label={`L’avis de ${CHARLES}`}>
        <h2 className="with-bow">
          <Icon name="bow" className="charles-bow" />
          L’avis de {CHARLES}
        </h2>
        <strong>{verdict(a)}</strong>
        {reason ? <p>{reason}</p> : a.missing.length > 0 && <p>Pour trancher, il manque : {a.missing.join(', ')}.</p>}
        <p className="muted small">
          Analyse conservée · {when(i.analysedAt)}
          {opinion && ` · ${opinion.source}`}
          {a.estimated && ' · profil estimé'}
        </p>
        {e?.advice && (
          <details data-testid="envie-avis">
            <summary>Avis de l’IA du {when(e.advice.at)}</summary>
            {e.advice.summary && <p>{e.advice.summary}</p>}
            {(
              [
                ['Pour', e.advice.for],
                ['Contre', e.advice.against],
                ['À vérifier', e.advice.unknown],
              ] as const
            ).map(([t, list]) => list.length > 0 && <div key={t}><h4>{t}</h4><ul>{list.map((x) => <li key={x}>{x}</li>)}</ul></div>)}
          </details>
        )}
        {!opinion && live.active && (
          <button type="button" className="btn" disabled={busy || asking} onClick={() => void ask()}>
            {asking ? 'Recherche en cours…' : `Enrichir avec ${CHARLES}`}
          </button>
        )}
        {problem && <p className="notice small" role="alert">{problem}</p>}
        {(opinion || !live.active) && !e?.advice && <OfferOpinion ideaId={i.id} name={i.name} available={live.active} onAsked={() => (live.refresh(), reload())} />}
        <LiveAiNote state={live.state} />
      </section>

      <section className="offer-card" data-testid="envie-gouts" aria-label="Adéquation à vos goûts">
        <h2>Adéquation à vos goûts</h2>
        <p className="wish-fit">
          <strong>{d.level === 'inconnue' ? 'À préciser' : cap(d.level)}</strong>
          {type && d.level !== 'inconnue' && <span className="muted small">Profil {type}</span>}
        </p>
        {axes.length > 0 && (
          <ul className="wish-axes">
            {axes.map((s) => (
              <li key={s.key}>
                {AROMA_ICONS[s.key] && <img src={AROMA_ICONS[s.key]} alt="" width={44} height={44} draggable={false} />}
                <span>{s.label}</span>
              </li>
            ))}
          </ul>
        )}
        {d.basis && <p className="muted small">{d.basis}</p>}
        <details>
          <summary>{a.scales?.length ? `Voir les ${a.scales.length} axes et la complémentarité` : 'Voir la complémentarité'}</summary>
          {(a.scales?.length ?? 0) > 0 && <TasteScales scales={a.scales!} compare />}
          <p className="small">{cap(a.dimensions.complementarite)}{a.dimensions.diversification && ` · ${a.dimensions.diversification}`}</p>
          {a.similar.length > 0 && <p className="muted small">Proches dans votre collection : {a.similar.map((s) => `${s.name}${s.active ? '' : ' (terminée)'}`).join(', ')}.</p>}
        </details>
      </section>

      <section className="offer-card" aria-label="Prix en Suisse">
        <h2>Prix en Suisse</h2>
        <p className="wish-fit">
          <strong className="wish-price">{i.criteria.price_chf === null ? 'Prix inconnu' : chf(i.criteria.price_chf)}</strong>
          {i.criteria.price_chf !== null && <span className="muted small">{i.criteria.price_volume_cl ? `${i.criteria.price_volume_cl} cl · ` : ''}Prix vu · non vérifié</span>}
        </p>
        <PricePanel idea={i} web={Boolean(live.state?.web)} onChange={reload} />
      </section>

      <BottleNotes analysis={a} opinion={opinion} details={(e?.facts ?? []).filter((f) => f.label !== 'Origine')} />

      <section className="offer-card" aria-label="Ma note">
        <p className="wish-fit">
          <strong className="wish-note">Ma note</strong>
          {!editing && (
            <button type="button" className="link-button" disabled={busy} onClick={() => setEditing({ note: i.note ?? '', link: i.referenceUrl ?? '' })}>
              Modifier
            </button>
          )}
        </p>
        {editing ? (
          <form
            className="wishlist-edit"
            onSubmit={(x) => {
              x.preventDefault();
              void act(async () => {
                await requestJson('PUT', `${base}/${i.id}`, { note: editing.note.trim() || null, reference_url: editing.link.trim() || null });
                setEditing(null);
              }, 'Envie mise à jour.');
            }}
          >
            <label className="field">
              <span>Note</span>
              <textarea rows={3} value={editing.note} maxLength={2000} onChange={(x) => setEditing({ ...editing, note: x.target.value })} />
            </label>
            <label className="field">
              <span>Lien de référence</span>
              <input type="url" inputMode="url" value={editing.link} maxLength={500} onChange={(x) => setEditing({ ...editing, link: x.target.value })} />
            </label>
            <div className="wishlist-actions">
              <button type="submit" className="btn btn-primary" disabled={busy}>
                Enregistrer
              </button>
              <button type="button" className="btn" onClick={() => setEditing(null)}>
                Annuler
              </button>
            </div>
          </form>
        ) : (
          <>
            <p className={i.note ? undefined : 'muted'}>{i.note ?? 'Aucune note.'}</p>
            {i.referenceUrl && (
              <p>
                <a href={i.referenceUrl} target="_blank" rel="noopener noreferrer nofollow" title={i.referenceUrl}>
                  Ouvrir le lien du marchand ›
                </a>
              </p>
            )}
          </>
        )}
      </section>

      <button type="button" className="btn fiche-wide" disabled={busy} onClick={onAgain}>
        Actualiser l’analyse (sans IA)
      </button>
      {converting ? (
        <form
          className="offer-card wishlist-edit"
          aria-label="Ajouter à ma collection"
          onSubmit={(x) => {
            x.preventDefault();
            void convert(true);
          }}
        >
          <p className="muted">
            Une fiche non publiée est créée avec ce qui est connu de la bouteille, ses sources et votre photo. Le prix vu n’est pas recopié comme prix d’achat. L’envie passe à « Achetée ».
          </p>
          <label className="field">
            <span>Catégorie de la fiche</span>
            <select value={converting.category} required onChange={(x) => setConverting({ ...converting, category: x.target.value })}>
              <option value="">Choisir…</option>
              {categories.map((c) => (
                <option key={c.slug} value={c.slug}>
                  {c.name}
                </option>
              ))}
            </select>
          </label>
          {i.referenceUrl && (
            <label>
              <input type="checkbox" checked={converting.publishLink} onChange={(x) => setConverting({ ...converting, publishLink: x.target.checked })} /> Ajouter le lien aux sources de la fiche (visible des invités une fois la fiche publiée)
            </label>
          )}
          {duplicate && (
            <p className="notice" role="alert">
              {duplicate}{' '}
              <button type="button" className="btn-link" disabled={busy} onClick={() => void convert(false)}>
                Créer quand même
              </button>
            </p>
          )}
          <div className="wishlist-actions">
            <button type="submit" className="btn btn-primary" disabled={busy}>
              Créer la fiche
            </button>
            <button type="button" className="btn" onClick={() => setConverting(null)}>
              Annuler
            </button>
          </div>
        </form>
      ) : (
        !i.bottle && (
          <>
            <button type="button" className="btn btn-primary fiche-wide" onClick={() => setConverting({ category: i.criteria.category ?? '', publishLink: false })}>
              Ajouter à ma collection
            </button>
            <p className="muted small">Reprend les informations connues dans une fiche non publiée.</p>
          </>
        )
      )}
    </div>
  );
}
