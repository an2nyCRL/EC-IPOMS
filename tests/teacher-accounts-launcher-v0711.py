#!/usr/bin/env python3
"""Exercise the teacher-account launcher against disposable mocked Docker state.

Native PHP generates and verifies real owner-demo profiles. Docker discovery,
resources, container execution and the teacher-account result are mocked. This is
not a native Docker, MySQL, real-inbox or deployed-site integration test.
"""

import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile


ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get("ECIPOMS_PHP", "php")
VERSION = (ROOT / "VERSION").read_text().strip()
MAIN = "ec-ipoms-fresh-063"
LIVE_ID = "a1b2c3d4e5f6"
DEMO_ID = "b1c2d3e4f5a6"
OTHER_ID = "c1d2e3f4a5b6"
LAUNCHER = "setup-teacher-accounts.sh"
BASE_ARGS = []
FILES = [LAUNCHER, "VERSION", "compose.owner-demo.yaml", "deploy/owner-demo/common.sh"]

FAKE_DOCKER = r'''#!/usr/bin/env python3
import json, os, pathlib, subprocess, sys
a = sys.argv[1:]
state_file = pathlib.Path(os.environ['FAKE_STATE'])
s = json.loads(state_file.read_text())
with state_file.with_suffix('.jsonl').open('a') as log:
    log.write(json.dumps({'args': a}) + '\n')
def fail(message, code=17):
    print(message, file=sys.stderr)
    sys.exit(code)
if a == ['info']:
    sys.exit(int(os.environ.get('FAKE_INFO_EXIT', '0')))
if a == ['compose', 'version']:
    print('Docker Compose version mocked')
    sys.exit(0)
if len(a) > 2 and a[0] in ('volume', 'network', 'image') and a[1] == 'inspect':
    group = {'volume': 'volumes', 'network': 'networks', 'image': 'images'}[a[0]]
    value = s[group].get(a[-1])
    if value is None:
        sys.exit(1)
    print(value if '--format' in a else json.dumps({'Name': a[-1]}))
    sys.exit(0)
if a[:2] == ['ps', '-q']:
    filters = []
    for index in range(2, len(a), 2):
        if a[index] != '--filter' or index + 1 >= len(a):
            fail('Unexpected discovery arguments')
        filters.append(a[index + 1])
    project_filters = [v for v in filters if v.startswith('label=com.docker.compose.project=')]
    if len(project_filters) != 1 or set(filters[1:]) != {
        'label=com.docker.compose.service=app', 'label=com.docker.compose.oneoff=False'
    }:
        fail('Discovery did not use exact app/project/one-off filters')
    project = project_filters[0].split('project=', 1)[1]
    if 'FAKE_PS_OUTPUT' in os.environ:
        print(os.environ['FAKE_PS_OUTPUT'])
    else:
        print('\n'.join(key for key, value in s['containers'].items()
                        if value['project'] == project and value['service'] == 'app'
                        and value.get('running') and not value.get('oneoff')))
    sys.exit(0)
if a and a[0] == 'run':
    if '--network' not in a or a[a.index('--network') + 1] != 'none':
        fail('Profile verification was not network-disabled')
    if '--rm' not in a or '--entrypoint' not in a or a[a.index('--entrypoint') + 1] != 'php':
        fail('Unexpected verification container')
    mount = a[a.index('--mount') + 1]
    if not mount.endswith(',readonly') or 'target=/profile' not in mount:
        fail('Profile verification mount was not read-only')
    parts = dict(part.split('=', 1) for part in mount.split(',') if '=' in part)
    tail = a[a.index('deploy/owner-demo/profile-cli.php') + 1:]
    if len(tail) != 3 or tail[:2] != ['verify', '--directory=/profile']:
        fail('Unexpected profile operation')
    if os.environ.get('FAKE_VERIFY_EXIT'):
        fail('Synthetic profile verification failure', int(os.environ['FAKE_VERIFY_EXIT']))
    result = subprocess.run([
        os.environ['ECIPOMS_PHP'], str(pathlib.Path(os.environ['SOURCE_ROOT']) / 'deploy/owner-demo/profile-cli.php'),
        'verify', '--directory=' + parts['source'], tail[2]
    ])
    sys.exit(result.returncode)
if a and a[0] == 'exec':
    container = s['containers'].get(a[1])
    if not container or not container.get('running') or container['service'] != 'app' or container.get('oneoff'):
        fail('Wrong container reached exec')
    if len(a) == 5 and a[2:4] == ['php', '-r'] and '/app/VERSION' in a[4]:
        if os.environ.get('FAKE_VERSION_EXIT'):
            fail('Synthetic version-read failure', int(os.environ['FAKE_VERSION_EXIT']))
        print(container.get('version', s['version']))
        sys.exit(0)
    if len(a) == 7 and a[2:4] == ['php', '/app/bin/console.php'] and a[4] in (
        'prepare-teacher-accounts', 'disable-teacher-accounts'
    ) and a[5:] == ['--config=/run/ecipoms/app.env', '--confirm-demo=1']:
        if os.environ.get('FAKE_CLI_EXIT'):
            fail('Synthetic teacher-account refusal; no database was modified', int(os.environ['FAKE_CLI_EXIT']))
        print(json.dumps({'mocked': True, 'project': container['project'], 'command': a[4], 'applied': True}))
        sys.exit(0)
    fail('Unexpected exec command')
fail('Unexpected Docker command: ' + ' '.join(a))
'''


