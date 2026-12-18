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
    FOREACH target IN ARRAY ARRAY[
        'properties', 'property_images', 'users', 'support_moderation_actions', 'geo_cells', 'governorates',
        'market_inventory_state', 'property_sai_terms', 'property_sai_attestations'
    ]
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
GRANT SELECT (id, revision) ON public.market_inventory_state TO aqer_doha_runtime;
GRANT SELECT (
    id, purpose, payer, source_mode, sai_policy_version, sai_rate_percent,
    sai_amount_type, fixed_sai_amount, fixed_sai_currency,
    selection_amount_type, selection_basis_amount, selection_currency,
    platform_terms_status, platform_share_percent
) ON public.property_sai_terms TO aqer_doha_runtime;
GRANT SELECT (property_id, sai_term_id) ON public.property_sai_attestations TO aqer_doha_runtime;

DROP POLICY IF EXISTS aqer_doha_candidate_read ON public.properties;
CREATE POLICY aqer_doha_candidate_read ON public.properties FOR SELECT TO aqer_doha_runtime
    USING (status = 'published' AND availability_status = 'available');

DROP POLICY IF EXISTS aqer_doha_candidate_read ON public.property_images;
CREATE POLICY aqer_doha_candidate_read ON public.property_images FOR SELECT TO aqer_doha_runtime
    USING (EXISTS (SELECT 1 FROM public.properties WHERE properties.id = property_images.property_id));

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

DROP POLICY IF EXISTS aqer_doha_discovery_inventory ON public.market_inventory_state;
CREATE POLICY aqer_doha_discovery_inventory ON public.market_inventory_state FOR SELECT TO aqer_doha_runtime
    USING (id = 1);

DROP POLICY IF EXISTS aqer_doha_discovery_current_term ON public.property_sai_terms;
CREATE POLICY aqer_doha_discovery_current_term ON public.property_sai_terms FOR SELECT TO aqer_doha_runtime
    USING (EXISTS (
        SELECT 1 FROM public.properties
        WHERE properties.id = property_sai_terms.property_id
          AND properties.current_sai_term_id = property_sai_terms.id
    ));

DROP POLICY IF EXISTS aqer_doha_discovery_current_attestation ON public.property_sai_attestations;
CREATE POLICY aqer_doha_discovery_current_attestation ON public.property_sai_attestations FOR SELECT TO aqer_doha_runtime
    USING (EXISTS (
        SELECT 1 FROM public.properties
        WHERE properties.id = property_sai_attestations.property_id
          AND properties.current_sai_term_id = property_sai_attestations.sai_term_id
    ));

DO $verify$
BEGIN
    IF has_table_privilege('aqer_doha_runtime', 'public.properties', 'INSERT, UPDATE, DELETE')
       OR has_column_privilege('aqer_doha_runtime', 'public.users', 'password', 'SELECT')
       OR has_table_privilege('aqer_doha_runtime', 'public.property_sai_terms', 'SELECT')
       OR has_table_privilege('aqer_doha_runtime', 'public.property_sai_attestations', 'SELECT')
       OR has_table_privilege('aqer_doha_runtime', 'public.listing_documents', 'SELECT')
       OR has_table_privilege('aqer_doha_runtime', 'public.user_push_devices', 'SELECT')
       OR has_table_privilege('aqer_doha_runtime', 'public.properties', 'TRUNCATE') THEN
        RAISE EXCEPTION 'The discovery role exceeds the authorized scope';
    END IF;
END;
$verify$;

COMMIT;
