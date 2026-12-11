<?php

/**
 * The Known-traps lookup: error text or a log file in, the matching entries of
 * references/pitfalls.md out. pitfalls.md is the one source; this script reads it on each call.
 *
 * Usage (from the project root):
 *   php pitfalls.php "<error text>" [--limit N]
 *   php pitfalls.php --log <file> [--limit N]
 *   php pitfalls.php --section <name or part of it>
 *   php pitfalls.php --sections
 *
 * Matching: an entry matches when one of its signature markers (`<!-- sig: a | b -->`, format at the
 * top of pitfalls.md) occurs in one line of the input; a short error text (one line, at most 200
 * characters) also matches an entry whose own text contains it. Log input is cleaned first (ANSI
 * sequences, BuildKit redraw frames, `\r` rewrites) with validate.php's log reader.
 *
 * Output: at most --limit entries (default 3, 0 = all), each with its section and the line that
 * matched; with more matches, all of them go to .ai-dev/pitfalls/match.md in the project root (the
 * working folder, when it holds a composer.json); outside a project root every match is printed and no
 * file is written. No match prints
 * "no match" and the section list, never the file.
 *
 * Exit codes: 0 a match or the section was found; 1 no match, or no such section; 2 usage, or a
 * file that cannot be read.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../spryker-import-tools/scripts/validate.php';

const PF_FILE = __DIR__ . '/../references/pitfalls.md';
const PF_DEFAULT_LIMIT = 3;
const PF_TEXT_SEARCH_MAX = 200;
const PF_DETAIL_FILE = '.ai-dev/pitfalls/match.md';
const PF_HELP = <<<'HELP'
Usage (from the project root):
  php pitfalls.php "<error text>" [--limit N]
  php pitfalls.php --log <file> [--limit N]
  php pitfalls.php --section <name or part of it>
  php pitfalls.php --sections

"<error text>"  The entries of references/pitfalls.md whose signature marker occurs in the text. A
                text of one line and at most 200 characters also matches an entry that contains it.
--log <file>    The same match, line by line, over a log file (for example .ai-dev/boot.log). The
                log is cleaned first: ANSI sequences, BuildKit redraw frames and \r rewrites.
--limit N       Entries printed (default 3, 0 = all). With more matches, all of them are written
                to .ai-dev/pitfalls/match.md in the project root (the working folder, when it
                holds a composer.json). Outside a project root every match is printed, no file.
--section       One section of pitfalls.md, by its heading or a unique part of it.
--sections      The section headings with their entry counts.
--file <path>   Another catalog in the same format (tests).

No match prints "no match" and the section list.

Exit codes: 0 a match, or the section; 1 no match, or no such section; 2 usage, or a file that
cannot be read.

HELP;

/**
 * The catalog: sections with their entries. An entry is a top-level list item (with its
 * continuation lines) or a table body row.
 *
 * @return list<array{title: string, text: string, entries: list<array{title: string, text: string, markers: list<string>, line: int}>}>
 */
function pf_load(string $file): array
{
    $lines = preg_split('/\r\n|\r|\n/', (string) file_get_contents($file)) ?: [];
    $sections = [];
    $current = null;
    $entry = null;
    $tableHeader = '';
    $flush = static function () use (&$current, &$entry): void {
        if ($current !== null && $entry !== null) {
            $current['entries'][] = pf_entry($entry['text'], $entry['line'], $entry['context'] ?? '');
        }
        $entry = null;
    };
    foreach ($lines as $number => $line) {
        if (preg_match('/^## (.+)$/', $line, $m)) {
            $flush();
            if ($current !== null) {
                $sections[] = $current;
            }
            $current = strcasecmp(trim($m[1]), 'Contents') === 0 ? null : ['title' => trim($m[1]), 'text' => $line, 'entries' => []];
            continue;
        }
        if ($current === null) {
            continue;
        }
        $current['text'] .= "\n" . $line;
        if (str_starts_with($line, '- ')) {
            $flush();
            $entry = ['text' => $line, 'line' => $number + 1];
        } elseif (str_starts_with($line, '|')) {
            $flush();
            if (preg_match('/^\|\s*signature\s*\|/i', $line)) {
                $tableHeader = $line;
            } elseif (!preg_match('/^\|\s*-{3,}/', $line)) {
                $entry = ['text' => $line, 'line' => $number + 1, 'context' => $tableHeader];
                $flush();
            }
        } elseif ($entry !== null && ($line !== '' && (str_starts_with($line, ' ') || str_starts_with($line, "\t")))) {
            $entry['text'] .= "\n" . $line;
        } else {
            $flush();
        }
    }
    $flush();
    if ($current !== null) {
        $sections[] = $current;
    }
    foreach ($sections as &$section) {
        $section['text'] = rtrim($section['text']);
    }

    return $sections;
}

/**
 * @return array{title: string, text: string, markers: list<string>, line: int, context: string}
 */
