#!/usr/bin/env python3
"""Run the maintained v0.7.3 PHP acceptance suites sequentially.

Usage: python3 docs/qa/v0.7.3/run-services.py --php /path/to/php \
           --baseline /path/to/untouched-v0.6.3
The baseline is used only by the upgrade rehearsal. All suites use disposable
fixtures; this runner does not connect to an installed business database.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import shlex
import subprocess
import sys
import time
from datetime import datetime, timezone


ROOT = Path(__file__).resolve().parents[3]
QA = Path(__file__).resolve().parent
SUITES = [
    ("staff-access-v064", "tests/staff-access-v064.php", None),
    ("installer-access-v064", "tests/installer-access-v064.php", None),
    ("inventory-v064", "tests/inventory-v064.php", "tests/inventory-v064-results.json"),
    ("reports-v064", "tests/reports-v064.php", "tests/reports-v064-results.json"),
    ("table-service-v070", "tests/table-service-v070.php", "tests/table-service-v070-results.json"),
    ("roles-v070", "tests/roles-v070.php", "tests/roles-v070-results.json"),
    ("upgrade-v070", "tests/upgrade-v070.php", "tests/upgrade-v070-results.json"),
    ("inventory-v060", "tests/inventory-v060.php", None),
    ("remote-config", "tests/remote-config.php", None),
    ("payment-qr-v071", "tests/payment-qr-v071.php", "tests/payment-qr-v071-results.json"),
    ("unli-portions-v072", "tests/unli-portions-v072.php", "tests/unli-portions-v072-results.json"),
    ("discount-review-access-v072", "tests/discount-review-access-v072.php", "tests/discount-review-access-v072-results.json"),
    ("closing-preview-v072", "tests/closing-preview-v072.php", "tests/closing-preview-v072-results.json"),
    ("inventory-review-filter-v072", "tests/ui/inventory-review-filter-v072.php", None),
    ("owner-access-v073", "tests/owner-access-v073.php", "tests/owner-access-v073-results.json"),
    ("owner-report-v073", "tests/owner-report-v073.php", "tests/owner-report-v073-results.json"),
    ("owner-demo-profile-v073", "tests/owner-demo-profile-v073.php", "tests/owner-demo-profile-v073-results.json"),
]


def utc() -> str:
    return datetime.now(timezone.utc).isoformat()


def sha(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def source_hashes(root: Path, include_tests: bool) -> dict[str, str]:
    files = {p for folder in ("app", "database", "config", "bin", "deploy", "deployment")
             for p in (root / folder).rglob("*") if p.is_file()}
    for pattern in ("bootstrap.php", "VERSION", ".env.example", "setup-fresh.*", "compose.*.yaml"):
        files.update(p for p in root.glob(pattern) if p.is_file())
    if include_tests:
        files.update(root / script for _, script, _ in SUITES)
        files.update(root / "tests" / name for name in ("Fixtures.php", "SqliteFfiDriver.php", "SqlitePdoDriver.php"))
        files.add(Path(__file__).resolve())
    return {str(p.relative_to(root)): sha(p) for p in sorted(files)}


def parse_result(output: str) -> dict:
    decoder = json.JSONDecoder()
    found = []
    for match in re.finditer(r"(?m)^\s*\{", output):
        try:
            value, _ = decoder.raw_decode(output[match.start():].lstrip())
            if isinstance(value, dict) and "passed" in value:
                found.append(value)
        except json.JSONDecodeError:
            pass
    if found:
        return found[-1]
    summary = re.search(r"(\d+) passed; (\d+) failed\.", output)
    if summary:
        checks = [
            {"name": line[5:], "pass": line.startswith("PASS ")}
            for line in output.splitlines() if line.startswith(("PASS ", "FAIL "))
        ]
        return {"passed": int(summary[1]), "failed": int(summary[2]), "checks": checks}
    raise ValueError("No fresh JSON or PASS/FAIL summary was emitted.")


def counts(result: dict) -> tuple[int, int, int]:
    if isinstance(result.get("passed"), bool):
        return (1, 0, 1) if result["passed"] else (0, 1, 1)
    passed = int(result["passed"])
    total = int(result.get("total", passed + int(result.get("failed", 0))))
    failed = int(result.get("failed", total - passed))
    if total <= 0 or passed < 0 or failed < 0 or passed + failed != total:
        raise ValueError("Inconsistent suite counts.")
    checks = result.get("checks", result.get("results", result.get("cases", result.get("tests"))))
    if checks is not None:
        actual_passed = sum(case.get("pass") is True for case in checks)
        if len(checks) != total or actual_passed != passed:
            raise ValueError("Summary does not match the individual checks.")
    return passed, failed, total


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", required=True, help="PHP executable or wrapper with PDO SQLite and sodium")
    parser.add_argument("--baseline", required=True, type=Path, help="Untouched v0.6.3 source tree")
    args = parser.parse_args()
    baseline = args.baseline.resolve()
    if not (baseline / "bootstrap.php").is_file():
        parser.error("The untouched baseline must contain bootstrap.php.")
    logs = QA / "service-logs"
    logs.mkdir(parents=True, exist_ok=True)
    started = utc()
    source_before = source_hashes(ROOT, True)
    baseline_before = source_hashes(baseline, False)
    probe_code = ('echo json_encode(["version"=>PHP_VERSION,"binary"=>PHP_BINARY,'
                  '"pdo_drivers"=>PDO::getAvailableDrivers(),'
                  '"pdo_sqlite"=>extension_loaded("pdo_sqlite"),'
                  '"pdo_mysql"=>extension_loaded("pdo_mysql"),'
                  '"sodium"=>extension_loaded("sodium"),'
                  '"zip"=>extension_loaded("zip")]),PHP_EOL;')
    probe = subprocess.run([args.php, "-r", probe_code], cwd=ROOT, text=True,
                           stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=True)
    runtime = json.loads(probe.stdout)
    if not runtime["pdo_sqlite"] or not runtime["sodium"]:
        raise RuntimeError("Native PDO SQLite and sodium are required for this acceptance run.")
    suite_results = []
    for name, script, result_file in SUITES:
        command = [args.php, script]
        environment = os.environ.copy()
        # A pre-existing report redirection must not make the checked report stale.
        environment.pop("ECIPOMS_PAYMENT_QR_QA_REPORT", None)
        env_overrides = {}
        if name == "upgrade-v070":
            env_overrides["ECIPOMS_BASELINE_ROOT"] = str(baseline)
            environment.update(env_overrides)
        prior_mtime = (ROOT / result_file).stat().st_mtime_ns if result_file and (ROOT / result_file).exists() else None
        entry = {"id": name, "test_file": script, "command": command,
                 "shell_command": " ".join([*(f"{k}={shlex.quote(v)}" for k, v in env_overrides.items()), shlex.join(command)]),
                 "cwd": str(ROOT), "environment_overrides": env_overrides,
                 "started_at": utc(), "test_source_sha256": sha(ROOT / script)}
        tick = time.monotonic()
        process = subprocess.run(command, cwd=ROOT, env=environment, text=True,
                                 stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
        entry.update({"finished_at": utc(), "duration_seconds": round(time.monotonic() - tick, 3),
                      "exit_code": process.returncode})
        log_file = logs / f"{name}.log"
        log_file.write_text(process.stdout)
        entry["log_file"] = str(log_file.relative_to(ROOT))
        entry["log_sha256"] = sha(log_file)
        try:
            if result_file:
                report_file = ROOT / result_file
                if not report_file.exists() or report_file.stat().st_mtime_ns == prior_mtime:
                    raise ValueError(f"Suite did not refresh {result_file}.")
                report = json.loads(report_file.read_text())
                entry["suite_generated_report"] = result_file
                entry["suite_generated_report_sha256"] = sha(report_file)
            else:
                report = parse_result(process.stdout)
            passed, failed, total = counts(report)
            saved = logs / f"{name}.json"
            saved.write_text(json.dumps(report, indent=2, ensure_ascii=False) + "\n")
            entry.update({"passed": passed, "failed": failed, "total": total,
                          "result_file": str(saved.relative_to(ROOT)), "result_sha256": sha(saved),
                          "ok": process.returncode == 0 and failed == 0})
        except Exception as exc:
            entry.update({"passed": 0, "failed": None, "total": None,
                          "ok": False, "collection_error": str(exc)})
        suite_results.append(entry)
        print(f"{'PASS' if entry['ok'] else 'FAIL'} {name}: {entry['passed']}/{entry['total']} checks, "
              f"exit {process.returncode}, {entry['duration_seconds']}s", flush=True)
        if not entry["ok"]:
            print(process.stdout[-4000:], flush=True)
    source_after = source_hashes(ROOT, True)
    baseline_after = source_hashes(baseline, False)
    source_changed = sorted(k for k in source_before.keys() | source_after.keys()
                            if source_before.get(k) != source_after.get(k))
    baseline_changed = sorted(k for k in baseline_before.keys() | baseline_after.keys()
                              if baseline_before.get(k) != baseline_after.get(k))
    ok = all(s["ok"] for s in suite_results) and not source_changed and not baseline_changed
    summary = {
        "suite": "EC-IPOMS v0.7.3 maintained PHP/service acceptance",
        "release_version": (ROOT / "VERSION").read_text().strip(),
        "started_at": started, "finished_at": utc(), "sequential": True,
        "runner_command": [sys.executable, str(Path(__file__).resolve()), "--php", args.php, "--baseline", str(baseline)],
        "cwd": str(ROOT), "runtime": runtime, "all_passed": ok,
        "suite_count": len(suite_results), "suites_passed": sum(s["ok"] for s in suite_results),
        "suites_failed": sum(not s["ok"] for s in suite_results),
        "passed": sum(s["passed"] for s in suite_results),
        "failed": sum(s["failed"] or 0 for s in suite_results),
        "total": sum(s["total"] or 0 for s in suite_results),
        "all_counts_collected": all(s["total"] is not None for s in suite_results),
        "source_hashes_unchanged": not source_changed, "source_changed_during_run": source_changed,
        "source_sha256": source_before,
        "baseline": {"path": str(baseline), "declared_release": "v0.6.3",
                     "version_file": (baseline / "VERSION").read_text().strip() if (baseline / "VERSION").is_file() else None,
                     "source_hashes_unchanged": not baseline_changed,
                     "source_changed_during_run": baseline_changed, "source_sha256": baseline_before},
        "scope": "Actual PHP services and helpers using disposable synthetic records and native PDO SQLite. The upgrade suite seeds with untouched v0.6.3 source before migrating that same disposable SQLite database with current code. Counts are named scenario checks, not individual assertions.",
        "limitations": [
            "No installed business database or production data was accessed.",
            "PDO MySQL availability does not constitute a MySQL server, locking, concurrency, or deployed upgrade test.",
            "No Docker or target-host installation was exercised; installer and remote-provider checks use isolated local fixtures.",
            "No live SMTP delivery, email-client navigation, GCash scan/payment, bank settlement, or external identity verification was performed.",
            "No rendered browser, mobile device, camera, printer, or live UI was tested by this runner.",
            "The PHP zip extension is unavailable in this runtime; these service suites do not validate ZIP-based deployment or restore operations.",
        ],
        "suites": suite_results,
    }
    destination = QA / "service-results.json"
    destination.write_text(json.dumps(summary, indent=2, ensure_ascii=False) + "\n")
    print(f"{'PASS' if ok else 'FAIL'} total: {summary['passed']}/{summary['total']} checks across "
          f"{summary['suite_count']} suites; source changes={source_changed}; baseline changes={baseline_changed}", flush=True)
    print(destination.relative_to(ROOT), flush=True)
    return 0 if ok else 1


if __name__ == "__main__":
    raise SystemExit(main())
