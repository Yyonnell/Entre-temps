# 0020 — Identité invitée de Mon carnet (lot 3b)

Statut : proposé (PR du lot 3b). Arbitrage de Lionel du 25.12.2026 (12h42, dans son fil) : **lien e-mail + passkey
facultative**. Un relais antérieur (#26, 12h29) mentionnait « sans passkey invité » : la question est reposée à Lionel ;
selon sa réponse, le point 6 est conservé ou retiré de cette PR.
**Mise à jour du 25.12.2026 (16h16) : Lionel retient « juste mail + mot de passe » ; passkey invité retirée,
voir la décision 0025.**

## Contexte

CDC v0.16 §2 et §5 : l'identification n'intervient que lorsque l'invité veut conserver ou retrouver ses
données ; connexion sans mot de passe par lien personnel à usage unique et à durée limitée ; passkey
facultative ensuite ; récupération par e-mail sur un nouvel appareil. La carte reste consultable sans
identification, et l'identité ne remplace jamais l'accès à la carte privée.

## Décision

1. **Lien personnel** : jeton aléatoire de 256 bits dans le fragment d'URL (`#carnet=…`), jamais envoyé au
   serveur par le navigateur ni ouvert par un robot de messagerie (l'échange se fait par POST en JavaScript).
   Seule son empreinte SHA-256 est stockée. Usage unique (verrou de ligne), validité 15 minutes
   (`GUEST_LINK_MINUTES`, plafonnée à 15).
2. **Pas d'invité sans adresse confirmée** : la demande ne crée qu'un lien ; l'invité est créé à l'ouverture.
   La réponse à une demande est identique que l'adresse soit connue, nouvelle ou limitée (pas d'énumération).
3. **Limites** : 3 liens par adresse sur 15 minutes, 5 demandes par minute et par adresse IP ; ouverture du
   lien et connexion par appareil limitées à 10 par minute ; compteurs propres au carnet.
4. **Séparation des accès** :
   - demander un lien et se connecter par appareil exigent la session de carte (pas de relais d'e-mails pour un inconnu) ;
   - ouvrir le lien reçu est possible sans session de carte (nouvel appareil) mais n'ouvre pas la carte ;
   - toutes les autres actions exigent la session de carte **et** l'identité, vérifiées à chaque requête.
5. **Session** : cookie distinct `et_carnet` (HttpOnly, SameSite=Lax, Secure selon l'environnement), valeur
   aléatoire dont seule l'empreinte est en base, durée glissante de 180 jours (`GUEST_SESSION_DAYS`).
   Une nouvelle connexion sur l'appareil remplace la précédente. Aucune donnée de carnet sur l'appareil.
6. **Appareil reconnu (passkey)** : facultatif, après identification ; vérification de l'utilisateur
   exigée ; 5 appareils au plus. Table `guest_passkeys` distincte de celle de l'administrateur : une clé
   d'invité n'ouvre jamais `/gestion`, une clé d'administrateur n'ouvre jamais un carnet. Retirer un
   appareil ferme les autres connexions de l'invité. L'interface invitée parle d'« appareil reconnu »
   (empreinte, Face ID), jamais de clé d'accès d'administration (contrôle du bundle invité).
7. **Confidentialité** : adresse masquée côté invité (`i•••@exemple.ch`) ; « Quitter mon carnet sur cet
   appareil », « Fermer mes autres connexions », « Effacer mon carnet et mon adresse ». Lionel voit la liste
   dans Plus › Invités de Mon carnet et peut effacer un invité (confirmation récente). Les deux effacements
   passent par `GuestIdentity::erase` : en une transaction, tous les liens de l'adresse (verrouillés puis
   supprimés), puis l'invité retrouvé par son adresse, ses sessions et appareils. Un ancien lien ne peut donc
   pas recréer le carnet, même ouvert au même instant.
8. **Sauvegarde** : `guests` est exporté (le carnet doit survivre d'une année à l'autre) ; liens, sessions et
   appareils reconnus sont exclus et vidés à la restauration (nouvelle connexion par e-mail).
9. **E-mail** : envoi immédiat par le mailer Laravel. En TEST/PROD, SMTP authentifié d'une adresse
   Infomaniak existante (limite de 200 à 500 envois par 24 h selon l'offre e-mail, sans coût supplémentaire ;
   sans offre e-mail, 50 envois non authentifiés par `mail()`). En cas d'échec : réponse « envoi indisponible »,
   sans détail, et l'interface ne prétend jamais que le lien est parti. Aucun lien sans preuve de possession
   de la boîte : pas de commande de secours. Les transports `log` et `array` (jeton en clair ou non envoyé)
   sont refusés hors essais, et `app:deploy-check` échoue si `GUEST_NOTEBOOK=true` sans envoi réel.
10. **Maintenance** : `carnet:purge` (planifiée et lancée par le WebCron quotidien) supprime liens expirés et
    sessions échues.
11. **Activation** : `GUEST_NOTEBOOK=false` par défaut. Tant que le carnet (3c) n'est pas livré, l'entrée
    « Mon carnet » et ses routes n'existent pas pour les invités (aucun bouton factice). Activée en e2e.

## À valider par Lionel avant activation

- Adresse d'expédition (une adresse Infomaniak existante) et mot de passe SMTP dans `.env` du serveur ; essai réel
  d'envoi lors de la recette d'activation.
- Durée d'identification proposée : 180 jours glissants (lien : 15 minutes).
- Reconnaissance d'appareil (point 6) : conservée ou retirée selon la réponse de Lionel.
- Conservation : l'adresse est gardée tant que l'invité ne l'efface pas (ou que Lionel ne l'efface pas).

## Suite

3c (dégustations, favoris, appréciations, isolation des données entre invités) s'appuie sur
`guest.identity` ; 3d (profil facultatif dans Me conseiller) ensuite.
