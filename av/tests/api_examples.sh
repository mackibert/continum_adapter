#!/usr/bin/env bash
#
# Drei Beispielaufrufe der Adressvalidierungs-API.
#
# Nutzung:
#   ./tests/api_examples.sh                       # gegen http://localhost:8080
#   HOST=https://deine-domain.de/av ./tests/api_examples.sh   # gegen deinen Server
#
set -euo pipefail
HOST="${HOST:-http://localhost:8080}"
URL="${HOST%/}/api.php"

echo "== Endpoint: $URL =="

echo
echo "===== Testfall 1: ein einzelner Datensatz (Objekt) ====="
echo "Erwartung: Straße wird in amtliche Schreibweise übernommen (Ackerstrasse -> Ackerstr.)"
curl -s -X POST "$URL" \
  -H 'Content-Type: application/json' \
  -d '{"name":"Max Mustermann","strasse":"Ackerstrasse","hausnummer":"12","plz":"10115","ort":"Berlin"}'

echo
echo "===== Testfall 2: mehrere Datensätze (Array: Objekt + Freitext-String) ====="
echo "Erwartung: 1) Straße kanonisiert; 2) Fehler – PLZ 99999 existiert nicht"
curl -s -X POST "$URL" \
  -H 'Content-Type: application/json' \
  -d '[
        {"name":"Anna Schmidt","strasse":"Georg-Glock-Straße","hausnummer":"3","plz":"40474","ort":"Duesseldorf"},
        "Peter Klein\nBahnhofstraße\n99999 Irgendwo"
      ]'

echo
echo "===== Testfall 3: Freitext mit mehreren Korrekturen ====="
echo "Erwartung: D-Präfix entfernt, Ort Hamburg -> Berlin korrigiert, Torstraße -> Torstr."
curl -s -X POST "$URL" \
  -H 'Content-Type: application/json' \
  -d '{"address":"Klaus Berger\nTorstraße 8\nD-10115 Hamburg"}'

echo
