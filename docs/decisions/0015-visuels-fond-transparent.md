# 0015 — Visuels des bouteilles à fond transparent

**Statut :** décidé par Lionel le 22.12.2026. Planifié, non développé (recette TEST en cours).

1. **Cible** : chaque visuel publiable de bouteille est détouré, sur fond réellement transparent (WebP avec canal alpha). Le halo ambré reste un effet CSS de l'interface, jamais incrusté dans l'image.
2. **Prise en charge prévue** : WebP transparent natif dans toutes les variantes (master, detail, thumb), dans le traitement des photos (`BottlePhoto` : plus de fond anthracite imposé pour un visuel détouré) et dans l'import ETIF (média harmonisé `segmentation_composite` accepté avec alpha, contrôlé).
3. **Affichage** : le fondu des bords (masque CSS) ne s'applique qu'aux images à fond opaque (démonstration, photos non détourées). Jamais aux images détourées : il atténuerait les contours de la bouteille.
4. **Provisoire** : les images de démonstration gardent le fondu.
5. **Import initial** : ChatGPT prépare les visuels transparents de la collection de Lionel (import sur TEST d'abord). Validation visuelle individuelle maintenue.
6. **Futur lot IA (lot 2)** : le détourage automatique produit ce même format. Aucun service payant supplémentaire sans l'accord de Lionel.
