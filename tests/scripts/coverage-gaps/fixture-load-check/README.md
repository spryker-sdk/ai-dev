# Fixture: class files that block the load check, and test classes with a parent cycle

Used by `../CoverageGapsTest.php` with `COVERAGE_GAPS_LOAD_TIMEOUT=1`. The script exits with code 3.

| File | Case |
|---|---|
| `src/Checked/Zed/Checked/Business/Model/BlockingStep.php` | Code at the top level sleeps: reported under "Could not analyse" after the timeout |
| `src/Checked/Zed/Checked/Business/Model/NoisyStep.php` | Writes 1 MiB to stderr in the load-check child process: loads without error |
| `src/Checked/Zed/Checked/Business/Model/ExtendedProvider.php` | Extends a core class, no test: counted as core-extended without test, also with exit code 3 |
| `tests/CheckedTest/Zed/Checked/Business/CycleATest.php`, `CycleBTest.php` | Extend each other; `CycleATest` tests `NoisyStep` |
| `tests/CheckedTest/Zed/Checked/Business/SelfParentTest.php` | Extends itself |
