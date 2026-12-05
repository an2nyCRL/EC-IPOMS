#!/usr/bin/env python3
"""Reject runtime changes outside the v0.7.4 presentation-only release policy.

Usage:
    python3 tools/check_presentation_delta_v074.py --baseline /path/EC-IPOMS_v0.7.3_Complete.zip

The v0.7.3 ZIP is pinned by SHA-256. No archive is extracted and no runtime
source is changed. The runtime/exclusion definition matches package-v073.py.
This is a source-integrity check, not a browser, PDF, or deployment test.
"""

from __future__ import annotations

import argparse
import datetime as dt
import hashlib
import json
from pathlib import Path, PurePosixPath
import re
import stat
import sys
import zipfile


BASELINE_SHA256 = "02c4fa004ae68d85849a0373fd60b59b4255e7812be482f5ab4737b6f73be7f4"
BASELINE_PREFIX = "EC-IPOMS-v0.7.3/"
EXCLUDE_DIRS = {".git", "node_modules", "vendor", "storage", "__pycache__", ".pytest_cache"}
RUNTIME_DIRS = {"app", "bin", "config", "database", "deploy", "public", "views", "deployment"}
ROOT_RUNTIME_FILES = {
    ".dockerignore", ".env.example", "Dockerfile", "Dockerfile.lan", "VERSION",
    "bootstrap.php", "composer.json", "composer.lock",
}
CSS_FILES = {
    "public/assets/app.css", "public/assets/auth-v064.css",
    "public/assets/inventory-v064.css", "public/assets/reports-v064.css",
    "public/assets/payment-qr-v064.css", "public/assets/service-v064.css",
}
RULES = {
    **{name: "active_stylesheet" for name in sorted(CSS_FILES)},
    "app/Modules/InvoiceDocument.php": "two_static_styles_only",
    "public/assets/app.js": "one_static_style_and_five_import_cache_versions",
    "public/assets/service-v064.js": "one_export_cache_version",
    "VERSION": "release_version_only",
    "views/shell.php": "fallback_version_and_theme_color_only",
    "public/manifest.webmanifest": "theme_and_background_colors_only",
    "public/assets/pos-icon.svg": "fill_and_stroke_palette_only",
}
QR_FILE = "config/payment-qr/eclissi-receive-money.webp"
STYLES = re.compile(rb"(<style>)(.*?)(</style>)", re.DOTALL)
APP_IMPORTS = ("auth-v064", "inventory-v064", "reports-v064", "payment-qr-v064", "service-v064")


