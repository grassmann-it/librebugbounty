#!/usr/bin/env python3
"""Run one Studio smoke script against its own loopback fixture."""
import argparse
import os
from pathlib import Path
import signal
import socket
import subprocess
import tempfile
import time

project = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("suite", choices=("product-navigation", "inventory-selection", "inventory-v2", "detail", "component-catalog"))
suite = parser.parse_args().suite

with tempfile.TemporaryDirectory(prefix=f"librebugbounty-studio-{suite}-", dir="/tmp") as temporary:
    fixture = Path(temporary) if suite == "detail" else Path(temporary) / "fixture"
    database = Path(temporary) / "demo.sqlite"
    output = project / "var" / f"studio-{suite}-acceptance"
    output.mkdir(parents=True, exist_ok=True)
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    address = f"127.0.0.1:{port}"
    base = "http://" + address
    env = {
        **os.environ,
        "APP_ENV": "demo",
        "APP_DEBUG": "0",
        "APP_SECRET": "isolated-studio-smoke",
        "PLAYWRIGHT_WORKER_URL": "http://127.0.0.1:1",
        "RETEST_DEFAULT_TIMEOUT_MS": "1000",
        "APP_RUNTIME_OPTIONS": '{"disable_dotenv":true}',
        "AI_SETUP_DIR": str(fixture / "ai-setup"),
        "DATABASE_URL": "sqlite:///" + str(database),
        "EVIDENCE_STORAGE_DIR": str(fixture / "artifacts"),
        "LBB_DEMO_DATABASE": str(database),
        "LBB_DEMO_ENV": "dev",
        "STUDIO_BROWSER_ROOT": str(fixture),
        "STUDIO_BROWSER_BASE": base,
        "STUDIO_BROWSER_OUTPUT": str(output),
    }

    if suite == "detail":
        fixture.rmdir()  # The detail router creates its own fresh fixture root.
        router = "tests/Support/studio_detail_browser_router.php"
        init = ["php", router, "init"]
    else:
        router = "scripts/demo-router.php"
        # Invoke the real seed command without the checkout's dotenv or cached container.
        seed = r"""require 'vendor/autoload.php';
            exit((new App\Command\DemoSeedCommand())->run(
                new Symfony\Component\Console\Input\ArrayInput(['--database' => getenv('LBB_DEMO_DATABASE')]),
                new Symfony\Component\Console\Output\ConsoleOutput()));"""
        init = ["php", "-r", seed]

    subprocess.run(init, cwd=project, env=env, check=True, timeout=90)
    with (output / "server.log").open("w") as log:
        server = subprocess.Popen(
            ["php", "-S", address, "-t", "public", router],
            cwd=project, env=env, stdout=log, stderr=subprocess.STDOUT, start_new_session=True,
        )
        try:
            deadline = time.monotonic() + 20
            while server.poll() is None:
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=0.2):
                        break
                except OSError:
                    if time.monotonic() >= deadline:
                        raise RuntimeError(f"Fixture server did not start. See {log.name}.")
                    time.sleep(0.1)
            else:
                raise RuntimeError(f"Fixture server exited. See {log.name}.")

            if suite == "component-catalog":
                args = ["tests/browser/component-catalog.cjs", base, "--without-baselines"]
            else:
                args = [f"tests/browser/studio-{suite}.cjs"]
                if suite in {"inventory-selection", "inventory-v2"}:
                    args.append(base)
            subprocess.run(["node", *args], cwd=project, env=env, check=True, timeout=300)
        finally:
            if server.poll() is None:
                os.killpg(server.pid, signal.SIGTERM)
                try:
                    server.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    os.killpg(server.pid, signal.SIGKILL)
                    server.wait()
