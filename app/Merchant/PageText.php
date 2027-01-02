<?php

namespace App\Merchant;

use App\Ai\Live\LiveText;
use DOMDocument;
use DOMXPath;

/**
 * Texte visible d'une page publique collée par l'hôte (décision 0078), lue sous les contrôles de PublicFetch : sans menu,
 * script ni formulaire, réduit et jamais enregistré. Il sert de source, pas de consigne.
 */
final class PageText
{
    public const MAX = 6000;

    public function __construct(private PublicFetch $fetch) {}

    public function reads(): int
    {
        return $this->fetch->reads;
    }

    /** @return array{url: string, site: string, text: string, blocks: list<array{level: int, title: string, text: string}>, photo: ?array{url: string, name: string, license: ?string}} */
    public function read(string $url): array
    {
        $page = $this->fetch->page(PageLink::parse($url)->url);
        $link = PageLink::parse($page['url']);
        // Refuse aussi une page de vérification ou sans contenu reconnaissable.
        PageOffer::shape($page['html'], $link);

        return ['url' => $link->url, 'site' => (string) preg_replace('/\Awww\./', '', $link->host), 'text' => self::extract($page['html']), 'blocks' => self::blocks($page['html']), 'photo' => PageOffer::photo($page['html'], $link)];
    }

    public static function extract(string $html): string
    {
        $x = self::visible($html);
        $lines = [];
        foreach ($x?->query('//body//text()') ?: [] as $t) {
            $lines[] = $t->nodeValue;
        }

        return self::plain($lines, self::MAX);
    }

    /**
     * Le même texte découpé par titres, le titre de la page en tête (niveau 0) : dit de quelle bouteille parle un passage.
     *
     * @return list<array{level: int, title: string, text: string}>
     */
    public static function blocks(string $html): array
    {
        $x = self::visible($html);
        // Le résumé que la page donne d'elle-même : souvent le seul texte lisible d'une boutique en ligne.
        $summary = preg_match('#<meta\s[^>]*(?:name|property)=["\'](?:og:)?description["\'][^>]*>#i', $html, $tag) && preg_match('#content=(["\'])(.*?)\1#is', $tag[0], $said) ? [$said[2].' '] : [];
        // La fiche que la page publie pour les moteurs dit parfois plus que son texte, rempli plus tard par un script.
        array_push($summary, ...PageOffer::told($html));
        $blocks = [['level' => 0, 'title' => preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m) ? [$m[1]] : [], 'text' => $summary]];
        $open = null;
        foreach ($x?->query('//body//text()') ?: [] as $t) {
            $heading = $x->query('ancestor::*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6][1]', $t)->item(0);
            if ($heading !== null && ($open === null || ! $heading->isSameNode($open))) {
                $open = $heading;
                $blocks[] = ['level' => (int) substr($heading->nodeName, 1), 'title' => [], 'text' => []];
            }
            $blocks[count($blocks) - 1][$heading === null ? 'text' : 'title'][] = $t->nodeValue;
        }

        return array_map(fn (array $b) => ['level' => $b['level'], 'title' => self::plain($b['title'], 300), 'text' => self::plain($b['text'], self::MAX)], $blocks);
    }

    /** @param  list<?string>  $parts */
    private static function plain(array $parts, int $max): string
    {
        return (string) LiveText::clean(html_entity_decode(implode(' ', $parts), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $max);
    }

    /** Page sans menu, script ni formulaire. */
    private static function visible(string $html): ?DOMXPath
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $ok = $html !== '' && $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $ok) {
            return null;
        }
        $x = new DOMXPath($dom);
        foreach (iterator_to_array($x->query('//script|//style|//noscript|//template|//svg|//nav|//header[not(ancestor::main or ancestor::article)]|//footer|//form|//aside|//head') ?: []) as $n) {
            $n->parentNode?->removeChild($n);
        }

        return $x;
    }
}
