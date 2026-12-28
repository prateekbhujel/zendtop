#!/bin/sh
set -eu

REPO="prateekbhujel/zendtop"
VERSION="${ZENDTOP_VERSION:-v0.4.2}"
INSTALL_DIR="${ZENDTOP_INSTALL_DIR:-${HOME}/.zendtop}"

if ! command -v php >/dev/null 2>&1; then
  echo "Error: php (>= 8.2) is required on PATH." >&2
  exit 1
fi

PHP_OK="$(php -r 'echo version_compare(PHP_VERSION, "8.2.0", ">=") ? "1" : "0";')"
if [ "${PHP_OK}" != "1" ]; then
  echo "Error: zendtop requires PHP 8.2 or higher (found $(php -r 'echo PHP_VERSION;'))." >&2
  exit 1
fi

if [ -n "${ZENDTOP_BIN_DIR:-}" ]; then
  BIN_DIR="${ZENDTOP_BIN_DIR}"
elif [ -d /usr/local/bin ] && [ -w /usr/local/bin ]; then
  BIN_DIR="/usr/local/bin"
else
  BIN_DIR="${HOME}/.local/bin"
fi

mkdir -p "${INSTALL_DIR}" "${BIN_DIR}"

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/zendtop-install.XXXXXX")"
trap 'rm -rf "${TMP_DIR}"' EXIT

TAR_URL="https://github.com/${REPO}/archive/refs/tags/${VERSION}.tar.gz"
echo "Installing zendtop ${VERSION} into ${INSTALL_DIR}..."

if command -v curl >/dev/null 2>&1; then
  curl -fsSL "${TAR_URL}" -o "${TMP_DIR}/zendtop.tar.gz"
elif command -v wget >/dev/null 2>&1; then
  wget -qO "${TMP_DIR}/zendtop.tar.gz" "${TAR_URL}"
else
  echo "Error: curl or wget is required to download zendtop." >&2
  exit 1
fi

tar -xzf "${TMP_DIR}/zendtop.tar.gz" -C "${TMP_DIR}"
SRC_DIR="$(find "${TMP_DIR}" -mindepth 1 -maxdepth 1 -type d | head -n 1)"

INSTALL_AGENT_FILES="0"
case "${ZENDTOP_AGENT_FILES:-}" in
  1|y|Y|yes|YES|true|TRUE)
    INSTALL_AGENT_FILES="1"
    ;;
  0|n|N|no|NO|false|FALSE)
    INSTALL_AGENT_FILES="0"
    ;;
  *)
    if [ -t 1 ] && [ -r /dev/tty ] && [ -z "${CI:-}" ]; then
      printf "Install AI agent files (llms.txt and skills/zendtop/SKILL.md)? [y/N] " >/dev/tty
      IFS= read -r AGENT_REPLY </dev/tty || AGENT_REPLY=""
      case "${AGENT_REPLY}" in
        y|Y|yes|YES) INSTALL_AGENT_FILES="1" ;;
      esac
    fi
    ;;
esac

rm -rf "${INSTALL_DIR}/bin" "${INSTALL_DIR}/src" "${INSTALL_DIR}/ext" "${INSTALL_DIR}/scripts" "${INSTALL_DIR}/examples" "${INSTALL_DIR}/skills" "${INSTALL_DIR}/llms.txt"
mkdir -p "${INSTALL_DIR}/scripts"
cp -R "${SRC_DIR}/bin" "${SRC_DIR}/src" "${SRC_DIR}/ext" "${INSTALL_DIR}/"
cp "${SRC_DIR}/scripts/build-ext.sh" "${INSTALL_DIR}/scripts/build-ext.sh"
if [ "${INSTALL_AGENT_FILES}" = "1" ]; then
  [ -d "${SRC_DIR}/skills" ] && cp -R "${SRC_DIR}/skills" "${INSTALL_DIR}/"
  [ -f "${SRC_DIR}/llms.txt" ] && cp "${SRC_DIR}/llms.txt" "${INSTALL_DIR}/llms.txt"
fi
chmod +x "${INSTALL_DIR}/bin/zendtop" "${INSTALL_DIR}/scripts/build-ext.sh"

ln -sf "${INSTALL_DIR}/bin/zendtop" "${BIN_DIR}/zendtop"

echo ""
echo "Installed zendtop to ${BIN_DIR}/zendtop"
if [ "${INSTALL_AGENT_FILES}" = "1" ]; then
  echo "Installed AI agent files to ${INSTALL_DIR}/llms.txt and ${INSTALL_DIR}/skills/zendtop/SKILL.md"
fi
case ":${PATH}:" in
  *":${BIN_DIR}:"*)
    echo "Ready! Run from any PHP / Laravel / Symfony project folder:"
    echo "  zendtop run -- php your-script.php"
    ;;
  *)
    echo "Add ${BIN_DIR} to your PATH to run \`zendtop\` directly:"
    echo "  export PATH=\"${BIN_DIR}:\$PATH\""
    echo ""
    echo "Or run right now with:"
    echo "  ${BIN_DIR}/zendtop run -- php your-script.php"
    ;;
esac