def require(value, message="Assertion failed"):
    if not value:
        raise AssertionError(message)


def snapshot(directory):
    result = {}
    for path in sorted(directory.rglob("*")):
        name = str(path.relative_to(directory))
        if path.is_symlink():
            result[name] = ("symlink", os.readlink(path))
        elif path.is_file():
            result[name] = ("file", path.stat().st_mode, hashlib.sha256(path.read_bytes()).hexdigest())
        elif path.is_dir():
            result[name] = ("directory", path.stat().st_mode)
    return result


class Fixture:
    def __init__(self):
        self.temp = tempfile.TemporaryDirectory(prefix="ecipoms-teacher-launcher-")
        self.base = Path(self.temp.name)
        self.path = self.base / "EC IPOMS classroom copy"
        self.path.mkdir()
        for name in FILES:
            target = self.path / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(ROOT / name, target)
        self.bin = self.base / "bin"
        self.bin.mkdir()
        docker = self.bin / "docker"
        docker.write_text(FAKE_DOCKER)
        docker.chmod(0o755)
        self.state_file = self.base / "state.json"
        self.state_file.write_text(json.dumps({
            "version": VERSION,
            "containers": {
                LIVE_ID: {"project": MAIN, "service": "app", "running": True},
                OTHER_ID: {"project": "unrelated-cafe", "service": "app", "running": True},
                "d1e2f3a4b5c6": {"project": MAIN, "service": "worker", "running": True},
                "e1f2a3b4c5d6": {"project": MAIN, "service": "app", "running": True, "oneoff": True},
            },
            "volumes": {MAIN + "_ec_ipoms_mysql": MAIN},
            "networks": {MAIN + "_default": MAIN},
            "images": {},
        }))
        self.env = {
            **os.environ,
            "PATH": str(self.bin) + os.pathsep + os.environ.get("PATH", ""),
            "FAKE_STATE": str(self.state_file),
            "SOURCE_ROOT": str(ROOT),
            "ECIPOMS_PHP": PHP,
        }
        for key in ("FAKE_PS_OUTPUT", "FAKE_INFO_EXIT", "FAKE_VERIFY_EXIT", "FAKE_VERSION_EXIT", "FAKE_CLI_EXIT"):
            self.env.pop(key, None)

    def __enter__(self):
        return self

    def __exit__(self, *_):
        self.temp.cleanup()

    def state(self):
        return json.loads(self.state_file.read_text())

    def setstate(self, state):
        self.state_file.write_text(json.dumps(state))

    def calls(self):
        log = self.state_file.with_suffix(".jsonl")
        return [json.loads(line)["args"] for line in log.read_text().splitlines()] if log.exists() else []

    def live(self, remote=False):
        private = self.path / "storage/private"
        private.mkdir(parents=True)
        for marker in ("fresh-install.started", "fresh-install.complete"):
            (private / marker).write_text(MAIN + "\n")
        (private / "lan-compose.env").write_text("COMPOSE_PROJECT_NAME=" + MAIN + "\n")
        (private / "lan-app.env").write_text("PRESERVED=synthetic-live-owner-and-keys\n")
        (private / "worker.env").write_text("PRESERVED=synthetic-mail-configuration\n")
        (private / "database.fixture").write_bytes(b"Existing staff, menu, inventory and sales.")
        (self.path / ".env").write_text("COMPOSE_PROJECT_NAME=unrelated-cafe\n")
        if remote:
            (private / "remote-app.env").write_text("PRESERVED=synthetic-remote-profile\n")
            (private / "remote-compose.env").write_text("COMPOSE_PROJECT_NAME=" + MAIN + "\n")
        return private

    def demo(self, name="default"):
        profile = self.path / "storage/owner-demo" / name
        profile.mkdir(parents=True)
        sender = self.base / ("sender-" + name + ".env")
        sender.write_text(
            "MAIL_TRANSPORT=smtp\nMAIL_HOST=smtp.school.edu.ph\nMAIL_PORT=587\n"
            "MAIL_ENCRYPTION=starttls\nMAIL_USERNAME=sender@school.edu.ph\n"
            "MAIL_PASSWORD=synthetic-test-only\nMAIL_FROM=sender@school.edu.ph\n"
            "MAIL_FROM_NAME=Classroom test\n"
        )
        result = subprocess.run([
            PHP, str(ROOT / "deploy/owner-demo/profile-cli.php"), "create",
            "--directory=" + str(profile), "--name=" + name, "--port=8092",
            "--owner-email=teacher@school.edu.ph", "--smtp-from=" + str(sender),
        ], text=True, capture_output=True)
        require(result.returncode == 0, result.stderr)
        project = "ec-ipoms-owner-demo" + ("" if name == "default" else "-" + name)
        # Initialization itself is tested in the owner-demo suites; this launcher
        # test supplies the normal marker without starting or creating a database.
        (profile / "initialized").write_text(project + "\n")
        state = self.state()
        state["containers"][DEMO_ID] = {"project": project, "service": "app", "running": True}
        for suffix in ("db", "runtime", "mail"):
            state["volumes"][project + "-" + suffix] = project
        state["networks"][project + "-network"] = project
        state["images"][project + ":local"] = project
        self.setstate(state)
        return profile, project

    def run(self, *args, good=True, **env):
        before = snapshot(self.path)
        state_before = self.state_file.read_bytes()
        call_start = len(self.calls())
        result = subprocess.run(
            ["sh", str(self.path / LAUNCHER), *args], cwd=self.base,
            env={**self.env, **env}, text=True, capture_output=True,
        )
        require((result.returncode == 0) == good, result.stdout + result.stderr)
        require(snapshot(self.path) == before, "Launcher changed existing files or created installation state")
        require(self.state_file.read_bytes() == state_before, "Launcher changed simulated Docker resources")
        recent = self.calls()[call_start:]
        for call in recent:
            require(not any(word in call for word in ("up", "start", "stop", "down", "restart", "build", "prune")),
                    "Launcher changed service lifecycle: " + repr(call))
            require(not (call and call[0] in ("rm", "create")), "Launcher created/deleted a resource")
        return result, recent


