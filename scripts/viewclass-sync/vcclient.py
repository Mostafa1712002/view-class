"""Minimal my.viewclass.com client using cookies exported from the user's own browser.
Login has reCAPTCHA, so this never logs in; it reuses the browser session."""
import json, os, time, urllib.parse, urllib.request, http.cookiejar

BASE = 'https://my.viewclass.com'
COOKIE_FILE = os.path.expanduser(os.environ.get('VC_COOKIE_FILE', '~/.config/cookie-store/my.viewclass.com.json'))


class VC:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        for c in json.load(open(COOKIE_FILE)):
            if 'viewclass' not in c['domain']:
                continue
            self.jar.set_cookie(http.cookiejar.Cookie(0, c['name'], c['value'], None, False, c['domain'], True,
                                                      c['domain'].startswith('.'), c.get('path', '/'), True,
                                                      c.get('secure', True), None, False, None, None, {}))
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))

    def _xsrf(self):
        for c in self.jar:
            if c.name == 'XSRF-TOKEN':
                return urllib.parse.unquote(c.value)
        return ''

    def req(self, path, data=None):
        headers = {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json',
                   'User-Agent': 'Mozilla/5.0', 'X-XSRF-TOKEN': self._xsrf()}
        body = urllib.parse.urlencode(data).encode() if data is not None else None
        r = self.op.open(urllib.request.Request(BASE + path, data=body, headers=headers), timeout=60)
        raw = r.read()
        if r.geturl().rstrip('/').endswith('/login'):
            raise SystemExit('session expired: export fresh cookies to ' + COOKIE_FILE)
        return json.loads(raw)

    def table(self, name, params=None, page=500):
        rows, start = [], 0
        while True:
            q = dict(params or {}, draw=1, start=start, length=page)
            j = self.req('/api/table/' + name + '?' + urllib.parse.urlencode(q))
            rows += j['data']
            start += page
            if start >= int(j.get('recordsFiltered') or j.get('recordsTotal') or 0):
                return rows
            time.sleep(0.3)
