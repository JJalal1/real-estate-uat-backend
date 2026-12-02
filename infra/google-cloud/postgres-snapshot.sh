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
[[ "$database" =~ ^aqer_(restore_rehearsal|candidate_[a-z0-9_]+)$ ]] || {
  echo 'Restore target must be a new Aqer candidate or rehearsal database.' >&2
  exit 1
}

psql_cmd=(psql -X --no-align --tuples-only --set=ON_ERROR_STOP=1 --dbname="$database")
nonempty="$("${psql_cmd[@]}" --command="
  SELECT count(*) FROM pg_class c
  WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r','p','v','m','S')
    AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid='pg_class'::regclass AND d.objid=c.oid AND d.deptype='e')
")"
if [[ "$nonempty" != 0 ]]; then
  echo 'Restore refused because the target public schema is occupied.' >&2
  exit 1
fi
if [[ "$("${psql_cmd[@]}" --command="SELECT count(*) FROM pg_extension WHERE extname='postgis'")" != 1 ]]; then
  echo 'Create PostGIS in the same schema as the source before restoring.' >&2
  exit 1
fi

table_list="$(mktemp)"
trap 'rm -f "$table_list"' EXIT
pg_restore --list "$archive" |
  sed -E '/^[0-9]+; [0-9]+ [0-9]+ (SCHEMA - public |COMMENT - SCHEMA public |EXTENSION - postgis |COMMENT - EXTENSION postgis )/d' > "$table_list"
pg_restore --use-list="$table_list" --dbname="$database" --single-transaction   --exit-on-error --no-owner --no-privileges "$archive"

# The table hardening migration also installs an event trigger for future
# tables. A schema-scoped dump preserves its function but omits the trigger.
"${psql_cmd[@]}" <<'SQL'
BEGIN;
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