function pf_entry(string $text, int $line, string $context = ''): array
{
    $markers = [];
    if (preg_match_all('/<!--\s*sig:(.*?)-->/s', $text, $m)) {
        foreach ($m[1] as $list) {
            foreach (explode('|', $list) as $fragment) {
                if (trim($fragment) !== '') {
                    $markers[] = trim($fragment);
                }
            }
        }
    }
    if (preg_match('/\*\*(.+?)\*\*/', $text, $t)) {
        $title = $t[1];
    } else {
        $cells = array_map('trim', explode('|', trim($text, "| \t")));
        $title = $cells[0] ?? $text;
    }

    return ['title' => mb_strimwidth(trim($title), 0, 120, '…'), 'text' => $text, 'markers' => $markers, 'line' => $line, 'context' => $context];
}

/**
 * A fragment as a regular expression: literal text, case-insensitive; `*` is any text inside the
 * line, a run of spaces is any whitespace.
 */
function pf_fragment_regex(string $fragment): string
{
    $parts = array_map(
        static fn (string $part): string => preg_replace('/\s+/', '\\\\s+', preg_quote(trim($part), '/')) ?? '',
        explode('*', $fragment)
    );

    return '/' . implode('.*?', array_filter($parts, static fn (string $p): bool => $p !== '')) . '/i';
}

/** Entry text without its markers, for display and for the text search. */
function pf_plain(string $text): string
{
    return trim((string) preg_replace('/\s*<!--\s*sig:.*?-->/s', '', $text));
}

/**
 * The entries whose markers occur in the lines, ranked by the number of fragments matched, then by
 * their order in the file. $search: a short error text that also matches entries containing it.
 *
 * @param list<array{title: string, text: string, entries: list<array{title: string, text: string, markers: list<string>, line: int}>}> $sections
 * @param list<array{line: int, text: string}> $lines
 * @return list<array{section: string, entry: array{title: string, text: string, markers: list<string>, line: int}, fragments: list<string>, at: ?array{line: int, text: string}}>
 */
function pf_match(array $sections, array $lines, ?string $search = null): array
{
    $matches = [];
    $order = 0;
    foreach ($sections as $section) {
        foreach ($section['entries'] as $entry) {
            $order++;
            $fragments = [];
            $at = null;
            foreach ($entry['markers'] as $fragment) {
                $regex = pf_fragment_regex($fragment);
                foreach ($lines as $line) {
                    if (preg_match($regex, $line['text']) === 1) {
                        $fragments[] = $fragment;
                        $at = $at === null || $line['line'] < $at['line'] ? $line : $at;
                        break;
                    }
                }
            }
            if ($fragments === [] && $search !== null && stripos(preg_replace('/\s+/', ' ', pf_plain($entry['text'])) ?? '', $search) !== false) {
                $fragments[] = 'text: ' . $search;
            }
            if ($fragments !== []) {
                $matches[] = ['section' => $section['title'], 'entry' => $entry, 'fragments' => $fragments, 'at' => $at, 'order' => $order];
            }
        }
    }
    usort($matches, static fn (array $a, array $b): int => [count($b['fragments']), $a['order']] <=> [count($a['fragments']), $b['order']]);

    return array_map(static function (array $m): array {
        unset($m['order']);

        return $m;
    }, $matches);
}

/**
 * The section whose title equals $name (case-insensitive), else the one section whose title contains it.
 *
 * @param list<array{title: string, text: string, entries: list<mixed>}> $sections
 * @return array{0: ?array{title: string, text: string, entries: list<mixed>}, 1: list<string>} the section, or the candidates
 */
function pf_find_section(array $sections, string $name): array
{
    $candidates = [];
    foreach ($sections as $section) {
        if (strcasecmp($section['title'], $name) === 0) {
            return [$section, []];
        }
        if (stripos($section['title'], $name) !== false) {
            $candidates[] = $section;
        }
    }

    return count($candidates) === 1 ? [$candidates[0], []] : [null, array_column($candidates, 'title')];
}

/** @param list<array{title: string, entries: list<mixed>}> $sections */
function pf_section_list(array $sections): string
{
    $out = '';
    foreach ($sections as $section) {
        $out .= sprintf("  %s (%d)\n", $section['title'], count($section['entries']));
    }

    return $out;
}

/** @param array{section: string, entry: array{title: string, text: string, markers: list<string>, line: int}, fragments: list<string>, at: ?array{line: int, text: string}} $match */
function pf_format_match(array $match, string $source): string
{
    $where = $match['at'] !== null
        ? sprintf('%s line %d: %s', $source, $match['at']['line'], mb_strimwidth($match['at']['text'], 0, 160, '…'))
        : 'matched: ' . implode(', ', $match['fragments']);

    $context = ($match['entry']['context'] ?? '') !== '' ? $match['entry']['context'] . "\n" : '';

    return sprintf("[%s] (pitfalls.md:%d)\n  %s\n%s%s\n", $match['section'], $match['entry']['line'], $where, $context, pf_plain($match['entry']['text']));
}

