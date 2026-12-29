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

    /** @return array{url: string, site: string, text: string} */
    public function read(string $url): array
    {
        $page = $this->fetch->page(PageLink::parse($url)->url);
        $link = PageLink::parse($page['url']);
        // Refuse aussi une page de vérification ou sans contenu reconnaissable.
        PageOffer::shape($page['html'], $link);

        return ['url' => $link->url, 'site' => (string) preg_replace('/\Awww\./', '', $link->host), 'text' => self::extract($page['html'])];
    }

    public static function extract(string $html): string
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $ok = $html !== '' && $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $ok) {
            return '';
        }
        $x = new DOMXPath($dom);
        foreach (iterator_to_array($x->query('//script|//style|//noscript|//template|//svg|//nav|//header|//footer|//form|//aside|//head') ?: []) as $n) {
            $n->parentNode?->removeChild($n);
        }
        $lines = [];
        foreach ($x->query('//body//text()') ?: [] as $t) {
            $lines[] = $t->nodeValue;
        }

        return (string) LiveText::clean(html_entity_decode(implode(' ', $lines), ENT_QUOTES | ENT_HTML5, 'UTF-8'), self::MAX);
    }
}
