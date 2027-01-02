import { Fragment, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { INTENSITY } from '../shared/AromaScales';
import { Icon } from '../shared/Icon';
import { axisRows, hostLines, MAX_COMPARE, sameTags, sameValues, suggestions, summary } from './compare';
import { longestWord } from './names';
import { normalize } from './search';
import type { PublicBottle, RefItem } from './types';


interface Props {
  bottles: PublicBottle[];
  pool: PublicBottle[];
  axes: RefItem[];
  backLabel: string;
  onAdd: (id: string) => void;
  onReplace: (index: number, id: string) => void;
  onRemove: (id: string) => void;
  onOpenFiche: (id: string) => void;
  onClose: () => void;
  /**
   * Référence demandée alors que la comparaison est complète : elle n'entre qu'à la place
   * d'une référence choisie explicitement (jamais de remplacement silencieux).
   */
  pending?: { bottle: PublicBottle; onReplace: (index: number) => void; onCancel: () => void } | null;
}

type Picking = { mode: 'add' } | { mode: 'replace'; index: number } | null;

function Thumb({ bottle }: { bottle: PublicBottle }) {
  return (
    <span className={bottle.photo.transparent ? 'compare-photo cutout' : 'compare-photo'}>{bottle.photo.thumb ? <img src={bottle.photo.thumb} alt="" loading="lazy" /> : <span aria-hidden="true">🥃</span>}</span>
  );
}

function Meter({ value, label, estimated }: { value: number | null; label: string; estimated: boolean }) {
  if (value === null) return <span className="muted small">Non renseigné</span>;
  return (
    <span className="compare-meter">
      <span className="scale" role="meter" aria-valuemin={0} aria-valuemax={5} aria-valuenow={value} aria-label={label} aria-valuetext={INTENSITY[value]}>
        {[1, 2, 3, 4, 5].map((i) => (
          <span key={i} className={i <= value ? 'on' : ''} />
        ))}
      </span>
      <span className="small">
        {INTENSITY[value]}
        {estimated && (
          <span className="star" title="Estimation non confirmée par une source" aria-label=" (estimé)">
            *
          </span>
        )}
      </span>
    </span>
  );
}

/** Comparaison côte à côte de 2 à 4 références : une colonne par bouteille du début à la fin, sans défilement horizontal. */
export function Compare({ bottles, pool, axes, backLabel, onAdd, onReplace, onRemove, onOpenFiche, onClose, pending }: Props) {
  const [picking, setPicking] = useState<Picking>(null);
  const [diffOnly, setDiffOnly] = useState(false);
  const dialog = useRef<HTMLDivElement>(null);
  const tooFew = bottles.length < 2;
  const showPicker = picking !== null || tooFew;

  useEffect(() => {
    dialog.current?.focus({ preventScroll: true });
  }, [showPicker]);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== 'Escape') return;
      if (picking && !tooFew) setPicking(null);
      else onClose();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [picking, tooFew, onClose]);

  // Les grandes cartes défilent ; dès qu'elles sortent de l'écran, une barre compacte rappelle quelle colonne est à qui.
  const [cards, setCards] = useState<HTMLDivElement | null>(null);
  const [scrolled, setScrolled] = useState(false);
  useEffect(() => {
    if (!cards) return;
    const watch = new IntersectionObserver(([e]) => setScrolled(!e!.isIntersecting), { root: cards.closest('.compare-scroll') });
    watch.observe(cards);
    return () => watch.disconnect();
  }, [cards]);

  const rows = useMemo(() => axisRows(bottles, axes), [bottles, axes]);
  const sum = useMemo(() => summary(bottles, rows), [bottles, rows]);
  const near = useMemo(() => (bottles.length < MAX_COMPARE ? suggestions(bottles, pool, axes) : []), [bottles, pool, axes]);

  const choose = (id: string) => {
    if (picking?.mode === 'replace') onReplace(picking.index, id);
    else onAdd(id);
    setPicking(null);
  };

  const style = { '--cols': bottles.length } as React.CSSProperties;
  const nothingDiffers =
    diffOnly &&
    !rows.some((r) => r.differs) &&
    sameTags(bottles.map((b) => b.tags)) &&
    [bottles.map((b) => b.nose), bottles.map((b) => b.palate), bottles.map((b) => b.finish)].every(sameValues);
  const line = (label: string, cells: ReactNode[], key = label, marked = false) => (
    <section className={marked ? 'compare-line marked' : 'compare-line'} key={key}>
      <h4>{label}</h4>
      <div className="compare-row">
        {cells.map((c, i) => (
          <div key={bottles[i]?.id ?? i}>{c}</div>
        ))}
      </div>
    </section>
  );
  const text = (v: string | null | undefined) => (v ? v : <span className="muted small">Non renseigné</span>);
  const keep = (values: (string | null | undefined)[]) => !diffOnly || !sameValues(values);
  const anyEstimated = rows.some((r) => r.values.some((v, i) => v !== null && r.estimated[i]));
  const details: { label: string; values: (string | null)[] }[] = [
    { label: 'Origine', values: bottles.map((b) => [b.country, b.region].filter(Boolean).join(' · ') || null) },
    { label: 'Degré', values: bottles.map((b) => (b.abv === null ? null : `${String(b.abv).replace('.', ',')} %`)) },
    { label: 'Âge', values: bottles.map((b) => b.age) },
    { label: 'Type d’alcool', values: bottles.map((b) => [b.category, b.subcategory].filter(Boolean).join(' · ') || null) },
  ];
  // Lot 8b-2 : une ligne par hôte qui publie, sans moyenne.
  const hosts = hostLines(bottles);

  return (
    <div className="fiche-backdrop">
      <div className="fiche compare" role="dialog" aria-modal="true" aria-labelledby="compare-title" tabIndex={-1} ref={dialog}>
        <div className="fiche-bar">
          <button type="button" className="link back-link" onClick={() => (picking && !tooFew ? setPicking(null) : onClose())}>
            ‹ {picking && !tooFew ? 'Retour à la comparaison' : backLabel}
          </button>
          <span className="muted small">
            {bottles.length} / {MAX_COMPARE} références
          </span>
        </div>

        {showPicker ? (
          <Picker
            title={picking?.mode === 'replace' ? 'Remplacer une référence' : bottles.length > 0 ? 'Ajouter une référence' : 'Choisir une référence à comparer'}
            anchor={bottles}
            pool={pool.filter((b) => !bottles.some((s) => s.id === b.id))}
            near={near}
            onChoose={choose}
          />
        ) : (
          <div className="compare-scroll" style={style} data-cols={bottles.length}>
            <h2 className="card-title" id="compare-title">
              Comparer des <span>bouteilles</span>
            </h2>
            {pending && (
              <div className="compare-pending" role="alert">
                <p>
                  La comparaison compte déjà {MAX_COMPARE} références. Laquelle remplacer par <strong>{pending.bottle.name}</strong> ?
                </p>
                <div className="compare-pending-actions">
                  {bottles.map((b, i) => (
                    <button type="button" className="btn" key={b.id} onClick={() => pending.onReplace(i)}>
                      Remplacer {b.name}
                    </button>
                  ))}
                  <button type="button" className="link-button" onClick={pending.onCancel}>
                    Garder la comparaison actuelle
                  </button>
                </div>
              </div>
            )}
            <div className="compare-table">
              <div className={scrolled ? 'compare-row compare-mini on' : 'compare-row compare-mini'} aria-hidden="true">
                {bottles.map((b) => (
                  <div key={b.id}>
                    <Thumb bottle={b} />
                    <span className="compare-mini-name">{b.name}</span>
                  </div>
                ))}
              </div>
              <div className="compare-row compare-head" ref={setCards}>
                {bottles.map((b, i) => (
                  <div className="compare-card" key={b.id}>
                    {/* Le bouton recouvre la carte : photo, nom et mentions restent des rangées communes à toutes les colonnes. */}
                    <button type="button" className="compare-open" onClick={() => onOpenFiche(b.id)} aria-label={`Voir la fiche de ${b.name}`} />
                    <Thumb bottle={b} />
                    <span className="compare-name">
                      <strong className="fit-name" style={longestWord(b.name)}>
                        {b.name}
                      </strong>
                    </span>
                    <span className="compare-meta">{[b.category, b.country].filter(Boolean).join(' · ')}</span>
                    <span className="compare-see">{bottles.length === 2 ? 'Voir la fiche ›' : 'Fiche ›'}</span>
                    <div className="compare-actions">
                      <button type="button" onClick={() => setPicking({ mode: 'replace', index: i })} aria-label={`Remplacer ${b.name}`}>
                        {bottles.length === 2 ? 'Remplacer' : <Icon name="replace" />}
                      </button>
                      <button type="button" onClick={() => onRemove(b.id)} aria-label={`Retirer ${b.name}`}>
                        {bottles.length === 2 ? 'Retirer' : <span aria-hidden="true">×</span>}
                      </button>
                    </div>
                  </div>
                ))}
              </div>

              <div className="compare-tools">
                {bottles.length < MAX_COMPARE && (
                  <button type="button" className="btn btn-primary" onClick={() => setPicking({ mode: 'add' })}>
                    + Ajouter une référence
                  </button>
                )}
                <label className="check">
                  <input type="checkbox" checked={diffOnly} onChange={(e) => setDiffOnly(e.target.checked)} />
                  Différences seulement
                </label>
              </div>

              <section className="compare-summary" aria-labelledby="coup-doeil">
                <h3 id="coup-doeil">En un coup d’œil</h3>
                {sum.differences.length > 0 && <p className="compare-strong">Les différences les plus marquées</p>}
                {sum.differences.length ? (
                  <ul className="glance">
                    {sum.differences.map((d) => (
                      <li key={d}>{d}</li>
                    ))}
                  </ul>
                ) : (
                  <p>{sum.basis === 'none' ? 'Profils insuffisamment renseignés pour conclure.' : 'Pas d’écart marqué sur les profils documentés.'}</p>
                )}
                {(sum.basis === 'partial' || (sum.basis === 'none' && sum.differences.length > 0)) && (
                  <p className="muted small">Comparaison partielle : des intensités manquent pour {sum.missing.join(', ')}.</p>
                )}
                {sum.common.length > 0 && (
                  <p>
                    En commun :{' '}
                    {sum.common.map((t) => (
                      <span className="tag" key={t}>
                        {t}
                      </span>
                    ))}
                  </p>
                )}
              </section>

              {nothingDiffers && sum.basis !== 'none' && (
                <p className="muted" role="status">
                  Aucune différence connue sur le goût entre ces références.
                </p>
              )}

              {rows.some((r) => !diffOnly || r.differs) && (
                <section aria-labelledby="cmp-profil">
                  <h3 id="cmp-profil">Profil gustatif</h3>
                  <div className="compare-profile">
                  {rows
                    .filter((r) => !diffOnly || r.differs)
                    .map((r) => line(r.label, r.values.map((v, i) => <Meter key={i} value={v} estimated={r.estimated[i]} label={`${r.label} : ${bottles[i].name}`} />), r.key, r.spread >= 2))}
                  </div>
                  <p className="footnote">
                    Intensités perçues, pas une note de qualité. « Non renseigné » n’est pas « absent ».
                    {anyEstimated && ' * Estimation non confirmée par une source.'}
                  </p>
                </section>
              )}

              {!nothingDiffers && (
              <section aria-labelledby="cmp-degustation">
                <h3 id="cmp-degustation">Arômes et dégustation</h3>
                {(!diffOnly || !sameTags(bottles.map((b) => b.tags))) &&
                  line(
                    'Arômes',
                    bottles.map((b) =>
                      b.tags.length ? (
                        <span className="tags">
                          {b.tags.map((t) => (
                            <span className={sum.common.some((c) => normalize(c) === normalize(t)) ? 'tag common' : 'tag'} key={t}>
                              {t}
                            </span>
                          ))}
                        </span>
                      ) : (
                        text(null)
                      ),
                    ),
                  )}
                {keep(bottles.map((b) => b.nose)) && line('Nez', bottles.map((b) => text(b.nose)))}
                {keep(bottles.map((b) => b.palate)) && line('Bouche', bottles.map((b) => text(b.palate)))}
                {keep(bottles.map((b) => b.finish)) && line('Finale', bottles.map((b) => text(b.finish)))}
              </section>
              )}

              <section aria-labelledby="cmp-details">
                <h3 id="cmp-details">Détails</h3>
                {details.filter((d) => keep(d.values)).map((d) => line(d.label, d.values.map(text)))}
              </section>

              {hosts.length > 0 && (
              <section aria-labelledby="cmp-hotes">
                <h3 id="cmp-hotes">Avis des hôtes</h3>
                {hosts.map(({ key, label, scores, comments }) => (
                  <Fragment key={key}>
                    {keep(scores.map((v) => (v === null ? null : String(v)))) && line(`Note de ${label}`, scores.map((v) => (v === null ? text(null) : `${v}/100`)))}
                    {keep(comments) && line(`Commentaire de ${label}`, comments.map(text))}
                  </Fragment>
                ))}
              </section>
              )}

              {near.length > 0 && (
                <section aria-labelledby="cmp-proches">
                  <h3 id="cmp-proches">Références au profil proche</h3>
                  <ul className="plain-list compare-near">
                    {near.map((b) => (
                      <li key={b.id}>
                        <Thumb bottle={b} />
                        <span>
                          <strong>{b.name}</strong>
                          <span className="muted small">{[b.category, b.country].filter(Boolean).join(' · ')}</span>
                        </span>
                        <button type="button" className="compare-add" onClick={() => onAdd(b.id)} aria-label={`Ajouter ${b.name} à la comparaison`}>
                          +
                        </button>
                      </li>
                    ))}
                  </ul>
                </section>
              )}
            </div>
          </div>
        )}
      </div>
    </div>
  );
}

