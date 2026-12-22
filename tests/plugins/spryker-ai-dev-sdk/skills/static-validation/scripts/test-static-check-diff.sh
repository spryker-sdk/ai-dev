#!/usr/bin/env bash
#
# Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
# Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
#
# Behaviour tests for static-check-diff.sh: test-file notice and XML definition validators.
# A stub replaces docker/sdk. No Docker, no network, no real project.

set -uo pipefail

unset STATIC_CHECK_BASE STATIC_CHECK_REPO STATIC_CHECK_FIX STATIC_CHECK_PHPMD_RULESET

REPO_ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../../../../../.." && pwd)"
SCRIPT="$REPO_ROOT/plugins/spryker-ai-dev-sdk/skills/static-validation/scripts/static-check-diff.sh"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

FAILURES=0
PROJECT="$WORK/project"
SCHEMA=src/Pyz/Zed/Foo/Persistence/Propel/Schema/foo.schema.xml
TRANSFER=src/Pyz/Shared/Foo/Transfer/foo.transfer.xml
SOURCE=src/Pyz/Zed/Foo/FooConfig.php
TEST=tests/PyzTest/Zed/Foo/FooTest.php

pass() { printf '  ok   %s\n' "$1"; }
fail() { printf '  FAIL %s\n      %s\n' "$1" "$2"; FAILURES=$((FAILURES + 1)); }
assert_rc()       { if [ "$RC" -eq "$2" ]; then pass "$1"; else fail "$1" "expected exit $2, got $RC: $OUT"; fi; }
assert_contains() { case "$OUT" in *"$2"*) pass "$1" ;; *) fail "$1" "missing '$2' in: $OUT" ;; esac; }
assert_absent()   { case "$OUT" in *"$2"*) fail "$1" "unexpected '$2' in: $OUT" ;; *) pass "$1" ;; esac; }

# new_project <file>... — a repository with the files untracked. The stub fails a console
# command with $STUB_RC and prints $STUB_OUT.
new_project() {
    rm -rf "$PROJECT"
    mkdir -p "$PROJECT/docker"
    cat > "$PROJECT/docker/sdk" <<'STUB'
#!/usr/bin/env bash
if [ "$2" = "console" ]; then printf '%s\n' "${STUB_OUT:-}"; exit "${STUB_RC:-0}"; fi
exit 0
STUB
    chmod +x "$PROJECT/docker/sdk"
    git -C "$PROJECT" init -q
    echo docker/ > "$PROJECT/.git/info/exclude"
    git -C "$PROJECT" -c user.name=t -c user.email=t@example.com commit -q --allow-empty -m init
    local f
    for f in "$@"; do mkdir -p "$PROJECT/$(dirname "$f")"; echo x > "$PROJECT/$f"; done
}

check() { OUT="$(cd "$PROJECT" && bash "$SCRIPT" -w "$@" 2>&1)"; RC=$?; }

echo "Test files"
new_project "$SOURCE" "$TEST"
check
assert_rc "source and test change passes" 0
assert_contains "the skipped test file is announced" "1 changed test file(s) skipped"
assert_absent "phpcs does not get the test file" "extensions=php $SOURCE $TEST"
check --include-tests
assert_contains "--include-tests hands the test file to phpcs" "extensions=php $SOURCE $TEST"
assert_absent "--include-tests prints no skip notice" "test file(s) skipped"
new_project "$TEST"
check
assert_rc "a test-only change is not a pass" 2
assert_contains "a test-only change is announced" "1 changed test file(s) skipped"

echo "XML definitions"
new_project "$SCHEMA"
check
assert_rc "valid schema passes" 0
assert_contains "a schema change runs propel:schema:validate" "docker/sdk cli console propel:schema:validate"
assert_absent "a schema change does not run transfer:validate" "cli console transfer:validate"
new_project "$TRANSFER"
check
assert_rc "valid transfer passes" 0
assert_contains "a transfer change runs transfer:validate" "docker/sdk cli console transfer:validate"
export STUB_RC=1 STUB_OUT="Attribute foo does not exist"
check
assert_rc "an invalid transfer is a violation" 1
check --tools phpcs
assert_absent "--tools without the validator does not run it" "cli console transfer:validate"
STUB_OUT='Command "transfer:validate" is not defined.'
check
assert_rc "an unregistered command is not a violation" 0
assert_contains "an unregistered command leaves the file not analysed" "$TRANSFER (transfer-validate: command not registered)"
STUB_OUT="PHP Fatal error: boom"
check
assert_rc "a crash is an environment error" 2
unset STUB_RC STUB_OUT
check --dry-run
assert_contains "--dry-run lists the validator" "[dry-run] transfer:validate"
assert_absent "--dry-run runs nothing" "docker/sdk cli"
new_project src/Orm/Propel/Schema/foo.schema.xml "$SOURCE"
check
assert_absent "generated schema is ignored" "propel:schema:validate"

if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES assertion(s) failed."
    exit 1
fi
echo "All assertions passed."
