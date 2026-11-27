#!/bin/bash
# Ionic bauen und www/ im Projektroot bereitstellen
set -e

cd "$(dirname "$0")/app"

echo "→ Ionic App bauen..."
ionic build

echo "→ www/ in Projektroot synchronisieren..."
rsync -a --delete www/ ../www/

echo "✓ Fertig. Starten mit:"
echo "  php -S localhost:8080 router.php"
