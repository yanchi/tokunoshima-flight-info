#!/usr/bin/env bash
#
# Runs PHPUnit with the PHP of the production image, for a machine whose own PHP
# differs. PHP 8.4.3's HTML parser corrupts a multibyte character that crosses a
# 4096-byte boundary, which fails page tests that pass on newer 8.4.
#
#   scripts/test.sh                        # all tests
#   scripts/test.sh --filter FlightsPage   # arguments go to PHPUnit
#
# The tree is mounted read-only and copied inside the container, so var/ and the
# generated config/reference.php of the host stay untouched. No network.
# vendor/ is the host's: run `composer install` first.
#
set -euo pipefail

cd "$(dirname "$0")/.."

# The version pinned in the production Dockerfile, so the two cannot drift.
version="$(sed -n 's/^FROM php:\([0-9.]*\)-fpm.*/\1/p' docker/production/Dockerfile)"
if [[ -z "$version" ]]; then
    echo 'PHP version not found in docker/production/Dockerfile' >&2
    exit 1
fi

# Local settings and ODPT responses are never copied.
exec docker run --rm --network none -v "$PWD:/src:ro" "php:${version}-cli" sh -c '
    mkdir /tmp/app
    tar -C /src --exclude=./var --exclude=./.git --exclude=./docs/evidence \
        --exclude="./.env*.local" --exclude=./.env.local.php --exclude=./.env.production \
        --exclude=./access-token.txt -cf - . | tar -C /tmp/app -xf -
    cd /tmp/app && exec php bin/phpunit "$@"
' sh "$@"
