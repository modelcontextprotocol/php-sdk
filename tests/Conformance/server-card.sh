#!/usr/bin/env bash
set -euo pipefail

work_dir=$(mktemp -d "${1:?Pass a directory for the runner and results}/server-card.XXXXXX")
url="${2:-http://localhost:8000/server-card-conformance}"
revision=057e2a560ca3a0086e458983bef9be5f013a3d04

mkdir "$work_dir/runner"
curl --fail --silent --show-error --location --max-time 60 \
    "https://codeload.github.com/modelcontextprotocol/conformance/tar.gz/$revision" \
    --output "$work_dir/conformance.tar.gz"
tar -xzf "$work_dir/conformance.tar.gz" -C "$work_dir/runner" --strip-components=1
npm ci --prefix "$work_dir/runner" --no-audit --no-fund

node "$work_dir/runner/dist/index.js" server --url "$url" \
    --spec-version 2026-07-28 --scenario sep-2127-server-card --force --output-dir "$work_dir/results"

set -- "$work_dir"/results/server-sep-2127-server-card-*/checks.json
if [[ $# != 1 || ! -f "$1" ]]; then
    echo "Expected exactly one Server Card check report in $work_dir/results" >&2
    exit 1
fi

node - "$1" <<'JS'
const checks = require(process.argv[2]);
const passed = checks.filter(check => check.status === 'SUCCESS').length;
console.log(`Server Card checks passed: ${passed}/${checks.length}`);
process.exitCode = checks.length > 0 && passed === checks.length ? 0 : 1;
JS
