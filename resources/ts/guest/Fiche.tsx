import { useEffect, useRef, useState, type ReactNode, type RefObject, type TouchEvent } from 'react';
import { INTENSITY } from '../shared/AromaScales';
import { Icon } from '../shared/Icon';
import { AROMA_ICONS } from './aromas';
import { position, swipeDirection } from './navigation';
import { photoLoaded } from './photo';
import { longestWord } from './names';
import type { Certainty, PublicBottle, RefItem } from './types';


const SOURCE_TYPES: Record<string, string> = {
  official: 'Site officiel',
  specialist: 'Spécialiste',
  merchant: 'Caviste',
  database: 'Base de données',
  label: 'Étiquette',
  owner: 'Ton hôte',
  other: 'Autre',
};

function formatDate(iso: string | null): string | null {
  if (!iso) return null;
  const [y, m, d] = iso.split('-');
  return `${d}.${m}.${y}`;
}

function formatNumber(n: number): string {
  return new Intl.NumberFormat('fr-CH', { maximumFractionDigits: 1 }).format(n);
}

function Estimated({ certainty }: { certainty?: Certainty }) {
  if (certainty !== 'estimated') return null;
  return (
    <span className="estimated" title="Valeur estimée, non confirmée par une source">
      estimé
    </span>
  );
}

function Section({ title, children, id }: { title: string; children: ReactNode; id: string }) {
  return (
    <section className="fiche-section" aria-labelledby={id} data-section={id}>
      <h3 id={id}>{title}</h3>
      {children}
    </section>
  );
}

const PARTS = [
  ['fiche', 'Fiche'],
  ['evaluations', 'Évaluations'],
  ['gestion', 'Gestion'],
] as const;

/** Gestion : raccourcis vers les trois parties d'une même fiche défilante ; celle qu'on lit est mise en avant. */
function FicheTabs({ scroller }: { scroller: RefObject<HTMLDivElement | null> }) {
  const [part, setPart] = useState<string>('fiche');
  const nav = useRef<HTMLElement>(null);
  const edge = () => (nav.current?.offsetHeight ?? 0) + 24;
  const startOf = (key: string) => scroller.current?.querySelector<HTMLElement>(`[data-part="${key}"]`);
  useEffect(() => {
    const box = scroller.current;
    if (!box) return;
    const read = () => {
      const top = box.getBoundingClientRect().top + edge() + 8;
      let now = 'fiche';
      for (const [key] of PARTS) {
        const el = startOf(key);
        if (el && el.getBoundingClientRect().top <= top) now = key;
      }
      setPart(now);
    };
    box.addEventListener('scroll', read, { passive: true });
    return () => box.removeEventListener('scroll', read);
  });
  return (
    <>
      <span data-part="fiche" />
      <nav className="fiche-tabs" aria-label="Parties de la fiche" ref={nav}>
        {PARTS.map(([key, label]) => (
          <button
            key={key}
            type="button"
            aria-current={part === key ? 'true' : undefined}
            onClick={() => {
              const el = startOf(key);
              const box = scroller.current;
              if (!el || !box) return;
              box.scrollTo({ top: box.scrollTop + el.getBoundingClientRect().top - box.getBoundingClientRect().top - edge() + 16 });
              setPart(key);
            }}
          >
            {label}
          </button>
        ))}
      </nav>
    </>
  );
}

interface Props {
  bottle: PublicBottle;
  ids: string[];
  axes: RefItem[];
  families: RefItem[];
  onNavigate: (id: string) => void;
  onClose: () => void;
  /** Sections ajoutées en bas de la fiche : données privées de Lionel (gestion) ou zone Mon carnet de l'invité (carte). */
  extra?: ReactNode;
  /** Gestion : évaluations des hôtes et avis des invités ; les avis externes les suivent. Affiche aussi les raccourcis. */
  opinions?: ReactNode;
  /** À côté du nom (gestion : favori). Jamais fourni côté invité. */
  titleAction?: ReactNode;
  /** Sous l'identification et le descriptif (gestion : Évaluer, Modifier, statut ; mandat du 27.12). Jamais côté invité. */
  identityActions?: ReactNode;
  /** Côté invité : emplacement de « J'ai dégusté » et « Favori », posés par le carnet à côté de « Comparer ». */
  actionsSlot?: (el: HTMLDivElement | null) => void;
  /** Accord avec les goûts, juste après le profil. */
  afterProfile?: ReactNode;
  /** Un panneau est ouvert par-dessus (gestion, évaluation rapide) : clavier et balayage de la fiche suspendus. */
  suspended?: boolean;
  /** Comparateur (1b-C) : « Comparer » ou « Retour à la comparaison ». */
  compare?: { label: string; onClick: () => void };
}

