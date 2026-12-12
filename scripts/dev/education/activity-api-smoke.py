"""Bounded EDUCATION_06 HTTP contract/race checks, only against the guarded local fixture."""

from __future__ import annotations

import argparse
import importlib.util
import json
import sys
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from typing import Any, TypeAlias
from uuid import uuid4

from smoke_runtime import DEFAULT_RUNTIME, loopback, read_proof, verify_fixture, verify_http_origin

JsonValue: TypeAlias = str | int | float | bool | None | list["JsonValue"] | dict[str, "JsonValue"]


def load_homework_client() -> Any:
    path = Path(__file__).with_name("homework-api-smoke.py")
    spec = importlib.util.spec_from_file_location("education_homework_smoke", path)
    assert spec and spec.loader
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)
    return module


def no_solutions(value: JsonValue) -> None:
    if isinstance(value, dict):
        assert not {
            "correctOptionId",
            "explanation",
            "exercise_private",
            "solution",
            "correctAnswer",
            "answerKey",
            "_answerKey",
            "_explanations",
            "expected",
        }.intersection(value)
        for item in value.values():
            no_solutions(item)
    elif isinstance(value, list):
        for item in value:
            no_solutions(item)


def verify_typing_arena(client: Any, student: Any, peer: Any, other_org: str) -> None:
    request = client.request
    prefix = "/api/activity"
    analytics = prefix + "/analytics?pluginCode=platform-typing"
    baseline = request(analytics, student)["summary"]["currencyBalance"]
    activity = request(prefix + "/typing/bootstrap", student, "POST", {})
    start = prefix + f"/items/{activity['id']}/attempts"
    ids: list[str] = []
    for submode in ("words", "quote"):
        attempt = request(
            start,
            student,
            "POST",
            {
                "config": {"mode": "words", "submode": submode, "wordCount": 20, "language": "en"},
                "idempotencyKey": str(uuid4()),
            },
            expected=(200, 201),
        )
        ids.append(attempt["id"])
        path = prefix + f"/attempts/{attempt['id']}/submit"
        body = {
            "submission": {
                "typedText": attempt["exercise"]["promptText"][:40],
                "elapsedSeconds": 10,
            },
            "revision": attempt["revision"],
            "idempotencyKey": str(uuid4()),
        }
        request(path, peer, "POST", body, expected=(403, 404))
        request(path, student, "POST", body, expected=(403, 404), org=other_org)
        first = request(path, student, "POST", body)
        replay = request(path, student, "POST", body)
        assert first["id"] == replay["id"] == attempt["id"]
        assert first["evaluation"]["metrics"]["incentiveCurrency"] == 1
        assert replay["evaluation"]["metrics"]["incentiveCurrency"] == 1

    expired = request(
        start,
        student,
        "POST",
        {
            "config": {
                "mode": "words",
                "submode": "time",
                "timeLimitSeconds": 10,
                "language": "en",
            },
        },
        expected=(200, 201),
    )
    path = prefix + f"/attempts/{expired['id']}"
    saved = request(
        path + "/draft",
        student,
        "PUT",
        {
            "answers": {"typedText": expired["exercise"]["promptText"][:35], "elapsedSeconds": 8},
            "revision": expired["revision"],
        },
    )
    assert saved["saved"]
    deadline = time.monotonic() + 14
    while True:
        final = request(path, student)
        if final["state"] == "EXPIRED":
            break
        assert time.monotonic() < deadline, "The timed typing run did not expire."
        time.sleep(1)
    assert final["evaluation"]["metrics"]["correctChars"] == 35
    ids.append(expired["id"])

    history = request(analytics, student)
    rows = history["recentAttempts"][:3]
    assert [row["id"] for row in rows] == ids[::-1]
    assert [row["currencyTotal"] for row in rows] == [baseline + 3, baseline + 2, baseline + 1]
    assert all(row["completedAt"] for row in rows)
    assert history["summary"]["currencyBalance"] == baseline + 3
    assert not set(ids).intersection(
        row["id"] for row in request(analytics, peer)["recentAttempts"]
    )


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--runtime", type=Path, default=DEFAULT_RUNTIME)
    parser.add_argument("--base", help="Optional Vite loopback origin serving this fixture")
    parser.add_argument("--data-dir", type=Path)
    parser.add_argument("--evidence", type=Path)
    args = parser.parse_args()
    runtime = verify_fixture(args.runtime)
    origin = runtime.api_origin
    if args.base is not None:
        parsed = loopback(args.base, origin_only=True)
        origin = f"{parsed.scheme}://{parsed.netloc}"
        verify_http_origin(origin, read_proof(args.runtime))
    data = args.data_dir or args.runtime / "data"
    args.evidence = args.evidence or args.runtime / "smoke/activity-api-evidence.json"
    helper = load_homework_client()
    fixture = helper.decode_object((data / "access.json").read_text(encoding="utf-8"), "fixture")
    demo = helper.decode_object(
        (data / "education04-demo.json").read_text(encoding="utf-8"), "demo"
    )
    client = helper.ApiClient(origin, helper.string_field(fixture, "organizationId"))
    student = client.login(demo["studentAccounts"][0])
    peer = client.login(demo["studentAccounts"][1])
    verify_typing_arena(client, student, peer, fixture["otherOrganizationId"])
    request = client.request
    prefix = "/api/education/student"
    catalog = request(prefix + "/activities", student)
    assert {"platform-typing", "platform-logic"}.issubset(
        {item["code"] for item in catalog["items"]}
    )

    typing = request(
        prefix + "/activities/platform-typing/attempts",
        student,
        "POST",
        {"timeLimitSeconds": 15, "language": "ru"},
        expected=(200, 201),
    )
    attempt = typing["attempt"]["id"]
    typed = typing["exercise"]["text"][:25]
    finish_path = prefix + f"/attempts/{attempt}/finish"
    finish = {"typed": typed, "elapsedSeconds": 15}
    request(finish_path, peer, "PUT", finish, expected=(403, 404))
    request(
        finish_path, student, "PUT", finish, expected=(403, 404), org=fixture["otherOrganizationId"]
    )
    request(finish_path, student, "PUT", {**finish, "score": 100000}, expected=422)
    with ThreadPoolExecutor(max_workers=2) as pool:
        futures = [pool.submit(request, finish_path, student, "PUT", finish) for _ in range(2)]
        results = [future.result() for future in futures]
    assert results[0] == results[1], (
        "Concurrent identical finishes must return one immutable result."
    )
    assert results[0]["correctChars"] == 25 and results[0]["accuracy"] == 100
    request(finish_path, student, "PUT", {**finish, "typed": typed + "changed"}, expected=409)
    achievements_before = request(prefix + "/achievements", student)
    request(finish_path, student, "PUT", finish)
    assert request(prefix + "/achievements", student) == achievements_before

    logic = request(
        prefix + "/activities/platform-logic/attempts",
        student,
        "POST",
        {"language": "en", "difficulty": 1, "rounds": 5},
        expected=(200, 201),
    )
    no_solutions(logic)
    logic_id = logic["attempt"]["id"]
    rounds = logic["exercise"]["rounds"]
    assert len(rounds) == 5
    assert all(
        len(item["options"]) >= 2 and all(isinstance(option, str) for option in item["options"])
        for item in rounds
    )
    answers = [{"roundId": item["id"], "optionId": item["options"][0]} for item in rounds]
    state_path = prefix + f"/attempts/{logic_id}/state"
    request(
        state_path,
        student,
        "PUT",
        {"version": 0, "state": {"answers": answers[:1], "currentRound": 1}},
    )
    loaded = request(prefix + f"/attempts/{logic_id}", student)
    no_solutions(loaded)
    assert loaded["attempt"]["state"]["answers"] == answers[:1]
    assert loaded["exercise"] == logic["exercise"]
    request(state_path, student, "PUT", {"version": 0, "state": {"answers": []}}, expected=409)
    request(
        prefix + f"/attempts/{logic_id}/finish",
        student,
        "PUT",
        {"answers": answers, "score": 999},
        expected=422,
    )
    logic_finish = prefix + f"/attempts/{logic_id}/finish"
    with ThreadPoolExecutor(max_workers=2) as pool:
        futures = [
            pool.submit(request, logic_finish, student, "PUT", {"answers": answers})
            for _ in range(2)
        ]
        logic_results = [future.result() for future in futures]
    assert logic_results[0] == logic_results[1]
    result = logic_results[0]
    assert result["correctAnswers"] + result["errors"] == 5
    assert result["accuracy"] == result["correctAnswers"] / 5 * 100
    options = {item["id"]: item["options"] for item in rounds}
    assert len(result["rounds"]) == len(rounds)
    assert all(
        item["explanation"] and item["expected"] in options[item["itemId"]]
        for item in result["rounds"]
    )
    history = request(prefix + "/attempts", student)
    ids = [item["id"] for item in history["items"]]
    assert ids.count(attempt) == 1 and ids.count(logic_id) == 1
    awards = request(prefix + "/achievements", student)
    unlocks = awards.get("items", awards.get("unlocks", []))
    active = [item for item in unlocks if item.get("unlockedAt") and not item.get("revokedAt")]
    keys = [(item.get("code"), item.get("ruleVersion")) for item in active]
    assert len(keys) == len(set(keys)), (
        "Concurrent completion must not duplicate achievement unlocks."
    )
    request(prefix + "/activity-progress", student)
    # Keep identity, tokens, answer text, private snapshots and raw DTOs out of evidence.
    evidence = {
        "contract": "EDUCATION_06",
        "checks": {
            "typing_arena_modes_expired_draft_and_currency_history": True,
            "catalog_two_games": True,
            "typing_unicode_legacy": True,
            "strict_server_metrics": True,
            "peer_and_organization_isolation": True,
            "typing_concurrent_same_payload": True,
            "changed_payload_conflict": True,
            "logic_no_solution_leak": True,
            "logic_state_resume_and_conflict": True,
            "logic_concurrent_same_payload": True,
            "server_solution_explanations": True,
            "history_single_result": True,
            "achievement_replay_and_unique": True,
            "activity_progress": True,
        },
        "typing": {"characters": 25, "wpm": results[0]["wpm"]},
        "logic": {"rounds": 5, "correct": result["correctAnswers"]},
        "activeUnlockCount": len(active),
    }
    args.evidence.parent.mkdir(parents=True, exist_ok=True)
    args.evidence.write_text(json.dumps(evidence, indent=2) + "\n", encoding="utf-8")
    print(
        "API PASS: Typing Arena history/currency, legacy Typing, Logic resume/server verification, tenant/peer isolation, concurrent finish and achievement replay; redacted evidence saved."
    )


if __name__ == "__main__":
    main()
