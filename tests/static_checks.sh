#!/bin/bash

echo "Running Static Analysis Checks..."
FAIL=0

# 1. Verify 1MB limit in image-compress.js
# Searching for 1024 * 1024
if grep -q "1024 \* 1024" grace_addon/files/general/www/public/js/image-compress.js; then
    echo "[PASS] Verified 1MB limit in image-compress.js"
else
    echo "[FAIL] Could not find '1024 * 1024' (1MB limit) in image-compress.js"
    FAIL=1
fi

# 2. Verify /data/grace.db path in init_db.php
if grep -q "/data/grace.db" grace_addon/files/general/www/public/init_db.php; then
    echo "[PASS] Verified /data/grace.db path in init_db.php"
else
    echo "[FAIL] Could not find '/data/grace.db' in init_db.php"
    FAIL=1
fi

# 3. Verify /data/uploads/ path in upload.php
if grep -q "/data/uploads/" grace_addon/files/general/www/public/upload.php; then
    echo "[PASS] Verified /data/uploads/ in upload.php"
else
    echo "[FAIL] Could not find '/data/uploads/' in upload.php"
    FAIL=1
fi

# 4. Verify Timezone in init_db.php
if grep -q "Pacific/Auckland" grace_addon/files/general/www/public/init_db.php; then
    echo "[PASS] Verified Pacific/Auckland timezone in init_db.php"
else
    echo "[FAIL] Could not find 'Pacific/Auckland' timezone in init_db.php"
    FAIL=1
fi

# 5. Check for dangerous relative paths
if grep -r "__DIR__ \. '/uploads/'" grace_addon/files/general/www/public/*.php; then
    echo "[FAIL] Found dangerous relative path usage!"
    FAIL=1
else
    echo "[PASS] No dangerous relative upload paths found"
fi

# 6. Check for duplicate script inclusions (catch Copy/Paste errors). The loop
#    reads find's output with process substitution, not a pipe: a piped loop
#    runs in a subshell, so FAIL=1 was lost and duplicates still "passed".
echo "Checking for duplicate script inclusions..."
while IFS= read -r -d '' file; do
    DUPLICATES=$(grep -o 'src="[^"]*"' "$file" | sort | uniq -d)
    if [ ! -z "$DUPLICATES" ]; then
        echo "[FAIL] Duplicate script(s) found in $file:"
        echo "$DUPLICATES"
        FAIL=1
    fi
done < <(find grace_addon/files/general/www/public/ -name "*.php" -print0)

# 7. Only use PHP functions the add-on image has. Its Dockerfile loads just
#    pdo, pdo_sqlite and session on top of PHP's core, so the ctype and
#    mbstring functions (present on most dev PCs) crash in production.
if grep -nE "\b(ctype|mb)_[a-z_]+\s*\(" grace_addon/files/general/www/public/*.php; then
    echo "[FAIL] Found ctype_/mb_ functions above, which the add-on image doesn't have"
    FAIL=1
else
    echo "[PASS] Only PHP functions the add-on image provides"
fi

# 8. Tests never touch the real /data. init_db.php opens /data/grace.db and
#    runs its migrations as soon as it's loaded, unless GRACE_TEST_MODE is
#    defined first. Four tests used to leave it out, so every CI run
#    opened the developer's own /data/grace.db.
TEST_MODE_FAIL=0
for file in tests/test_*.php; do
    first_load=$(grep -n -m1 -E "^\s*(require|include)(_once)?\b.*(publicDir|grace_addon/files/general/www/public)" "$file" | cut -d: -f1)
    if [ -z "$first_load" ]; then
        continue
    fi
    test_mode=$(grep -n -m1 "define('GRACE_TEST_MODE'" "$file" | cut -d: -f1)
    if [ -z "$test_mode" ] || [ "$test_mode" -gt "$first_load" ]; then
        echo "[FAIL] $file loads GRACe's PHP without defining GRACE_TEST_MODE first, so it opens /data/grace.db"
        TEST_MODE_FAIL=1
        FAIL=1
    fi
done
if [ $TEST_MODE_FAIL -eq 0 ]; then
    echo "[PASS] Every test defines GRACE_TEST_MODE before loading GRACe's PHP"
fi

echo "Static Analysis Complete"
if [ $FAIL -eq 1 ]; then
    exit 1
else
    exit 0
fi
