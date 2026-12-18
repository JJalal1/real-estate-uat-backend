#!/usr/bin/env python3
"""Read-only C04 source-pin preparation check; this is never a build command."""
import argparse
import hashlib
import json
from pathlib import Path
import sys

ROOT=Path(__file__).resolve().parents[1]


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--require-final-ready',action='store_true')
    args=parser.parse_args()
    recipe=json.loads((ROOT/'infra/doha/c04-build-recipe.json').read_text(encoding='utf-8'))
    failures=[]
    for name,expected in recipe['source_file_sha256'].items():
        p=ROOT/name
        if not p.is_file() or hashlib.sha256(p.read_bytes().replace(b'\r\n',b'\n')).hexdigest()!=expected:
            failures.append('Source pin changed: '+name)
    if args.require_final_ready:
        if not recipe['final_build_authorized'] or not recipe['final_unified_software_commit']:
            failures.append('Final software source and owner build authorization are still pending.')
        if not recipe['origins']['topology_approved']:
            failures.append('HTTPS/API/share origin and access topology are not approved.')
        if not recipe['dependencies']['effective_android_lock'] or recipe['dependencies']['effective_android_lock'].startswith('pending'):
            failures.append('The effective pinned dependency lock is not accepted.')
        if not recipe['ios']['signing_certificate_and_profile_verified']:
            failures.append('iOS device signing is unverified; Simulator output cannot replace it.')
    if failures:
        print('\n'.join(failures),file=sys.stderr)
        return 1
    print('C04 preparation source pins verified. Final build, publishing and migration remain disabled.')
    return 0


if __name__=='__main__':
    raise SystemExit(main())
