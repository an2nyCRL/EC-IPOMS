#!/usr/bin/env python3
"""Verify the v0.7.7 presentation release against pinned v0.7.6 runtime hashes.

Default (portable; no old checkout needed):
    python3 tools/check_presentation_delta_v077.py

Also compare the original v0.7.6 directory:
    python3 tools/check_presentation_delta_v077.py --baseline /path/EC-IPOMS-v0.7.6

Before packaging, require the saved audit to match the current files:
    python3 tools/check_presentation_delta_v077.py --verify-recorded

The runtime selection and exclusions are imported from package_release_v074.py.
The baseline manifest is pinned by its runtime fingerprint. This verifies source
preservation and the reviewed app.js hash; it is not a native-browser, database,
deployment, email-delivery, QR-scanning or payment test.
"""

from __future__ import annotations

import argparse
import datetime as dt
import hashlib
import importlib.util
import json
from pathlib import Path
import re
import sys


ROOT = Path(__file__).resolve().parents[1]
BASELINE_FINGERPRINT = "11d9b8cfac9c80b925f1d378d72a28648fcd23064d386b62fe45b76fd6e3b918"
RUNTIME_DEFINITION_SHA256 = "11ed8a795257471bb0429a4b15dba672591ec3a5695a46644d36bbd978513538"
REVIEWED_APP_JS_SHA256 = "a6447361b1aba070fbedc9dc73ebe1c9843bdb09d5e4ff344e7bf7a0cc1f2aab"
QR_PATH = "config/payment-qr/eclissi-receive-money.webp"
QR_SHA256 = "d626925442e3f20eee70690158d6ef734749febafe76bdd69f520508acde818f"
SDD_PATH = "docs/academic/EC-IPOMS_SDD_v0.7.6_Revised.docx"
SDD_SHA256 = "61427cec77f19e91a6b4617a93f86fc89b8c128ca0d1ea62dcf562ef137e56d6"
ASSET_STEMS = (
    "app", "auth-v064", "inventory-v064", "reports-v064",
    "payment-qr-v064", "service-v064",
)
ACTIVE_ASSETS = {
    "public/assets/" + stem + suffix
    for stem in ASSET_STEMS for suffix in (".css", ".js")
}
ALLOWED_CHANGES = ACTIVE_ASSETS | {"VERSION", "views/shell.php"}


def sha_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def sha_file(path: Path) -> str:
    return sha_bytes(path.read_bytes())


def fingerprint(rows: list[dict]) -> str:
    return sha_bytes("".join(
        row["path"] + "\0" + row["sha256"] + "\n"
        for row in sorted(rows, key=lambda row: row["path"])
    ).encode("utf-8"))


def expect(condition: bool, message: str) -> None:
    if not condition:
        raise ValueError(message)


def load_runtime_rules(root: Path):
    path = root / "tools/package_release_v074.py"
    expect(sha_file(path) == RUNTIME_DEFINITION_SHA256,
           "The historical runtime/exclusion definition changed")
    spec = importlib.util.spec_from_file_location("ecipoms_runtime_definition_v074", path)
    expect(spec is not None and spec.loader is not None, "Cannot load runtime definition")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def runtime_rows(rules, root: Path) -> list[dict]:
    rules.ROOT = root
    return [
        {"path": path.relative_to(root).as_posix(), "sha256": sha_file(path),
         "size_bytes": path.stat().st_size}
        for path in rules.files() if rules.runtime(path)
    ]


def load_baseline_manifest(root: Path) -> dict:
    path = root / "docs/qa/v0.7.7/runtime-baseline-v076.json"
    data = json.loads(path.read_text(encoding="utf-8"))
    rows = data.get("runtime_files", [])
    names = [row["path"] for row in rows]
    expect(data.get("release") == "0.7.6", "Incorrect baseline release")
    expect(len(rows) == len(set(names)) == data.get("runtime_file_count") == 201,
           "Expected 201 unique v0.7.6 runtime files")
    expect(names == sorted(names), "Baseline runtime rows must be sorted")
    expect(data.get("runtime_definition_sha256") == RUNTIME_DEFINITION_SHA256,
           "Baseline runtime definition differs")
    expect(fingerprint(rows) == data.get("runtime_source_sha256") == BASELINE_FINGERPRINT,
           "The pinned v0.7.6 runtime fingerprint does not match the baseline manifest")
    expect({row["path"]: row["sha256"] for row in data.get("protected_documents", [])}
           .get(SDD_PATH) == SDD_SHA256, "The baseline corrected SDD hash differs")
    return data


