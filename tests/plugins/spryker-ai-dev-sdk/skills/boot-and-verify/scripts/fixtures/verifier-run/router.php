<?php

/**
 * The fake shop of verifier-run.test.php (php -S router): storefront store DE in de_DE, Back Office,
 * Merchant Portal, Glue and Glue backend on one host. The JSON file in FAKE_SHOP_MODE switches defects on.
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
$header .= $on('rawKeys') ? '<button aria-label="cart.mini_cart.title">x</button><span>global.search</span>' : '<button aria-label="Mini-Warenkorb">x</button>';
$price = $on('wrongCurrency') ? '<span class="money-price">$12.50</span>' : '<span class="money-price">12,50 €</span>';
$markers = [
    '/DE/de/cfg' => '<form class="configuration-form" action="/product-configurator-gateway/request"><button>Konfigurieren</button></form>',
    '/DE/de/bnd' => '<ul class="bundle-items"><li>A-1</li></ul>',
    '/DE/de/opt' => '<select name="product-option[Garantie]"><option>1 Jahr</option></select>',
    '/DE/de/pu' => '<div class="packaging-unit-quantity-selector"></div>',
    '/DE/de/mu' => '<div class="measurement-quantity-selector"></div>',
    '/DE/de/of' => '<div class="merchant-product-offer-item">Händler</div>',
    '/DE/de/gc' => '<div class="variant-configurator"><select name="attributes[value]"></select></div>',
    '/DE/de/configurable-bundle/configurator/template-selection' => '<ul class="template-list__list"><li class="template-list__item-name">Vorlage</li></ul>',
    '/DE/de/sets/set-1' => '<div class="product-set-details">Set</div>',
    '/DE/de/produkt-a-1' => '<h1>Produkt A</h1>',
];

if ($path === '/DE/de/' || $path === '/DE/de') {
    $second = $on('jsBlocks') ? '<script>window.slides = [{"title": "Zweite Folie"}];</script>' : '<section class="jumbotron"><h2>Zweite Folie</h2></section>';
    $featured = $on('missingBlock') ? '' : '<section class="section"><h2 class="section__title">Empfohlene Produkte</h2></section>';

    return $page("<header>{$header}</header><nav><a href=\"/DE/de/login\">Anmelden</a><a href=\"/DE/de/kategorie\">Kategorie</a></nav>"
        . "<section class=\"jumbotron\"><h2>Erste Folie</h2></section>{$second}{$featured}", $on('wrongLang') ? 'en' : 'de');
}
if ($path === '/DE/de/kategorie') {
    $src = $on('remoteImage') ? 'http://images.example.com/a.png' : '/img/a.png';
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
if (isset($markers[$path])) {
    return $page("<header>{$header}</header>" . ($on('noMarkers') && $path !== '/DE/de/produkt-a-1' ? '' : $markers[$path]) . $price);
}
if ($path === '/DE/de/customer/overview') {
    return isset($_COOKIE['yves']) || $on('noAuthRedirect') ? $page('<h1>Übersicht</h1>') : $redirect('/DE/de/login');
}
if ($path === '/DE/de/cart') {
    return isset($_COOKIE['yves']) ? $page("<header>{$header}</header><h1>" . ($on('noTranslation') ? 'Cart' : 'Warenkorb') . '</h1>') : $redirect('/DE/de/login');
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
