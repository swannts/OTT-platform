"""Compare the Laravel route inventory with native Axum route registrations."""

import argparse
import json
from pathlib import Path
import re


def path_shape(path):
    return re.sub(r"\{[^}]+\}", "{}", path.strip("/"))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("inventory", type=Path, help="JSON from Laravel artisan route:list")
    args = parser.parse_args()
    routes = json.loads(args.inventory.read_text())
    laravel = {
        (method, path_shape(route["uri"]))
        for route in routes
        if route["uri"] == "api" or route["uri"].startswith("api/")
        for method in route["method"].split("|")
        if method != "HEAD" or "GET" not in route["method"].split("|")
    }
    source = Path(__file__).resolve().parents[1] / "src" / "routes.rs"
    rust = {
        (method.upper(), path_shape(path))
        for path, method in re.findall(
            r'\.route\(\s*"([^"]+)"\s*,\s*(get|post|put|patch|delete)\(', source.read_text()
        )
    }

    for method, path in sorted(laravel - rust):
        print(f"{method:7} /{path}")
    print(f"Laravel methods and paths: {len(laravel)}")
    print(f"Matching Rust registrations: {len(laravel & rust)}")
    print(f"Missing Rust registrations: {len(laravel - rust)}")
    print("Registration coverage only. HTTP behavior and side effects require separate tests.")


if __name__ == "__main__":
    main()
