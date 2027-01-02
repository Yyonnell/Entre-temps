import { api, uploadCutout, type AdminBottle } from './api';

/** Photo de cette édition publiée par une page lue (décision 0105). L'adresse de l'image reste sur le serveur. */
export interface PhotoOffer {
  token: string;
  preview: string;
  site: string;
  page: string;
  name: string;
  /** Repères que la page n'écrit pas, ou que la fiche ne connaît pas encore. */
  unsure: string[];
  /** Ce qui permet l'usage ; null : rien de publié, à confirmer. */
  rights: string | null;
  sure: boolean;
}

/**
 * Photo du producteur ou d'une source citée, à la place de celle de l'hôte. Elle ne se choisit d'elle-même que si tout concorde, si
 * son usage est permis et si le détourage a échoué ; sinon, l'hôte regarde et confirme.
 */
export function ProductPhotoChoice({ offer, mine, failed, chosen, onChoose }: { offer: PhotoOffer; mine: string | null; failed: boolean; chosen: boolean; onChoose: (theirs: boolean) => void }) {
  const body = (
    <>
      <div className="photo-pair">
        {mine && (
          <figure>
            <img src={mine} alt="Votre photo" />
            <figcaption>Votre photo</figcaption>
          </figure>
        )}
        <figure>
          <img src={offer.preview} alt={`Photo publiée par ${offer.site}`} />
          <figcaption>
            <a href={offer.page} target="_blank" rel="noreferrer noopener">
              {offer.site}
            </a>
          </figcaption>
        </figure>
      </div>
      <p className="small">
        {offer.name}. {offer.unsure.length === 0 ? 'Nom, degré et contenance identiques aux vôtres.' : `À comparer vous-même : ${offer.unsure.join(', ')}.`} {offer.rights ? `${offer.rights}.` : 'L’usage de cette photo reste à confirmer.'}
      </p>
      <label className="check">
        <input type="checkbox" checked={chosen} onChange={(e) => onChoose(e.target.checked)} />
        <span>
          <b>Utiliser cette photo</b>
          <small className="muted">{offer.sure ? 'La vôtre reste gardée, en privé.' : `Je confirme : c’est exactement ma bouteille${offer.rights ? '' : ', et son usage est permis'}. La mienne reste gardée, en privé.`}</small>
        </span>
      </label>
    </>
  );
  return failed ? (
    <section className="photo-offer" data-testid="photo-source">
      <h4>Le détourage de votre photo n’a pas abouti</h4>
      {body}
    </section>
  ) : (
    <details className="photo-offer" data-testid="photo-source">
      <summary>Une photo de cette bouteille est publiée par {offer.site}</summary>
      {body}
    </details>
  );
}

/** Après l'enregistrement : copie privée, puis détourage sur cet appareil. Au moindre doute, la photo de l'hôte reste en place. */
export async function applyProductPhoto(id: string, offer: PhotoOffer): Promise<AdminBottle> {
  const { bottle, photo } = await api.useSourcePhoto(id, offer.token, !offer.sure);
  const source = bottle.photos.find((p) => p.id === photo);
  if (!source?.width || !source.height) throw new Error('photo illisible');
  if (bottle.photos.some((p) => p.primary && p.from === source.id)) return bottle;
  const { computeMask, CUTOUT_MODEL } = await import('../detourage/cutout');
  const { assertBottle } = await import('../detourage/preview');
  const made = await computeMask(source.url, source.width, source.height);
  assertBottle(made);
  const cut = await uploadCutout(id, made.mask, source.id, made.sha256, CUTOUT_MODEL);
  const ready = cut.photos.find((p) => p.needsReview && p.cutout);
  if (!ready?.cutout) throw new Error('détourage introuvable');
  return (await api.approveCutout(id, ready.cutout.source)).bottle;
}
