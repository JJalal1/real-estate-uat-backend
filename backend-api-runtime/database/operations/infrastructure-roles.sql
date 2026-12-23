-- Review/apply only with the accepted infrastructure migration. No existing
-- customer/financial table, role membership or privilege is changed here.
BEGIN;
DO $$ BEGIN
  IF current_database() NOT IN ('aqer_yemen','real_estate_audit') THEN
    RAISE EXCEPTION 'Unapproved infrastructure database target';
  END IF;
END $$;

REVOKE ALL ON infrastructure_providers,infrastructure_records,infrastructure_sync_runs,
  infrastructure_invitations,infrastructure_read_sessions FROM PUBLIC;
GRANT SELECT ON infrastructure_providers,infrastructure_records,infrastructure_sync_runs TO aqari_prod_api;
GRANT SELECT,INSERT,UPDATE,DELETE ON infrastructure_invitations,infrastructure_read_sessions TO aqari_prod_api;
GRANT USAGE ON SEQUENCE infrastructure_read_sessions_id_seq TO aqari_prod_api;
GRANT SELECT,INSERT,UPDATE ON infrastructure_providers,infrastructure_records,infrastructure_sync_runs TO aqari_prod_reminders;
GRANT USAGE ON SEQUENCE infrastructure_providers_id_seq,infrastructure_records_id_seq,infrastructure_sync_runs_id_seq TO aqari_prod_reminders;

DO $$ DECLARE t text; BEGIN
  FOREACH t IN ARRAY ARRAY['infrastructure_providers','infrastructure_records','infrastructure_sync_runs'] LOOP
    EXECUTE format('DROP POLICY IF EXISTS infrastructure_api_read ON %I',t);
    EXECUTE format('CREATE POLICY infrastructure_api_read ON %I FOR SELECT TO aqari_prod_api USING (true)',t);
    EXECUTE format('DROP POLICY IF EXISTS infrastructure_sync_write ON %I',t);
    EXECUTE format('CREATE POLICY infrastructure_sync_write ON %I FOR ALL TO aqari_prod_reminders USING (true) WITH CHECK (true)',t);
    IF EXISTS (SELECT 1 FROM pg_namespace WHERE nspname='aqari_prod_reminder_view') THEN
      EXECUTE format('CREATE OR REPLACE VIEW aqari_prod_reminder_view.%I WITH (security_invoker=true) AS SELECT * FROM public.%I',t,t);
      EXECUTE format('GRANT SELECT,INSERT,UPDATE ON aqari_prod_reminder_view.%I TO aqari_prod_reminders',t);
    END IF;
  END LOOP;
  FOREACH t IN ARRAY ARRAY['infrastructure_invitations','infrastructure_read_sessions'] LOOP
    EXECUTE format('DROP POLICY IF EXISTS infrastructure_api_access ON %I',t);
    EXECUTE format('CREATE POLICY infrastructure_api_access ON %I FOR ALL TO aqari_prod_api USING (true) WITH CHECK (true)',t);
  END LOOP;
END $$;
COMMIT;
