# 0003 — TOTP configuré en console

Le secret TOTP est créé et confirmé uniquement en console (`admin:create`, `admin:reset-2fa`). Le navigateur ne connaît jamais d’état « mot de passe seul ». La désactivation du TOTP par le web est bloquée.
