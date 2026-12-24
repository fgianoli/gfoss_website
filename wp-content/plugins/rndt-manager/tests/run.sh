#!/bin/sh
# Test del plugin RNDT Manager.
#
# Gira dentro il container php:8.3-cli (non serve PHP sulla macchina):
#   1. php -l su tutti i file PHP del plugin;
#   2. ogni tests/*.test.php.
#
# Uso, dalla radice del plugin (Git Bash su Windows o shell Linux):
#   sh tests/run.sh
set -e

cd "$(dirname "$0")/.."

# Su Git Bash serve il percorso Windows e niente conversione dei path.
if command -v cygpath >/dev/null 2>&1; then
    ROOT="$(pwd -W)"
    export MSYS_NO_PATHCONV=1
else
    ROOT="$(pwd)"
fi

docker run --rm -v "$ROOT:/p:ro" -w /p php:8.3-cli sh -c '
    set -e
    echo "== Sintassi PHP"
    errors=0
    for f in $(find . -name "*.php" -not -path "./node_modules/*" -not -path "./vendor/*"); do
        php -l "$f" >/dev/null || errors=1
    done
    [ "$errors" = 0 ] && echo "  ok"
    status=$errors
    for t in tests/*.test.php; do
        echo
        echo "== $t"
        php -d display_errors=1 -d error_reporting=E_ALL "$t" || status=1
    done
    exit $status
'
