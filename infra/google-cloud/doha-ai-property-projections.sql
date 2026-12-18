-- Reviewed patch for the existing service projections. Apply only after approval.
-- Supply existing schemas with psql -v worker_schema=... -v video_schema=...
-- Run as their existing owner. This script creates no roles or schemas.
\set ON_ERROR_STOP on
\if :{?worker_schema}
\else
    \echo 'worker_schema is required'
    \quit 1
\endif
\if :{?video_schema}
\else
    \echo 'video_schema is required'
    \quit 1
\endif

BEGIN;
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '30s';
SELECT set_config('aqari_patch.worker_schema', :'worker_schema', true);
SELECT set_config('aqari_patch.video_schema', :'video_schema', true);

DO $patch$
DECLARE
    target record;
    view_oid oid;
    view_owner oid;
    kind "char";
    invoker boolean;
    existing_columns text[];
    selected_columns text;
BEGIN
    FOR target IN SELECT * FROM (VALUES
        (current_setting('aqari_patch.worker_schema'), 'aqari_prod_worker', ARRAY[
            'id','user_id','title','description','status','review_status','availability_status',
            'availability_notified_at','availability_due_at','availability_confirmed_at','availability_event_id',
            'purpose','property_asset_id','created_at','published_at','updated_at','draft_expires_at'
        ]::text[]),
        (current_setting('aqari_patch.video_schema'), 'aqari_prod_video', ARRAY[
            'id','user_id','status','review_status','availability_status','draft_expires_at'
        ]::text[])
    ) AS contracts(schema_name, role_name, allowed_columns)
    LOOP
        IF target.schema_name IN ('public', 'extensions', 'pg_catalog', 'information_schema')
            OR target.schema_name LIKE 'pg_%' THEN
            RAISE EXCEPTION 'A dedicated existing service projection schema is required';
        END IF;
        view_oid := to_regclass(format('%I.properties', target.schema_name));
        SELECT c.relkind, c.relowner, coalesce('security_invoker=true' = ANY(c.reloptions), false)
            INTO kind, view_owner, invoker FROM pg_class c WHERE c.oid = view_oid;
        IF view_oid IS NULL OR kind <> 'v' OR NOT invoker
            OR pg_has_role(target.role_name, view_owner, 'MEMBER') THEN
            RAISE EXCEPTION 'The projection must be an independently owned security-invoker view';
        END IF;
        IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = target.role_name
            AND (rolsuper OR rolbypassrls OR rolcreaterole OR rolcreatedb OR rolreplication))
            OR has_table_privilege(target.role_name, 'public.properties', 'SELECT')
            OR NOT (SELECT relrowsecurity FROM pg_class WHERE oid='public.properties'::regclass) THEN
            RAISE EXCEPTION 'Restricted roles and base-table RLS are required';
        END IF;
        SELECT array_agg(attname::text ORDER BY attnum) INTO existing_columns
            FROM pg_attribute WHERE attrelid = view_oid AND attnum > 0 AND NOT attisdropped;
        IF NOT (target.allowed_columns @> existing_columns
            AND existing_columns @> array_remove(target.allowed_columns, 'draft_expires_at')) THEN
            RAISE EXCEPTION 'Existing projection columns differ from the reviewed contract';
        END IF;
        -- Preserve the deployed column order, including the alphabetic order used by Codex.
        IF NOT ('draft_expires_at' = ANY(existing_columns)) THEN
            existing_columns := array_append(existing_columns, 'draft_expires_at');
        END IF;
        SELECT string_agg(quote_ident(column_name), ', ' ORDER BY ordinal) INTO selected_columns
            FROM unnest(existing_columns) WITH ORDINALITY AS projected(column_name, ordinal);
        EXECUTE format('CREATE OR REPLACE VIEW %I.properties WITH (security_invoker=true) AS SELECT %s FROM public.properties',
            target.schema_name, selected_columns);
        EXECUTE format('GRANT SELECT (draft_expires_at) ON public.properties TO %I', target.role_name);
        EXECUTE format('GRANT SELECT (draft_expires_at) ON %I.properties TO %I', target.schema_name, target.role_name);
    END LOOP;
END;
$patch$;
COMMIT;
