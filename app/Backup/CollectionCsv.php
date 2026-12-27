<?php

namespace App\Backup;

use Illuminate\Database\Connection;

/**
 * Vue tableur de la collection, pour une lecture sans l'application (Excel, Numbers, LibreOffice).
 * Séparateur « ; », UTF-8 avec BOM ; une cellule qui commencerait par = + - @ est neutralisée.
 * La restauration ne lit jamais ce fichier : elle repart des tables JSON.
 */
final class CollectionCsv
{
    private const HEADERS = [
        'Nom', 'Marque', 'Catégorie', 'Statut', 'À la carte', 'Pays', 'Région', 'Degré', 'Âge', 'Millésime', 'Volume (ml)',
        'Dernier achat (CHF)', 'Date d’achat', 'Fournisseur', 'Prix du marché (CHF)', 'Dernière note /100', 'Date de la note',
        'Commentaire', 'Favori', 'Notes personnelles', 'Identifiant',
    ];

    public function __construct(private Connection $db) {}

    public function build(): string
    {
        $lastPurchase = $this->db->table('acquisitions as a')
            ->select('a.bottle_id', 'a.price_chf', 'a.acquired_on', 'a.supplier')
            ->whereRaw('a.id = (select a2.id from acquisitions a2 where a2.bottle_id = a.bottle_id order by a2.acquired_on desc, a2.id desc limit 1)')
            ->get()->keyBy('bottle_id');
        $lastRating = $this->db->table('owner_ratings as r')
            ->select('r.bottle_id', 'r.score_100', 'r.rated_on', 'r.comment')
            // Lot 8b : colonnes de note du propriétaire historique (comme avant) ; l'export chiffré complet garde
            // les évaluations de chaque hôte.
            ->whereNull('r.host_id')
            ->whereRaw('r.id = (select r2.id from owner_ratings r2 where r2.bottle_id = r.bottle_id and r2.host_id is null order by r2.rated_on desc, r2.id desc limit 1)')
            ->get()->keyBy('bottle_id');
        $notes = $this->db->table('owner_bottle_notes')->get()->keyBy('bottle_id');

        $bottles = $this->db->table('bottles as b')
            ->leftJoin('categories as c', 'c.id', '=', 'b.category_id')
            ->select('b.*', 'c.name as category_name')
            ->orderBy('b.name')->orderBy('b.id')
            ->get();

        $out = fopen('php://temp', 'w+b');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::HEADERS, ';', '"', '');
        foreach ($bottles as $b) {
            $p = $lastPurchase[$b->id] ?? null;
            $r = $lastRating[$b->id] ?? null;
            $n = $notes[$b->id] ?? null;
            fputcsv($out, array_map(self::cell(...), [
                $b->name, $b->brand, $b->category_name,
                $b->status === 'finished' ? 'Terminée' : 'Disponible',
                $b->status === 'available' && $b->published_at !== null ? 'oui' : 'non',
                $b->country, $b->region, $b->abv, $b->age_statement, $b->vintage, $b->volume_ml,
                $p?->price_chf, $p?->acquired_on, $p?->supplier, $n?->market_price_chf,
                $r?->score_100, $r?->rated_on, $r?->comment,
                $n && $n->favorite ? 'oui' : '', $n?->notes, $b->uuid,
            ]), ';', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    private static function cell(mixed $value): string
    {
        $text = $value === null ? '' : (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $text) ? "'".$text : $text;
    }
}
