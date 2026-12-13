"""Marketplace screenshots of the module page, from the development HumHub
of tests/docker-compose.yml filled by tests/bin/dev-setup.sh.

Usage, from the module root (Chrome and selenium needed):
    python tests/bin/take-screenshots.py

English screenshots go to resources/screenshots (listed in module.json, shown
on the Marketplace); the same screenshots in Italian go to
resources/screenshots/it. The language is set on the account and checked on
the page before any screenshot: the language of the page, the admin menu of
HumHub and the tabs of the module.
"""
import base64
import re
import subprocess
import time
from pathlib import Path

from selenium import webdriver
from selenium.webdriver.chrome.options import Options
from selenium.webdriver.common.by import By

BASE = 'http://localhost:8083'
REPO = Path(__file__).resolve().parents[2]
SETUP = (REPO / 'tests' / 'bin' / 'dev-setup.sh').read_text(encoding='utf-8')
USER = re.search(r"^ADMIN_USER=(\S+)", SETUP, re.M).group(1)
PW = re.search(r"^ADMIN_PASS='([^']+)'", SETUP, re.M).group(1)
COMPOSE = ['docker', 'compose', '-f', 'tests/docker-compose.yml', 'exec', '-T', 'db',
           'mariadb', '-u', 'humhub', '-phumhub', 'humhub', '-e']
CHROME = r'C:\Program Files\Google\Chrome\Application\chrome.exe'
OUT = REPO / 'resources' / 'screenshots'

# Screenshot name: page of the module.
SHOTS = {
    'checks': '/system-health/admin/index?range=7d',
    'charts-30d': '/system-health/admin/index?range=30d',
    'settings': '/system-health/admin/settings',
}
# Checked on every page: the "html lang" attribute, the Users entry of the
# admin menu of HumHub (translated by HumHub) and the first tab of the module
# (translated by the module).
LANGS = {
    'en': {'chrome': 'en-US', 'html': 'en', 'admin_users': 'Users', 'tab': 'Checks', 'out': OUT},
    'it': {'chrome': 'it-IT', 'html': 'it', 'admin_users': 'Utenti', 'tab': 'Controlli', 'out': OUT / 'it'},
}


def set_user_language(code):
    subprocess.run(COMPOSE + ["UPDATE user SET language='%s' WHERE username='%s'" % (code, USER)],
                   cwd=REPO, check=True, capture_output=True)


def check_language(driver, lang):
    cfg = LANGS[lang]
    html = driver.find_element(By.TAG_NAME, 'html').get_attribute('lang')
    users = driver.find_element(By.CSS_SELECTOR, 'a[href="/admin/user"]').text.strip()
    tabs = [el.text.strip() for el in driver.find_elements(By.CSS_SELECTOR, '.nav-tabs a.nav-link')]
    if not html.startswith(cfg['html']) or users != cfg['admin_users'] or not tabs or tabs[0] != cfg['tab']:
        raise RuntimeError(f'Language check failed for {lang}: html lang "{html}", admin menu "{users}", tabs {tabs}')
    return html, users, tabs


def shoot(driver, out, charts=False):
    driver.execute_cdp_cmd('Emulation.setDeviceMetricsOverride', {
        'width': 1280, 'height': 900, 'deviceScaleFactor': 1, 'mobile': False,
    })
    time.sleep(0.5)
    clip = {}
    if charts:
        # From the heading of the measurements to the end of the last chart,
        # with the whole width of the panel: no chart is cut.
        box = driver.execute_script('''
            const charts = [...document.querySelectorAll('[id^="system-health-chart-"]')].map(e => e.getBoundingClientRect());
            const panel = document.querySelector('.panel.system-health').getBoundingClientRect();
            const head = document.querySelector('.btn-group a[aria-current]').closest('.d-flex').getBoundingClientRect();
            return [panel.left + scrollX, head.top + scrollY - 16, panel.width, Math.max(...charts.map(c => c.bottom)) - head.top + 32];''')
        clip = {'clip': {'x': box[0], 'y': box[1], 'width': box[2], 'height': box[3], 'scale': 1}}
    png = driver.execute_cdp_cmd('Page.captureScreenshot', {'format': 'png', 'captureBeyondViewport': True, **clip})
    with open(out, 'wb') as fh:
        fh.write(base64.b64decode(png['data']))
    print(out)


def run(lang):
    cfg = LANGS[lang]
    cfg['out'].mkdir(parents=True, exist_ok=True)
    set_user_language(lang)
    o = Options()
    o.binary_location = CHROME
    o.add_argument('--headless=new')
    o.add_argument('--lang=' + cfg['chrome'])
    o.add_argument('--window-size=1280,1400')
    o.add_argument('--hide-scrollbars')
    o.add_experimental_option('prefs', {'intl.accept_languages': cfg['chrome']})
    d = webdriver.Chrome(options=o)
    try:
        d.get(BASE + '/user/auth/login')
        time.sleep(1.5)
        d.find_element(By.ID, 'login_username').send_keys(USER)
        d.find_element(By.ID, 'continue-button').click()
        time.sleep(1.5)
        d.find_element(By.ID, 'login_password').send_keys(PW)
        d.find_element(By.ID, 'login-button').click()
        time.sleep(2.5)

        for name, url in SHOTS.items():
            d.get(BASE + url)
            time.sleep(3)
            html, users, tabs = check_language(d, lang)
            if name == 'checks':
                print(lang, 'html lang:', html, '| admin menu:', users, '| tabs:', tabs)
                if not d.find_elements(By.CSS_SELECTOR, '#system-health-checks tbody tr'):
                    raise RuntimeError('No checks on the page')
            if name.startswith('charts') and not d.find_elements(By.CSS_SELECTOR, 'svg.system-health-chart'):
                raise RuntimeError(f'No chart drawn: {d.current_url}')
            shoot(d, str(cfg['out'] / f'{name}.png'), name.startswith('charts'))
    finally:
        d.quit()


if __name__ == '__main__':
    try:
        run('en')
        run('it')
    finally:
        set_user_language('')
