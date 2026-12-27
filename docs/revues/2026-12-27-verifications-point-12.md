# Vérifications finales du plan en 12 points (point 12)

Périmètre : PR 68, 70 à 77 (ergonomie, 9A à 9F, PWA de gestion). Données fictives uniquement ; aucune IA réelle, aucun déploiement.

## Mon carnet (vérifier, pas redévelopper)

| Exigence | Constat | Preuve |
|---|---|---|
| Carte sans identification | Inchangé : session de carte par QR, aucun compte | `CardAccessTest`, `RouteGuardsTest` |
| Enregistrement explicite (dégustation, favori), avis facultatif, brouillon conservé | Conforme | `GuestNotebookTest::test_tasting_without_rating_then_completed_and_a_second_distinct_opinion`, e2e `carnet-degustations` |
| Connexion : e-mail + mot de passe choisi par l'invité (décision de l'hôte du 27.12, au lieu du seul lien de 15 min) | Conforme : un lien à usage unique confirme l'adresse et permet de choisir ou remplacer le mot de passe ; ensuite connexion par mot de passe. Sans passkey invité | `GuestIdentityTest` (lien unique, fenêtre close, mot de passe, tentatives limitées, routes passkey absentes), e2e `carnet` |
| Pas de coût d'envoi supplémentaire | SMTP de l'hébergement existant ; aucun service payant | configuration `MAIL_*` saisie par l'hôte |
| Historique retrouvé sur un autre appareil, jusqu'à suppression par l'invité | Conforme | e2e `carnet` (nouvel appareil), `GuestNotebookTest::test_delete_and_export_my_notebook` |
| Avis multiples datés, références terminées | Conforme | `test_finished_reference_stays_in_the_notebook_marked_without_exposing_its_id`, `test_deleted_reference_keeps_its_name_in_the_notebook` |
| Information sur les données accessibles aux hôtes | **Ajouté** : paragraphe « Confidentialité » du carnet (e-mail, dégustations, avis, favoris ; profil seulement s'il est activé ; rien pour les autres invités ; consultations non suivies) | e2e `carnet` |
| Aucun accès entre invités | Conforme | `test_two_guests_are_isolated`, `test_two_guests_never_see_or_change_each_other` |
| Pas de suivi automatique des consultations | Conforme : aucune écriture à la lecture de la carte | `GuestReviewTest::test_reading_reviews_changes_nothing`, revue du code des contrôleurs de carte |
| Second hôte désactivé | Inchangé (`HOSTS_SECOND_ENABLED=false` par défaut) | `TwoHostsTest` |

## Sécurité

- **Inventaire exact des gardes** (nouveau `RouteGuardsTest`), pour chaque couple méthode/route : `/gestion` = administrateur + TOTP confirmé (avec ou sans confirmation récente) ; `api/card/moi/…` = session de carte + Mon carnet + identité invitée (carnet, export, dégustations organisées, mot de passe, effacement) ; autres `api/card` = session de carte ; `api/ia` = jeton de tâche. Les couples hors règle (connexion, second facteur, confirmation, ouverture du carnet) ont leurs gardes exacts listés ; les six couples publics sont justifiés, et la liste ne peut contenir d'entrée périmée. Toute route nouvelle ou tout garde retiré fait échouer le test.
- Limites de débit toutes nommées sous `/gestion` (`ThrottleKeysTest`).
- Carte : liste blanche `PublicBottleResource` inchangée ; « Demander au sommelier » ne reçoit que des champs publics (`GuestAiAdvisorTest`), quotas atomiques.
- Moteurs : tous simulés ; réponses de moteur traitées comme données non fiables (prix, corrections, suggestions) ; aucune donnée personnelle dans les charges utiles affichées.
- Bundle invité sans code d'administration (`check-guest-bundle`).

## Sauvegarde et restauration

- Nouvelle colonne `purchase_ideas.price_observations` : aller-retour export/restauration vérifié sur le relevé complet (tous ses champs), et archive antérieure sans la colonne restaurable (valeur nulle) — `ExportRestoreTest`.
- Migrations des PR 68 à 77 : additives uniquement.
- L'essai réel de restauration sur TEST reste un prérequis à la production.

## Reste à faire sur TEST (par l'hôte)

Déploiement du paquet unique, recette sur données fictives, installation de la gestion sur Android et iPhone, essai de restauration, WebCron.
