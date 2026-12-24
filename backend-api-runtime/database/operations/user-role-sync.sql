-- Apply as the existing database owner/migrator inside an operator transaction.
-- AccessControlService::replaceRoles updates these two pivot attributes when
-- an already assigned role remains selected. Role identifiers remain immutable
-- to UPDATE; existing INSERT/DELETE grants still implement role replacement.
GRANT UPDATE (assigned_by_user_id, created_at) ON public.user_role TO aqari_prod_api;

DO $role_sync$
DECLARE
    existing_policy record;
BEGIN
    IF NOT (SELECT relrowsecurity FROM pg_class WHERE oid = 'public.user_role'::regclass) THEN
        RAISE EXCEPTION 'user_role row security must remain enabled';
    END IF;

    SELECT cmd, roles, qual, with_check INTO existing_policy
    FROM pg_policies
    WHERE schemaname = 'public' AND tablename = 'user_role'
      AND policyname = 'aqari_work_api_update';

    IF FOUND THEN
        IF existing_policy.cmd <> 'UPDATE'
           OR existing_policy.roles <> ARRAY['aqari_prod_api']::name[]
           OR existing_policy.qual <> 'true'
           OR existing_policy.with_check <> 'true' THEN
            RAISE EXCEPTION 'Unexpected existing user_role update policy; review before changing it';
        END IF;
    ELSE
        CREATE POLICY aqari_work_api_update ON public.user_role
            FOR UPDATE TO aqari_prod_api USING (true) WITH CHECK (true);
    END IF;
END
$role_sync$;
