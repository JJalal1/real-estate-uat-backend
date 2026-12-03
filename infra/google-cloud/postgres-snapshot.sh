#!/usr/bin/env bash
set -euo pipefail

# Use libpq connection settings / .pgpass for passwords. DATABASE is a name,
# never a URL. This utility intentionally restores only into empty databases.
operation="${1:-}"
database="${2:-}"
archive="${3:-}"
if [[ ! "$operation" =~ ^(export|restore)$ || ! "$database" =~ ^[a-z][a-z0-9_]{0,62}$ || -z "$archive" ]]; then
  echo 'Usage: postgres-snapshot.sh export|restore DATABASE ARCHIVE' >&2
  exit 2
fi
umask 077

if [[ "$operation" == export ]]; then
  [[ ! -e "$archive" ]] || { echo "Export archive already exists." >&2; exit 1; }
  temporary="$(mktemp -- "${archive}.XXXXXX")"
  trap 'rm -f -- "$temporary"' EXIT
  pg_dump --dbname="$database" --format=custom --schema=public --no-owner --no-privileges --file="$temporary"
  pg_restore --list "$temporary" >/dev/null
  # Refuse replacement if another run created the same archive concurrently.
  ln -- "$temporary" "$archive"
  sha256sum -- "$archive"
  exit
fi

[[ -s "$archive" ]] || { echo 'Backup archive is absent.' >&2; exit 1; }
[[ "$database" =~ ^aqer_(yemen|restore_rehearsal|candidate_[a-z0-9_]+)$ ]] || {
  echo 'Restore target must be a named Aqer launch, candidate, or rehearsal database.' >&2
  exit 1
}

table_list="$(mktemp)"
trap 'rm -f "$table_list"' EXIT
pg_restore --list "$archive" |
  sed -E '/^[0-9]+; [0-9]+ [0-9]+ (SCHEMA - public |COMMENT - SCHEMA public |EXTENSION - postgis |COMMENT - EXTENSION postgis )/d' > "$table_list"

# Send COMMIT only after the archive decoder and all database statements succeed.
# Keep the emptiness check, application data, and RLS trigger in one transaction.
{
  cat <<'SQL'
BEGIN;
SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtext('aqer application snapshot restore'));
DO $restore_preflight$
BEGIN
    IF EXISTS (
        SELECT 1
        FROM pg_catalog.pg_class c
        WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r','p','v','m','S')
            AND NOT EXISTS (
                SELECT 1 FROM pg_catalog.pg_depend d
                WHERE d.classid = 'pg_catalog.pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e'
            )
    ) THEN
        RAISE EXCEPTION 'Restore refused because the target public schema is occupied.';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_extension WHERE extname = 'postgis') THEN
        RAISE EXCEPTION 'Create PostGIS in the same schema as the source before restoring.';
    END IF;
END;
$restore_preflight$;
SQL
  pg_restore --use-list="$table_list" --file=- --no-owner --no-privileges "$archive" || exit 1

  # A schema-scoped dump preserves the hardening function but omits the event
  # trigger. A trigger error must roll back the restored tables and data.
  cat <<'SQL'
REVOKE ALL ON FUNCTION public.enable_rls_for_new_public_tables() FROM PUBLIC;
CREATE EVENT TRIGGER enable_rls_on_public_table_create
ON ddl_command_end
WHEN TAG IN ('CREATE TABLE', 'CREATE TABLE AS', 'SELECT INTO')
EXECUTE FUNCTION public.enable_rls_for_new_public_tables();
COMMIT;
SELECT 'users', count(*) FROM public.users
UNION ALL SELECT 'properties', count(*) FROM public.properties
UNION ALL SELECT 'property_images', count(*) FROM public.property_images;
SQL
} | psql -X --quiet --no-align --tuples-only --set=ON_ERROR_STOP=1 --set=VERBOSITY=terse --dbname="$database"
