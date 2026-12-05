# Historical POS Controls verification

POS Controls were retired in v0.6.2. Earlier lifecycle, Docker-protocol, control HTTP/UI and MySQL v0.5.2 test results are retained as historical evidence only. They must not be included in current passing totals or presented as current deployment verification.

The superseded test entrypoints now return `status: RETIRED` and no passing count. Current verification uses `tests/control-retirement.php`, `tests/http/control-retirement.py`, the revised Compose/configuration/launcher/proxy suites, and the current safe-upgrade suite. The historical migration 007 files and database history remain preserved.

The legacy `ServiceControlFixtures.php` file is an uninvoked historical test helper. The runtime classes at old control paths are inert compatibility files. No source test here establishes real Docker shutdown/startup, native Windows desktop behavior, target phone/tablet access or email delivery.