RESULTS = []


def check(name, operation):
    try:
        operation()
        RESULTS.append({"name": name, "pass": True})
        print("PASS", name)
    except Exception as error:
        RESULTS.append({"name": name, "pass": False, "error": str(error)})
        print("FAIL", name, str(error))


def no_load(calls):
    require(not any(set(call) & {"prepare-teacher-accounts", "disable-teacher-accounts"} for call in calls), "Preflight failure reached account mutation")


def exact_target(calls, container, project, command="prepare-teacher-accounts"):
    discovery = [call for call in calls if call[:2] == ["ps", "-q"]]
    require(len(discovery) == 1 and "label=com.docker.compose.project=" + project in discovery[0], "Wrong project discovery")
    executions = [call for call in calls if call and call[0] == "exec"]
    require(len(executions) == 2 and all(call[1] == container for call in executions), "Wrong or repeated container execution")
    require(executions[1][2:] == ["php", "/app/bin/console.php", command,
                                   "--config=/run/ecipoms/app.env", "--confirm-demo=1"],
            "Unexpected loading options or configuration path")


def argument_preflight():
    invalid = [["--unknown"], ["--confirm-demo"], ["--owner-username", "teacher_owner"],
               ["--name", "default"], ["--disable", "--disable"],
               ["--owner-demo", "--owner-demo"],
               ["--owner-demo", "--name", "../current-cafe"],
               ["--owner-demo", "--name", "default", "--name", "lesson2"],
               ["--owner-demo", "--name"], ["--owner-demo", "--name="]]
    for args in invalid:
        with Fixture() as fixture:
            fixture.live()
            _, calls = fixture.run(*args, good=False)
            require(not calls, "Invalid option reached Docker: " + repr(args))


