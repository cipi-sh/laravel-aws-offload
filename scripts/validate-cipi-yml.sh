#!/usr/bin/env bash
#
# validate-cipi-yml.sh — check cipi.yml with the parser Cipi itself runs on
# the server (the validator inside lib/yml.sh of cipi-sh/cipi), from your
# laptop or CI. Needs curl and python3.
#
#   ./scripts/validate-cipi-yml.sh                 # app "billing", ./cipi.yml
#   ./scripts/validate-cipi-yml.sh myapp cipi.yml
#   CIPI_REF=master ./scripts/validate-cipi-yml.sh # another branch of cipi-sh/cipi
#
# It checks the file (keys, values, namespaces), like `sudo cipi yml validate`.
# What only the server knows — AWS set up, the app's domains, a cut-over
# app — is checked by `sudo cipi yml plan <app>` on the server.

set -euo pipefail

APP="${1:-billing}"
FILE="${2:-cipi.yml}"
REF="${CIPI_REF:-latest}"

[[ -f "$FILE" ]] || { echo "$0: no $FILE here" >&2; exit 2; }
command -v python3 >/dev/null 2>&1 || { echo "$0: python3 is required" >&2; exit 2; }

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

curl -fsSL "https://raw.githubusercontent.com/cipi-sh/cipi/${REF}/lib/yml.sh" -o "$tmp/yml.sh"

# The validator is the Python program between <<'CIPIYAMLPY' and CIPIYAMLPY.
awk 'f && /^CIPIYAMLPY$/ { exit } f { print } /<<.CIPIYAMLPY.$/ { f = 1 }' "$tmp/yml.sh" > "$tmp/validator.py"
[[ -s "$tmp/validator.py" ]] || { echo "$0: no validator found in lib/yml.sh@${REF}" >&2; exit 2; }

set +e
python3 -I "$tmp/validator.py" "$FILE" "$APP" > "$tmp/result.json"
set -e

python3 -I - "$tmp/result.json" "$FILE" "$REF" <<'PY'
import json, sys
path, file, ref = sys.argv[1], sys.argv[2], sys.argv[3]
try:
    result = json.load(open(path))
except ValueError:
    print("%s: the validator gave no answer" % file)
    sys.exit(2)
for w in result.get("warnings", []):
    print("warning: %s" % w)
if result.get("ok"):
    data = result.get("data", {})
    print("✓ %s is valid for Cipi (cipi-sh/cipi@%s): %s" % (file, ref, ", ".join(sorted(data)) or "empty"))
    sys.exit(0)
for e in result.get("errors", []):
    print("✗ %s" % e)
sys.exit(1)
PY
