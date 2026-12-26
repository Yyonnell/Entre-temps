import { EventsPanel } from './degustations/EventsPanel';
import { navigate } from './router';

const LINKS: [string, string, string][] = [
  ['/gestion/avis', 'Avis invités', 'Dégustations, favoris et appréciations enregistrés par les invités ; profils qu’ils ont activés.'],
  ['/gestion/invites', 'Invités de Mon carnet', 'Adresses confirmées par lien e-mail, mot de passe choisi ou non, effacement à la demande.'],
];

/** Rubrique « Dégustations » (lots 6b et 6e) : dégustations organisées et retours des invités. */
export function DegustationsPage() {
  return (
    <section aria-labelledby="degustations-titre" className="plus">
      <h1 id="degustations-titre">Dégustations</h1>
      <p className="muted">Vos dégustations organisées et les appréciations enregistrées par vos invités. Vos propres évaluations restent dans la Collection.</p>
      <nav aria-label="Dégustations" className="plus-nav">
        <ul>
          {LINKS.map(([href, title, help]) => (
            <li key={href}>
              <a href={href} onClick={(e) => (e.preventDefault(), navigate(href))}>
                <strong>{title}</strong>
                <span className="muted small">{help}</span>
                <span className="chevron" aria-hidden="true">
                  ›
                </span>
              </a>
            </li>
          ))}
        </ul>
      </nav>
      <EventsPanel />
    </section>
  );
}
