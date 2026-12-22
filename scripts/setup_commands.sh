#!/usr/bin/env bash
# Pick the php and composer commands for this environment.
# Locally the ones on PATH are right. On cPanel `php` is often the wrong version,
# so use the ea-phpXX binary that matches the requirement in composer.json.

PHP_CMD="php"
COMPOSER_CMD="composer"

if $IS_LOCAL; then
    echo "✅ Using php and composer from PATH"
elif [ -d "/usr/local/cpanel" ] || [ -f "/etc/cpanel-release" ]; then
    echo "🖥️  Detected cPanel environment"

    # "php": "^8.3" -> ea-php83
    PHP_VERSION=$(grep -o '"php":[[:space:]]*"[^"]*"' composer.json 2>/dev/null | grep -o '[0-9]\+\.[0-9]\+' | head -1)
    EA_PHP="ea-php$(echo "${PHP_VERSION:-8.3}" | tr -d '.')"

    if command -v "$EA_PHP" >/dev/null 2>&1; then
        PHP_CMD="$EA_PHP"

        # Composer is a phar, so run it through the same php binary.
        for path in "$(command -v composer)" /opt/cpanel/composer/bin/composer /usr/local/bin/composer /usr/bin/composer; do
            if [ -x "$path" ]; then
                COMPOSER_CMD="$EA_PHP $path"
                break
            fi
        done

        echo "✅ Using $PHP_CMD and $COMPOSER_CMD"
    else
        echo "⚠️  $EA_PHP not found, falling back to php and composer from PATH"
    fi
fi

run_php() { $PHP_CMD "$@"; }
run_composer() { $COMPOSER_CMD "$@"; }

export PHP_CMD COMPOSER_CMD