def audit(root: Path, original_baseline: Path | None = None) -> dict:
    rules = load_runtime_rules(root)
    baseline = load_baseline_manifest(root)
    before_rows = baseline["runtime_files"]
    after_rows = runtime_rows(rules, root)
    before = {row["path"]: row for row in before_rows}
    after = {row["path"]: row for row in after_rows}
    errors = []
    checks = {}

    def check(name: str, condition: bool, message: str) -> None:
        checks[name] = bool(condition)
        if not condition:
            errors.append(message)

    original_checked = original_baseline is not None
    if original_checked:
        actual_baseline = runtime_rows(rules, original_baseline)
        check("original_baseline_matches_manifest", actual_baseline == before_rows,
              "The original baseline directory differs from its pinned runtime manifest")
        check("original_sdd_matches_pinned_hash",
              sha_file(original_baseline / SDD_PATH) == SDD_SHA256,
              "The original baseline corrected SDD differs")

    added = sorted(after.keys() - before.keys())
    removed = sorted(before.keys() - after.keys())
    changed = sorted(name for name in before.keys() & after.keys()
                     if before[name]["sha256"] != after[name]["sha256"])
    unchanged = sorted(name for name in before.keys() & after.keys()
                       if before[name]["sha256"] == after[name]["sha256"])
    unexpected = sorted(set(changed) - ALLOWED_CHANGES)
    missing_changes = sorted(ALLOWED_CHANGES - set(changed))
    check("runtime_file_count", len(after_rows) == 201, "Expected 201 current runtime files")
    check("no_runtime_files_added", not added, "Runtime files were added: " + ", ".join(added))
    check("no_runtime_files_removed", not removed, "Runtime files were removed: " + ", ".join(removed))
    check("only_permitted_files_changed", not unexpected,
          "Unexpected runtime changes: " + ", ".join(unexpected))
    check("all_14_expected_files_changed", not missing_changes and len(changed) == 14,
          "The runtime delta differs from VERSION, shell fallback and 12 active assets")
    check("release_version_only", (root / "VERSION").read_bytes() == b"0.7.7\n"
          and before["VERSION"]["sha256"] == sha_bytes(b"0.7.6\n"),
          "VERSION does not contain the expected release text")

    shell = (root / "views/shell.php").read_bytes()
    old_fallback = b"return is_string($digest) ? $digest : '0.7.6';"
    new_fallback = b"return is_string($digest) ? $digest : '0.7.7';"
    shell_preserved = (shell.count(new_fallback) == 1
                       and sha_bytes(shell.replace(new_fallback, old_fallback, 1))
                       == before["views/shell.php"]["sha256"])
    check("shell_fallback_only", shell_preserved,
          "The shell changed beyond the exact asset fallback version")

    database_names = sorted(name for name in before if name.startswith("database/"))
    migration_names = [name for name in database_names
                       if re.fullmatch(r"database/\d{3}_.+\.(?:php|mysql\.sql)", name)]
    database_preserved = all(name in after and before[name] == after[name]
                             for name in database_names)
    check("all_30_database_files_identical", len(database_names) == 30 and database_preserved,
          "The 30 database files are not byte-identical to v0.7.6")
    check("all_27_numbered_migration_files_identical", len(migration_names) == 27
          and all(name in after and before[name] == after[name] for name in migration_names),
          "The 27 numbered migration files are not byte-identical to v0.7.6")

    protected_runtime = sorted(name for name in before
                               if not name.startswith(("public/", "views/")) and name != "VERSION")
    check("backend_api_configuration_and_deployment_identical",
          all(name in after and before[name] == after[name] for name in protected_runtime),
          "Backend, API, database, configuration or deployment runtime files changed")
    qr_sha = sha_file(root / QR_PATH)
    sdd_sha = sha_file(root / SDD_PATH)
    check("supplied_qr_unchanged", qr_sha == QR_SHA256 == before[QR_PATH]["sha256"],
          "The supplied QR image changed")
    check("corrected_sdd_unchanged", sdd_sha == SDD_SHA256,
          "The corrected SDD changed")
    current_app_sha = after["public/assets/app.js"]["sha256"]
    check("reviewed_app_js_unchanged_since_review", current_app_sha == REVIEWED_APP_JS_SHA256,
          "app.js changed after independent presentation/behavior-preservation review")
    differences = []
    for name in changed:
        rule = ("release_version_only" if name == "VERSION" else
                "asset_fallback_version_only" if name == "views/shell.php" else
                "active_stylesheet" if name.endswith(".css") else "reviewed_ui_markup_and_cache_versions")
        accepted = (name in ALLOWED_CHANGES
                    and (name != "VERSION" or checks["release_version_only"])
                    and (name != "views/shell.php" or checks["shell_fallback_only"])
                    and (name != "public/assets/app.js" or checks["reviewed_app_js_unchanged_since_review"]))
        differences.append({"path": name, "rule": rule, "accepted": accepted,
                            "baseline_sha256": before[name]["sha256"],
                            "current_sha256": after[name]["sha256"],
                            "baseline_size_bytes": before[name]["size_bytes"],
                            "current_size_bytes": after[name]["size_bytes"]})
    return {
        "suite": "v0.7.7 runtime preservation and independent app.js review",
        "release": "0.7.7", "baseline_release": "0.7.6",
        "generated_at_utc": dt.datetime.now(dt.timezone.utc).isoformat(),
        "verifier_sha256": sha_file(Path(__file__)),
        "baseline_manifest": "runtime-baseline-v076.json",
        "baseline_manifest_sha256": sha_file(root / "docs/qa/v0.7.7/runtime-baseline-v076.json"),
        "baseline_directory_checked": original_checked,
        "runtime_definition": "tools/package_release_v074.py: files() and runtime()",
        "runtime_definition_sha256": RUNTIME_DEFINITION_SHA256,
        "checks_pass": not errors, "checks": checks, "errors": errors,
        "baseline_runtime_file_count": len(before_rows), "runtime_file_count": len(after_rows),
        "changed_file_count": len(changed), "expected_changed_file_count": 14,
        "unchanged_file_count": len(unchanged), "changed_existing": changed,
        "new_runtime_files": added, "missing_runtime_files": removed,
        "unexpected_runtime_changes": unexpected, "expected_changes_missing": missing_changes,
        "allowed_changes": sorted(ALLOWED_CHANGES), "differences": differences,
        "baseline_runtime_source_sha256": BASELINE_FINGERPRINT,
        "runtime_source_sha256": fingerprint(after_rows), "runtime_files": after_rows,
        "database": {"file_count": len(database_names), "numbered_migration_file_count": len(migration_names),
                     "all_files_byte_identical": database_preserved, "files": database_names,
                     "note": "30 database files comprise 27 numbered migrations, schema.php and two catalog JSON files."},
        "supplied_qr": {"path": QR_PATH, "sha256": qr_sha, "expected_sha256": QR_SHA256,
                        "unchanged": checks["supplied_qr_unchanged"]},
        "corrected_sdd": {"path": SDD_PATH, "sha256": sdd_sha, "expected_sha256": SDD_SHA256,
                          "unchanged": checks["corrected_sdd_unchanged"]},
        "app_js_review": {
            "path": "public/assets/app.js", "reviewed_sha256": REVIEWED_APP_JS_SHA256,
            "current_sha256": current_app_sha, "matches_reviewed_source": current_app_sha == REVIEWED_APP_JS_SHA256,
            "review": "Independent comparison of all seven diff hunks against v0.7.6; no unexpected behavior change found.",
            "changes": ["Five module import cache versions", "Readable nested proposal facts and explicit empty values",
                        "Removed redundant ECLISSI WORKSPACE text from shared page titles",
                        "Overview shortcut descriptions and business-day layout", "Grouped saved-order actions and metadata",
                        "Proposal review/execute headings, details and disclosure layout"],
            "preserved": ["API routes and payload construction", "Role and capability conditions",
                          "Payment/refund guards", "Approval signer and identity-review conditions",
                          "Action data attributes and delegated event handling"],
            "limit": "Manual review bound to this app.js hash; not an automated proof of JavaScript semantic equivalence."
        },
        "scope": "Exact source hashes and runtime-selection preservation; no native browser, live database, deployment, email, payment or physical scan claim."
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--root", type=Path, default=ROOT, help="Current release directory")
    parser.add_argument("--baseline", type=Path, help="Optional original v0.7.6 directory to verify")
    parser.add_argument("--output", type=Path, help="Audit JSON (default: docs/qa/v0.7.7/runtime-delta.json)")
    parser.add_argument("--verify-recorded", action="store_true", help="Verify the saved audit without rewriting it")
    args = parser.parse_args()
    root = args.root.resolve()
    output = args.output.resolve() if args.output else root / "docs/qa/v0.7.7/runtime-delta.json"
    try:
        result = audit(root, args.baseline.resolve() if args.baseline else None)
        if args.verify_recorded:
            recorded = json.loads(output.read_text(encoding="utf-8"))
            expect(result["checks_pass"] and recorded.get("checks_pass"), "Runtime preservation checks failed")
            for key in ("runtime_source_sha256", "runtime_files", "baseline_manifest_sha256",
                        "verifier_sha256", "changed_existing", "corrected_sdd", "supplied_qr"):
                expect(recorded.get(key) == result[key], "Recorded runtime audit is stale: " + key)
        else:
            output.parent.mkdir(parents=True, exist_ok=True)
            output.write_text(json.dumps(result, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
        print(json.dumps({key: result[key] for key in (
            "release", "checks_pass", "runtime_file_count", "changed_file_count",
            "unchanged_file_count", "runtime_source_sha256", "errors")}, indent=2))
        return 0 if result["checks_pass"] else 1
    except (OSError, ValueError, KeyError, TypeError, RuntimeError) as error:
        print("Runtime audit failed: " + str(error), file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
