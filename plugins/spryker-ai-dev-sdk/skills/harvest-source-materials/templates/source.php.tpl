<?php

/**
 * Source adapter for harvest.php: the only part of the fetcher that knows this source's pages.
 * harvest.php does the fetching, caching, retries, caps, image paths, coverage and exports.
 *
 * Fill both functions from the survey (README.md, Pass A). Prefer a structured payload (JSON-LD, an
 * embedded JSON state blob) over markup. Helpers that harvest.php defines:
 *   hv_dom($html): DOMXPath           hv_json_ld($html): list<array>
 *   hv_abs($baseUrl, $href): string   hv_embedded_json($html, $marker): ?array
 *
 * listing(): the product masters a listing page shows, and the next page URL or null.
 * product(): one master record, or null when the page holds no product. Each variant is one colour (or
 * the single variant of a source without a colour axis: code ''). A variant with 'complete' => false and
 * its own 'url' is fetched on its own page for heroes (and for the imagery of extra supporting colours).
 * Image 'label' is the source's own label for the asset; harvest.php maps it to a role (main, action,
 * secondary, detail, swatch) and keeps the label.
 */

declare(strict_types=1);

return [
    'listing' => static function (string $html, string $url): array {
        $xpath = hv_dom($html);
        $masters = [];
        foreach ($xpath->query('//a[@href]') ?: [] as $a) {
            $href = hv_abs($url, $a->getAttribute('href'));
            // Adjust: the product URL pattern the survey found, and which part is the master id.
            if (preg_match('#/p/([A-Za-z0-9_-]+)#', $href, $m) === 1) {
                $masters[$m[1]] = ['id' => $m[1], 'url' => $href];
            }
        }
        $links = $xpath->query('//a[@rel="next"]');
        $next = $links !== false ? $links->item(0) : null;

        return ['masters' => array_values($masters), 'next' => $next instanceof DOMElement ? hv_abs($url, $next->getAttribute('href')) : null];
    },

    'product' => static function (string $html, string $url): ?array {
        foreach (hv_json_ld($html) as $node) {
            if (($node['@type'] ?? '') !== 'Product') {
                continue;
            }
            $offer = $node['offers'] ?? [];
            $offer = isset($offer[0]) ? $offer[0] : $offer;
            $images = array_map(static fn ($u): array => ['url' => hv_abs($url, (string) $u), 'label' => 'packshot'], (array) ($node['image'] ?? []));

            return [
                'id' => (string) ($node['productID'] ?? $node['sku'] ?? basename(parse_url($url, PHP_URL_PATH) ?: $url)),
                'name' => (string) ($node['name'] ?? ''),
                'url' => $url,
                'breadcrumb' => [],
                'copy' => (string) ($node['description'] ?? ''),
                'details' => [],
                'related' => [],
                'variants' => [[
                    'code' => '',
                    'name' => '',
                    'complete' => true,
                    'price_gross' => isset($offer['price']) ? (float) $offer['price'] : null,
                    'price_net' => null,
                    'currency' => (string) ($offer['priceCurrency'] ?? ''),
                    'sizes' => [],
                    'images' => $images,
                ]],
            ];
        }

        return null;
    },
];