check("Invalid, duplicated or ambiguous target options fail before Docker", argument_preflight)


def help_is_read_only():
    with Fixture() as fixture:
        result, calls = fixture.run("--help")
        require("published classroom passwords" in result.stdout and "--disable" in result.stdout and not calls)


check("Help needs no configured installation and performs no Docker call", help_is_read_only)


def missing_live_profile():
    for missing in ("storage", "fresh-install.started", "fresh-install.complete", "lan-app.env", "lan-compose.env"):
        with Fixture() as fixture:
            private = fixture.live()
            if missing == "storage":
                shutil.rmtree(fixture.path / "storage")
            else:
                (private / missing).unlink()
            _, calls = fixture.run(*BASE_ARGS, good=False)
            require(not calls, "Missing profile reached Docker: " + missing)


check("Incomplete current profiles are refused without starting or recreating anything", missing_live_profile)


def wrong_live_target():
    for name in ("fresh-install.started", "fresh-install.complete", "lan-compose.env"):
        with Fixture() as fixture:
            private = fixture.live()
            (private / name).write_text(("COMPOSE_PROJECT_NAME=" if name.endswith(".env") else "") + "unrelated-cafe\n")
            _, calls = fixture.run(*BASE_ARGS, good=False)
            require(not calls, "Mismatched project reached Docker")


check("Mismatched current-project markers cannot select another installation", wrong_live_target)


def symlink_profiles():
    for name in ("lan-app.env", "fresh-install.complete"):
        with Fixture() as fixture:
            private = fixture.live()
            original = private / name
            target = fixture.base / ("linked-" + name)
            original.rename(target)
            original.symlink_to(target)
            _, calls = fixture.run(*BASE_ARGS, good=False)
            require(not calls, "Linked profile reached Docker")


check("Linked current configuration and completion markers are refused", symlink_profiles)


def missing_volume():
    with Fixture() as fixture:
        fixture.live()
        state = fixture.state()
        state["volumes"].clear()
        fixture.setstate(state)
        result, calls = fixture.run(*BASE_ARGS, good=False)
        require("database volume is missing" in result.stderr)
        no_load(calls)
        require(not any(call[:2] == ["ps", "-q"] for call in calls))


check("Missing current database volume is refused and never recreated", missing_volume)


def unavailable_docker():
    with Fixture() as fixture:
        fixture.live()
        _, calls = fixture.run(*BASE_ARGS, good=False, FAKE_INFO_EXIT="1")
        require(calls == [["info"]])


check("Unavailable Docker stops at the readiness check", unavailable_docker)


def missing_or_ambiguous_app():
    for mode in ("missing", "stopped", "two", "malformed"):
        with Fixture() as fixture:
            fixture.live()
            state = fixture.state()
            if mode == "missing":
                del state["containers"][LIVE_ID]
            elif mode == "stopped":
                state["containers"][LIVE_ID]["running"] = False
            elif mode == "two":
                state["containers"]["f1e2d3c4b5a6"] = dict(state["containers"][LIVE_ID])
            fixture.setstate(state)
            env = {"FAKE_PS_OUTPUT": "not-a-container"} if mode == "malformed" else {}
            _, calls = fixture.run(*BASE_ARGS, good=False, **env)
            no_load(calls)
            require(not any(call and call[0] == "exec" for call in calls))


check("Missing, stopped, ambiguous and malformed app discoveries never reach exec", missing_or_ambiguous_app)


def version_preflight():
    for fail_read in (False, True):
        with Fixture() as fixture:
            fixture.live()
            state = fixture.state()
            state["containers"][LIVE_ID]["version"] = "0.7.8"
            fixture.setstate(state)
            _, calls = fixture.run(*BASE_ARGS, good=False, **({"FAKE_VERSION_EXIT": "19"} if fail_read else {}))
            no_load(calls)
            require(len([call for call in calls if call and call[0] == "exec"]) == 1)


