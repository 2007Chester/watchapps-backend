#!/usr/bin/env bash
# Устанавливает Russian Trusted Root CA (Минцифры) в системное хранилище.
# Нужен для HTTPS к securepay.tinkoff.ru / T‑Bank eacq (сертификат *.tinkoff.ru
# выпущен Russian Trusted Sub CA, которого нет в стандартном Mozilla CA bundle).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
SRC="${ROOT}/certs/russian_trusted_root_ca.crt"
DEST="/usr/local/share/ca-certificates/russian_trusted_root_ca.crt"

if [[ ! -f "$SRC" ]]; then
  echo "Не найден сертификат: $SRC" >&2
  exit 1
fi

if [[ "$(id -u)" -ne 0 ]]; then
  echo "Запустите от root: sudo $0" >&2
  exit 1
fi

install -m 0644 "$SRC" "$DEST"
update-ca-certificates

echo "OK: Russian Trusted Root CA установлен."
echo "Проверка: curl -fsI https://securepay.tinkoff.ru/ >/dev/null && echo SSL OK"
