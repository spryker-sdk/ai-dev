<?php

declare(strict_types=1);

/**
 * The redaction table of rl_clean() in run-log.php. run-log.test.php runs it against rl_clean();
 * ai-debug-cleanup.test.php runs it against dc_redact(), which calls rl_clean().
 *
 * Each row: name => [input, the values that must not stay, the texts that must stay].
 *
 * @return array<string, array{0: string, 1: list<string>, 2: list<string>}>
 */
return [
    // the patterns named in the help of run-log.php
    'NAME_PASSWORD=x' => ['SPRYKER_DB_PASSWORD=Hunter2xyz', ['Hunter2xyz'], ['SPRYKER_DB_PASSWORD=***']],
    '*_TOKEN=x' => ['GITHUB_TOKEN=Hunter2xyz', ['Hunter2xyz'], ['GITHUB_TOKEN=***']],
    '*_KEY=x' => ['SPRYKER_OAUTH_KEY=Hunter2xyz', ['Hunter2xyz'], ['SPRYKER_OAUTH_KEY=***']],
    'password: x' => ['password: Hunter2xyz', ['Hunter2xyz'], ['password: ***']],
    'password x' => ['Login admin@spryker.com with password Hunter2xyz', ['Hunter2xyz'], ['admin@spryker.com']],
    'Authorization: <scheme> x' => ['Authorization: Digest Hunter2xyz', ['Hunter2xyz'], ['Authorization: Digest ***']],
    'Bearer x' => ['curl -H "Authorization: Bearer abcdEFGH12345678"', ['abcdEFGH12345678'], ['Authorization: Bearer ***']],
    '--password x' => ['run --password Hunter2xyz', ['Hunter2xyz'], ['--password ***']],
    '-u user:x' => ['curl -u admin:Hunter2xyz http://x', ['Hunter2xyz'], ['-u admin:***']],
    'mysql -px' => ['mysql -uroot -pHunter2xyz', ['Hunter2xyz'], ['-p***']],
    'redis-cli -a x' => ['redis-cli -a Hunter2xyz ping', ['Hunter2xyz'], ['ping']],
    'URL credentials' => ['clone https://deploy:Hunter2xyz@x@git.example.com/shop.git', ['Hunter2xyz'], ['https://***@git.example.com/shop.git']],
    'GitHub token' => ['ghp_abcdefghijklmnopqrstuvwxyz0123456789', ['abcdefghijklmnop'], []],
    'Cookie: a=x' => ['Cookie: PHPSESSID=Hunter2xyz', ['Hunter2xyz'], ['Cookie: ***']],
    // the cases of the review
    'PEM private key body' => ["-----BEGIN RSA PRIVATE KEY-----\nMIIEpAIBAAKCAQEAHunter2xyz\n-----END RSA PRIVATE KEY-----", ['MIIEpAIBAAKCAQEA'], ['-----BEGIN RSA PRIVATE KEY-----']],
    'PEM private key in a PHP string' => ['$key = "-----BEGIN PRIVATE KEY-----\nMIIEvQIBADHunter2xyz\n-----END PRIVATE KEY-----";', ['MIIEvQIBAD'], ['$key = ']],
    'AWS access key id' => ['the key AKIAIOSFODNN7EXAMPLE is set', ['AKIAIOSFODNN7EXAMPLE'], ['is set']],
    'composer github-oauth (JSON)' => ['{"github-oauth": {"github.com": "0123456789abcdef0123456789abcdef01234567"}}', ['0123456789abcdef'], ['"github-oauth": ']],
    'composer github-oauth (config)' => ['composer config -g github-oauth.github.com 0123456789abcdef0123456789abcdef01234567', ['0123456789abcdef'], ['github-oauth.github.com']],
    'Stripe sk_live_' => ['STRIPE=sk_live_51HunterXyzABCDEF0123', ['51HunterXyz'], []],
    "PHP 'password' => 'x'" => ["'password' => 'Hunter2xyz',", ['Hunter2xyz'], ["'password' => "]],
    'PHP $config[...PASSWORD] = x' => ["\$config[DatabaseConstants::PASSWORD] = 'Hunter2xyz';", ['Hunter2xyz'], ['$config[DatabaseConstants::PASSWORD] = ']],
    'docker login -p' => ['docker login -u ci -p Hunter2xyz registry.example.com', ['Hunter2xyz'], ['registry.example.com']],
    'pw=' => ['db pw=Hunter2xyz', ['Hunter2xyz'], ['pw=***']],
    'Slack webhook URL' => ['https://hooks.slack.com/services/T0001/B0002/Hunter2xyzABC', ['Hunter2xyzABC', 'B0002'], ['hooks.slack.com/services/']],
    '?code=' => ['https://shop.example.com/callback?code=Hunter2xyz&state=1', ['Hunter2xyz'], ['state=1']],
    '?sig=' => ['https://blob.example.com/x?sv=2020&sig=Hunter2xyz', ['Hunter2xyz'], ['sv=2020']],
    'JSON number value' => ['{"password": 123456789, "user": "admin"}', ['123456789'], ['"user": "admin"']],
    'JSON array value' => ['{"token": ["Hunter2xyz"]}', ['Hunter2xyz'], []],
    'the second cookie of Cookie:' => ['Cookie: lang=de; shopsid=Hunter2xyz', ['Hunter2xyz'], []],
    '"password": "x" with a space' => ['{"password": "Hunter2xyz"}', ['Hunter2xyz'], []],
    'client_secret=' => ['client_secret=Hunter2xyz', ['Hunter2xyz'], []],
    '?access_token=' => ['https://api.example.com/x?access_token=Hunter2xyz', ['Hunter2xyz'], ['api.example.com']],
    // prose and commands with no secret stay as they are
    'prose with token, key and password' => ['the token and the key are read from the env; the password field is empty', [], ['the token and the key are read from the env; the password field is empty']],
    'mkdir -p' => ['mkdir -p src/Pyz', [], ['mkdir -p src/Pyz']],
];