function Picker({ title, anchor, pool, near, onChoose }: { title: string; anchor: PublicBottle[]; pool: PublicBottle[]; near: PublicBottle[]; onChoose: (id: string) => void }) {
  const [q, setQ] = useState('');
  const [category, setCategory] = useState('');
  const categories = useMemo(() => [...new Set(pool.map((b) => b.category).filter((c): c is string => !!c))].sort((a, b) => a.localeCompare(b, 'fr')), [pool]);
  const list = useMemo(() => {
    const n = normalize(q);
    return pool
      .filter((b) => (!category || b.category === category) && (!n || normalize([b.name, b.brand, b.category, b.country, b.tags.join(' ')].join(' ')).includes(n)))
      .sort((a, b) => a.name.localeCompare(b.name, 'fr'));
  }, [pool, q, category]);
  const nearIds = new Set(near.map((b) => b.id));
  const ordered = q || category ? list : [...near, ...list.filter((b) => !nearIds.has(b.id))];

  return (
    <div className="fiche-scroll compare-picker">
      <h2 id="compare-title">{title}</h2>
      {anchor.length > 0 && (
        <div className="tasting-bottle">
          {anchor.map((b) => b.photo.thumb && <img key={b.id} src={b.photo.thumb} alt="" />)}
          <p>
            <span className="muted small">Comparer avec</span> <b>{anchor.map((b) => b.name).join(' · ')}</b>
          </p>
        </div>
      )}
      <div className="picker-search">
        <label className="search">
          <span className="sr-only">Rechercher une référence</span>
          <Icon name="search" className="search-glyph" />
          <input type="search" placeholder="Nom, arôme, pays…" value={q} onChange={(e) => setQ(e.target.value)} />
        </label>
        <label className="select">
          <span className="sr-only">Type d’alcool</span>
          <select value={category} onChange={(e) => setCategory(e.target.value)}>
            <option value="">Type d’alcool : Tous</option>
            {categories.map((c) => (
              <option key={c}>{c}</option>
            ))}
          </select>
        </label>
      </div>
      <h3>Références disponibles</h3>
      <ul className="plain-list compare-choices" aria-label="Références disponibles">
        {ordered.map((b) => (
          <li key={b.id}>
            <button type="button" className="compare-choice" onClick={() => onChoose(b.id)}>
              <Thumb bottle={b} />
              <span>
                <strong>{b.name}</strong>
                <span className="muted small">
                  {[b.category, b.country].filter(Boolean).join(' · ')}
                </span>
                {nearIds.has(b.id) && !q && !category && <span className="compare-see">Profil proche</span>}
              </span>
              <span className="compare-add" aria-hidden="true">
                +
              </span>
            </button>
          </li>
        ))}
      </ul>
      {ordered.length === 0 && <p className="muted">Aucune autre référence ne correspond.</p>}
    </div>
  );
}
