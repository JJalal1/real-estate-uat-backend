#!/usr/bin/env python3
"""Validate a secret's binding without printing it or opening a connection.

Mobile compilation and synthetic CI must never receive database credentials.
This preflight is only for the existing, independent legacy iOS UAT binding.
"""
from __future__ import annotations

import os
import re
import sys
from urllib.parse import parse_qsl, unquote, urlsplit


def validate(value: str, project_ref: str) -> str | None:
    if not value.strip():
        return 'AQER_IOS_UAT_DB_URL is required; configure the approved environment secret. No fallback is permitted.'
    if not re.fullmatch(r'[a-z0-9]{20}', project_ref):
        return 'AQER_IOS_UAT_SUPABASE_PROJECT_REF must explicitly identify the approved legacy iOS project.'
    try:
        parsed = urlsplit(value.strip())
        password = unquote(parsed.password or '')
        valid = (
            parsed.scheme == 'postgresql'
            and parsed.username == f'postgres.{project_ref}'
            and bool(re.fullmatch(r'aws-[0-9]+-[a-z0-9-]+\.pooler\.supabase\.com', parsed.hostname or ''))
            and parsed.port == 5432
            and parsed.path == '/postgres'
            and not parsed.fragment
            and parse_qsl(parsed.query, keep_blank_values=True) == [('sslmode', 'require')]
            and password not in ('', 'PUT_PASSWORD_HERE', '[YOUR-DATABASE-PASSWORD]')
            and not re.search(r'[\x00-\x1f\x7f]', password)
        )
    except ValueError:
        valid = False
    if not valid:
        return 'The iOS database secret does not match the approved TLS session-pooler binding. Its value was not logged.'
    return None


def main() -> int:
    error = validate(os.getenv('AQER_IOS_UAT_DB_URL', ''), os.getenv('AQER_IOS_UAT_SUPABASE_PROJECT_REF', ''))
    if error:
        print('::error::' + error, file=sys.stderr)
        return 1
    print('Private iOS database reference is structurally valid. No database connection or app build was performed.')
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
