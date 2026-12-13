<?php

/**
 * The fake shop of verifier-run.test.php (php -S router): storefront store DE in de_DE, Back Office,
 * Merchant Portal, Glue and Glue backend on one host. The JSON file in FAKE_SHOP_MODE switches defects on.
 * A second server with this router stands for an image host (a CDN): the paths /cdn/*; /cdn/a.jpg logs each
 * request to the file in `imageLog` of the mode.
 */

$mode = json_decode((string)@file_get_contents((string)getenv('FAKE_SHOP_MODE')), true) ?: [];
$on = static fn (string $flag): bool => !empty($mode[$flag]);
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$bearer = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
$page = static function (string $body, string $lang = 'de'): bool {
    header('Content-Type: text/html; charset=utf-8');
    echo "<!DOCTYPE html>\n<html lang=\"{$lang}\" data-locale=\"de_DE\"><head><title>Shop</title></head><body>{$body}</body></html>";

    return true;
};
$redirect = static function (string $to): bool {
    header('Location: ' . $to, true, 302);

    return true;
};
$form = static fn (string $action): string => '<form name="loginForm" method="post" action="' . $action . '"><input type="email" name="email"><input type="password" name="password"><button>Anmelden</button></form>';
$passwordOk = static fn (): bool => ($_POST['password'] ?? '') === 'secret' && !$on('badLogin');
$header = $on('noTranslation') ? '<input placeholder="Search"><a href="/DE/de/cart">Cart</a>' : '<input placeholder="Suche"><a href="/DE/de/cart">Warenkorb</a>';
$header = $on('noShopText') ? '<input placeholder=""><a href="/DE/de/cart">&#128722;</a>' : $header;
$footer = $on('noShopText') ? '' : '<footer><p>Erhalten Sie Neuigkeiten zu unseren Produkten.</p></footer>';
$header .= $on('rawKeys') ? '<button aria-label="cart.mini_cart.title">x</button><span>global.search</span>' : ($on('noShopText') ? '' : '<button aria-label="Mini-Warenkorb">x</button>');
$price = $on('wrongCurrency') ? '<span class="money-price">$12.50</span>' : '<span class="money-price">12,50 €</span>';
// The elements of the product types, in the shapes of a b2b demo shop PDP (trimmed): the packaging unit
// selector wraps the quantity field of every PDP; only a concrete page has the amount field and the sales units.
$quantity = static fn (string $inside = ''): string => "<packaging-unit-quantity-selector class=\"custom-element packaging-unit-quantity-selector\" data-qa=\"component packaging-unit-quantity-selector\" json='{&quot;isAddToCartDisabled&quot;:false}' decimal-separator=','>"
    . "<quantity-counter class=\"custom-element quantity-counter\" data-qa=\"component quantity-counter quantity\" value='1' type='number' name='quantity'></quantity-counter>{$inside}</packaging-unit-quantity-selector>";
$variants = "<variant-configurator class=\"custom-element variant-configurator\" data-qa=\"component variant-configurator\"><form method=\"GET\"><div class=\"variant__title\">Packaging unit</div>"
    . "<custom-select class=\"custom-element custom-select\" data-qa=\"component custom-select attribute[packaging_unit]\"><select class=\"custom-select__select js-custom-select\" auto-init name='attribute[packaging_unit]' data-form-submitter>"
    . "<option value=\"\" >Bitte einen Attributwert wählen</option><option value=\"Item\" >Item</option><option value=\"5-pack\" >5-pack</option></select></custom-select></form></variant-configurator>";