export function Fiche({ bottle: b, ids, axes, families, onNavigate, onClose, extra, opinions, compare, titleAction, identityActions, actionsSlot, afterProfile, suspended = false }: Props) {
  const [zoom, setZoom] = useState(false);
  const dialog = useRef<HTMLDivElement>(null);
  const scroller = useRef<HTMLDivElement>(null);
  const touch = useRef<{ x: number; y: number; t: number; multi: boolean } | null>(null);
  const pos = position(ids, b.id);

  // Nouvelle fiche : retour en haut et focus sur le dialogue (lecteurs d'écran, clavier).
  useEffect(() => {
    scroller.current?.scrollTo({ top: 0 });
    dialog.current?.focus({ preventScroll: true });
  }, [b.id]);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (suspended) return;
      if (e.key === 'Escape') {
        e.preventDefault();
        if (zoom) setZoom(false);
        else onClose();
        return;
      }
      if (zoom || e.altKey || e.ctrlKey || e.metaKey) return;
      // Les flèches d'un champ de saisie déplacent le curseur, pas la fiche (revue ChatGPT de la PR 62).
      const t = e.target as HTMLElement | null;
      if (t && (t.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName))) return;
      if (e.key === 'ArrowLeft' && pos?.prev) onNavigate(pos.prev);
      if (e.key === 'ArrowRight' && pos?.next) onNavigate(pos.next);
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [zoom, suspended, pos?.prev, pos?.next, onNavigate, onClose]);

  const onTouchStart = (e: TouchEvent) => {
    const t = e.touches[0];
    touch.current = { x: t.clientX, y: t.clientY, t: Date.now(), multi: e.touches.length > 1 };
  };
  const onTouchEnd = (e: TouchEvent) => {
    const start = touch.current;
    touch.current = null;
    if (!start || start.multi || zoom || suspended) return;
    const t = e.changedTouches[0];
    const dir = swipeDirection({
      dx: t.clientX - start.x,
      dy: t.clientY - start.y,
      ms: Date.now() - start.t,
      scale: window.visualViewport?.scale ?? 1,
    });
    if (dir === 'next' && pos?.next) onNavigate(pos.next);
    if (dir === 'prev' && pos?.prev) onNavigate(pos.prev);
  };

  const familyLabel = (key: string) => families.find((f) => f.key === key)?.label ?? key;
  const meta = [b.category, b.subcategory, b.country].filter(Boolean).join(' · ');
  const documentedAxes = axes.filter((a) => b.axes[a.key] !== undefined);
  const anyEstimatedAxis = documentedAxes.some((a) => b.axes[a.key].certainty === 'estimated');

  const facts: { label: string; value: string; field: string }[] = [];
  if (b.abv !== null) facts.push({ label: 'Degré', value: `${formatNumber(b.abv)} %`, field: 'abv' });
  if (b.age) facts.push({ label: 'Âge', value: b.age, field: 'age' });
  if (b.vintage) facts.push({ label: 'Millésime', value: String(b.vintage), field: 'vintage' });
  if (b.region) facts.push({ label: 'Région', value: b.region, field: 'region' });

  const technical: { label: string; value: string }[] = [];
  const push = (label: string, value: string | number | null) => {
    if (value !== null && value !== '') technical.push({ label, value: String(value) });
  };
  push('Marque', b.brand);
  push('Expression', b.expression);
  push('Producteur', b.producer);
  push('Distillerie', b.distillery);
  push('Embouteilleur', b.bottler ? `${b.bottler}${b.bottlerType === 'independent' ? ' (indépendant)' : ''}` : null);
  if (!b.bottler && b.bottlerType === 'independent') push('Embouteillage', 'Embouteilleur indépendant');
  push('Édition', b.edition);
  push('Lot', b.batch);
  push('Fût', b.cask);
  push('Mise en bouteille', b.bottledYear);
  push('Contenance', b.volumeMl ? `${b.volumeMl / 10} cl` : null);
  for (const d of b.typeDetails) push(d.label, Array.isArray(d.value) ? d.value.join(', ') : d.value);

  return (
    <div className="fiche-backdrop">
      <div
        className="fiche"
        role="dialog"
        aria-modal="true"
        aria-labelledby="fiche-titre"
        tabIndex={-1}
        ref={dialog}
        onTouchStart={onTouchStart}
        onTouchEnd={onTouchEnd}
      >
        <div className="fiche-bar">
          <span className="fiche-kicker">Fiche spiritueux</span>
          <div className="fiche-nav">
            <button type="button" className="round" aria-label="Fiche précédente" disabled={!pos?.prev} onClick={() => pos?.prev && onNavigate(pos.prev)}>
              ‹
            </button>
            {pos && (
              <span className="fiche-count" aria-live="polite">
                {pos.index + 1} / {pos.total}
              </span>
            )}
            <button type="button" className="round" aria-label="Fiche suivante" disabled={!pos?.next} onClick={() => pos?.next && onNavigate(pos.next)}>
              ›
            </button>
            <button type="button" className="round" aria-label="Fermer la fiche" onClick={onClose}>
              ×
            </button>
          </div>
        </div>

        <div className="fiche-scroll" ref={scroller}>
          {/* 1. Photo, identité, descriptif */}
          <div className="fiche-hero" data-section="identite">
            {b.photo.detail || b.photo.thumb ? (
              <button key={b.id} type="button" className={`fiche-photo loading-photo${b.photo.transparent ? ' cutout' : ''}`} onClick={() => setZoom(true)} aria-label={`Agrandir la photo de ${b.name}`}>
                <img src={b.photo.detail ?? b.photo.thumb ?? ''} alt="" decoding="async" onLoad={photoLoaded} onError={photoLoaded} />
                <span className="fiche-zoom" aria-hidden="true">
                  <Icon name="expand" />
                </span>
              </button>
            ) : (
              <div className="fiche-photo empty" aria-hidden="true">
                ◈
              </div>
            )}
            <div className="fiche-identity">
              {meta && <p className="kicker">{meta}</p>}
              <div className="fiche-title-row">
                <h2 id="fiche-titre" className="fit-name" style={longestWord(b.name)}>
                  {b.name}
                </h2>
                {titleAction}
              </div>
              {facts.length > 0 && (
                <dl className="facts">
                  {facts.map((f) => (
                    <div key={f.field}>
                      <dt>{f.label}</dt>
                      <dd>
                        {f.value} <Estimated certainty={b.certainty[f.field]} />
                      </dd>
                    </div>
                  ))}
                </dl>
              )}
            </div>
          </div>
          {b.description && (
            <p className="fiche-description">
              {b.description} <Estimated certainty={b.certainty.description} />
            </p>
          )}
          {identityActions}
          {(actionsSlot || compare) && (
            <div className="quick-actions">
              {actionsSlot && <div className="quick-slot" ref={actionsSlot} />}
              {compare && (
                <button type="button" className="btn" onClick={compare.onClick}>
                  <Icon name="compare" />
                  {compare.label}
                </button>
              )}
            </div>
          )}
          {opinions !== undefined && <FicheTabs key={b.id} scroller={scroller} />}

          {/* 2. Signature aromatique */}
          {b.signature.length > 0 && (
            <Section title="Signature aromatique" id="signature">
              <ul className="signature">
                {b.signature.map((s) => (
                  <li key={s.family}>
                    {AROMA_ICONS[s.family] && <img src={AROMA_ICONS[s.family]} alt="" width={48} height={48} />}
                    <strong>{familyLabel(s.family)}</strong>
                    {s.descriptors.length > 0 && <span>{s.descriptors.join(', ')}</span>}
                  </li>
                ))}
              </ul>
            </Section>
          )}

          {/* 3. Nez, bouche, finale */}
          {(b.nose || b.palate || b.finish) && (
            <Section title="Nez, bouche et finale" id="degustation">
              <dl className="tasting">
                {(
                  [
                    ['Nez', b.nose, 'nose'],
                    ['Bouche', b.palate, 'palate'],
                    ['Finale', b.finish, 'finish'],
                  ] as const
                ).map(([label, text, field]) =>
                  text ? (
                    <div key={field}>
                      <dt>
                        {label} <Estimated certainty={b.certainty[field]} />
                      </dt>
                      <dd>{text}</dd>
                    </div>
                  ) : null,
                )}
              </dl>
            </Section>
          )}

          {/* 4. Histoire, seulement si validée (le serveur ne l'envoie pas sinon) */}
          {b.story && (
            <Section title={b.storyTitle ?? 'L’histoire de cette bouteille'} id="histoire">
              <p className="story">{b.story}</p>
            </Section>
          )}

          {/* 5. Profil gustatif : échelles horizontales, axes inconnus masqués, jamais de radar */}
          {documentedAxes.length > 0 && (
            <Section title="Profil gustatif" id="profil">
              <ul className="scales">
                {documentedAxes.map((a) => {
                  const v = b.axes[a.key];
                  return (
                    <li key={a.key}>
                      <span className="scale-label">{a.label}</span>
                      <span className="scale" role="meter" aria-valuemin={0} aria-valuemax={5} aria-valuenow={v.value} aria-label={a.label} aria-valuetext={INTENSITY[v.value]}>
                        {[1, 2, 3, 4, 5].map((i) => (
                          <span key={i} className={i <= v.value ? 'on' : ''} />
                        ))}
                      </span>
                      <span className="scale-value">
                        {INTENSITY[v.value] ?? v.value}
                        {v.certainty === 'estimated' && <span className="star" aria-label=" (estimé)">*</span>}
                      </span>
                    </li>
                  );
                })}
              </ul>
              <p className="footnote">
                Intensités perçues, pas une note de qualité.{anyEstimatedAxis && ' * Estimation non confirmée par une source.'}
              </p>
            </Section>
          )}

          {afterProfile}

          {/* 6. Détails techniques visibles d'emblée, les sources repliées. */}
          {technical.length > 0 && (
            <Section title="Détails techniques" id="details">
              <dl className="technical technical-rows">
                {technical.map((t) => (
                  <div key={t.label}>
                    <dt>{t.label}</dt>
                    <dd>{t.value}</dd>
                  </div>
                ))}
              </dl>
            </Section>
          )}
          {b.sources.length > 0 && (
            <details className="fiche-section fiche-more" data-section="sources">
              <summary>Sources</summary>
              <ul className="sources">
                {b.sources.map((s, i) => (
                  <li key={i}>
                    <span className="muted">{SOURCE_TYPES[s.type] ?? s.type} · </span>
                    {s.url ? (
                      <a href={s.url} target="_blank" rel="noopener noreferrer nofollow">
                        {s.title}
                      </a>
                    ) : (
                      s.title
                    )}
                    {s.publisher && <span className="muted"> · {s.publisher}</span>}
                    {s.retrievedAt && <span className="muted"> · consulté le {formatDate(s.retrievedAt)}</span>}
                  </li>
                ))}
              </ul>
            </details>
          )}

          {opinions}

          {/* 7. Avis externes sourcés, distincts des faits ; chez les hôtes, dernière partie des évaluations */}
          {b.externalRatings.length > 0 && (
            <Section title="Avis externes" id="avis">
              <ul className="ratings">
                {b.externalRatings.map((r, i) => (
                  <li key={i}>
                    <strong>
                      {formatNumber(r.score)} / {formatNumber(r.scaleMax)}
                    </strong>
                    <span className="muted">
                      {[r.reviewer, r.publication, formatDate(r.ratedOn)].filter(Boolean).join(' · ')}
                    </span>
                  </li>
                ))}
              </ul>
              <p className="footnote">Opinions de tiers, citées avec leur source.</p>
            </Section>
          )}

          {/* 8. L'avis des hôtes (lot 8b-2) : chacun sous son nom affiché, selon ses propres réglages, sans moyenne */}
          {opinions === undefined && b.hosts && b.hosts.length > 0 && (
            <Section title="L’avis des hôtes" id="hote">
              {b.hosts.map((h) => (
                <div className="host-opinion" key={h.key} data-testid="avis-hote">
                  <p className="host-opinion-name">
                    <strong>{capitalize(h.name)}</strong>
                    {h.favorite && (
                      <span className="host-favorite" aria-label="Favori">
                        {' '}
                        ♥ Favori
                      </span>
                    )}
                  </p>
                  {h.score !== null && <p className="owner-score">{h.score} / 100</p>}
                  {h.comment && <p>{h.comment}</p>}
                </div>
              ))}
            </Section>
          )}

          {extra}
        </div>
      </div>

      {zoom && (
        <div className="lightbox" role="dialog" aria-modal="true" aria-label={`Photo de ${b.name}`} onClick={() => setZoom(false)}>
          <img src={b.photo.detail ?? b.photo.thumb ?? ''} alt={b.name} />
          <button type="button" className="round lightbox-close" aria-label="Fermer la photo" onClick={() => setZoom(false)}>
            ×
          </button>
        </div>
      )}
    </div>
  );
}

function capitalize(s: string): string {
  return s.charAt(0).toUpperCase() + s.slice(1);
}
