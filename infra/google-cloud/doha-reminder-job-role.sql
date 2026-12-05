\set ON_ERROR_STOP on
BEGIN;
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '30s';

DO $verify$
DECLARE
    target text;
BEGIN
    IF current_database() NOT IN ('aqer_candidate_restore', 'aqer_doha_role_test') THEN
        RAISE EXCEPTION 'Reminder grants are limited to the Doha candidate and its isolated test database';
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'aqer_doha_reminders') THEN
        CREATE ROLE aqer_doha_reminders NOLOGIN NOINHERIT CONNECTION LIMIT 2;
    END IF;
    IF EXISTS (
        SELECT 1 FROM pg_roles role
        WHERE role.rolname = 'aqer_doha_reminders'
          AND (role.rolsuper OR role.rolbypassrls OR role.rolcreaterole OR role.rolcreatedb
               OR role.rolreplication OR EXISTS (SELECT 1 FROM pg_auth_members WHERE member = role.oid))
    ) THEN
        RAISE EXCEPTION 'The reminder role must be independent and cannot bypass RLS';
    END IF;

    FOREACH target IN ARRAY ARRAY[
        'properties', 'property_publication_blocks', 'users', 'support_moderation_actions',
        'broker_customer_followups', 'message_threads', 'message_thread_participants',
        'account_verification_profiles', 'user_notification_preferences', 'user_notifications',
        'property_platform_receivables', 'property_payments', 'broker_deal_outcomes',
        'support_tasks', 'support_task_events', 'support_cases', 'support_case_messages',
        'support_case_events', 'support_teams', 'support_team_members', 'support_report_groups',
        'roles', 'role_permission', 'user_role', 'permissions', 'user_permission_overrides',
        'market_inventory_state', 'geo_cells', 'governorates'
    ]
    LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_class
            WHERE oid = to_regclass('public.' || target)
              AND relrowsecurity
              AND relowner <> 'aqer_doha_reminders'::regrole
        ) THEN
            RAISE EXCEPTION 'RLS and independent ownership are required on %', target;
        END IF;
    END LOOP;
    EXECUTE format('GRANT CONNECT ON DATABASE %I TO aqer_doha_reminders', current_database());
END;
$verify$;

CREATE SCHEMA IF NOT EXISTS aqer_reminder_job;
GRANT USAGE ON SCHEMA aqer_reminder_job, public, extensions TO aqer_doha_reminders;

-- Eloquent loads user models during follow-up processing. This job-specific
-- projection preserves those calls without making password hashes readable.
CREATE OR REPLACE VIEW aqer_reminder_job.users WITH (security_invoker = true) AS
    SELECT id, name, email, account_status, phone_verified_at, is_platform_owner,
           broker_enrolled_at, account_type, broker_verification_status, broker_verified_at,
           support_publication_hold_case_id, marketplace_governorate
    FROM public.users;

GRANT SELECT ON aqer_reminder_job.users TO aqer_doha_reminders;
GRANT SELECT (id, name, email, account_status, phone_verified_at, is_platform_owner,
    broker_enrolled_at, account_type, broker_verification_status, broker_verified_at,
    support_publication_hold_case_id, marketplace_governorate)
    ON public.users TO aqer_doha_reminders;

GRANT SELECT (id, reported_user_id) ON public.support_report_groups TO aqer_doha_reminders;
GRANT SELECT ON public.properties, public.property_publication_blocks,
    public.support_moderation_actions, public.broker_customer_followups,
    public.message_threads, public.message_thread_participants, public.account_verification_profiles,
    public.user_notification_preferences, public.user_notifications, public.property_platform_receivables,
    public.property_payments, public.broker_deal_outcomes, public.support_tasks, public.support_task_events,
    public.support_cases, public.support_case_messages, public.support_case_events, public.support_teams,
    public.support_team_members, public.roles, public.role_permission, public.user_role,
    public.permissions, public.user_permission_overrides, public.market_inventory_state,
    public.geo_cells, public.governorates TO aqer_doha_reminders;

