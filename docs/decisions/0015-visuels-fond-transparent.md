# 0015 — Visuels des bouteilles à fond transparent

**Statut :** décidé par Lionel le 22.12.2026 ; mis en œuvre le 24.12.2026 à sa demande (photos, import ETIF, carte, démonstration).

1. **Cible** : chaque visuel publiable de bouteille est détouré, sur fond réellement transparent (WebP avec canal alpha). Le halo ambré reste un effet CSS de l'interface, jamais incrusté dans l'image.
2. **Prise en charge prévue** : WebP transparent natif dans toutes les variantes (master, detail, thumb), dans le traitement des photos (`BottlePhoto` : plus de fond anthracite imposé pour un visuel détouré) et dans l'import ETIF (média harmonisé `segmentation_composite` accepté avec alpha, contrôlé).
3. **Affichage** : le fondu des bords (masque CSS) ne s'applique qu'aux images à fond opaque (démonstration, photos non détourées). Jamais aux images détourées : il atténuerait les contours de la bouteille.
4. **Démonstration** : les images fictives sont détourées (outil local gratuit, hors ligne) ; relancer `DemoSeeder` met à jour leurs seules photos, sans doublon.
7. **Mise en œuvre** : colonne additive `media.has_alpha` (détection sur l'image) ; la carte reçoit `photo.transparent` (liste blanche testée) ; classe `cutout` : pas de masque, ombre portée douce, halo CSS. Une photo opaque garde le fond anthracite et le fondu des bords.
5. **Import initial** : ChatGPT prépare les visuels transparents de la collection de Lionel (import sur TEST d'abord). Validation visuelle individuelle maintenue.
6. **Futur lot IA (lot 2)** : le détourage automatique produit ce même format. Aucun service payant supplémentaire sans l'accord de Lionel.