check("Old running version and failed version reads stop before account setup", version_preflight)


def current_and_remote_target():
    for remote in (False, True):
        with Fixture() as fixture:
            fixture.live(remote=remote)
            result, calls = fixture.run(*BASE_ARGS, COMPOSE_PROJECT_NAME="unrelated-cafe",
                                       COMPOSE_FILE="/unrelated/compose.yaml", COMPOSE_ENV_FILES="/unrelated/secrets.env")
            exact_target(calls, LIVE_ID, MAIN)
            require("Teacher account results" in result.stdout)
            require(not any(call and call[0] in ("compose", "run") for call in calls))


check("Current LAN and saved remote profiles use only their exact running app despite Compose overrides", current_and_remote_target)


def failed_loader_propagates():
    with Fixture() as fixture:
        fixture.live(remote=True)
        result, calls = fixture.run(*BASE_ARGS, good=False, FAKE_CLI_EXIT="23")
        require(result.returncode == 23, "Loader exit status was lost")
        exact_target(calls, LIVE_ID, MAIN)
        require("Teacher account results" not in result.stdout, "A failed loader printed completion instructions")


check("Mocked account setup failure propagates its exit status without printing success", failed_loader_propagates)


def owner_demo_targets():
    for name in ("default", "lesson2"):
        with Fixture() as fixture:
            fixture.live(remote=True)
            _, project = fixture.demo(name)
            args = BASE_ARGS + ["--owner-demo"] + ([] if name == "default" else ["--name", name])
            _, calls = fixture.run(*args, COMPOSE_PROJECT_NAME=MAIN, ECIPOMS_OWNER_DEMO_PROJECT=MAIN)
            exact_target(calls, DEMO_ID, project)
            require(not any(call and call[0] == "exec" and call[1] == LIVE_ID for call in calls))
            verification = [call for call in calls if call and call[0] == "run"]
            require(len(verification) == 1 and "verify" in verification[0])


check("Default and named owner demos select their exact app and preserve the existing remote café", owner_demo_targets)


def explicit_default_name():
    with Fixture() as fixture:
        _, project = fixture.demo()
        _, calls = fixture.run("--owner-demo", "--name=default")
        exact_target(calls, DEMO_ID, project)


check("Documented explicit default name and equals-style values are accepted", explicit_default_name)


def missing_demo_profile():
    with Fixture() as fixture:
        fixture.live()
        _, calls = fixture.run(*BASE_ARGS, "--owner-demo", good=False)
        require(not calls, "A missing demo fell back to another installation")


check("A missing owner-demo profile never falls back to the current café", missing_demo_profile)


def uninitialized_demo():
    for mode in ("missing", "wrong", "linked"):
        with Fixture() as fixture:
            profile, _ = fixture.demo()
            marker = profile / "initialized"
            marker.unlink()
            if mode == "wrong":
                marker.write_text(MAIN + "\n")
            elif mode == "linked":
                target = fixture.base / "fake-initialized"
                target.write_text("ec-ipoms-owner-demo\n")
                marker.symlink_to(target)
            _, calls = fixture.run(*BASE_ARGS, "--owner-demo", good=False)
            require(not calls, "Uninitialized demo reached Docker")


check("Missing, wrong and linked owner-demo initialization markers fail before Docker", uninitialized_demo)


def tampered_demo_target():
    with Fixture() as fixture:
        profile, project = fixture.demo()
        compose = profile / "compose.env"
        compose.write_text(compose.read_text().replace("ECIPOMS_OWNER_DEMO_PROJECT=" + project,
                                                      "ECIPOMS_OWNER_DEMO_PROJECT=" + MAIN))
        _, calls = fixture.run(*BASE_ARGS, "--owner-demo", good=False)
        require(not calls, "Tampered demo project reached Docker")


check("Tampered owner-demo target configuration cannot redirect to the current café", tampered_demo_target)


