"""Role permission matrix of every school → <OUT_DIR>/roles/<school id>.json (raw GET /api/request/schools.permissions).
Usage: python3 pull_roles.py <snapshot dir>   (switches the session school like pull.py, restores it at the end)"""
import json, os, sys
from vcclient import VC
from pull import set_school


def main():
    out = os.path.join(os.path.expanduser(sys.argv[1]), 'roles')
    os.makedirs(out, mode=0o700, exist_ok=True)
    v = VC()
    sel = v.req('/getMainSelect', {})[1]
    orig = next(s for s in sel['schools'] if s['id'] == sel['school_id'])
    try:
        for school in sel['schools']:
            set_school(v, sel, school)
            if str(v.req('/getMainSelect', {})[1]['school_id']) != str(school['id']):
                raise SystemExit(f"school switch failed for {school['id']}")
            j = v.req('/api/request/schools.permissions')
            json.dump(j, open(os.path.join(out, f"{school['id']}.json"), 'w'), ensure_ascii=False)
            print(school['id'], len(j[1]), 'roles', flush=True)
    finally:
        set_school(v, sel, orig)


if __name__ == '__main__':
    main()
