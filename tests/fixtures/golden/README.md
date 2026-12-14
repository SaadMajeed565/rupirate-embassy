# Vendored NYML goldens

These are regression fixtures for `tests/Core/GoldenTest.php`, generated
from the current PHP renderers. They catch accidental output changes in
CI but are **not** an independent reference: they are produced by the
implementation they test.

The shared reference goldens (from the Python implementation) still take
priority when available. To verify against them, point
`NYML_GOLDEN_DIR` at the reference `golden/` directory:

```bash
NYML_GOLDEN_DIR=/path/to/embassy-nyml/golden vendor/bin/phpunit --filter GoldenTest
```
