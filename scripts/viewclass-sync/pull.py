"""Snapshot every school of the client's my.viewclass.com account into JSON files.
Usage: python3 pull.py [OUT_DIR]   (default ~/vc-snapshot/<date>, chmod 700: holds students' national ids)"""
import json, os, sys, time
from vcclient import VC

ALL = {'is_active': 'الكل', 'is_can_login': 'الكل'}
PER_SCHOOL = {
    'students': ('student.getAll', {}),
    'teachers': ('users.teacher_datatable', ALL),
    'parents': ('users.parent_datatable', {}),
    'users': ('users.users_list', ALL),
    'subjects': ('materials.schoolsMaterials', {}),
    'question_banks': ('QuestionBank.index', {}),
    'books': ('books.index', {}),
}


def set_school(v, sel, school, season=None):
    # same call the header school picker makes; the server picks that school's current term
    v.req('/setChooser', {'selectName': 'schools', 'data[index]': school['index'], 'data[id]': school['id'],
                          'data[title]': school['title'], 'data[logo]': school.get('logo') or '', 'route': 'dashboard.index'})


def main():
    out = os.path.expanduser(sys.argv[1] if len(sys.argv) > 1 else '~/vc-snapshot/' + time.strftime('%Y-%m-%d'))
    os.makedirs(out, mode=0o700, exist_ok=True)
    v = VC()
    sel = v.req('/getMainSelect', {})[1]
    orig = next(s for s in sel['schools'] if s['id'] == sel['school_id'])
    season = next(s for s in sel['seasons'] if s['id'] == sel['season_id'])
    dump = lambda name, data: json.dump(data, open(os.path.join(out, name), 'w'), ensure_ascii=False)
    dump('selector.json', {k: v_ for k, v_ in sel.items() if k != 'roles'})
    dump('schools.json', v.table('schools.all'))
    try:
        for school in sel['schools']:
            set_school(v, sel, school, season)
            if str(v.req('/getMainSelect', {})[1]['school_id']) != str(school['id']):
                raise SystemExit(f"school switch failed for {school['id']}")
            d = os.path.join(out, str(school['id']))
            os.makedirs(d, mode=0o700, exist_ok=True)
            counts = {}
            for key, (name, params) in PER_SCHOOL.items():
                try:
                    rows = v.table(name, params)
                except Exception as e:  # one broken table must not stop the snapshot
                    rows, counts[key + '_error'] = [], str(e)[:200]
                json.dump(rows, open(os.path.join(d, key + '.json'), 'w'), ensure_ascii=False)
                counts[key] = len(rows)
            print(school['id'], school['title'], counts, flush=True)
    finally:
        set_school(v, sel, orig, season)  # give the user his browser school back


if __name__ == '__main__':
    main()
