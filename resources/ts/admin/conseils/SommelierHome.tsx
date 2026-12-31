import type { MouseEvent } from 'react';
import { Icon, type IconName } from '../../shared/Icon';
import { CHARLES, CHARLES_TITLE } from '../../shared/charles';
import { navigate } from '../router';

const ENTRIES: { label: string; hint: string; to: string; icon: IconName }[] = [
  { label: 'Mes goûts', hint: 'Ce que vous appréciez, et ce qui est juste ou à corriger', to: '/gestion/sommelier/gouts', icon: 'glass' },
  { label: 'Conseils d’achat', hint: `Analyser une offre avec ${CHARLES}, ou voir ses suggestions`, to: '/gestion/sommelier/conseils', icon: 'idea' },
  { label: 'Ma liste d’envies', hint: 'Les bouteilles envisagées, avec leur analyse', to: '/gestion/sommelier/envies', icon: 'heart' },
];

/** Mon sommelier en trois entrées visuelles (mandat ergonomie du 27.12), à la place de la longue page. */
export function SommelierHome() {
  const go = (to: string) => (e: MouseEvent) => {
    e.preventDefault();
    navigate(to);
  };
  return (
    <section className="plus advice" aria-labelledby="sommelier-titre">
      <h1 id="sommelier-titre">Mon sommelier – {CHARLES}</h1>
      <p className="charles-title">{CHARLES_TITLE}</p>
      <p className="muted">Vos goûts sont calculés ici, à partir de vos évaluations. {CHARLES}, sommelier virtuel, n’utilise l’IA que lorsque vous le demandez. Un prix ou une source vient toujours d’un site cité.</p>
      <nav aria-label="Entrées de Mon sommelier">
        <ul className="tiles tiles-main">
          {ENTRIES.map((t) => (
            <li key={t.to}>
              <a className="tile" href={t.to} onClick={go(t.to)}>
                <Icon name={t.icon} />
                <span className="tile-label">{t.label}</span>
                <span className="tile-hint">{t.hint}</span>
              </a>
            </li>
          ))}
        </ul>
      </nav>
    </section>
  );
}
