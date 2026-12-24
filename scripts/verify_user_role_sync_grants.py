"""Functional PostgreSQL regression for the administrative pivot grants.

Run only against a disposable loopback database whose name starts with
aqari_access_grants_test. AQARI_ROLE_GRANT_TEST_DSN is never printed.
Requires psycopg in the operator/CI environment; no application dependency.
"""
from pathlib import Path
import json,os
if os.name=='nt' and os.environ.get('AQARI_ROLE_GRANT_TEST_LIBPQ_DIR'):
    _libpq_dlls=os.add_dll_directory(os.environ['AQARI_ROLE_GRANT_TEST_LIBPQ_DIR'])
import psycopg
from psycopg.conninfo import conninfo_to_dict

ROOT=Path(__file__).resolve().parents[1]
dsn=os.environ['AQARI_ROLE_GRANT_TEST_DSN']
parts=conninfo_to_dict(dsn)
assert parts.get('host') in ('127.0.0.1','localhost','::1'),'Loopback test database required'
assert parts.get('dbname','').startswith('aqari_access_grants_test'),'Disposable test database name required'
sql=(ROOT/'backend-api-runtime/database/operations/user-role-sync.sql').read_text(encoding='utf-8')
checks=[]

def attempt(db,query,expected=None):
    db.execute('SAVEPOINT role_probe')
    try:
        db.execute('SET LOCAL ROLE aqari_prod_api')
        rows=db.execute(query).fetchall()
        assert expected is None,'Expected privilege denial'
        return rows
    except psycopg.Error as error:
        assert error.sqlstate==expected,(error.sqlstate,expected)
        return error.sqlstate
    finally:
        db.execute('ROLLBACK TO SAVEPOINT role_probe')
        db.execute('RELEASE SAVEPOINT role_probe')

with psycopg.connect(dsn,autocommit=True) as db:
    with db.transaction():
        assert db.execute("SELECT to_regclass('public.user_role')").fetchone()[0] is None,'Test database must be empty'
        if not db.execute("SELECT 1 FROM pg_roles WHERE rolname='aqari_prod_api'").fetchone():
            db.execute('CREATE ROLE aqari_prod_api NOLOGIN NOSUPERUSER NOBYPASSRLS')
        assert db.execute("SELECT rolsuper,rolbypassrls FROM pg_roles WHERE rolname='aqari_prod_api'").fetchone()==(False,False)
        db.execute('CREATE TABLE public.user_role (user_id bigint NOT NULL,role_id bigint NOT NULL,assigned_by_user_id bigint,created_at timestamp NOT NULL,PRIMARY KEY(user_id,role_id))')
        db.execute("INSERT INTO public.user_role VALUES(55,8,NULL,'2026-01-01')")
        db.execute('ALTER TABLE public.user_role ENABLE ROW LEVEL SECURITY')
        db.execute('GRANT USAGE ON SCHEMA public TO aqari_prod_api')
        db.execute('GRANT SELECT,INSERT,DELETE ON public.user_role TO aqari_prod_api')
        db.execute('CREATE POLICY api_read ON public.user_role FOR SELECT TO aqari_prod_api USING(true)')
        db.execute('CREATE POLICY api_insert ON public.user_role FOR INSERT TO aqari_prod_api WITH CHECK(true)')
        db.execute('CREATE POLICY api_delete ON public.user_role FOR DELETE TO aqari_prod_api USING(true)')
        metadata_update="UPDATE public.user_role SET assigned_by_user_id=57,created_at='2026-12-24' WHERE user_id=55 AND role_id=8 RETURNING user_id,role_id,assigned_by_user_id"
        assert attempt(db,metadata_update,'42501')=='42501'
        checks.append('missing_update_grant_reproduces_42501')
        # A column grant alone still leaves the row inaccessible to UPDATE.
        db.execute('GRANT UPDATE(assigned_by_user_id,created_at) ON public.user_role TO aqari_prod_api')
        assert attempt(db,metadata_update)==[]
        checks.append('missing_update_policy_updates_zero_rows')
        db.execute(sql)
        assert attempt(db,metadata_update)==[(55,8,57)]
        checks.append('metadata_update_succeeds_with_rls_enabled')
        assert db.execute("SELECT has_table_privilege('aqari_prod_api','public.user_role','UPDATE')").fetchone()==(False,)
        checks.append('no_table_wide_update_grant')
        for column in ('user_id','role_id'):
            assert attempt(db,f'UPDATE public.user_role SET {column}={column} WHERE user_id=55 RETURNING user_id','42501')=='42501'
            checks.append(column+'_update_denied')
        db.execute(sql)
        assert attempt(db,metadata_update)==[(55,8,57)]
        checks.append('operation_is_idempotent')
        assert db.execute('SELECT user_id,role_id,assigned_by_user_id FROM public.user_role').fetchall()==[(55,8,None)]
        checks.append('all_probe_writes_rolled_back')
        assert db.execute("SELECT relrowsecurity FROM pg_class WHERE oid='public.user_role'::regclass").fetchone()==(True,)
        checks.append('rls_remains_enabled')
        db.execute('REVOKE UPDATE(assigned_by_user_id,created_at) ON public.user_role FROM aqari_prod_api')
        db.execute('DROP POLICY aqari_work_api_update ON public.user_role')
        assert attempt(db,metadata_update,'42501')=='42501'
        checks.append('documented_rollback_restores_denial')
        raise psycopg.Rollback()
print(json.dumps({'passed':len(checks),'checks':checks,'all_fixture_changes_rolled_back':True}),flush=True)
