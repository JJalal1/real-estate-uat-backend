-- Prepared only. Run against the approved synthetic window, never production.
SELECT current_database()='aqer_doha_handset_test'
       AND COALESCE(shobj_description(oid,'pg_database')='Aqer Doha dedicated synthetic load database',false) AS isolated
FROM pg_database WHERE datname=current_database() \gset
\if :isolated
SET default_transaction_read_only=on;
SET statement_timeout=5000;
SELECT 'sample='||jsonb_build_object(
  'epoch',extract(epoch from clock_timestamp()),
  'role_limit',(SELECT rolconnlimit FROM pg_roles WHERE rolname='aqer_doha_preview_api'),
  'max_connections',current_setting('max_connections')::integer,
  'role_total',count(*) FILTER(WHERE usename='aqer_doha_preview_api'),
  'role_active',count(*) FILTER(WHERE usename='aqer_doha_preview_api' AND state='active'),
  'role_idle',count(*) FILTER(WHERE usename='aqer_doha_preview_api' AND state='idle'),
  'role_idle_transaction',count(*) FILTER(WHERE usename='aqer_doha_preview_api' AND state='idle in transaction'),
  'role_lock_wait',count(*) FILTER(WHERE usename='aqer_doha_preview_api' AND wait_event_type='Lock'),
  'role_io_wait',count(*) FILTER(WHERE usename='aqer_doha_preview_api' AND wait_event_type='IO'),
  'role_client_wait',count(*) FILTER(WHERE usename='aqer_doha_preview_api' AND wait_event_type='Client'),
  'role_running_no_wait',count(*) FILTER(WHERE usename='aqer_doha_preview_api' AND state='active' AND wait_event_type IS NULL),
  'instance_total_excluding_observer',count(*)
)::text
FROM pg_stat_activity WHERE pid<>pg_backend_pid() AND backend_type='client backend'
\watch i=0.2 c=300
\else
\echo 'Refused: not the marked synthetic acceptance database.'
\quit 1
\endif
