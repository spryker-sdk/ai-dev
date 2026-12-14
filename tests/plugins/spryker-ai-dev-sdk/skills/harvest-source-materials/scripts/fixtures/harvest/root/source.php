<?php

declare(strict_types=1);

// Fixture adapter: listings by /p/<id> links, product pages by the embedded window.__STATE__ object.
return [
    'listing' => static function (string $html, string $url): array {
        $xpath = hv_dom($html);
        $masters = [];
        foreach ($xpath->query('//a[@href]') as $a) {
            $href = hv_abs($url, $a->getAttribute('href'));
            if (preg_match('#/p/([A-Z0-9]+)$#', $href, $m) === 1) {
                $masters[] = ['id' => $m[1], 'url' => $href];
            }
        }
        $next = $xpath->query('//a[@rel="next"]')->item(0);

        return ['masters' => $masters, 'next' => $next instanceof DOMElement ? hv_abs($url, $next->getAttribute('href')) : null];
    },
    'product' => static function (string $html, string $url): ?array {
        $state = hv_embedded_json($html, 'window.__STATE__');
        $p = $state['product'] ?? null;
        if (!is_array($p)) {
            return null;
        }
        $variants = [];
        foreach ($p['colours'] as $c) {
            $variants[] = [
                'code' => $c['code'], 'name' => $c['name'], 'complete' => $c['complete'], 'url' => $c['url'] ?? null,
                'price_gross' => $c['price'] ?? null, 'currency' => $c['currency'] ?? null,
                'sizes' => $c['sizes'] ?? [], 'images' => $c['images'] ?? [],
            ];
        }

        return ['id' => $p['id'], 'name' => $p['name'], 'url' => $url, 'breadcrumb' => $p['breadcrumb'], 'copy' => $p['copy'] ?? '', 'related' => $p['related'] ?? [], 'variants' => $variants];
    },
];