def tampered_demo_identity():
    with Fixture() as fixture:
        profile, _ = fixture.demo()
        app = profile / "app.env"
        app.write_text(app.read_text() + "INJECTED_SETTING=changed\n")
        _, calls = fixture.run(*BASE_ARGS, "--owner-demo", good=False)
        no_load(calls)
        require(any(call and call[0] == "run" for call in calls), "Native profile verification was not exercised")
        require(not any(call[:2] == ["ps", "-q"] for call in calls))


check("Real PHP profile verification rejects changed owner-demo identity before app discovery", tampered_demo_identity)


def wrong_demo_resources():
    for group, suffix in (("images", ":local"), ("volumes", "-db"), ("volumes", "-mail"), ("networks", "-network")):
        with Fixture() as fixture:
            _, project = fixture.demo()
            state = fixture.state()
            state[group][project + suffix] = "unrelated-cafe"
            fixture.setstate(state)
            _, calls = fixture.run(*BASE_ARGS, "--owner-demo", good=False)
            no_load(calls)
            require(not any(call[:2] == ["ps", "-q"] for call in calls))


check("Owner-demo image, database, mail and network ownership mismatches prevent loading", wrong_demo_resources)


def missing_demo_database():
    with Fixture() as fixture:
        _, project = fixture.demo()
        state = fixture.state()
        del state["volumes"][project + "-db"]
        fixture.setstate(state)
        result, calls = fixture.run(*BASE_ARGS, "--owner-demo", good=False)
        require("database volume is missing" in result.stderr)
        no_load(calls)
        require(not any(call[:2] == ["ps", "-q"] for call in calls))


check("Missing owner-demo database is refused without creating an empty replacement", missing_demo_database)


def demo_version_mismatch():
    with Fixture() as fixture:
        fixture.demo()
        state = fixture.state()
        state["containers"][DEMO_ID]["version"] = "0.7.8"
        fixture.setstate(state)
        _, calls = fixture.run(*BASE_ARGS, "--owner-demo", good=False)
        no_load(calls)


check("An old owner-demo app is refused even when the current café has the right version", demo_version_mismatch)


def disable_target():
    for selected in ("live", "default", "lesson2"):
        with Fixture() as fixture:
            fixture.live(remote=True)
            args=["--disable"]
            if selected == "live":
                project,container=MAIN,LIVE_ID
            else:
                _,project=fixture.demo(selected)
                container=DEMO_ID
                args += ["--owner-demo", "--name="+selected]
            result,calls=fixture.run(*args)
            exact_target(calls,container,project,"disable-teacher-accounts")
            require('"command": "disable-teacher-accounts"' in result.stdout)
            require(not any("prepare-teacher-accounts" in call for call in calls))


check("Disable selects only the dedicated disable command in the current or explicitly named demo", disable_target)


def failed_disable():
    with Fixture() as fixture:
        fixture.live()
        result,calls=fixture.run("--disable",good=False,FAKE_CLI_EXIT="24")
        require(result.returncode==24)
        exact_target(calls,LIVE_ID,MAIN,"disable-teacher-accounts")
        require("Teacher account results" not in result.stdout)


check("A failed disable propagates failure without a misleading completion message", failed_disable)


report = {
    "release": VERSION,
    "suite": "teacher-accounts-launcher-v0711",
    "scope": "Real shell launcher; native PHP owner-demo profile creation and verification; mocked Docker discovery, resources and CLI outcome.",
    "limitations": "No native Docker daemon, real container execution, MySQL service, real email delivery or deployed-site update was exercised.",
    "checks": RESULTS,
    "source_sha256": {name: hashlib.sha256((ROOT/name).read_bytes()).hexdigest() for name in FILES + ["deploy/owner-demo/Profile.php", "deploy/owner-demo/profile-cli.php", "tests/teacher-accounts-launcher-v0711.py"]},
    "passed": sum(row["pass"] for row in RESULTS),
    "failed": sum(not row["pass"] for row in RESULTS),
}
output = Path(os.environ.get("ECIPOMS_TEACHER_LAUNCHER_QA_OUTPUT", ROOT / "docs/qa/v0.7.11/teacher-launcher-results.json"))
output.parent.mkdir(parents=True, exist_ok=True)
output.write_text(json.dumps(report, indent=2) + "\n")
print(json.dumps({"passed": report["passed"], "failed": report["failed"], "report": str(output)}))
raise SystemExit(1 if report["failed"] else 0)
