-- Numeric cumulative counters only. Capture before/after; never reset shared stats.
SELECT current_database()='aqer_doha_handset_test'
       AND COALESCE(shobj_description(oid,'pg_database')='Aqer Doha dedicated synthetic load database',false) AS isolated
FROM pg_database WHERE datname=current_database() \gset
\if :isolated
SET default_transaction_read_only=on;
SET statement_timeout=5000;
SELECT quote_ident(n.nspname)||'.pg_stat_statements' AS stats_view
FROM pg_extension e JOIN pg_namespace n ON n.oid=e.extnamespace
WHERE e.extname='pg_stat_statements' \gset
SELECT to_regclass(:'stats_view') IS NOT NULL AS has_statements \gset
SELECT 'database='||jsonb_build_object('epoch',extract(epoch from clock_timestamp()),
  'numbackends',numbackends,'commits',xact_commit,'rollbacks',xact_rollback,
  'blocks_read',blks_read,'blocks_hit',blks_hit,'temp_files',temp_files,'temp_bytes',temp_bytes,
  'deadlocks',deadlocks,'read_ms',blk_read_time,'write_ms',blk_write_time)::text
FROM pg_stat_database WHERE datname=current_database();
\if :has_statements
SELECT 'statement='||jsonb_build_object(
  'queryid',queryid::text,'calls',calls,'execution_ms',total_exec_time,'planning_ms',total_plan_time,
  'rows',rows,'shared_hit_blocks',shared_blks_hit,'shared_read_blocks',shared_blks_read,
  'temp_read_blocks',temp_blks_read,'temp_write_blocks',temp_blks_written,
  'family',CASE
    WHEN query ILIKE '%"cache_locks"%' THEN 'cache_lock'
    WHEN query ILIKE '%"cache"%' THEN 'cache_entry'
    WHEN query ILIKE '%"broker_deal_outcomes"%' THEN 'broker_ranking'
    WHEN query ILIKE '%"property_images"%' THEN 'images'
    WHEN query ILIKE '%"property_sai_%' THEN 'sai'
    WHEN query ILIKE '%translate(%' OR query ILIKE '%replace(%' THEN 'text_search'
    WHEN query ILIKE '%"properties"%' THEN 'listings'
    ELSE 'other' END)::text
FROM :stats_view
WHERE dbid=(SELECT oid FROM pg_database WHERE datname=current_database())
  AND userid=(SELECT oid FROM pg_roles WHERE rolname='aqer_doha_preview_api');
\else
\echo 'pg_stat_statements unavailable: use per-request PDO groups and guarded read-only EXPLAIN; no extension installed.'
\endif
\else
\echo 'Refused: not the marked synthetic acceptance database.'
\quit 1
\endif
