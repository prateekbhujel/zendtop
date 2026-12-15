#!/bin/sh
set -eu

SCRIPT_DIR="$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)"
ROOT_DIR="$(CDPATH= cd -- "${SCRIPT_DIR}/.." && pwd)"
EXT_SRC="${ROOT_DIR}/ext"
OUT_DIR="${EXT_SRC}/modules"
mkdir -p "${OUT_DIR}"

# phpize rejects paths containing whitespace; stage into a clean temp dir when needed.
BUILD_DIR="$(mktemp -d "${TMPDIR:-/tmp}/zendtop-build.XXXXXX")"
trap 'rm -rf "${BUILD_DIR}"' EXIT

cp "${EXT_SRC}/config.m4" "${EXT_SRC}/php_zendtop.h" "${EXT_SRC}/zendtop.c" "${BUILD_DIR}/"

JOBS="$(sysctl -n hw.ncpu 2>/dev/null || nproc 2>/dev/null || echo 2)"

(
  cd "${BUILD_DIR}"
  phpize --clean >/dev/null 2>&1 || true
  phpize
  ./configure --enable-zendtop
  make -j"${JOBS}" CFLAGS="-O2 -Wall -Wextra"
)

cp "${BUILD_DIR}/modules/zendtop.so" "${OUT_DIR}/zendtop.so"
echo "Built ${OUT_DIR}/zendtop.so"
ls -lh "${OUT_DIR}/zendtop.so"
