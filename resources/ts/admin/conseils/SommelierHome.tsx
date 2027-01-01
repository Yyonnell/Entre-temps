import type { MouseEvent } from 'react';
import { Icon, type IconName } from '../../shared/Icon';
import { CHARLES, CHARLES_TITLE } from '../../shared/charles';
import { navigate } from '../router';

const ENTRIES: { label: string; hint: string; to: string; icon: IconName }[] = [
  { label: 'Mes goûts', hint: 'Comprendre et ajuster votre profil gustatif.', to: '/gestion/sommelier/gouts', icon: 'glass' },
  { label: 'Conseils d’achat', hint: 'Analyser une offre ou découvrir des suggestions.', to: '/gestion/sommelier/conseils', icon: 'idea' },
  { label: 'Ma liste d’envies', hint: 'Retrouver les bouteilles que vous envisagez.', to: '/gestion/sommelier/envies', icon: 'heart' },
];

/** Accueil du sommelier (direction artistique du 01.01) : qui est Charles, puis ses trois entrées sur toute la largeur. */
export function SommelierHome() {
  const go = (to: string) => (e: MouseEvent) => {
    e.preventDefault();
    navigate(to);
  };
  return (
    <section className="plus advice" aria-labelledby="sommelier-titre">
      <h1 id="sommelier-titre" className="card-title">
        Mon <span>sommelier</span>
      </h1>
      <div className="charles-card charles-hero">
        <Icon name="bow" className="charles-bow" />
        <p className="charles-card-text">
          <strong>{CHARLES}</strong>
          <span>{CHARLES_TITLE}</span>
        </p>
      </div>
      <nav aria-label="Entrées de Mon sommelier">
        <ul className="entry-list">
          {ENTRIES.map((t) => (
            <li key={t.to}>
              <a className="entry" href={t.to} onClick={go(t.to)}>
                <Icon name={t.icon} />
                <span className="entry-text">
                  <strong>{t.label}</strong>
                  <span className="muted">{t.hint}</span>
                </span>
                <span className="chevron" aria-hidden="true">
                  ›
                </span>
              </a>
            </li>
          ))}
        </ul>
      </nav>
      <p className="muted">{CHARLES} utilise l’IA uniquement à votre demande.</p>
    </section>
  );
}