/**
 * @param list<string> $argv
 */
function pf_main(array $argv): int
{
    $args = array_slice($argv, 1);
    if ($args === [] || array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo PF_HELP;

        return $args === [] ? 2 : 0;
    }
    $options = ['limit' => (string) PF_DEFAULT_LIMIT, 'file' => PF_FILE];
    $text = null;
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        $arg = $args[$i];
        if ($arg === '--sections') {
            $options['sections'] = true;
        } elseif (in_array($arg, ['--log', '--section', '--limit', '--file'], true)) {
            if (!isset($args[$i + 1])) {
                fwrite(STDERR, "{$arg} needs a value. Run: php pitfalls.php --help\n");

                return 2;
            }
            $options[substr($arg, 2)] = $args[++$i];
        } elseif (str_starts_with($arg, '--')) {
            fwrite(STDERR, "Unknown option {$arg}. Run: php pitfalls.php --help\n");

            return 2;
        } else {
            $text = $text === null ? $arg : $text . ' ' . $arg;
        }
    }
    if (preg_match('/^\d+$/', $options['limit']) !== 1) {
        fwrite(STDERR, "--limit needs a whole number (0 = all), not '{$options['limit']}'. Run: php pitfalls.php --help\n");

        return 2;
    }
    if (!is_file($options['file'])) {
        fwrite(STDERR, "Cannot read the catalog {$options['file']}.\n");

        return 2;
    }
    $sections = pf_load($options['file']);

    if (isset($options['sections'])) {
        echo "Sections of pitfalls.md:\n" . pf_section_list($sections);

        return 0;
    }
    if (isset($options['section'])) {
        [$section, $candidates] = pf_find_section($sections, $options['section']);
        if ($section === null) {
            echo $candidates === []
                ? "No section matches \"{$options['section']}\". Sections:\n" . pf_section_list($sections)
                : "\"{$options['section']}\" matches several sections; name one:\n  " . implode("\n  ", $candidates) . "\n";

            return 1;
        }
        echo pf_plain_section($section['text']) . "\n";

        return 0;
    }

    if (isset($options['log'])) {
        if (!is_file($options['log']) || !is_readable($options['log'])) {
            fwrite(STDERR, "Cannot read the log {$options['log']}.\n");

            return 2;
        }
        $lines = validate_clean_log((string) file_get_contents($options['log']));
        $source = $options['log'];
        $search = null;
    } elseif ($text !== null && trim($text) !== '') {
        $lines = validate_clean_log($text);
        $source = 'text';
        $oneLine = trim((string) preg_replace('/\s+/', ' ', $text));
        $search = !str_contains(trim($text), "\n") && mb_strlen($oneLine) <= PF_TEXT_SEARCH_MAX ? $oneLine : null;
    } else {
        fwrite(STDERR, "Give an error text, --log <file>, --section <name> or --sections. Run: php pitfalls.php --help\n");

        return 2;
    }

    $matches = pf_match($sections, $lines, $search);
    if ($matches === []) {
        echo "no match in pitfalls.md. Sections (php pitfalls.php --section <name>):\n" . pf_section_list($sections);

        return 1;
    }
    $limit = max(0, (int) $options['limit']);
    $root = pf_project_root();
    // Without a project root there is no place for the detail file: every match goes to the output.
    $shown = $limit === 0 || $root === null ? $matches : array_slice($matches, 0, $limit);
    printf("%d %s in pitfalls.md%s:\n\n", count($matches), count($matches) === 1 ? 'entry matches' : 'entries match', count($shown) < count($matches) ? ', the first ' . count($shown) . ' below' : '');
    foreach ($shown as $match) {
        echo pf_format_match($match, $source) . "\n";
    }
    if (count($shown) < count($matches) && $root !== null) {
        $detail = '';
        foreach ($matches as $match) {
            $detail .= pf_format_match($match, $source) . "\n";
        }
        $path = $root . '/' . PF_DETAIL_FILE;
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0777, true);
        }
        if (@file_put_contents($path, "# pitfalls.php matches for {$source}\n\n" . $detail) !== false) {
            printf("%d more: all %d entries are in %s\n", count($matches) - count($shown), count($matches), PF_DETAIL_FILE);
        } else {
            printf("%d more: run again with --limit 0\n", count($matches) - count($shown));
        }
    }

    return 0;
}

/** The project root: the working folder when it holds a composer.json, as preflight.php requires; else null. */
function pf_project_root(): ?string
{
    $cwd = realpath((string) getcwd());

    return $cwd !== false && is_file($cwd . '/composer.json') ? $cwd : null;
}

function pf_plain_section(string $text): string
{
    return (string) preg_replace('/\s*<!--\s*sig:.*?-->/s', '', $text);
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(pf_main($argv));
}
