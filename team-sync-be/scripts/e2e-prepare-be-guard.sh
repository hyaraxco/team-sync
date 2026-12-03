#!/usr/bin/env bash
set -euo pipefail

compose_file="${1:-}"
script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
expected="${script_dir}/e2e/docker-compose.e2e.yml"

if [[ "${compose_file}" != "${expected}" || ! -f "${compose_file}" ]]; then
  echo "Refusing E2E reset: only the approved isolated Compose target is allowed." >&2
  exit 1
fi

actual_hash="$(shasum -a 256 "${compose_file}" | awk '{print $1}')"
expected_hash="49e0e4d5961eed872bb1f7dce90767132104831c4a869b3ab9bf98d65159be7b"
expected_hash="9362dd6b10c9dda7cfaad3f2e43322fe169658715fa0456ee0f2b2dddacdd3ff"
if [[ "${actual_hash}" != "${expected_hash}" ]]; then
  echo "Refusing E2E reset: isolated Compose target does not match the approved definition." >&2
  exit 1
fi
