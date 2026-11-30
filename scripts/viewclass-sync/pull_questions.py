"""Snapshot the questions of every question bank (banks are company-wide; listed under any school that has them).
Usage: python3 pull_questions.py SNAPSHOT_DIR"""
import json, os, sys, glob
from vcclient import VC
from pull import set_school

out = os.path.expanduser(sys.argv[1])
v = VC()
sel = v.req('/getMainSelect', {})[1]
orig = next(s for s in sel['schools'] if str(s['id']) == str(sel['school_id']))
banks, host = {}, None
for f in sorted(glob.glob(os.path.join(out, '*/question_banks.json'))):
    for b in json.load(open(f)):
        banks.setdefault(b['id'], b)
        host = host or f.split('/')[-2]
school = next(s for s in sel['schools'] if str(s['id']) == host)
try:
    set_school(v, sel, school)
    d = os.path.join(out, 'questions'); os.makedirs(d, mode=0o700, exist_ok=True)
    for bid, b in banks.items():
        rows = v.table('questions.index', {'questions_bank_id': bid})
        json.dump(rows, open(os.path.join(d, f'{bid}.json'), 'w'), ensure_ascii=False)
        print(bid, b['title_ar'], b.get('questions_count'), len(rows), flush=True)
finally:
    set_school(v, sel, orig)
