#!/usr/bin/env bash
# Synthetic configuration/parser checks only; no remote connection.
set -euo pipefail
export APP_KEY="base64:$(php -r 'echo base64_encode(str_repeat("x", 32));')"
fixture_user="postgres.${AQER_IOS_UAT_SUPABASE_PROJECT_REF}"
fixture_password='fixture%40password'
export DB_URL="$(printf '%s://%s:%s@%s:%s/%s' postgresql "$fixture_user" "$fixture_password" aws-0-eu-central-1.pooler.supabase.com 5432 postgres)"
php -l app/Support/IosUatDatabaseUrl.php
php -l config/database.php
php -l docker/verify-ios-uat.php
sh -n docker/uat-entrypoint.sh
php docker/verify-ios-uat.php
DB_URL="$DB_URL?sslmode=require" php docker/verify-ios-uat.php
raw_password_url="${DB_URL/fixture%40password/fixture#?\/@+%}"
DB_URL="$raw_password_url" php docker/verify-ios-uat.php
DB_URL="$raw_password_url" php -r '
    require "vendor/autoload.php";
    require "bootstrap/app.php";
    $config = require "config/database.php";
    $connection = (new Illuminate\Support\ConfigurationUrlParser)->parseConfiguration($config["connections"]["pgsql"]);
    exit($connection["password"] === "fixture#?/@+%"
        && $connection["username"] === "postgres.abcdefghijklmnopqrst"
        && $connection["host"] === "aws-0-eu-central-1.pooler.supabase.com"
        && $connection["sslmode"] === "require" ? 0 : 1);
'
if DB_URL= php docker/verify-ios-uat.php; then exit 1; fi
if DB_URL="${DB_URL/abcdefghijklmnopqrst/foreignproject000000}" php docker/verify-ios-uat.php; then exit 1; fi
if DB_URL="$DB_URL?username=postgres.foreignproject000000" php docker/verify-ios-uat.php; then exit 1; fi
if DB_URL="$DB_URL?sslmode=require&host=example.invalid" php docker/verify-ios-uat.php; then exit 1; fi
if DB_URL="$DB_URL#not-a-password" php docker/verify-ios-uat.php; then exit 1; fi
if DB_URL="${DB_URL/fixture%40password/%5BYOUR-DATABASE-PASSWORD%5D}" php docker/verify-ios-uat.php; then exit 1; fi
if SUPABASE_URL=https://foreignproject000000.supabase.co php docker/verify-ios-uat.php; then exit 1; fi
if APP_KEY=base64:invalid php docker/verify-ios-uat.php; then exit 1; fi
export AQER_IOS_UAT_DB_METHOD=parameters DB_URL=unused
export DB_HOST=aws-0-eu-central-1.pooler.supabase.com DB_PORT=5432
export DB_DATABASE=postgres DB_SSLMODE=require DB_USERNAME=postgres.abcdefghijklmnopqrst
export DB_PASSWORD='fixture#?/@+%40'
php docker/verify-ios-uat.php
php -r '
    require "vendor/autoload.php";
    require "bootstrap/app.php";
    $config = require "config/database.php";
    $connection = (new Illuminate\Support\ConfigurationUrlParser)->parseConfiguration($config["connections"]["pgsql"]);
    exit($connection["password"] === "fixture#?/@+%40"
        && $connection["username"] === "postgres.abcdefghijklmnopqrst"
        && $connection["host"] === "aws-0-eu-central-1.pooler.supabase.com"
        && $connection["sslmode"] === "require"
        && $config["connections"]["pgsql"]["url"] === null ? 0 : 1);
'
if DB_PASSWORD= php docker/verify-ios-uat.php; then exit 1; fi
if DB_USERNAME=postgres.foreignproject000000 php docker/verify-ios-uat.php; then exit 1; fi
if DB_HOST=localhost php docker/verify-ios-uat.php; then exit 1; fi