$puConcrete = ($_GET['attribute']['packaging_unit'] ?? '') === 'Item';
$markers = [
    '/DE/de/cfg' => '<div class="configuration-form" data-qa="component configuration-form"><form name="product_configurator_request_data_form" method="post" action="/DE/de/product-configurator-gateway/request"><button class="button">Konfigurieren</button></form></div>',
    '/DE/de/bnd' => '<div class="bundle-items" data-qa="component bundle-items"><h2 class="bundle-items__title title title--h6">Das Bundle enthält</h2><div class="bundle-items__item"><a href="/DE/de/produkt-a-1">Produkt A</a></div></div>',
    '/DE/de/opt' => "<div class=\"product-options\"><div class=\"product-options__item\"><div class=\"product-options__title\">Garantie</div><custom-select class=\"custom-element custom-select\" data-qa=\"component custom-select product-option[product.option.group.name.warranty]\"><select class=\"custom-select__select js-custom-select\" auto-init name='product-option[product.option.group.name.warranty]'><option value=\"0\">Option wählen</option><option value=\"5\"> 1 Jahr 0,00 € </option></select></custom-select></div></div>",
    '/DE/de/pu' => $puConcrete ? $quantity('<div class="col packaging-unit-quantity-selector__unit-field"><input type="hidden" value="1" name="amount-sales-unit[PU-1]" data-qa=\'quantity-input\' disabled><input class="js-packaging-unit-quantity-selector__amount" type="hidden" value="1" name="amount[PU-1]"></div>') : $variants,
    '/DE/de/mu' => $quantity('<div class="col packaging-unit-quantity-selector__unit-field"><div class="packaging-unit-quantity-selector__unit-field-label">Verkaufseinheiten:</div><custom-select class="custom-element custom-select custom-select--small" data-qa="component custom-select id-product-measurement-sales-unit"><select class="custom-select__select js-custom-select js-packaging-unit-quantity-selector__select-measurement-unit" auto-init name=\'id-product-measurement-sales-unit\'><option value="7" selected>Meter</option><option value="8" >Stück</option></select></custom-select></div>'),
    '/DE/de/of' => "<seller-list class=\"custom-element seller-list\"><ul class=\"seller-list__items\"><seller-list-item class=\"custom-element seller-list-item seller-list__item\" data-qa=\"component seller-list-item\" offer-reference=''><span class=\"radio seller-list-item__radio\" data-qa=\"component radio product_offer_reference\" type='radio' checked name='product_offer_reference' value=''></span><span class=\"seller-list-item__name\">Shop GmbH</span></seller-list-item>"
        . "<seller-list-item class=\"custom-element seller-list-item seller-list__item\" data-qa=\"component seller-list-item\" offer-reference='OFR-1'><span class=\"radio seller-list-item__radio\" data-qa=\"component radio product_offer_reference\" type='radio' name='product_offer_reference' value='OFR-1'></span><span class=\"seller-list-item__name\">Händler AG</span></seller-list-item></ul></seller-list>",
    '/DE/de/gc' => '<div class="variant-configurator"><select name="attributes[value]"></select></div>',
    '/DE/de/configurable-bundle/configurator/template-selection' => '<div class="template-list" data-qa="component template-list"><ul class="grid"><li class="col"><a href="/DE/de/configurable-bundle/configurator/1/slots" class="template-list__item-title"><span class="template-list__item-name">Vorlage</span></a></li></ul></div>',
    '/DE/de/sets/set-1' => '<div class="product-set-details">Set</div>',
    '/DE/de/produkt-a-1' => '<h1>Produkt A</h1>',
];
// Without the element: the generic parts stay (the quantity selector of every PDP, an empty template list, the own seller line).
$withoutMarkers = [
    '/DE/de/pu' => $puConcrete ? $quantity() : $variants,
    '/DE/de/mu' => $quantity(),
    '/DE/de/of' => "<seller-list class=\"custom-element seller-list\"><ul class=\"seller-list__items\"><seller-list-item class=\"custom-element seller-list-item seller-list__item\" data-qa=\"component seller-list-item\" offer-reference=''><span class=\"radio seller-list-item__radio\" type='radio' checked name='product_offer_reference' value=''></span></seller-list-item></ul></seller-list>",
    '/DE/de/configurable-bundle/configurator/template-selection' => '<div class="template-list" data-qa="component template-list"><ul class="grid"></ul></div>',
    '/DE/de/produkt-a-1' => '<h1>Produkt A</h1>',
];