def digest(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def packaged(name: str) -> bool:
    rel = PurePosixPath(name)
    return not (
        any(part in EXCLUDE_DIRS for part in rel.parts)
        or rel.name in {".env", ".DS_Store"}
        or rel.suffix == ".pyc"
        or (rel.name.endswith(".env") and not rel.name.endswith(".example.env"))
    )


def runtime(name: str) -> bool:
    rel = PurePosixPath(name)
    if not rel.parts or not packaged(name):
        return False
    if rel.parts[0] in RUNTIME_DIRS:
        return True
    return len(rel.parts) == 1 and (
        name in ROOT_RUNTIME_FILES
        or re.fullmatch(r"compose.*\.yaml", name) is not None
        or re.fullmatch(r"(setup|start|stop|upgrade).*\.(sh|ps1)", name) is not None
    )


def expect(condition: bool, message: str) -> None:
    if not condition:
        raise ValueError(message)


def replace_exact(data: bytes, old: bytes, new: bytes, count: int = 1) -> bytes:
    expect(data.count(old) == count, "Expected literal occurrence count differs: " + repr(old))
    return data.replace(old, new)


def static_styles(data: bytes, count: int) -> tuple[bytes, list[bytes]]:
    matches = list(STYLES.finditer(data))
    expect(len(matches) == count, f"Expected exactly {count} embedded style blocks")
    styles = [match.group(2) for match in matches]
    for css in styles:
        # These templates embed plain CSS in single-quoted PHP/JS strings.
        # A quote or escape would invalidate a claim that only CSS changed.
        expect(not any(token in css for token in (b"'", b"\\", b"<?", b"?>", b"</")),
               "Embedded stylesheet contains source-string or markup delimiters")
        expect(bool(css.strip()), "Embedded stylesheet is empty")
        css.decode("utf-8")
    return STYLES.sub(lambda match: match.group(1) + match.group(3), data), styles


def normalize_cache_versions(data: bytes, version: str, modules: tuple[str, ...], directive: str) -> bytes:
    for module in modules:
        pattern = re.compile(
            rb"^(" + directive.encode() + rb" [^\r\n]* from '\./"
            + re.escape(module.encode()) + rb"\.js\?v=)"
            + re.escape(version.encode()) + rb"(';)$", re.MULTILINE
        )
        data, count = pattern.subn(lambda match: match.group(1) + b"PRESENTATION_VERSION" + match.group(2), data)
        expect(count == 1, f"Expected one {directive} cache query for {module} at {version}")
    return data


def style_details(before: list[bytes], after: list[bytes]) -> list[dict]:
    return [
        {"block": number, "baseline_sha256": digest(old), "current_sha256": digest(new)}
        for number, (old, new) in enumerate(zip(before, after), 1)
    ]


def check_change(name: str, before: bytes, after: bytes) -> dict:
    """Validate a changed file; raise for any unapproved content change."""
    expect(name in RULES, "Runtime file has no presentation exception")
    if name in CSS_FILES:
        expect(bool(after.strip()), "Active stylesheet is empty")
        after.decode("utf-8")
        return {"scope": "All content in this active CSS stylesheet is presentation scope"}
    if name == "app/Modules/InvoiceDocument.php":
        old_source, old_styles = static_styles(before, 2)
        new_source, new_styles = static_styles(after, 2)
        expect(old_source == new_source, "PHP outside the two embedded styles changed")
        # Preserve all print geometry, font metrics, repeating headers and breaks.
        def geometry(css: bytes) -> bytes:
            css = css.replace(b".brand{color:#8a3028;", b".brand{")
            css = css.replace(b".business{color:#8a3028;", b".business{")
            return re.sub(rb"#[0-9a-fA-F]{3,8}\b", b"COLOR", css)
        expect(all(geometry(old) == geometry(new) for old, new in zip(old_styles, new_styles)),
               "PDF stylesheet changed beyond colors and business identity color")
        return {"non_style_source_sha256": digest(new_source), "non_style_source_identical": True,
                "print_geometry_and_font_metrics_identical": True, "styles": style_details(old_styles, new_styles)}
    if name == "public/assets/app.js":
        old_source, old_styles = static_styles(before, 1)
        new_source, new_styles = static_styles(after, 1)
        old_source = normalize_cache_versions(old_source, "0.7.3", APP_IMPORTS, "import")
        new_source = normalize_cache_versions(new_source, "0.7.4", APP_IMPORTS, "import")
        expect(old_source == new_source, "JavaScript outside receipt CSS and exact import cache queries changed")
        return {"normalized_source_sha256": digest(new_source), "non_presentation_source_identical": True,
                "cache_queries": len(APP_IMPORTS), "styles": style_details(old_styles, new_styles)}
    if name == "public/assets/service-v064.js":
        old_source = normalize_cache_versions(before, "0.7.3", ("flavor-picker-v072",), "export")
        new_source = normalize_cache_versions(after, "0.7.4", ("flavor-picker-v072",), "export")
        expect(old_source == new_source, "Service JavaScript changed beyond the exact export cache query")
        return {"normalized_source_sha256": digest(new_source), "cache_queries": 1}
    if name == "VERSION":
        expect(before == b"0.7.3\n" and after == b"0.7.4\n", "Unexpected release version content")
        return {"baseline_version": "0.7.3", "current_version": "0.7.4"}
    if name == "views/shell.php":
        expected = replace_exact(before,
            b"return is_string($digest) ? $digest : '0.7.3';",
            b"return is_string($digest) ? $digest : '0.7.4';")
        expected = replace_exact(expected,
            b'<meta name="theme-color" content="#783d35">',
            b'<meta name="theme-color" content="#8a3028">')
        expect(after == expected, "Shell changed beyond fallback version and theme color")
        return {"exact_literal_replacements": 2}
    if name == "public/manifest.webmanifest":
        expected = replace_exact(before, b'"background_color": "#f7f4ef"', b'"background_color": "#f4f2ec"')
        expected = replace_exact(expected, b'"theme_color": "#783d35"', b'"theme_color": "#8a3028"')
        expect(after == expected, "Manifest changed beyond the two color values")
        return {"exact_literal_replacements": 2}
    if name == "public/assets/pos-icon.svg":
        expected = replace_exact(before, b'fill="#783d35"', b'fill="#8a3028"')
        expected = replace_exact(expected, b'stroke="#f7f4ef"', b'stroke="#f4f2ec"', 2)
        expect(after == expected, "Icon changed beyond the fill and two stroke colors")
        return {"exact_literal_replacements": 3, "geometry_identical": True}
    raise ValueError("Unimplemented presentation policy")


def load_baseline(path: Path) -> dict[str, bytes]:
    expect(digest(path.read_bytes()) == BASELINE_SHA256, "Baseline ZIP SHA-256 does not match the pinned v0.7.3 release")
    result = {}
    with zipfile.ZipFile(path) as archive:
        expect(archive.testzip() is None, "Baseline ZIP failed CRC verification")
        names = archive.namelist()
        expect(len(names) == len(set(names)), "Baseline ZIP has duplicate member names")
        for info in archive.infolist():
            if info.is_dir():
                continue
            expect(info.filename.startswith(BASELINE_PREFIX), "Unexpected baseline archive root")
            name = info.filename[len(BASELINE_PREFIX):]
            parts = PurePosixPath(name).parts
            expect(parts and not name.startswith("/") and ".." not in parts, "Unsafe baseline member path")
            if runtime(name):
                expect(not stat.S_ISLNK(info.external_attr >> 16), "Baseline runtime symlink: " + name)
                result[name] = archive.read(info)
        manifest = json.loads(archive.read(BASELINE_PREFIX + "source-manifest.json"))
        expected_rows = [
            {"path": name, "sha256": digest(result[name]), "size_bytes": len(result[name])}
            for name in sorted(result)
        ]
        expect(manifest.get("runtime_files") == expected_rows,
               "Runtime selection differs from the baseline release manifest")
        expect(manifest.get("runtime_file_count") == len(result)
               and manifest.get("runtime_source_sha256") == fingerprint(result),
               "Baseline runtime fingerprint does not match its release manifest")
    expect(bool(result), "No baseline runtime files found")
    return result


def load_current(root: Path) -> dict[str, bytes]:
    result = {}
    for path in sorted(root.rglob("*")):
        name = path.relative_to(root).as_posix()
        if runtime(name):
            expect(not path.is_symlink(), "Current runtime symlink: " + name)
            if path.is_file():
                result[name] = path.read_bytes()
    return result


def fingerprint(files: dict[str, bytes]) -> str:
    return digest("".join(name + "\0" + digest(files[name]) + "\n" for name in sorted(files)).encode())


def audit(root: Path, baseline_path: Path) -> dict:
    before = load_baseline(baseline_path)
    after = load_current(root)
    new = sorted(set(after) - set(before))
    missing = sorted(set(before) - set(after))
    changed = sorted(name for name in set(before) & set(after) if before[name] != after[name])
    errors = []
    differences = []
    for name in changed:
        row = {"path": name, "rule": RULES.get(name), "accepted": False}
        try:
            row["details"] = check_change(name, before[name], after[name])
            row["accepted"] = True
        except (ValueError, UnicodeError) as error:
            row["error"] = str(error)
            errors.append(name + ": " + str(error))
        differences.append(row)
    not_applied = sorted(set(RULES) - set(changed))
    if new:
        errors.append("Unexpected new runtime files: " + ", ".join(new))
    if missing:
        errors.append("Missing runtime files: " + ", ".join(missing))
    if not_applied:
        errors.append("Expected presentation changes not found: " + ", ".join(not_applied))
    qr_unchanged = QR_FILE in before and QR_FILE in after and before[QR_FILE] == after[QR_FILE]
    if not qr_unchanged:
        errors.append("The supplied GCash QR bytes are missing or changed")
    rows = []
    for name in sorted(set(before) | set(after)):
        status = "new" if name in new else "missing" if name in missing else "changed" if name in changed else "unchanged"
        rows.append({"path": name, "status": status,
                     "baseline_sha256": digest(before[name]) if name in before else None,
                     "current_sha256": digest(after[name]) if name in after else None,
                     "baseline_size_bytes": len(before[name]) if name in before else None,
                     "current_size_bytes": len(after[name]) if name in after else None})
    return {
        "checks_pass": not errors,
        "baseline_archive_sha256": BASELINE_SHA256,
        "baseline_archive_hash_and_crc_verified": True,
        "baseline_runtime_manifest_verified": True,
        "baseline_runtime_file_count": len(before), "runtime_file_count": len(after),
        "unchanged_file_count": sum(row["status"] == "unchanged" for row in rows),
        "changed_file_count": len(changed), "expected_changed_file_count": len(RULES),
        "new_runtime_files": new, "missing_runtime_files": missing,
        "expected_changes_missing": not_applied,
        "unexpected_runtime_changes": [row["path"] for row in differences if not row["accepted"]],
        "baseline_runtime_source_sha256": fingerprint(before), "runtime_source_sha256": fingerprint(after),
        "supplied_qr": {"path": QR_FILE, "unchanged": qr_unchanged,
                        "sha256": digest(after[QR_FILE]) if QR_FILE in after else None},
        "invariants": {
            "business_logic_schema_config_and_deployment_unchanged": not errors,
            "same_runtime_file_set": not new and not missing,
            "all_non_allowlisted_runtime_bytes_identical": not new and not missing and not (set(changed) - set(RULES)),
            "exact_presentation_exceptions_pass": all(row["accepted"] for row in differences) and not not_applied,
        },
        "errors": errors, "differences": differences, "runtime_files": rows,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--baseline", required=True, type=Path, help="Pinned v0.7.3 Complete ZIP")
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[1], help="Current project root")
    parser.add_argument("--output", type=Path, help="JSON report; relative paths are resolved against --root")
    args = parser.parse_args()
    root = args.root.resolve()
    output = args.output or Path("docs/qa/v0.7.4/presentation-delta.json")
    if not output.is_absolute():
        output = root / output
    expect(not runtime(output.relative_to(root).as_posix()) if output.is_relative_to(root) else True,
           "The JSON report must not overwrite a runtime file")
    report = {
        "suite": "v0.7.4 presentation-only runtime delta", "release": "0.7.4", "baseline_release": "0.7.3",
        "generated_at_utc": dt.datetime.now(dt.timezone.utc).isoformat(),
        "baseline_archive": str(args.baseline.resolve()), "current_root": str(root),
        "verifier_sha256": digest(Path(__file__).read_bytes()),
        "scope": "Exact byte comparison of all packaged runtime files. Only the enumerated presentation changes are allowed. No browser, PDF rendering, database execution, physical printing or deployment is claimed.",
        "runtime_definition": {"directories": sorted(RUNTIME_DIRS), "root_files": sorted(ROOT_RUNTIME_FILES),
            "root_patterns": [r"compose.*\.yaml", r"(setup|start|stop|upgrade).*\.(sh|ps1)"],
            "excluded_directories": sorted(EXCLUDE_DIRS),
            "excluded_files": [".env", ".DS_Store", "*.pyc", "*.env except *.example.env"],
            "basis": "v0.7.3 packager runtime() and allowed() definitions"},
        "allowed_changes": RULES,
    }
    try:
        report.update(audit(root, args.baseline.resolve()))
    except (OSError, ValueError, zipfile.BadZipFile) as error:
        report.update({"checks_pass": False, "errors": [str(error)]})
    output.parent.mkdir(parents=True, exist_ok=True)
    output.write_text(json.dumps(report, indent=2, ensure_ascii=False) + "\n")
    print(json.dumps({key: report.get(key) for key in (
        "checks_pass", "runtime_file_count", "unchanged_file_count", "changed_file_count", "errors"
    )} | {"report": str(output)}, indent=2))
    return 0 if report["checks_pass"] else 1


if __name__ == "__main__":
    sys.exit(main())
