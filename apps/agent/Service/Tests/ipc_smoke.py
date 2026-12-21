"""Exercise the actual console service's named pipe; never enable native Windows operations."""

import json
import os
import queue
import subprocess
import tempfile
import threading
import time
import uuid
from pathlib import Path


def main():
    root = Path(__file__).resolve().parents[2]
    service = next(
        (
            root / f"Service/bin/{configuration}/net10.0-windows/Platform.Service.dll"
            for configuration in ("Release", "Debug")
            if (
                root / f"Service/bin/{configuration}/net10.0-windows/Platform.Service.dll"
            ).is_file()
        ),
        None,
    )
    if service is None:
        raise RuntimeError("Build Platform.Agent.sln before running this smoke check.")
    agent = (
        root
        / "Agent"
        / "bin"
        / service.parents[1].name
        / service.parent.name
        / "Platform.Agent.dll"
    )
    if not agent.is_file():
        raise RuntimeError("Build Platform.Agent in the same configuration as Platform.Service.")
    with tempfile.TemporaryDirectory(prefix="platform-ipc-smoke-") as directory:
        checks = subprocess.run(
            [
                "powershell.exe",
                "-NoProfile",
                "-NonInteractive",
                "-File",
                str(Path(__file__).with_name("DeploymentChecks.ps1")),
                "-TemporaryRoot",
                directory,
            ],
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            creationflags=subprocess.CREATE_NO_WINDOW,
            timeout=30,
        )
        print(checks.stdout.decode(errors="replace").strip())
        checks.check_returncode()
        env = dict(os.environ)
        env.update(
            PLATFORM_AGENT_STATE_DIR=directory,
            PLATFORM_AGENT_BASE_URL="http://127.0.0.1:9",
            PLATFORM_AGENT_ALLOW_INSECURE_HTTP="1",
            PLATFORM_AGENT_DANGEROUS_WINDOWS_MODE="0",
            PLATFORM_AGENT_DANGEROUS_MODE="false",
        )
        for bad_config in (
            {"PLATFORM_AGENT_BASE_URL": "http://example.invalid/"},
            {"PLATFORM_AGENT_BASE_URL": "https://example.invalid/?unexpected=1"},
            {"PLATFORM_AGENT_TRANSFER_CONCURRENCY": "0"},
        ):
            rejected = subprocess.run(
                ["dotnet", str(service), "--console"],
                env=dict(env, **bad_config),
                capture_output=True,
                creationflags=subprocess.CREATE_NO_WINDOW,
                timeout=10,
            )
            assert rejected.returncode == 2, "Invalid configuration must stop startup."
            assert not list(Path(directory).glob("agent-state.json*")), (
                "Invalid configuration modified the journal."
            )
        for unsupported in (["--unknown"], ["--console", "--unknown"]):
            result = subprocess.run(
                ["dotnet", str(service), *unsupported],
                env=env,
                capture_output=True,
                creationflags=subprocess.CREATE_NO_WINDOW,
                timeout=10,
            )
            assert result.returncode == 2 and b"Usage:" in result.stderr
            assert not list(Path(directory).glob("agent-state.json*")), (
                "Invalid arguments modified the journal."
            )
        print(
            "PASS service preflight rejects invalid arguments, endpoints and transfer bounds before writing state"
        )

        process = subprocess.Popen(
            ["dotnet", str(service), "--console"],
            env=env,
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            creationflags=subprocess.CREATE_NO_WINDOW,
        )
        try:

            def exchange(payload):
                deadline = time.monotonic() + 10
                while True:
                    try:
                        with open(r"\\.\pipe\platform-agent", "r+b", buffering=0) as pipe:
                            pipe.write(payload.encode("utf-8") + b"\n")
                            data = bytearray()
                            while len(data) < 16384:
                                byte = pipe.read(1)
                                if byte == b"\n":
                                    return json.loads(data)
                                if not byte:
                                    raise RuntimeError("Service disconnected without a response.")
                                data.extend(byte)
                            raise RuntimeError("Oversized service response.")
                    except OSError:
                        if process.poll() is not None or time.monotonic() >= deadline:
                            raise
                        time.sleep(0.05)

            def request(command, **values):
                request_id = str(uuid.uuid4())
                response = exchange(
                    json.dumps(dict(version=1, requestId=request_id, command=command, **values))
                )
                assert response["requestId"] == request_id
                return response

            state = request("status")
            assert state["ok"] and state["state"]["testAdapter"]
            assert state["state"]["sessionStatus"] == "CLOSED"
            assert not state["state"]["serverConnected"]
            assert request("run_powershell")["error"] == "unknown_command"
            assert (
                request("end_session", sessionId=str(uuid.uuid4()))["error"] == "session_mismatch"
            )
            assert exchange("not-json")["error"] == "invalid_request"
            assert (
                exchange(
                    json.dumps(
                        dict(
                            version=1,
                            requestId=str(uuid.uuid4()),
                            command="enroll",
                            isAdministrator=True,
                        )
                    )
                )["error"]
                == "invalid_request"
            )
            print(
                "PASS actual service IPC: status, unknown command, session binding, malformed JSON, identity injection"
            )

            # Exercise the desktop agent's pipe client without opening a window.
            client = subprocess.Popen(
                ["dotnet", str(agent), "--console"],
                env=dict(env, PLATFORM_AGENT_ALLOW_CONSOLE_IPC="1"),
                stdout=subprocess.PIPE,
                stderr=subprocess.STDOUT,
                creationflags=subprocess.CREATE_NO_WINDOW,
            )
            client_output = client.stdout
            assert client_output is not None
            lines: queue.Queue[bytes] = queue.Queue()

            def read_client_output() -> None:
                for line in iter(client_output.readline, b""):
                    lines.put(line)

            reader = threading.Thread(target=read_client_output, daemon=True)
            reader.start()
            try:
                deadline = time.monotonic() + 10
                while True:
                    line = lines.get(timeout=max(0, deadline - time.monotonic()))
                    if b"{" not in line:
                        continue
                    response = json.loads(line[line.index(b"{") :])
                    assert response["version"] == 1 and response["ok"]
                    assert response["state"]["testAdapter"]
                    assert response["state"]["sessionStatus"] == state["state"]["sessionStatus"]
                    print(
                        "PASS Agent pipe client: actual service identity and matching status response"
                    )
                    break
            finally:
                client.terminate()
                client.wait(timeout=10)
                reader.join(timeout=2)
                client_output.close()
        finally:
            process.terminate()
            output, _ = process.communicate(timeout=10)
            if process.returncode not in (0, 1):
                # Terminating a disposable console process is expected; report only startup failure if relevant.
                if b"console mode" not in output:
                    raise RuntimeError(output.decode("utf-8", errors="replace"))


if __name__ == "__main__":
    main()