GRANT UPDATE (availability_status, availability_confirmed_at, availability_due_at, availability_notified_at, updated_at)
    ON public.properties TO aqer_doha_reminders;
GRANT UPDATE (reminded_at, updated_at) ON public.broker_customer_followups TO aqer_doha_reminders;
GRANT UPDATE (snapshot, updated_at) ON public.broker_deal_outcomes TO aqer_doha_reminders;
GRANT UPDATE (last_reminded_at, status, updated_at) ON public.property_platform_receivables TO aqer_doha_reminders;
GRANT UPDATE (title, body, data) ON public.user_notifications TO aqer_doha_reminders;
GRANT UPDATE (metadata, updated_at) ON public.support_tasks TO aqer_doha_reminders;
GRANT UPDATE (updated_at) ON public.support_cases TO aqer_doha_reminders;
GRANT UPDATE (revision) ON public.market_inventory_state TO aqer_doha_reminders;

GRANT INSERT ON public.user_notifications, public.support_tasks, public.support_task_events,
    public.support_cases, public.support_case_messages, public.support_case_events,
    public.support_team_members TO aqer_doha_reminders;

DO $policies$
DECLARE
    item record;
    predicate text;
    insert_sequence text;
BEGIN
    FOR item IN SELECT * FROM (VALUES
        ('properties', 'true'),
        ('property_publication_blocks', 'is_active'),
        ('users', 'true'),
        ('support_moderation_actions', 'scope IN (''account'', ''listing'')'),
        ('broker_customer_followups', 'remind_at IS NOT NULL'),
        ('message_threads', 'true'),
        ('message_thread_participants', 'true'),
        ('account_verification_profiles', 'true'),
        ('user_notification_preferences', 'true'),
        ('user_notifications', 'type IN (''broker_availability_due'', ''broker_customer_followup_due'', ''platform_receivable_reminder'', ''support_deal_confirmation_reminder'')'),
        ('property_platform_receivables', 'debtor_role = ''broker'' OR debtor_role IS NULL'),
        ('property_payments', 'mode = ''platform_receivable'''),
        ('broker_deal_outcomes', 'status = ''pending_customer'''),
        ('support_tasks', 'source_type IN (''support_ticket'', ''receivable_followup'')'),
        ('support_task_events', 'EXISTS (SELECT 1 FROM public.support_tasks WHERE support_tasks.id = support_task_events.support_task_id)'),
        ('support_cases', 'target_type IN (''broker_deal_outcome'', ''receivable_followup'')'),
        ('support_case_messages', 'EXISTS (SELECT 1 FROM public.support_cases WHERE support_cases.id = support_case_messages.support_case_id)'),
        ('support_case_events', 'EXISTS (SELECT 1 FROM public.support_cases WHERE support_cases.id = support_case_events.support_case_id)'),
        ('support_teams', 'true'),
        ('support_team_members', 'true'),
        ('support_report_groups', 'true'),
        ('roles', 'true'),
        ('role_permission', 'true'),
        ('user_role', 'true'),
        ('permissions', 'true'),
        ('user_permission_overrides', 'true'),
        ('market_inventory_state', 'id = 1'),
        ('geo_cells', 'true'),
        ('governorates', 'true')
    ) AS grants(tab, allowed)
    LOOP
        EXECUTE format('DROP POLICY IF EXISTS aqer_doha_reminder_read ON public.%I', item.tab);
        EXECUTE format('CREATE POLICY aqer_doha_reminder_read ON public.%I FOR SELECT TO aqer_doha_reminders USING (%s)', item.tab, item.allowed);
    END LOOP;

    FOR item IN SELECT * FROM (VALUES
        ('properties', 'status = ''published'' AND availability_status IN (''available'', ''confirmation_paused'')', 'status = ''published'' AND availability_status = ''available'''),
        ('broker_customer_followups', 'remind_at IS NOT NULL AND reminded_at IS NULL', 'reminded_at IS NOT NULL'),
        ('broker_deal_outcomes', 'status = ''pending_customer''', 'status = ''pending_customer'''),
        ('property_platform_receivables', '(debtor_role = ''broker'' OR debtor_role IS NULL) AND status IN (''open'', ''overdue'')', '(debtor_role = ''broker'' OR debtor_role IS NULL) AND status = ''overdue'''),
        ('user_notifications', 'type = ''broker_availability_due''', 'type = ''broker_availability_due'''),
        ('support_tasks', 'source_type IN (''support_ticket'', ''receivable_followup'')', 'source_type = ''receivable_followup'''),
        ('support_cases', 'target_type = ''broker_deal_outcome''', 'false'),
        ('market_inventory_state', 'id = 1', 'id = 1')
    ) AS grants(tab, previous, changed)
    LOOP
        EXECUTE format('DROP POLICY IF EXISTS aqer_doha_reminder_update ON public.%I', item.tab);
        EXECUTE format('CREATE POLICY aqer_doha_reminder_update ON public.%I FOR UPDATE TO aqer_doha_reminders USING (%s) WITH CHECK (%s)', item.tab, item.previous, item.changed);
    END LOOP;

    FOR item IN SELECT * FROM (VALUES
        ('user_notifications', 'type IN (''broker_availability_due'', ''broker_customer_followup_due'', ''platform_receivable_reminder'', ''support_deal_confirmation_reminder'')'),
        ('support_tasks', 'source_type = ''receivable_followup'''),
        ('support_task_events', 'event = ''receivable_became_overdue'' AND actor_user_id IS NULL AND EXISTS (SELECT 1 FROM public.support_tasks WHERE support_tasks.id = support_task_events.support_task_id AND source_type = ''receivable_followup'')'),
        ('support_cases', 'kind = ''support_ticket'' AND channel = ''human'' AND target_type = ''receivable_followup'''),
        ('support_case_messages', 'actor_role = ''system'' AND actor_user_id IS NULL AND NOT is_internal AND EXISTS (SELECT 1 FROM public.support_cases WHERE support_cases.id = support_case_messages.support_case_id AND target_type = ''receivable_followup'')'),
        ('support_case_events', 'event = ''created'' AND actor_user_id IS NULL AND EXISTS (SELECT 1 FROM public.support_cases WHERE support_cases.id = support_case_events.support_case_id AND target_type = ''receivable_followup'')'),
        ('support_team_members', 'member_role = ''agent'' AND EXISTS (SELECT 1 FROM public.support_teams WHERE id = support_team_id AND code = ''general-support'' AND is_active) AND EXISTS (SELECT 1 FROM public.user_role ur JOIN public.roles role ON role.id = ur.role_id WHERE ur.user_id = support_team_members.user_id AND role.key = ''support_agent'')')
    ) AS grants(tab, allowed)
    LOOP
        EXECUTE format('DROP POLICY IF EXISTS aqer_doha_reminder_insert ON public.%I', item.tab);
        EXECUTE format('CREATE POLICY aqer_doha_reminder_insert ON public.%I FOR INSERT TO aqer_doha_reminders WITH CHECK (%s)', item.tab, item.allowed);
        insert_sequence := pg_get_serial_sequence('public.' || item.tab, 'id');
        IF insert_sequence IS NOT NULL THEN
            EXECUTE format('GRANT USAGE ON SEQUENCE %s TO aqer_doha_reminders', insert_sequence::regclass);
        END IF;
    END LOOP;
END;
$policies$;

DO $verify$
BEGIN
    IF has_column_privilege('aqer_doha_reminders', 'public.users', 'password', 'SELECT')
       OR has_table_privilege('aqer_doha_reminders', 'public.user_push_devices', 'SELECT')
       OR has_column_privilege('aqer_doha_reminders', 'public.properties', 'price', 'UPDATE')
       OR has_table_privilege('aqer_doha_reminders', 'public.properties', 'DELETE, TRUNCATE')
       OR has_table_privilege('aqer_doha_reminders', 'public.user_role', 'INSERT, UPDATE, DELETE') THEN
        RAISE EXCEPTION 'The scheduled role exceeds the reminder scope';
    END IF;
END;
$verify$;

COMMIT;
