#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
FAIL=0

echo "Running ManasFresh static security scan..."

# 1. Disallow eval()
if grep -rnE '\beval\s*\(' "$ROOT" --include='*.php' --exclude-dir=vendor --exclude-dir=tests; then
    echo "FAIL: eval() detected!"
    FAIL=1
fi

# 2. Disallow md5() for password hashing or weak crypto
if grep -rnE 'md5\s*\(\s*\$.*pass' "$ROOT" --include='*.php' --exclude-dir=vendor --exclude-dir=tests; then
    echo "FAIL: md5() used on password!"
    FAIL=1
fi

# 3. Disallow direct superglobals interpolated into SQL strings
if grep -rnE '(SELECT|INSERT|UPDATE|DELETE).*\$_(GET|POST|REQUEST|COOKIE)' "$ROOT" --include='*.php' --exclude-dir=vendor --exclude-dir=tests; then
    echo "FAIL: Direct superglobal inside SQL statement!"
    FAIL=1
fi

# 4. Disallow shell_exec/system/passthru/proc_open/exec in app code (excluding PDO->exec)
if grep -rnE '(^|[^a-zA-Z0-9_>-])(shell_exec|passthru|system|proc_open|exec)\s*\(' "$ROOT/includes" "$ROOT/api" "$ROOT/admin" "$ROOT/user" --include='*.php' | grep -v -- '->exec('; then
    echo "FAIL: Dangerous command execution function found!"
    FAIL=1
fi

# 5. Disallow unescaped CDN links in frontend assets/views
if grep -rnE 'https?://(cdn\.|unpkg\.com|fonts\.googleapis\.com)' "$ROOT/includes/views" "$ROOT/assets" --include='*.php' --include='*.css' --include='*.js'; then
    echo "FAIL: External CDN reference detected (must be vendored)!"
    FAIL=1
fi

if [ "$FAIL" -ne 0 ]; then
    exit 1
fi

echo "PASS: Security scan clean."
