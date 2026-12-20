# 0004 — PHPUnit au lieu de Pest

Le plan 1a mentionnait Pest. L’environnement de développement de Claude ne pouvait pas télécharger les paquets Pest et Larastan (accès GitHub restreint au seul dépôt du projet). PHPUnit 12, fourni avec Laravel, couvre les mêmes besoins. Larastan (analyse statique) pourra être ajouté dans une PR séparée, vérifiée par la CI.
