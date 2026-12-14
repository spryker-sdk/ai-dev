<?php

/**
 * Stand-in for validate.php in wizard-step.test.php: `gate` answers by FAKE_GATE
 * (ok | warning | red | error | broken) and echoes its arguments.
 */

$args = array_slice($argv, 1);
$mode = getenv('FAKE_GATE') ?: 'ok';
if ($mode === 'broken') {
    echo "PHP Parse error: not a gate report\n";
    exit(255);
}
$result = [
    'ok' => ['status' => 'ok', 'gatingCount' => 0, 'warningCount' => 0, 'errors' => [], 'exit' => 0],
    'warning' => ['status' => 'warning', 'gatingCount' => 0, 'warningCount' => 3, 'errors' => [], 'exit' => 1],
    'red' => ['status' => 'error', 'gatingCount' => 2, 'warningCount' => 1, 'errors' => [], 'exit' => 2],
    'error' => ['status' => 'error', 'gatingCount' => 1, 'warningCount' => 0, 'errors' => ['no import manifest found'], 'exit' => 2],
][$mode];
$exit = $result['exit'];
unset($result['exit']);
echo json_encode(['check' => 'gate', 'args' => $args] + $result, JSON_PRETTY_PRINT) . "\n";
exit($exit);