if ($path === '/DE/de/' || $path === '/DE/de') {
    $second = $on('jsBlocks') ? '<script>window.slides = [{"title": "Zweite Folie"}];</script>' : '<section class="jumbotron"><h2>Zweite Folie</h2></section>';
    $featured = $on('missingBlock') ? '' : '<section class="section"><h2 class="section__title">Empfohlene Produkte</h2></section>';

    return $page("<header>{$header}</header><nav><a href=\"/DE/de/login\">Anmelden</a><a href=\"/DE/de/kategorie\">Kategorie</a></nav>"
        . "<section class=\"jumbotron\"><h2>Erste Folie</h2></section>{$second}{$featured}{$footer}", $on('wrongLang') ? 'en' : 'de');
}
if ($path === '/DE/de/kategorie') {
    $src = $on('remoteImage') ? $mode['imageBase'] . ($mode['imagePath'] ?? '/cdn/a.jpg') : '/img/a.png';
    $tile = '<product-item class="product-item" data-qa="component product-item"><a class="product-item__link-detail-page" href="/DE/de/produkt-a-1"><img class="lazy-image__image" src="data:image/png;base64,AAAA" data-src="' . $src . '" alt="Produkt A"></a></product-item>';

    return $page("<header>{$header}</header><div data-qa=\"component view-mode-switch\"></div>" . ($on('noTiles') ? '' : $tile . $tile));
}
if ($path === '/img/a.png') {
    if ($on('badImage')) {
        http_response_code(404);
        header('Content-Type: text/html');
        echo 'not found';

        return true;
    }
    header('Content-Type: image/png');
    echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');

    return true;
}
if ($path === '/cdn/a.jpg') {
    file_put_contents((string)$mode['imageLog'], json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'host' => $_SERVER['HTTP_HOST'] ?? '', 'range' => $_SERVER['HTTP_RANGE'] ?? null, 'cookie' => $_SERVER['HTTP_COOKIE'] ?? null, 'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null]) . "\n", FILE_APPEND);
    $jpeg = "\xFF\xD8\xFF\xE0" . str_repeat('x', 3000);
    $range = preg_match('/^bytes=(\d+)-(\d+)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $r) === 1 ? [(int)$r[1], min((int)$r[2], strlen($jpeg) - 1)] : null;
    header('Content-Type: image/jpeg');
    if ($range !== null) {
        http_response_code(206);
        header('Content-Range: bytes ' . $range[0] . '-' . $range[1] . '/' . strlen($jpeg));
        echo substr($jpeg, $range[0], $range[1] - $range[0] + 1);

        return true;
    }
    echo $jpeg;

    return true;
}
if ($path === '/cdn/moved.jpg') {
    return $redirect('http://elsewhere.shop.invalid/a.jpg');
}
if (isset($markers[$path])) {
    return $page("<header>{$header}</header>" . ($on('noMarkers') ? $withoutMarkers[$path] ?? '' : $markers[$path]) . $price);
}
if ($path === '/DE/de/customer/overview') {
    return isset($_COOKIE['yves']) || $on('noAuthRedirect') ? $page('<h1>Übersicht</h1>') : $redirect('/DE/de/login');
}
if ($path === '/DE/de/cart') {
    return isset($_COOKIE['yves']) ? $page("<header>{$header}</header><h1>" . ($on('noShopText') ? '&#128722;' : ($on('noTranslation') ? 'Cart' : 'Warenkorb')) . '</h1>') : $redirect('/DE/de/login');
}
if ($path === '/DE/de/currency/switch') {
    return $redirect((string)($_GET['referrer-url'] ?? '/DE/de/'));
}
if ($path === '/login' || $path === '/DE/de/login') {
    return $page("<header>{$header}</header><h1>Anmelden</h1>" . $form('/login_check'));
}
if ($path === '/login_check' && $post) {
    if (!$passwordOk()) {
        return $redirect('/DE/de/login');
    }
    setcookie('yves', '1', ['path' => '/']);

    return $redirect('/DE/de/customer/overview');
}
if ($path === '/security-gui/login' || $path === '/security-merchant-portal-gui/login') {
    return $page($form($path . '_check'));
}
if ($path === '/security-gui/login_check' && $post) {
    if (!$passwordOk()) {
        return $redirect('/security-gui/login');
    }
    setcookie('bo', '1', ['path' => '/']);

    return $redirect('/dashboard');
}
if ($path === '/security-merchant-portal-gui/login_check' && $post) {
    if (!$passwordOk()) {
        return $redirect('/security-merchant-portal-gui/login');
    }
    setcookie('mp', '1', ['path' => '/']);

    return $redirect('/merchant-start');
}
if ($path === '/dashboard') {
    return isset($_COOKIE['bo']) ? $page('Dashboard') : $redirect('/security-gui/login');
}
if ($path === '/merchant-start') {
    return isset($_COOKIE['mp']) ? $page('Start') : $redirect('/security-merchant-portal-gui/login');
}
if ($path === '/dashboard-merchant-portal-gui/dashboard') {
    if ($on('mpDown')) {
        http_response_code(500);

        return $page('Error');
    }

    return isset($_COOKIE['mp']) ? $page('Merchant dashboard') : $redirect('/security-merchant-portal-gui/login');
}
if ($path === '/product-management/index/table') {
    if (!isset($_COOKIE['bo'])) {
        return $redirect('/security-gui/login');
    }
    header('Content-Type: application/json');
    echo json_encode($on('emptyProducts') ? ['recordsTotal' => 0, 'data' => []] : ['recordsTotal' => 3, 'data' => [[1], [2], [3]]]);

    return true;
}
if ($path === '/access-tokens' && $post) {
    $body = json_decode((string)file_get_contents('php://input'), true);
    $ok = ($body['data']['attributes']['password'] ?? '') === 'secret' && !$on('badLogin');
    http_response_code($ok ? 201 : 401);
    header('Content-Type: application/vnd.api+json');
    echo json_encode($ok ? ['data' => ['type' => 'access-tokens', 'attributes' => ['accessToken' => 'tok-glue', 'expiresIn' => 3600]]] : ['errors' => [['status' => 401]]]);

    return true;
}
if ($path === '/token' && $post) {
    $ok = $passwordOk();
    http_response_code($ok ? 200 : 400);
    header('Content-Type: application/json');
    echo json_encode($ok ? ['access_token' => 'tok-be', 'expires_in' => 3600] : ['error' => 'invalid_grant']);

    return true;
}
if ($path === '/carts') {
    http_response_code($bearer === 'Bearer tok-glue' && !$on('glueDown') ? 200 : 401);
    echo '{"data": []}';

    return true;
}
if ($path === '/categories' || $path === '/customers') {
    http_response_code($bearer === 'Bearer tok-be' && !$on('backendDown') ? 200 : 404);
    echo '{"data": []}';

    return true;
}
http_response_code(404);

return $page('Not found');
