# 0002 — Accès à la carte par lien révocable

Jeton 256 bits dans le fragment d’URL (`#acces=`), échangé par POST contre une session rattachée au lien. Révoquer coupe toutes les sessions ; renouveler remplace le lien et impose de réimprimer le QR. Le jeton est conservé chiffré pour réimprimer le QR d’un lien encore actif (compromis assumé, voir `docs/securite.md`).
