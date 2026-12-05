\set ON_ERROR_STOP on
BEGIN;
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '30s';

DO $verify$
DECLARE
    target text;
BEGIN
    IF current_database() NOT IN ('aqer_candidate_restore', 'aqer_doha_role_test') THEN
        RAISE EXCEPTION 'This grant file is limited to the Doha candidate and its isolated test database';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM pg_roles
        WHERE rolname = 'aqer_doha_runtime'
          AND NOT (rolsuper OR rolbypassrls OR rolcreaterole OR rolcreatedb)
    ) THEN
        RAISE EXCEPTION 'The pre-existing non-owner candidate API role is required';
    END IF;
    FOREACH target IN ARRAY ARRAY['properties', 'property_images', 'users', 'support_moderation_actions', 'geo_cells', 'governorates']
    LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_class
            WHERE oid = to_regclass('public.' || target)
              AND relrowsecurity
              AND relowner <> 'aqer_doha_runtime'::regrole
        ) THEN
            RAISE EXCEPTION 'RLS and independent ownership are required on %', target;
        END IF;
    END LOOP;
END;
$verify$;

GRANT USAGE ON SCHEMA public, extensions TO aqer_doha_runtime;
GRANT SELECT ON public.properties, public.property_images TO aqer_doha_runtime;
GRANT SELECT (id, support_publication_hold_case_id) ON public.users TO aqer_doha_runtime;
GRANT SELECT (id, user_id, property_id, scope, lifted_at, expires_at)
    ON public.support_moderation_actions TO aqer_doha_runtime;
GRANT SELECT ON public.geo_cells, public.governorates TO aqer_doha_runtime;

DROP POLICY IF EXISTS aqer_doha_discovery_owner ON public.users;
CREATE POLICY aqer_doha_discovery_owner ON public.users FOR SELECT TO aqer_doha_runtime
    USING (EXISTS (
        SELECT 1 FROM public.properties
        WHERE properties.user_id = users.id
          AND properties.status = 'published' AND properties.availability_status = 'available'
    ));

DROP POLICY IF EXISTS aqer_doha_discovery_restriction ON public.support_moderation_actions;
CREATE POLICY aqer_doha_discovery_restriction ON public.support_moderation_actions FOR SELECT TO aqer_doha_runtime
    USING (scope IN ('account', 'listing'));

DROP POLICY IF EXISTS aqer_doha_discovery_geo_cells ON public.geo_cells;
CREATE POLICY aqer_doha_discovery_geo_cells ON public.geo_cells FOR SELECT TO aqer_doha_runtime USING (true);

DROP POLICY IF EXISTS aqer_doha_discovery_governorates ON public.governorates;
CREATE POLICY aqer_doha_discovery_governorates ON public.governorates FOR SELECT TO aqer_doha_runtime USING (true);

DO $verify$
BEGIN
    IF has_table_privilege('aqer_doha_runtime', 'public.properties', 'INSERT, UPDATE, DELETE')
       OR has_column_privilege('aqer_doha_runtime', 'public.users', 'password', 'SELECT')
       OR has_table_privilege('aqer_doha_runtime', 'public.user_push_devices', 'SELECT')
       OR has_table_privilege('aqer_doha_runtime', 'public.properties', 'TRUNCATE') THEN
        RAISE EXCEPTION 'The discovery role exceeds the authorized scope';
    END IF;
END;
$verify$;

COMMIT;
