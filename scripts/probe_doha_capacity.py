"""Measure a fixed, synthetic Aqar Yemen workload in isolated environments."""
import argparse
import concurrent.futures
import json
import math
import os
import re
from pathlib import Path
import statistics
import threading
import time
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import build_opener, HTTPRedirectHandler, ProxyHandler, Request

ORIGIN = "http://127.0.0.1:8098"
MAX_BODY = 2 * 1024 * 1024
STAGE_SECONDS = 28
LATENCY_LIMIT_MS = 2000

PATHS = {
    "home": "/api/marketplace?" + urlencode({"governorate": "إب"}),
    "search": "/api/properties?" + urlencode({"per_page": 20, "search": "مكتب"}),
    "nearby": "/api/properties/nearby?latitude=15.123456&longitude=44.654321&radius_km=5",
}
JOURNEY = ("home", "search", "nearby", "thumbnail", "home")


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def read(path, image=False):
    opener = build_opener(ProxyHandler({}), NoRedirect())
    request = Request(ORIGIN + path, headers={"Accept": "image/jpeg" if image else "application/json"})
    start = time.monotonic()
    try:
        with opener.open(request, timeout=6) as response:
            body = response.read(MAX_BODY + 1)
            if response.status != 200 or len(body) > MAX_BODY:
                raise ValueError("Unexpected response status or size")
            if image:
                if response.headers.get_content_type() != "image/jpeg" or not body.startswith(b"\xff\xd8") or b"Exif\x00\x00" in body:
                    raise ValueError("Invalid synthetic listing thumbnail")
                return (time.monotonic() - start) * 1000, None
            payload = json.loads(body)
            if not isinstance(payload, dict):
                raise ValueError("Unexpected payload")
    except HTTPError as error:
        error.close()
        raise ValueError(f"HTTP {error.code}") from None
    return (time.monotonic() - start) * 1000, payload


def request_endpoint(name):
    elapsed, payload = read(PATHS[name], image=name == "thumbnail")
    if name == "thumbnail":
        return elapsed
    data = payload.get("data")
    if name == "home":
        if not isinstance(data, dict) or not data.get("sections", {}).get("latest"):
            raise ValueError("Home fixtures missing")
    elif not isinstance(data, list) or not data:
        raise ValueError("Search fixtures missing")
    return elapsed


def worker(worker_id, user_count, start, deadline, stopped):
    samples = []
    errors = []
    # Stagger users and leave time between taps in each place in the journey.
    if stopped.wait(max(0, start + 5 * worker_id / user_count - time.monotonic())):
        return samples, errors
    turn = worker_id
    while time.monotonic() < deadline and not stopped.is_set():
        name = JOURNEY[turn % len(JOURNEY)]
        clicked = time.monotonic()
        try:
            samples.append((name, request_endpoint(name)))
        except (OSError, ValueError) as error:
            errors.append({"journey": name, "reason": type(error).__name__, "status": str(error) if str(error).startswith("HTTP ") else None})
            stopped.set()
            break
        spacing = 3.5 + 0.25 * ((worker_id + turn) % 7)
        stopped.wait(max(0, min(clicked + spacing, deadline) - time.monotonic()))
        turn += 1
    return samples, errors


def summary(samples):
    ordered = sorted(samples)
    if not ordered:
        return {"requests": 0}
    return {
        "requests": len(ordered),
        "p50_ms": round(statistics.median(ordered), 1),
        "p95_ms": round(ordered[math.ceil(0.95 * len(ordered)) - 1], 1),
        "max_ms": round(ordered[-1], 1),
    }


def run_stage(user_count):
    stopped = threading.Event()
    start = time.monotonic()
    deadline = start + STAGE_SECONDS
    with concurrent.futures.ThreadPoolExecutor(max_workers=user_count) as pool:
        futures = [
            pool.submit(worker, index, user_count, start, deadline, stopped)
            for index in range(user_count)
        ]
        samples, errors = [], []
        for future in futures:
            worker_samples, worker_errors = future.result()
            samples.extend(worker_samples)
            errors.extend(worker_errors)

    results = summary([elapsed for _, elapsed in samples])
    return {
        "users": user_count,
        "rps": round(len(samples) / (time.monotonic() - start), 2),
        **results,
        "errors": errors,
        "endpoints": {
            label: summary([elapsed for name, elapsed in samples if name == label])
            for label in PATHS
        },
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()
    _, health = read("/api/health")
    if health.get("database") is not True or health.get("postgis") is not True:
        raise SystemExit("PostgreSQL/PostGIS preflight failed.")

    _, search = read(PATHS["search"])
    if search.get("meta", {}).get("total") != 10000:
        raise SystemExit("Expected the isolated 10,000-listing synthetic fixture.")
    _, fixture = read("/api/properties/1")
    photo = urlsplit(fixture["data"]["images"][0]["url"])
    if not re.fullmatch(r"/api/property-media/[0-9]+", photo.path):
        raise SystemExit("Expected a local API route for the synthetic listing thumbnail.")
    PATHS["thumbnail"] = photo.path + "?variant=thumb"

    for name in PATHS:
        request_endpoint(name)

    report = {
        "source_sha": os.getenv("GITHUB_SHA"),
        "scope": "Isolated 10,000-listing synthetic workload with loopback origin.",
        "seconds_per_stage": STAGE_SECONDS,
        "p95_target_ms": LATENCY_LIMIT_MS,
        "stages": [],
        "passed": False,
    }
    try:
        for user_count in (10, 30, 50):
            result = run_stage(user_count)
            report["stages"].append(result)
            print(json.dumps(result), flush=True)
            if result["errors"] or result.get("p95_ms", math.inf) > LATENCY_LIMIT_MS:
                raise SystemExit(f"Stopped at {user_count} virtual users.")
        report["passed"] = True
    finally:
        args.output.write_text(json.dumps(report, indent=2) + "\n")


if __name__ == "__main__":
    main()
