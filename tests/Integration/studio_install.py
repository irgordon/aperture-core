import argparse, sys, os, secrets, tempfile, subprocess as sp, shutil, re, io, json
from contextlib import contextmanager
from pathlib import Path
from zipfile import ZipFile
import hashlib, hmac
import httpx
from lxml import html
from PIL import Image, ImageCms
import numpy as np
here=Path(__file__).resolve().parent
sys.path.insert(0,str(here))
from lab import MAIL_SINK, Site, execute, background, wait_ready
parser=argparse.ArgumentParser(description="Disposable Studio installation and HTTP lifecycle regression")
parser.add_argument('--wordpress',type=Path,required=True,help='Official WordPress 7.2 ZIP')
parser.add_argument('--db-basedir',type=Path,help='Optional MariaDB basedir')
parser.add_argument('--unsupported-php',type=Path,help='Optional PHP 8.3 executable for negative checks only')
parser.add_argument('--race-fpm', type=Path, help='Optional PHP-FPM executable for disposable transaction races')
parser.add_argument('--package', type=Path, help='Check and install a locally built Studio ZIP')
parser.add_argument('--mysql', action='store_true', help='Use a disposable MySQL 8 server for the serial suite')
args=parser.parse_args()
if args.mysql and args.race_fpm:
    parser.error('The race fixtures require MariaDB')
source=here.parent.parent/'studio'
def check(condition, label):
    if not condition: raise AssertionError(label)
    print('PASS',label,flush=True)
def soup(r):
    check(r.status_code==200, 'HTTP response 200') if r.status_code!=200 else None
    return html.fromstring(r.text)
def submit(s,r,action,fields=None,files=None,follow=True,op=None):
    f=None
    for form in soup(r).xpath('//form'):
        i=form.xpath(f'.//input[@value="{action}"]')
        if i and (op is None or form.xpath(f'.//input[@name="op"][@value="{op}"]')): f=form; break
    if f is None: raise AssertionError(f'missing form {action}; text={soup(r).text_content()[-500:]}')
    data={}
    for i in f.xpath('.//input[@name] | .//select[@name] | .//textarea[@name]'):
        if i.get('type') in ('file','submit','button') or (i.get('type') in ('radio','checkbox') and i.get('checked') is None): continue
        if i.tag=='select':
            selected=i.xpath('.//option[@selected]') or i.xpath('.//option')
            data[i.get('name')]=selected[0].get('value','') if selected else ''
        else: data[i.get('name')]=i.get('value',i.text_content() if i.tag=='textarea' else '')
    data.update(fields or {})
    headers = {'Origin':'null','Sec-Fetch-Site':'same-origin'} if not action.startswith('aperture_') else {'Origin':site.base}
    return s.post(f.get('action'),headers=headers,data=data,files=files,follow_redirects=follow,timeout=30)


def private_headers(response, label):
    cache = response.headers.get('cache-control','')
    check('private' in cache and 'no-store' in cache
          and response.headers.get('x-content-type-options')=='nosniff'
          and response.headers.get('referrer-policy')=='no-referrer','AUTH-19 '+label)


def issued_link(owner, response, project, kind):
    page = soup(response)
    links = page.xpath('//textarea[@id="client-link" and @readonly]/text()')
    back = page.xpath('//a/@href')
    check(len(links)==1 and not response.history and 'location' not in response.headers and back==[project],
          'AUTH-22 private POST response and clean return for '+kind)
    link = links[0]
    token = httpx.URL(link).params['token'].split('.')[0]
    private_headers(response,kind)
    rows = site.sql("SELECT option_name, option_value FROM wp_options")
    check('ap_inv_link_' not in rows and 'ap_dl_link_' not in rows and token not in rows,
          'AUTH-22 options before project reload '+kind)
    later = owner.get(project)
    check(later.status_code==200 and token not in later.text and token not in str(response.headers)
          and token not in site.sql('SELECT option_value FROM wp_options')
          and token not in site.sql('SELECT * FROM wp_aperture_audit')
          and not (site.tmp/'link-write').exists(),
          'AUTH-22 no bearer in storage, cache writes, audit or later views for '+kind)
    return link

def unavailable_media(path, request, label):
    saved = path.with_suffix('.saved')
    outside = site.tmp/'outside.jpg'
    outside.write_bytes(b'outside-private-root')
    count = 'SELECT download_count FROM wp_aperture_releases WHERE id=1'
    initial = site.sql(count)
    path.rename(saved)
    try:
        for mode in ('missing','directory','symlink'):
            if mode=='directory':
                path.mkdir()
            if mode=='symlink':
                path.rmdir()
                path.symlink_to(outside)
            response = request()
            check(response.status_code==404 and outside.read_bytes() not in response.content
                  and str(site.tmp) not in response.text and site.sql(count)==initial,
                  'AUTH-18/21 '+label+' '+mode+' denied without disclosure or charge')
    finally:
        if not path.is_symlink() and path.is_dir():
            path.rmdir()
        else:
            path.unlink(missing_ok=True)
        saved.rename(path)
        outside.unlink()

def device():
    return httpx.Client(trust_env=False, follow_redirects=True, timeout=30)

def post_portal(session, action, route='portal', **fields):
    return session.post(site.base+'/?aperture='+route, headers={'Origin':site.base},
                        data={'aperture_action':action, **fields}, follow_redirects=False)

def last_mail():
    return json.loads((site.tmp/'mail.jsonl').read_text().splitlines()[-1])['message']

def denial(response, label, reason=None, status=403):
    if response.status_code != status or response.content != b'Request denied.':
        raise AssertionError((label, response.status_code))
    if reason:
        result = site.sql("SELECT reason_code FROM wp_aperture_audit WHERE outcome='deny' ORDER BY id DESC LIMIT 1")
        if result != reason:
            raise AssertionError((label, result))
    check('no-store' in response.headers['cache-control'], label)

def session_id(session):
    version, secret, gid, purpose, rid = session.cookies['aperture_session'].split('.')
    digest = hashlib.sha256(f'ap_sess_v1|{secret}|{gid}|{purpose}|{rid}'.encode()).hexdigest()
    row = site.sql(f"SELECT id FROM wp_aperture_tokens WHERE token_hash='{digest}' AND purpose='session'")
    if version != 'v1' or not row.isdecimal():
        raise AssertionError('Missing domain-bound session')
    return int(row)

def state():
    tables = ('projects','clients','assets','releases','tokens','payments','approvals','selections')
    return site.sql(''.join(f'SELECT * FROM wp_aperture_{t} ORDER BY id;' for t in tables)
                    + "SELECT option_name,option_value FROM wp_options WHERE option_name LIKE 'aperture_%' ORDER BY option_name")

def csrf_matrix(session, page, actions, other=None):
    """Replay rendered forms and verify redacted denials in request order."""
    before = state()
    last = int(site.sql('SELECT COALESCE(MAX(id),0) FROM wp_aperture_audit'))
    reasons = []
    key = 'aperture_csrf'
    label = ', '.join(actions)
    def reject(response, reason, code=403):
        body = b'' if response.request.method=='HEAD' else b'Request denied.'
        if (response.status_code != code or response.content != body or 'set-cookie' in response.headers
                or 'no-store' not in response.headers.get('cache-control','')):
            raise AssertionError((label, reason, response.status_code))
        reasons.append(reason)
    for action in actions:
        form = soup(page).xpath('//form[.//input[@name="aperture_action" and @value=$a]]',a=action)[0]
        url = form.get('action')
        data = {i.get('name'):i.get('value','') for i in form.xpath('.//input[@name]')}
        def post(payload, headers):
            return session.post(url, data=payload, headers=headers, follow_redirects=False)
        for method in ('GET','HEAD'):
            response = session.request(method,url+'&aperture_action='+action,follow_redirects=False)
            reject(response,'invalid_method',405)
        for headers in ({'Origin':'https://foreign.example'}, {'Referer':'https://foreign.example/'},
                        {'Origin':'null','Sec-Fetch-Site':'cross-site'}):
            reject(post(data,headers),'invalid_origin')
        if action == 'continue':
            check(key not in data and page.headers['referrer-policy']=='no-referrer',
                  'AUTH-14 link exchange requires origin without pre-session CSRF')
            continue
        values = form.xpath('.//input[@type="hidden" and @name="aperture_csrf"]/@value')
        secret = session.cookies['aperture_session'].split('.')[1]
        sid = session_id(session)
        expected = hmac.new(secret.encode(),f'ap_csrf_v1|{sid}'.encode(),hashlib.sha256).hexdigest()
        stored = site.sql(f'SELECT csrf_hash FROM wp_aperture_tokens WHERE id={sid}')
        check(values==[expected] and stored==hashlib.sha256(expected.encode()).hexdigest()
              and not session.cookies.get(key) and expected not in url,
              'AUTH-12 session-derived hidden field and stored digest '+action)
        data.pop(key)
        origin = {'Origin':site.base}
        changed = ('a' if expected[0]!='a' else 'b') + expected[1:]
        reject(post(data,origin),'csrf_missing')
        reject(post({**data,key:''},origin),'csrf_missing')
        reject(post({**data,key:'invalid'},origin),'csrf_mismatch')
        reject(post({**data,key:changed},origin),'csrf_mismatch')
        reject(post(data,{**origin,'Cookie':f"aperture_session={session.cookies['aperture_session']}; {key}={expected}"}),'csrf_missing')
        reject(post(data,{**origin,'X-Aperture-CSRF':changed}),'csrf_mismatch')
        reject(post({**data,key:expected},{**origin,'X-Aperture-CSRF':changed}),'csrf_mismatch')
        if other is not None:
            foreign = soup(other).xpath('//input[@name="aperture_csrf"]/@value')[0]
            reject(post({**data,key:foreign},origin),'csrf_mismatch')
            check(foreign != expected,'AUTH-13 second session rejects first session token '+action)
    events = site.sql(f"SELECT reason_code FROM wp_aperture_audit WHERE id>{last} AND outcome='deny' "
                      "AND actor_ref='wp:0' AND action_key='request.denied' AND subject_ref='studio:0' ORDER BY id")
    check(events.splitlines()==reasons, f'AUTH-23 {label} redacted denials in order ({len(reasons)})')
    check(state()==before,'AUTH-12/14/15 no business, session or allowance changes for '+label)

@contextmanager
def stored_value(table, row_id, column, value):
    """Change only synthetic fixture metadata. Never reset allowances or audit rows."""
    target = f"wp_aperture_{table}"
    original = site.sql(f"SELECT HEX(CAST({column} AS BINARY)) FROM {target} WHERE id={row_id}")
    try:
        site.sql(f"UPDATE {target} SET {column}=UNHEX('{value.encode().hex()}') WHERE id={row_id}")
        yield
    finally:
        site.sql(f"UPDATE {target} SET {column}=UNHEX('{original}') WHERE id={row_id}")


def verify_inventory(root, sql):
    """Reconcile every private media file before disposable uninstall."""
    assets = sql('SELECT original_rel_path,derivative_rel_path,sha256_hex,byte_size FROM wp_aperture_assets').splitlines()
    releases = sql('SELECT zip_rel_path FROM wp_aperture_releases').splitlines()
    keys = list(releases)
    for row in assets:
        original, derivative, _, _ = row.split('\t')
        keys.extend((original, derivative))
    actual = set()
    for category in ('originals', 'proofs', 'finals', 'archives'):
        folder = root/category
        if folder.is_symlink() or not folder.is_dir():
            raise AssertionError('Missing or linked storage category')
        for path in folder.rglob('*'):
            if path.is_symlink() or path.name.endswith('.tmp'):
                raise AssertionError('Linked entry or staging residue')
            if not path.is_dir():
                if not path.is_file() or path.stat().st_nlink != 1:
                    raise AssertionError('Unexpected private file type')
                actual.add(str(path.relative_to(root)))
    if len(keys) != len(actual) or set(keys) != actual:
        raise AssertionError(('Private inventory mismatch', len(keys), len(actual), len(actual-set(keys))))
    for row in assets:
        original, derivative, digest, size = row.split('\t')
        if hashlib.sha256((root/original).read_bytes()).hexdigest() != digest or (root/derivative).stat().st_size != int(size):
            raise AssertionError('Original hash or derivative size mismatch')
    for key in releases:
        with ZipFile(root/key) as archive:
            if not archive.namelist() or archive.testzip() is not None:
                raise AssertionError('Invalid release ZIP')
    return f'Private inventory matches {len(assets)} assets, {len(releases)} releases and {len(actual)} files with no temporary or orphan files'


def delivery_paths(download, page, final_id):
    root = site.tmp/'private'
    manifest = json.loads(bytes.fromhex(site.sql('SELECT HEX(manifest_json) FROM wp_aperture_releases WHERE id=1')))
    entry = next(item for item in manifest if item['final_asset_id']==int(final_id))
    count = 'SELECT download_count FROM wp_aperture_releases WHERE id=1'

    def rejected(action, label, reason='storage_containment_denied'):
        last = int(site.sql('SELECT MAX(id) FROM wp_aperture_audit'))
        response = submit(download,page,action,follow=False)
        events = site.sql(f"SELECT outcome,reason_code FROM wp_aperture_audit WHERE id>{last} ORDER BY id")
        check(response.status_code==404 and response.content==b'Request denied.'
              and site.sql(count)=='0' and events=='deny\t'+reason,
              'AUTH-18/21 '+label+' denied without charge or transfer start')

    for key in ('finals/p2/foreign.jpg','finals/p10/prefix.jpg','originals/p1/wrong.jpg'):
        target = root/key
        target.parent.mkdir(parents=True,exist_ok=True)
        target.write_bytes(b'synthetic private file')
        entry['derivative_rel_path'] = key
        with stored_value('releases',1,'manifest_json',json.dumps(manifest)):
            if key.startswith('finals/p2/'):
                rejected('download_file','manifest and asset disagree','manifest_mismatch')
            with stored_value('assets',final_id,'derivative_rel_path',key):
                rejected('download_file','matching asset and manifest in '+str(Path(key).parent))
        target.unlink()
    for key in ('archives/p2/foreign.zip','archives/p10/prefix.zip','finals/p1/wrong.zip'):
        target = root/key
        target.parent.mkdir(parents=True,exist_ok=True)
        target.write_bytes(b'synthetic private archive')
        with stored_value('releases',1,'zip_rel_path',key):
            rejected('download_zip','archive in '+str(Path(key).parent))
        target.unlink()


def gallery_preview(session, detail, role):
    before = state()
    url = soup(session.get(detail)).xpath('//a[contains(@href,"action=aperture_gallery_preview")]/@href')[0]
    page = session.get(url)
    private_headers(page,role+' gallery preview')
    proof = soup(page).xpath('//figure/img/@src')
    check('Preview Mode — Read-Only' in page.text and 'Fixture portrait' in page.text and 'USD 50.00' in page.text
          and not soup(page).xpath('//form | //input | //textarea') and 'aperture_csrf' not in page.text
          and 'aperture_session' not in page.headers.get('set-cookie','') and 'token=' not in page.text
          and len(proof)==1 and 'action=aperture_admin_preview' in proof[0],
          role+' gets only protected proofs and pricing without client controls or credentials')
    key = site.sql('SELECT derivative_rel_path FROM wp_aperture_assets WHERE id=1')
    check(session.get(proof[0]).content==(site.tmp/'private'/key).read_bytes() and state()==before,
          role+' sees the exact watermarked proof without changing selections, approvals or tokens')
    return page


def revoke_invitation(owner, detail, invited, portal, invite):
    form = owner.get(detail)
    expiry = site.sql("SELECT expires_at FROM wp_aperture_tokens WHERE purpose='invite' AND revoked_at IS NULL")
    check(expiry and 'Invitation active until '+expiry+' UTC' in form.text,'Invitation expiry remains visible after delivery')
    before = state()
    denial(submit(owner,form,'aperture_revoke_invite',{'project_id':'2'},follow=False),
           'Invitation nonce cannot revoke another project','nonce_invalid')
    site.sql("DELIMITER //\nCREATE TRIGGER reject_invite_receipt BEFORE INSERT ON wp_aperture_audit FOR EACH ROW "
             "BEGIN IF NEW.action_key='invite.revoke' AND NEW.outcome='commit' THEN "
             "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'; END IF; END//\n")
    try:
        refused = submit(owner,form,'aperture_revoke_invite',follow=False)
        check('invite_review' in refused.headers.get('location','') and state()==before and invited.get(portal).status_code==200,
              'Failed revocation receipt rolls back and retains proof access')
    finally:
        site.sql('DROP TRIGGER reject_invite_receipt')
    def unaffected():
        return site.sql("SELECT * FROM wp_aperture_tokens WHERE purpose!='invite' ORDER BY id;"
                        "SELECT * FROM wp_aperture_releases ORDER BY id; SELECT COUNT(*) FROM wp_aperture_tokens")
    with device() as second:
        submit(second,second.get(invite),'continue')
        check(bool(second.cookies.get('aperture_session')), 'Second proofing device active before revocation')
        prior = unaffected()
        mail = (site.tmp/'mail.jsonl').read_bytes()
        revoked = submit(owner,form,'aperture_revoke_invite')
        check('No active invitation.' in revoked.text and 'value="aperture_revoke_invite"' not in revoked.text
              and prior==unaffected() and mail==(site.tmp/'mail.jsonl').read_bytes()
              and site.sql("SELECT COUNT(*) FROM wp_aperture_audit WHERE action_key='invite.revoke' AND outcome='commit'")=='1',
              'Owner revokes only invitations with one receipt, no replacement email or allowance change')
        for session in (invited,second):
            denial(session.get(portal),'AUTH-08 originating invite revocation ends the session','no_valid_session')
        denial(post_portal(second,'continue',token=httpx.URL(invite).params['token']),
               'Revoked invitation cannot create a fresh session','invalid_grant')


def grant_matrix(invited, invite, link, proof_url, owner, detail):
    """Keep the original invitation session open while a separate download grant is active."""
    portal = site.base+'/?aperture=portal'
    bearer = httpx.URL(link).params['token']
    secret, rid = bearer.split('.')
    digest = hashlib.sha256(f'ap_dl_v1|{secret}|{rid}'.encode()).hexdigest()
    grant_id = int(site.sql(f"SELECT id FROM wp_aperture_tokens WHERE token_hash='{digest}' AND purpose='download'"))
    check(len(secret)==64 and rid=='1' and grant_id>0, 'AUTH-08 issued bearer binds the exact release')
    invite_csrf = soup(invited.get(portal)).xpath('//input[@name="aperture_csrf"]/@value')[0]
    denial(post_portal(invited,'download_zip','download',release_id=rid,aperture_csrf=invite_csrf),
           'AUTH-07 invitation cannot inherit a live download grant')
    check('download_zip' not in invited.get(portal).text,'AUTH-07 invitation hub hides download controls')
    with device() as guest:
        bad = secret+'.2'
        invalid = guest.get(link.replace(bearer,bad))
        check(invalid.status_code==404 and 'Fixture portrait' not in invalid.text and not guest.cookies,
              'AUTH-08 altered release ID has a generic landing without cookies')
        for token in (bad, secret+'.01', secret, httpx.URL(invite).params['token']):
            denial(post_portal(guest,'continue','download',token=token),'AUTH-07/08 reject incorrect download credential','invalid_grant')
        denial(post_portal(guest,'continue',token=bearer),'AUTH-07 reject download bearer on invite route','invalid_grant')
        for column, value in [('expires_at',"'2000-01-01 00:00:00'"),('revoked_at','UTC_TIMESTAMP()'),('consumed_at','UTC_TIMESTAMP()')]:
            site.sql(f'UPDATE wp_aperture_tokens SET {column}={value} WHERE id={grant_id}')
            response = guest.get(link)
            check(response.status_code==404 and response.content==invalid.content,
                  'AUTH-09 same failure landing for '+column)
            denial(post_portal(guest,'continue','download',token=bearer),'AUTH-09 exchange refuses '+column,'invalid_grant')
            site.sql(f"UPDATE wp_aperture_tokens SET {column}="+("DATE_ADD(UTC_TIMESTAMP(),INTERVAL 20 DAY)" if column=='expires_at' else "NULL")+f" WHERE id={grant_id}")
    with device() as download:
        original_expiry = site.sql('SELECT expires_at FROM wp_aperture_releases WHERE id=1')
        site.sql('UPDATE wp_aperture_releases SET expires_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 HOUR) WHERE id=1')
        landing = download.get(link)
        check('Fixture portrait' not in landing.text and 'Test Client' not in landing.text,'AUTH-09 landing withholds project and client names')
        response = submit(download,landing,'continue',follow=False)
        check(response.status_code==303 and 'token=' not in response.headers['location'],
              'AUTH-08 grant exchange redirects to a clean URL')
        sid = session_id(download)
        check(site.sql(f'SELECT t.expires_at=r.expires_at FROM wp_aperture_tokens t JOIN wp_aperture_releases r ON r.id=1 WHERE t.id={sid}')=='1',
              'AUTH-08 new session capped by earlier release expiry')
        site.sql(f"UPDATE wp_aperture_releases SET expires_at='{original_expiry}' WHERE id=1")
        denial(download.get(proof_url),'AUTH-07 download-only session cannot request proofs','grant_scope')
        denial(post_portal(download,'download_zip','download',release_id=2),'AUTH-04 foreign release rejected','project_scope_denied')
        downloads = download.get(portal)
        csrf_matrix(download,downloads,['download_file','download_zip'])
        token = soup(downloads).xpath('//input[@name="aperture_csrf"]/@value')[0]
        denial(post_portal(download,'download_file','download',release_id=1,asset_id=1,aperture_csrf=token),
               'AUTH-04 proof outside the final manifest rejected','project_scope_denied')
        parts = download.cookies['aperture_session'].split('.')
        for index, value in [(0,'v0'),(2,str(grant_id+1)),(3,'invite'),(4,'2'),(4,'01'),(2,'9'*19)]:
            changed = parts.copy()
            changed[index] = value
            with device() as other:
                other.cookies.set('aperture_session','.'.join(changed))
                denial(other.get(portal),'AUTH-08 reject altered cookie component '+str(index),'no_valid_session')
        for table, target, column, value, reset in [
            ('tokens',sid,'consumed_at','UTC_TIMESTAMP()','NULL'),
            ('tokens',sid,'revoked_at','UTC_TIMESTAMP()','NULL'),
            ('tokens',sid,'expires_at',"'2000-01-01 00:00:00'","DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR)"),
            ('tokens',grant_id,'revoked_at','UTC_TIMESTAMP()','NULL'),
            ('releases',1,'download_count','max_downloads','0'),
            ('releases',1,'revoked_at','UTC_TIMESTAMP()','NULL'),
            ('clients',1,'erased_at','UTC_TIMESTAMP()','NULL')]:
            site.sql(f'UPDATE wp_aperture_{table} SET {column}={value} WHERE id={target}')
            denial(post_portal(download,'download_zip','download',release_id=1),
                   f'AUTH-09/20 immediate denial for {table}.{column}','no_valid_session')
            if table == 'clients':
                denial(post_portal(download,'continue','download',token=bearer),
                       'AUTH-09 erased client blocked before session creation','invalid_grant')
            site.sql(f'UPDATE wp_aperture_{table} SET {column}={reset} WHERE id={target}')
        check(site.sql('SELECT download_count FROM wp_aperture_releases WHERE id=1')=='0',
              'AUTH-20 negative requests preserve the download allowance')
        for action,query in [('download_file',"SELECT derivative_rel_path FROM wp_aperture_assets WHERE asset_kind='final' AND project_id=1 ORDER BY id LIMIT 1"),
                             ('download_zip','SELECT zip_rel_path FROM wp_aperture_releases WHERE id=1')]:
            unavailable_media(site.tmp/'private'/site.sql(query),
                              lambda:submit(download,downloads,action,follow=False),action)
        final_id=site.sql("SELECT id FROM wp_aperture_assets WHERE asset_kind='final' AND project_id=1 LIMIT 1")
        refused=invited.get(portal+'&aperture_action=proof&asset='+final_id)
        check(refused.status_code==404 and refused.content==b'Request denied.','AUTH-05 invitation cannot stream a final as proof')
        for kind in ('proof','final'):
            key=site.sql("SELECT original_rel_path FROM wp_aperture_assets WHERE project_id=1 AND asset_kind='"+kind+"' LIMIT 1")
            for session,scope in [(invited,'invitation'),(download,'delivery')]:
                resp=session.get(portal+'&aperture_action=proof&asset='+key)
                check(resp.status_code in (403,404) and resp.content==b'Request denied.',
                      'AUTH-05 '+scope+' rejects original key for '+kind)
        delivery_paths(download,downloads,final_id)
        revoke_invitation(owner,detail,invited,portal,invite)
        final = submit(download,downloads,'download_file',follow=False)
        private_headers(final,'individual download')
        check(final.status_code==200 and final.headers.get('Content-Type')=='image/jpeg'
              and site.sql('SELECT download_count FROM wp_aperture_releases WHERE id=1')=='1',
              'AUTH-12/14 existing paid session spends one allowance after invitation revocation')
    return grant_id

def replacement_matrix(old):
    """Isolate release binding even if an old grant row has not been revoked."""
    grant_id, link, old_cookie = old
    site.sql(f'UPDATE wp_aperture_tokens SET revoked_at=NULL WHERE id={grant_id}')
    with device() as previous:
        previous.cookies.set('aperture_session',old_cookie)
        denial(previous.get(site.base+'/?aperture=portal'),'AUTH-08 Release 1 session cannot access Release 2','no_valid_session')
        denial(post_portal(previous,'continue','download',token=httpx.URL(link).params['token']),
               'AUTH-08 Release 1 bearer cannot exchange for Release 2','invalid_grant')
    site.sql(f'UPDATE wp_aperture_tokens SET revoked_at=UTC_TIMESTAMP() WHERE id={grant_id}')

def delivery_matrix(owner, admin, php):
    """Exercise the exclusive shared-host ceiling using a disposable five-final gallery."""
    submit(owner,owner.get(admin+'aperture-project-new'),'aperture_create_project',
           {'title':'Delivery preview','client_name':'ZIP Test','client_email':'zip@example.org',
            'payment_required':'0','base_price':'0.00','included_count':'5'})
    pid = int(site.sql("SELECT id FROM wp_aperture_projects WHERE title='Delivery preview'"))
    detail = admin+f'aperture-projects&project_id={pid}&tab='
    small = io.BytesIO()
    Image.new('RGB',(640,480),'navy').save(small,'JPEG')
    files = [('assets[]',(f'p{i}.jpg',small.getvalue(),'image/jpeg')) for i in range(5)]
    submit(owner,owner.get(detail+'proofs'),'aperture_upload_assets',files=files)
    ids = list(map(int,site.sql(f"SELECT id FROM wp_aperture_assets WHERE project_id={pid} ORDER BY id").splitlines()))
    check(len(ids)==5,'Five proofs for the ZIP boundary fixture')
    site.sql("INSERT INTO wp_aperture_approvals (project_id,proofing_revision,selected_asset_ids_json,selected_count,"
             f"total_price_cents,currency,approved_at) VALUES ({pid},1,'{json.dumps(ids)}',5,0,'USD',UTC_TIMESTAMP());"
             f"UPDATE wp_aperture_projects SET status='approved' WHERE id={pid}")
    page = owner.get(detail+'finals')
    for proof, name in zip(ids,['same.jpg','same.jpg','same-2.jpg','Same.jpg','other.jpg']):
        form = soup(page).xpath(f'//form[.//input[@name="parent_asset_id" and @value="{proof}"]]')[0]
        fields = {i.get('name'):i.get('value','') for i in form.xpath('.//input[@type="hidden"]')}
        owner.post(form.get('action'),headers={'Origin':site.base},data=fields,
                   files={'assets[]':(name,small.getvalue(),'image/jpeg')})
    finals = f"FROM wp_aperture_assets WHERE project_id={pid} AND asset_kind='final'"
    keys = site.sql('SELECT derivative_rel_path '+finals+' ORDER BY id').splitlines()
    check(len(keys)==5, 'Five matched finals for ZIP boundary fixture')
    original = [(site.tmp/'private'/key).read_bytes() for key in keys]
    ceiling = 12*1024**2
    probe = r"""require 'wp-load.php';
$id = """+str(pid)+r""";
$rows = $GLOBALS['wpdb']->get_results("SELECT derivative_rel_path FROM wp_aperture_assets WHERE project_id=$id AND asset_kind='final' ORDER BY id");
$entries = [];
foreach ($rows as $i => $row) {
    $file = \ApertureCore\Media::open_private_file($id,'finals',$row->derivative_rel_path);
    $entries[] = ['derivative_rel_path'=>$row->derivative_rel_path, 'archive_entry_name'=>"fixture-$i.jpg", 'byte_size'=>$file['size'], 'mime_type'=>'image/jpeg'];
}
$result = \ApertureCore\Media::build_release_zip($id,1,$entries);
if (is_wp_error($result)) exit($result->get_error_code());
wp_delete_file($result['handle']->getPathname());
echo 'accepted';
"""
    def resize(total):
        extra = total - sum(map(len, original))
        data = list(original)
        # Embed valid JPEG padding segments for the synthetic archive-size fixture.
        each, remainder = divmod(extra, len(keys))
        for i, (key, photo) in enumerate(zip(keys, original)):
            padding = bytearray()
            left = each + (i < remainder)
            while left:
                frame = min(left, 65537)
                if 0 < left - frame < 4:
                    frame -= 4
                padding += b'\xff\xef' + (frame-2).to_bytes(2,'big') + b'\0'*(frame-4)
                left -= frame
            data[i] = photo[:2] + padding + photo[2:]
            (site.tmp/'private'/key).write_bytes(data[i])
        return data
    php("require 'wp-load.php'; $s=get_option('aperture_core_settings'); $s['max_zip_mb']=512; update_option('aperture_core_settings',$s);")
    check('Under 12 MiB' in owner.get(admin+'aperture-settings').text
          and not soup(owner.get(admin+'aperture-settings')).xpath('//input[@name="max_zip_mb"]'),
          'Legacy archive option is retired in Settings')
    for total in (ceiling, ceiling+1):
        resize(total)
        blocked = owner.get(detail+'release')
        check(not soup(blocked).xpath('//input[@name="plan_hash"]')
              and soup(blocked).xpath('//input[@value="aperture_fulfill_manually"]')
              and php(probe)=='zip_budget_exceeded',
              f'ZIP input {total} refused before staging; partial or oversized work can be handled manually')
    resize(ceiling-1)
    page = owner.get(detail+'release')
    refused = submit(owner,page,'aperture_release_project',follow=False)
    archives = site.tmp/'private'/'archives'/f'p{pid}'
    check('zip_budget_exceeded' in refused.headers.get('location','') and not list(archives.glob('*'))
          and site.sql(f'SELECT COUNT(*) FROM wp_aperture_releases WHERE project_id={pid}')=='0',
          'ZIP overhead crosses the ceiling, cleans up staging and issues no release')
    data = resize(ceiling-4096)
    # Keep the synthetic derivative lengths consistent for the final file inventory.
    for key, photo in zip(keys, data):
        site.sql(f"UPDATE wp_aperture_assets SET byte_size={len(photo)} WHERE project_id={pid} AND derivative_rel_path='{key}'")
    page = owner.get(detail+'release')
    names = soup(page).xpath('//*[@class="ap-archive-name"]/text()')
    check(names==['same.jpg','same-2.jpg','same-2-2.jpg','Same-3.jpg','other.jpg'],
          'Preview disambiguates duplicate, pre-suffixed and mixed-case filenames in approval order')
    reply = submit(owner,page,'aperture_release_project',follow=False)
    link = soup(reply).xpath('//textarea[@id="client-link"]/text()')[0]
    releases = f'FROM wp_aperture_releases WHERE project_id={pid}'
    manifest = json.loads(site.sql('SELECT manifest_json '+releases))
    with device() as recipient:
        hub = submit(recipient,recipient.get(link),'continue')
        response = submit(recipient,hub,'download_zip')
    with ZipFile(io.BytesIO(response.content)) as archive:
        check(len(response.content)<ceiling and archive.namelist()==names==[i['archive_entry_name'] for i in manifest]
              and all(i.compress_type==0 and archive.read(i)==photo for i,photo in zip(archive.infolist(),data)),
              'Under-limit CM_STORE ZIP downloads with exact reviewed JPEG bytes')
    active = owner.get(detail+'release')
    prior = site.sql('SELECT expires_at '+releases)
    site.sql(f'UPDATE wp_aperture_releases SET download_count=max_downloads WHERE project_id={pid}')
    exhausted = owner.get(detail+'release')
    refused = submit(owner,active,'aperture_manage_release',{'extend_days':'2'},op='extend',follow=False)
    check('Exhausted' in exhausted.text and 'value="extend"' not in exhausted.text and 'value="revoke"' in exhausted.text
          and 'value="aperture_release_project"' not in exhausted.text and 'err_blocked' in refused.headers.get('location','')
          and site.sql('SELECT expires_at '+releases)==prior, 'Exhausted delivery cannot be extended or silently replaced')
    site.sql(f'UPDATE wp_aperture_releases SET expires_at=UTC_TIMESTAMP() WHERE project_id={pid}')
    check('<strong>Expired</strong>' in owner.get(detail+'release').text,'Expiry takes precedence over exhaustion')
    site.sql(f'UPDATE wp_aperture_releases SET revoked_at=UTC_TIMESTAMP() WHERE project_id={pid}')
    check('<strong>Revoked</strong>' in owner.get(detail+'release').text,'Revocation takes precedence over expiry')


def manual_matrix(owner, admin):
    """Verify a receipt and notification from the ordinary owner and portal forms."""
    submit(owner, owner.get(admin+'aperture-project-new'),'aperture_create_project',
           {'title':'Manual delivery','client_name':'Manual test','client_email':'manual@example.org',
            'payment_required':'1','base_price':'10.00','included_count':'2'})
    pid = int(site.sql("SELECT id FROM wp_aperture_projects WHERE title='Manual delivery'"))
    detail = admin+f'aperture-projects&project_id={pid}&tab='
    image = io.BytesIO()
    profile = ImageCms.ImageCmsProfile(ImageCms.createProfile('sRGB')).tobytes()
    exif = Image.Exif()
    exif[274] = 1
    exif[315] = 'Private photographer fixture'
    Image.new('RGB',(80,60),'navy').save(image,'JPEG',icc_profile=profile,exif=exif)
    photo = image.getvalue()
    page = owner.get(detail+'proofs')
    check('Limit per file: 8.00 MB.' in page.text and not soup(page).xpath('//input[@name="workstation_prepared"]/@checked'),
          'Prepared checkbox defaults off and reports current WordPress upload ceiling')
    fields = {'response_format':'json','upload_operation':'c0ffee001234abcd','workstation_prepared':'1'}
    files = {'assets[]':('Photo.jpg',photo,'image/jpeg')}
    first = submit(owner,page,'aperture_upload_assets',fields,files,follow=False)
    retry = submit(owner,page,'aperture_upload_assets',{**fields,'workstation_prepared':'0'},files,follow=False)
    card = first.json()['asset']
    saved = Image.open(io.BytesIO(owner.get(card['preview_url']).content))
    check(first.status_code==201 and retry.status_code==200 and retry.json()['reconciled']
          and retry.json()['asset']==card and saved.info['icc_profile']==profile and not saved.getexif()
          and saved.tobytes()==Image.open(io.BytesIO(photo)).tobytes(),
          'Prepared upload preserves pixels and ICC, strips EXIF and reconciles with the toggle off')
    rejected = submit(owner,page,'aperture_upload_assets',{**fields,'upload_operation':'c0ffee001234abce'},
                      {'assets[]':('bad.jpg',photo+b'payload','image/jpeg')},follow=False)
    check(rejected.status_code==422 and rejected.json()['code']=='prepared_jpeg_invalid',
          'Prepared upload denies trailing data with a redacted error')
    submit(owner,page,'aperture_upload_assets',{'workstation_prepared':'1'},
           {'assets[]':('photo.jpeg',photo,'image/jpeg')})
    ids = list(map(int,site.sql(f'SELECT id FROM wp_aperture_assets WHERE project_id={pid} ORDER BY id DESC').splitlines()))
    check(len(ids)==2, 'Prepared option works with the HTML form fallback')
    submit(owner,owner.get(detail+'proofs'),'aperture_publish_invite')
    link = re.search(r'http[^\s]+',last_mail()).group(0)
    site.sql("INSERT INTO wp_aperture_approvals (project_id,proofing_revision,selected_asset_ids_json,selected_count,"
             f"total_price_cents,currency,approved_at) VALUES ({pid},1,'{json.dumps(ids)}',2,1000,'USD',UTC_TIMESTAMP());"
             f"UPDATE wp_aperture_projects SET status='approved' WHERE id={pid};"
             "INSERT INTO wp_aperture_selections (project_id,proofing_revision,asset_id,is_selected,client_comment,updated_at)"
             f" VALUES ({pid},1,{ids[0]},1,'Keep this crop',UTC_TIMESTAMP())")
    action = 'aperture_fulfill_manually'
    initial = owner.get(detail+'release')
    check(action not in initial.text,'Unsettled balance hides manual fulfillment')
    submit(owner,owner.get(detail+'payments'),'aperture_record_payment',{'amount':'10.00','reason':'Fixture payment'})
    page = owner.get(detail+'release')
    check(action in page.text and 'value="aperture_release_project"' not in page.text,
          'Manual fulfillment is available with zero finals')
    post_url = site.base+'/wp-admin/admin-post.php'
    denial(owner.get(post_url+'?action='+action),'Manual fulfillment rejects GET','invalid_method',405)
    denial(submit(owner,page,action,{'approval_id':'999999'},follow=False),'Manual form binds approval','nonce_invalid')
    denial(submit(owner,page,action,{'project_id':str(pid+1)},follow=False),'Manual form binds project','nonce_invalid')
    mail_log = site.tmp/'mail.jsonl'
    before = mail_log.read_text()
    with stored_value('projects',pid,'partial_refund_hold','1'):
        blocked = submit(owner,page,action,follow=False)
        check('err_blocked' in blocked.headers.get('location','') and mail_log.read_text()==before,
              'Manual POST rechecks the refund hold under lock')
    approval = site.sql(f'SELECT id FROM wp_aperture_approvals WHERE project_id={pid}')
    receipt = ("SELECT COUNT(*) FROM wp_aperture_audit WHERE action_key='release.manual_fulfillment' "
               f"AND subject_ref='approval_{approval}' AND outcome='commit'")
    site.sql("""DELIMITER //
CREATE TRIGGER reject_manual_receipt BEFORE INSERT ON wp_aperture_audit FOR EACH ROW
BEGIN
    IF NEW.action_key='release.manual_fulfillment' AND NEW.outcome='commit' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture';
    END IF;
END//
""")
    try:
        blocked = submit(owner,page,action,follow=False)
        check('err_blocked' in blocked.headers.get('location','')
              and site.sql(f'SELECT status FROM wp_aperture_projects WHERE id={pid}')=='approved'
              and site.sql(receipt)=='0' and mail_log.read_text()==before,
              'Failed manual receipt rolls back project state and sends no email')
    finally:
        site.sql('DROP TRIGGER reject_manual_receipt')
    with device() as client:
        opened = submit(client,client.get(link),'continue')
        check(opened.status_code==200 and bool(client.cookies.get('aperture_session')),
              'Manual fixture client has an authenticated proofing session')
        if args.race_fpm:
            from studio_races import delivery_request, overlap, pool
            request = delivery_request(owner,page,action)
            with pool(site,args.race_fpm):
                replies = overlap(site,[request,request],project_id=pid)
            locations = [h.get('location','') for h,_ in replies]
        else:
            locations = [submit(owner,page,action,follow=False).headers.get('location','') for _ in range(2)]
        new_mail = mail_log.read_text()[len(before):].splitlines()
        mail = json.loads(new_mail[0])['message']
        summary = owner.get(detail+'release')
        work = soup(summary).xpath('//textarea[@id="ap-lightroom-list"]/text()')
        portal = client.get(site.base+'/?aperture=portal')
        check(sum('manual_requested' in loc for loc in locations)==1
              and sum('err_blocked' in loc for loc in locations)==1
              and site.sql(receipt)=='1' and len(new_mail)==1 and 'Keep this crop' in mail
              and 'tab=release' in mail and '/private/' not in mail,
              'Manual fulfillment commits once and sends one owner notification')
        check(work==['photo, Photo'] and 'Duplicate stem' in summary.text and 'Keep this crop' in summary.text,
              f'Manual work list follows approval order, rendered stems {work!r}')
        check('preparing your delivery' in portal.text and 'download_zip' not in portal.text,
              f'Manual client portal displays preparation state, HTTP {portal.status_code}')
        check(site.sql(f"SELECT COUNT(*) FROM wp_aperture_tokens WHERE project_id={pid} AND purpose='download'")=='0'
              and site.sql(f'SELECT COUNT(*) FROM wp_aperture_releases WHERE project_id={pid}')=='0',
              'Manual fulfillment creates no release or download grant')
        site.sql(f"UPDATE wp_aperture_selections SET client_comment=NULL WHERE project_id={pid}")
        check('Keep this crop' not in owner.get(detail+'release').text and len(mail_log.read_text()[len(before):].splitlines())==1,
              'Work list honors erased comments and page refresh sends no email')


def portal_matrix(owner, admin, fixture, php):
    """Use the reopened project and the staff-uploaded second proof."""
    one = admin+'aperture-projects&project_id=1'
    two = admin+'aperture-projects&project_id=2'
    portal = site.base+'/?aperture=portal'
    def publish(project):
        submit(owner,owner.get(project),'aperture_publish_invite')
        return re.search(r'http[^\s]+',last_mail()).group(0)
    def code():
        return re.search(r'\b[0-9]{6}\b',last_mail()).group()
    with fixture.open('rb') as fh:
        submit(owner,owner.get(one),'aperture_upload_assets',files={'assets[]':('new-round.jpg',fh,'image/jpeg')})
    link = publish(one)
    second = publish(two)
    asset = int(site.sql("SELECT id FROM wp_aperture_assets WHERE project_id=2 AND asset_kind='proof' LIMIT 1"))
    with device() as first, device() as a, device() as b:
        home = submit(first,first.get(link),'continue')
        check('Other studio job' not in home.text and 'new-round.jpg' in home.text,'AUTH-04 first gallery isolated after reopening')
        denial(first.get(portal+'&project_id=2'),'AUTH-04 other gallery denied','project_scope_denied')
        denial(first.get(portal+f'&aperture_action=proof&asset={asset}'),'AUTH-04 other project proof denied',status=404)
        denial(submit(first,home,'select',{'asset_id':asset,'selected':'1'},follow=False),
               'AUTH-04 foreign selection denied',status=404)
        denial(post_portal(first,'approve',project_id=2,proofing_revision=2,confirm=1),
               'AUTH-04 approval for foreign project denied','project_scope_denied')
        denial(first.get(portal+'&aperture_action=proof&asset=1'),'AUTH-06 obsolete proof refused','revision_mismatch',status=404)
        for action in ('select','approve'):
            denial(post_portal(first,action,project_id=1,proofing_revision=1,confirm=1,asset_id=1),
                   'AUTH-06 stale '+action+' form denied','revision_mismatch')
        check(site.sql('SELECT COUNT(*) FROM wp_aperture_approvals')=='1' and
              site.sql('SELECT COUNT(*) FROM wp_aperture_selections WHERE project_id=2 OR proofing_revision=2')=='0',
              'AUTH-04/06 no foreign selection or approval written')
        challenge_a = submit(a,a.get(second),'continue')
        challenge_b = submit(b,b.get(second),'continue')
        code_b = code()
        csrf_matrix(b,challenge_b,['otp_verify','otp_resend','logout'],challenge_a)
        check(all('otp_verify' in page.text and 'Other studio job' not in page.text and 'aperture_action=proof' not in page.text
                  for page in (challenge_a,challenge_b)), 'AUTH-10 two devices see only OTP prompts')
        sid_a, sid_b = session_id(a), session_id(b)
        def challenge(sid):
            owner_hash = hashlib.sha256(f'ap_otp_owner_v1|{sid}'.encode()).hexdigest()
            return int(site.sql("SELECT id FROM wp_aperture_tokens WHERE purpose='otp' "
                                f"AND csrf_hash='{owner_hash}' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1"))
        otp_a, otp_b = challenge(sid_a), challenge(sid_b)
        check(otp_a != otp_b, 'AUTH-10 challenge ownership differs by session')
        denial(a.get(portal+f'&aperture_action=proof&asset={asset}'),'AUTH-10 unverified proof access denied','otp_required')
        for action in ('select','approve','download_file','download_zip'):
            denial(post_portal(a,action),'AUTH-10 unverified '+action+' denied','otp_required')
        denial(post_portal(a,'continue',token=code_b),'AUTH-07 OTP cannot redeem an invitation','invalid_grant')
        challenge_a = submit(a,challenge_a,'otp_resend')
        code_a = code()
        new_a = challenge(sid_a)
        check(new_a != otp_a and challenge(sid_b)==otp_b and site.sql(f'SELECT revoked_at IS NOT NULL FROM wp_aperture_tokens WHERE id={otp_a}')=='1',
              'AUTH-10 resend replaces only device A challenge')
        wrong = '000000' if code_a != '000000' else '999999'
        for attempt in range(5):
            attempt_response = submit(a,challenge_a,'otp_verify',{'code':wrong},follow=False)
            if attempt<4 and attempt_response.status_code!=302:
                raise AssertionError('Unexpected OTP lockout before attempt five')
        denial(attempt_response,'AUTH-10 fifth failure locks challenge','otp_locked')
        denial(submit(a,challenge_a,'otp_verify',{'code':code_a},follow=False),
               'AUTH-10 correct code after lockout denied','otp_locked')
        check(site.sql(f'SELECT attempt_count FROM wp_aperture_tokens WHERE id={new_a}')=='5' and
              site.sql(f'SELECT attempt_count FROM wp_aperture_tokens WHERE id={otp_b}')=='0',
              'AUTH-10 attempts bounded independently')
        gallery = submit(b,challenge_b,'otp_verify',{'code':code_b})
        check('Other studio job' in gallery.text and 'Fixture portrait' not in gallery.text and
              site.sql(f'SELECT consumed_at IS NOT NULL FROM wp_aperture_tokens WHERE id={otp_b}')=='1',
              'AUTH-10 device B verifies its original code after A locks')
        denial(submit(b,challenge_b,'otp_verify',{'code':code_b},follow=False),
               'AUTH-09/10 consumed OTP cannot be replayed')
        gallery = submit(b,gallery,'select',{'selected':'1'})
        submit(b,gallery,'approve',{'confirm':'1'})
        with fixture.open('rb') as fh:
            submit(owner,owner.get(two+'&tab=finals'),'aperture_upload_assets',files={'assets[]':('second.jpg',fh,'image/jpeg')})
        submit(owner,owner.get(two+'&tab=release'),'aperture_release_project',follow=False)
        rid = int(site.sql('SELECT id FROM wp_aperture_releases WHERE project_id=2'))
        denial(post_portal(first,'download_zip','download',release_id=rid),
               'AUTH-04 foreign issued ZIP rejected','project_scope_denied')
        saved = first.cookies['aperture_session']
        sid = session_id(first)
        logged_out = submit(first,home,'logout',follow=False)
        check(logged_out.status_code==302 and not first.cookies.get('aperture_session') and not first.cookies.get('aperture_csrf')
              and site.sql(f'SELECT revoked_at IS NOT NULL FROM wp_aperture_tokens WHERE id={sid}')=='1',
              'AUTH-09 logout revokes the session and clears both cookies')
        first.cookies.set('aperture_session',saved)
        denial(first.get(portal),'AUTH-09 logged-out cookie replay denied','no_valid_session')
        active = "FROM wp_aperture_tokens WHERE client_id=2 AND revoked_at IS NULL AND consumed_at IS NULL"
        check(site.sql('SELECT COUNT(DISTINCT purpose) '+active)=='4','AUTH-09 all four purposes present before privacy erasure')
        result = php("""require 'wp-load.php';$handlers=apply_filters('wp_privacy_personal_data_erasers',array());
            $result=$handlers['aperture-core']['callback']('other@example.org',1);echo (int)$result['done'].','.$result['items_retained'];""")
        check(result=='1,1', 'AUTH-09 eraser reports only the second client approval as retained')
        check(site.sql('SELECT COUNT(*) '+active)=='0' and
              site.sql('SELECT erased_at IS NOT NULL FROM wp_aperture_clients WHERE id=2')=='1',
              'AUTH-09 registered eraser revokes all four purposes and marks the client erased')
        denial(b.get(portal),'AUTH-09 erasure terminates verified device B','no_valid_session')
        denial(a.get(portal),'AUTH-09 erasure terminates pending device A','no_valid_session')

def final_match_matrix(owner, url, fixture):
    """Each batch item posts its selected proof's own form and existing nonce."""
    page = owner.get(url)
    check(len(soup(page).xpath('//section[contains(@class,"ap-final-batch")]//input[@multiple]'))==1
          and soup(page).xpath('//table[contains(@class,"ap-matches")]//td/@data-asset-id')==['0'],
          'Approved round exposes the batch picker and empty slot alongside the single-file form')
    def upload(operation, expected, **extra):
        with fixture.open('rb') as fh:
            return submit(owner,page,'aperture_upload_assets',
                          dict(response_format='json', upload_operation=operation, expected_final_id=expected, **extra),
                          files={'assets[]':('final.jpg',fh,'image/jpeg')}, follow=False)
    op = '0123abcd0123abcd'
    denial(upload(op,'0',parent_asset_id='999999'), 'Final match cannot reuse another proof nonce','nonce_invalid')
    first = upload(op,'0')
    private_headers(first,'batch final receipt')
    check(first.status_code==201 and first.json()['asset']['label']=='final.jpg' and
          site.sql("SELECT parent_asset_id FROM wp_aperture_assets WHERE asset_kind='final'")=='1',
          'Final stored under the selected approved proof')
    current = str(first.json()['asset']['id'])
    check(soup(owner.get(url)).xpath('//table[contains(@class,"ap-matches")]//td/@data-asset-id')==[current],
          'Match Finals renders the current replacement target')
    before = state()
    retry = upload(op,'0')
    check(retry.status_code==200 and retry.json()['reconciled'] and retry.json()['asset']==first.json()['asset'],
          'Retry reconciles a saved final before comparing the prior match')
    stale = upload('0123abcd0123abce','0')
    check(stale.status_code==409 and stale.json()['code']=='final_changed' and state()==before,
          'Earlier batch cannot silently replace a final matched in another tab')


def queue_matrix(owner, sessions, detail, second, post_url, nonce):
    """Run against the reopened round, after the historical approval checks."""
    from io import BytesIO
    image = BytesIO()
    Image.new('RGB', (90, 60), 'navy').save(image, 'JPEG')
    jpeg = image.getvalue()
    page = owner.get(detail+'&tab=proofs')
    form = soup(page).xpath('//form[@class="ap-upload"]')[0]
    check(form.get('data-max-bytes') == str(8*1024**2) and form.get('data-max-pixels') == '25000000',
          'Queue uses the smaller host ceiling and default Studio pixel limit')
    fields = dict(action='aperture_upload_assets', project_id='1', asset_kind='proof',
                  response_format='json', _wpnonce=nonce(page,'upload_assets'))
    def send(operation, content=jpeg, name='queue.jpg', session=owner, origin=site.base, **extra):
        data = dict(fields, upload_operation=operation)
        data.update(extra)
        return session.post(post_url, data=data, headers={'Origin':origin},
                            files={'assets[]':(name, content, 'image/jpeg')}, follow_redirects=False)
    def files():
        return {p for p in (site.tmp/'private').rglob('*') if p.is_file()}
    before = files()
    op = 'abcdef0123456701'
    for role in ('other','reader','helper'):
        denial(send(op, session=sessions[role]), 'Queue denied to '+role)
    denial(send(op, _wpnonce=''), 'Queue missing nonce', 'nonce_invalid')
    denial(send(op, _wpnonce=nonce(owner.get(second+'&tab=proofs'),'upload_assets')),
           'Queue foreign nonce', 'nonce_invalid')
    denial(send(op, origin='https://invalid.example'), 'Queue invalid origin', 'origin')
    denial(owner.get(post_url+'?action=aperture_upload_assets&response_format=json'),
           'Queue refuses GET', 'invalid_method', 405)
    denial(send(op.upper()), 'Queue rejects malformed ID', 'invalid_upload_operation')
    pos = jpeg.index(b'\xff\xc0')+5
    def dimensions(side):
        return jpeg[:pos]+side.to_bytes(2,'big')*2+jpeg[pos+4:]
    plugin = site.root/'wp-content/mu-plugins/queue-memory.php'
    plugin.write_text("<?php add_action('admin_post_aperture_upload_assets',static function(){ini_set('memory_limit','96M');},1);")
    try:
        for content, code in ((b'bad', 'disallowed_format'), (dimensions(6000),'pixel_budget'),
                              (dimensions(4000),'insufficient_memory'), (jpeg+b'0'*8388608,'size_limit')):
            response = send(op, content)
            check(response.status_code == 422 and response.json()['code']==code and str(site.tmp) not in response.text,
                  'Queue redacted rejection '+code)
    finally:
        plugin.unlink()
    check(files()==before, 'Queue denials and budget failures leave storage intact')
    first = send(op)
    private_headers(first,'queue receipt')
    asset = first.json()['asset']
    check(first.status_code==201 and not first.json()['duplicate_warning'] and
          owner.get(asset['preview_url']).content.startswith(b'\xff\xd8'), 'Queue persists a protected preview')
    retry = send(op)
    check(retry.status_code==200 and retry.json()['reconciled'] and retry.json()['asset']==asset,
          'Lost acknowledgement returns the same card')
    check(send(op, jpeg+b'x').status_code==409 and len(files()-before)==2,
          'Operation cannot be rebound to different bytes')
    for digit, content, name, kind in (('2',jpeg,'another.jpg','exact'),('3',jpeg+b'x','queue.jpg','filename')):
        result = send(op[:-1]+digit, content, name)
        check(result.status_code==201 and result.json()['duplicate_kind']==kind,
              'Intentional duplicate accepted with warning '+kind)
    if args.race_fpm:
        from studio_races import pool, overlap
        before = files()
        operation = op[:-1]+'4'
        request = (owner,post_url,dict(fields,upload_operation=operation),{'assets[]':('parallel.jpg',jpeg,'image/jpeg')})
        with pool(site,args.race_fpm):
            replies = overlap(site,[request, request])
        cards = [json.loads(body) for _,body in replies]
        check(sorted(card['reconciled'] for card in cards)==[False,True] and cards[0]['asset']==cards[1]['asset']
              and len(files()-before)==2 and site.sql("SELECT COUNT(*) FROM wp_aperture_audit WHERE "
              f"correlation_id='{operation}' AND action_key='asset.upload' AND outcome='commit'")=='1',
              'Concurrent queue retry commits one photo, one receipt and one pair of files')
    removal_matrix(owner, detail, post_url, nonce, asset['id'], files, lambda: send(op))


def removal_matrix(owner, detail, post_url, nonce, target, files, replay):
    page = owner.get(detail+'&tab=proofs')
    fields = dict(action='aperture_delete_assets', project_id='1', proofing_revision='2',
                  _wpnonce=nonce(page,'delete_assets'))
    def remove(*ids, **extra):
        return owner.post(post_url, headers={'Origin':site.base},
                          data={**fields,'asset_ids[]':[str(i) for i in ids],**extra},follow_redirects=False)
    table = 'wp_aperture_assets'
    rows = site.sql(f"SELECT id FROM {table} WHERE project_id=1 AND proofing_revision=2 AND asset_kind='proof' ORDER BY id")
    other, protected = [int(i) for i in rows.splitlines() if int(i)!=target][:2]
    def paths(i):
        return {site.tmp/'private'/key for key in site.sql(
            f'SELECT original_rel_path,derivative_rel_path FROM {table} WHERE id={i}').split('\t')}
    expected = paths(target) | paths(other)
    before = files()
    denial(remove(target,proofing_revision='1'),'Removal nonce is round-bound','nonce_invalid')
    denial(remove(target,project_id='2'),'Removal nonce is project-bound','nonce_invalid')
    denial(remove('1bad'),'Removal rejects malformed IDs','invalid_request')
    denial(remove(*range(1,52)),'Removal caps open file pairs','invalid_request')
    def skipped(label):
        result = remove(protected)
        check('ok=0&fail=1' in result.headers.get('location','') and files()==before and
              site.sql(f'SELECT id FROM {table} WHERE id={protected}')==str(protected), label)
    site.sql('''INSERT INTO wp_aperture_approvals
        (project_id,proofing_revision,selected_asset_ids_json,selected_count,total_price_cents,currency,approved_at)
        SELECT project_id,2,selected_asset_ids_json,selected_count,total_price_cents,currency,approved_at
        FROM wp_aperture_approvals WHERE project_id=1 AND proofing_revision=1''')
    try:
        denial(remove(target),'Approval after page load blocks removal','removal_refused')
        check(files()==before, 'Late approval preserves files')
    finally:
        site.sql('DELETE FROM wp_aperture_approvals WHERE project_id=1 AND proofing_revision=2')
    original = site.sql(f'SELECT HEX(original_rel_path) FROM {table} WHERE id={protected}')
    try:
        site.sql(f"UPDATE {table} SET original_rel_path=(SELECT original_rel_path FROM "
                 f"(SELECT original_rel_path FROM {table} WHERE project_id=2 LIMIT 1) AS f) WHERE id={protected}")
        skipped('Foreign original key cannot remove either file')
    finally:
        site.sql(f"UPDATE {table} SET original_rel_path=UNHEX('{original}') WHERE id={protected}")
    releases = 'wp_aperture_releases'
    rid = site.sql(f'SELECT MIN(id) FROM {releases} WHERE project_id=1')
    old = site.sql(f'SELECT HEX(manifest_json) FROM {releases} WHERE id={rid}')
    try:
        site.sql(f"UPDATE {releases} SET manifest_json=JSON_SET(manifest_json,'$[0].proof_asset_id',{protected}) WHERE id={rid}")
        skipped('Historical release references protect a proof')
    finally:
        site.sql(f"UPDATE {releases} SET manifest_json=UNHEX('{old}') WHERE id={rid}")
    final = site.sql(f"SELECT MIN(id) FROM {table} WHERE asset_kind='final' AND project_id=1")
    parent = site.sql(f'SELECT parent_asset_id FROM {table} WHERE id={final}')
    try:
        site.sql(f'UPDATE {table} SET parent_asset_id={protected} WHERE id={final}')
        skipped('A matched final blocks proof removal')
    finally:
        site.sql(f'UPDATE {table} SET parent_asset_id={parent} WHERE id={final}')
    site.sql(f"""INSERT INTO wp_aperture_selections
        (project_id,proofing_revision,asset_id,is_selected,client_comment,updated_at)
        VALUES(1,2,{protected},0,'Please keep',UTC_TIMESTAMP())""")
    skipped('Comment on an unselected proof prevents removal')
    site.sql(f"UPDATE wp_aperture_selections SET is_selected=1,client_comment='' WHERE asset_id={protected}")
    skipped('Selected proof without a comment remains protected')
    site.sql(f"UPDATE wp_aperture_selections SET is_selected=0 WHERE asset_id={protected}")
    snapshot = state()
    site.sql("""DELIMITER //
CREATE TRIGGER reject_delete BEFORE INSERT ON wp_aperture_audit FOR EACH ROW
BEGIN IF NEW.action_key='asset.delete' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'; END IF; END//
""")
    try:
        denial(remove(target),'Removal rolls back before denial','removal_refused')
        check(files()==before and state()==snapshot, 'Failed removal receipt preserves both files and asset')
    finally:
        site.sql('DROP TRIGGER reject_delete')
    if args.race_fpm:
        from studio_races import pool, post
        marker = site.tmp/'commit-mode'
        try:
            with pool(site,args.race_fpm):
                marker.write_text('before')
                h,_ = post(site,owner,post_url,{**fields,'asset_ids[]':str(target)})
                check('removal_review' in h.get('location','') and files()==before and state()==snapshot,
                      'Uncertain removal leaves both files intact')
        finally:
            marker.unlink(missing_ok=True)
    foreign = site.sql(f'SELECT MIN(id) FROM {table} WHERE project_id=2')
    result = remove(target,other,target,protected,final,foreign)
    check('ok=2&fail=3' in result.headers.get('location','') and files()==before-expected and
          site.sql("SELECT COUNT(*) FROM wp_aperture_audit WHERE action_key='asset.delete' AND outcome='commit'")=='2',
          'Bulk removal deduplicates IDs, skips protected and foreign rows, unlinks only committed pairs')
    after = state()
    response = replay()
    check(response.status_code==409 and response.json()['code']=='asset_removed' and
          state()==after and files()==before-expected, 'Delayed upload retry cannot recreate a removed proof')
    if args.race_fpm:
        # The server committed but the connection dropped before PHP confirmed it.
        uncertain = int(site.sql(f"SELECT id FROM {table} WHERE display_label='parallel.jpg' AND project_id=1"))
        retained = paths(uncertain)
        try:
            with pool(site,args.race_fpm):
                marker.write_text('after')
                h,_ = post(site,owner,post_url,{**fields,'asset_ids[]':str(uncertain)})
                check('removal_review' in h.get('location','') and files()==before-expected
                      and not site.sql(f'SELECT id FROM {table} WHERE id={uncertain}'),
                      'Lost removal acknowledgement keeps files even after database commit')
        finally:
            marker.unlink(missing_ok=True)
        # Operator reconciliation in this disposable fixture only, after proving the row absent.
        for path in retained:
            path.unlink()
        expected |= retained
    site.sql(f'DELETE FROM wp_aperture_selections WHERE asset_id={protected}')
    remaining = paths(protected)
    check('ok=1&fail=0' in remove(protected).headers.get('location','') and files()==before-expected-remaining,
          'Single proof removal uses the same guarded action')


def admin_matrix(site, php, owner, admin, post_url, fixture, pw, old):
    """Exercise real admin-post and menu dispatch with separate WordPress sessions."""
    roles = {'other':'administrator', 'helper':'aperture_staff', 'reader':'subscriber', 'writer':'contributor'}
    users = json.loads(php("""require 'wp-load.php';
        $ids=array();
        foreach(json_decode('%s',true) as $name=>$role){
            $ids[$name]=wp_insert_user(array('user_login'=>$name,'user_pass'=>'%s','role'=>$role));
        }
        $user=get_userdata($ids['helper']);
        $user->add_cap('aperture_manage_delivery');
        update_user_meta($user->ID,'aperture_delivery_grant','1');
        echo json_encode($ids);""" % (json.dumps(roles), pw)))
    sessions = {}
    for name in roles:
        session = httpx.Client(trust_env=False,timeout=25)
        login = session.post(site.base+'/wp-login.php', data={'log':name,'pwd':pw,'wp-submit':'Log In'})
        check(login.status_code == 302 and any(k.startswith('wordpress_logged_in_') for k in session.cookies),
              'Fixture login '+roles[name])
        sessions[name] = session
    other, staff = sessions['other'], sessions['helper']
    actions = ('claim_owner onboarding_owner onboarding_identity onboarding_storage onboarding_finish '
               'save_settings create_project update_assignment upload_assets delete_assets publish_invite revoke_invite reopen_proofing '
               'record_payment clear_hold release_project manage_release fulfill_manually').split()
    registered = re.findall(r"'aperture_(\w+)'\s*=> array\( self::class, 'handle_", (source/'includes/class-admin.php').read_text())
    check(len(registered) == 18 and set(registered) == set(actions), 'AUTH-03 complete handler inventory')
    projects = admin+'aperture-projects'
    detail = projects+'&project_id=1'
    screens = [projects, detail, projects+'&action=new', admin+'aperture-project-new',
               admin+'aperture-settings', admin+'aperture-setup']
    def deny(session, action, reason='capability_denied', method='POST', origin=None, **fields):
        url = post_url+'?action=aperture_'+action if method != 'READ' else action
        response = session.request('GET' if method == 'READ' else method, url, data=fields,
                                   headers={'Origin':origin or site.base}, follow_redirects=False, timeout=25)
        if (response.status_code != (405 if reason == 'invalid_method' else 403)
                or response.content != (b'' if method == 'HEAD' else b'Request denied.')
                or 'no-store' not in response.headers.get('cache-control','')):
            raise AssertionError((action,method,response.status_code))
        reasons.append(reason)
        return response.content
    def nonce(response, action, op=None):
        for form in soup(response).xpath('//form'):
            if form.xpath('.//input[@name="action" and @value=$a]',a='aperture_'+action) and (
                    not op or form.xpath('.//input[@name="op" and @value=$o]',o=op)):
                return form.xpath('.//input[@name="_wpnonce"]/@value')[0]
        raise AssertionError('Missing nonce for '+action)
    def start():
        reasons.clear()
        return state(), int(site.sql('SELECT MAX(id) FROM wp_aperture_audit'))
    def verify(snapshot, label):
        before, last = snapshot
        events = site.sql(f"SELECT reason_code FROM wp_aperture_audit WHERE id>{last} AND outcome='deny' "
                          "AND action_key='request.denied' AND subject_ref='studio:0' ORDER BY id")
        check(events.splitlines() == reasons, f'AUTH-23 {label} audited in order ({len(reasons)} denials)')
        check(state() == before, label+' preserves all eight business tables and Studio options')
    reasons = []
    gallery = post_url+'?action=aperture_gallery_preview&project_id=1'
    snapshot = start()
    for denied in (staff,other,sessions['reader']):
        deny(denied,gallery,'assignment_denied',method='READ')
    deny(staff,'revoke_invite',project_id=1)
    deny(owner,'gallery_preview','invalid_method')
    verify(snapshot,'Read-only gallery and owner-only invitation boundaries')
    submit(owner,owner.get(detail),'aperture_update_assignment',{'assigned_staff_id':str(users['helper'])})
    gallery_preview(staff,detail,'Assigned staff')
    check('value="aperture_revoke_invite"' not in staff.get(detail).text,'Assigned staff cannot revoke an invitation')
    preview = staff.get(detail+'&tab=release')
    denial(staff.post(post_url,headers={'Origin':site.base},data={'action':'aperture_fulfill_manually','project_id':'1','approval_id':'1'}),
           'Assigned staff with delivery capability cannot request manual fulfillment','capability_denied')
    release_nonce = nonce(preview,'release_project')
    plan = soup(preview).xpath('//input[@name="plan_hash"]/@value')[0]
    check(bool(release_nonce),'AUTH-02 assigned staff with delivery grant can prepare initial release')
    yield  # Owner delivers and revokes the gallery using the original workflow.
    snapshot = start()
    deny(staff,'release_project','project_scope_denied',project_id=1,_wpnonce=release_nonce,plan_hash=plan)
    for name in ('reader','writer'):
        prior = len(reasons)
        for action in actions:
            deny(sessions[name],action)
        for url in screens:
            deny(sessions[name],url,method='READ')
        check(len(reasons)-prior == len(actions)+len(screens), 'AUTH-03 '+roles[name]+' denied all 18 actions and six screen routes')
    for method in ('GET','HEAD'):
        prior = len(reasons)
        for action in actions:
            deny(owner,action,'invalid_method',method=method)
        check(len(reasons)-prior == len(actions),'AUTH-15 '+method+' rejected across all actions')
    for url in screens:
        deny(other,url,method='READ')
    for action in actions:
        deny(other,action,project_id=1)
    deny(owner,'save_settings','origin',origin='https://foreign.example')
    check(owner.get(admin+'aperture-settings').status_code == 200,'AUTH-01 owner retains settings access')
    for action in actions[:5]:
        deny(owner,action)
    wrong = nonce(owner.get(admin+'aperture-project-new'),'create_project')
    for action in actions[5:]:
        fields = dict(project_id=1,proofing_revision=1,asset_kind='proof',release_id=1,approval_id=1,op='restore')
        deny(owner,action,'nonce_invalid',**fields)
        deny(owner,action,'nonce_invalid',_wpnonce='invalid',**fields)
        cross = nonce(owner.get(admin+'aperture-settings'),'save_settings') if action == 'create_project' else wrong
        deny(owner,action,'nonce_invalid',_wpnonce=cross,**fields)
    verify(snapshot,'AUTH-01/03/11/15 administrator, role, method and nonce gates')

    # A second project gives the SQL list and object-scoped nonces real foreign rows.
    submit(owner,owner.get(admin+'aperture-project-new'),'aperture_create_project',
           {'title':'Other studio job','client_name':'Other Client','client_email':'other@example.org','payment_required':'0','require_otp':'1'})
    listing = staff.get(projects)
    check(listing.status_code == 200 and 'Fixture portrait' in listing.text and 'Other studio job' not in listing.text,
          'AUTH-02 assigned staff list scoped to one of two projects')
    page = staff.get(detail)
    check(page.status_code == 200 and all(x not in page.text for x in
          ['aperture_update_assignment','aperture_publish_invite','aperture_record_payment','Balance:','tab=payments']),
          'AUTH-02 assigned staff detail omits owner controls and balances')
    second = projects+'&project_id=2'
    submit(owner,owner.get(second),'aperture_update_assignment',{'assigned_staff_id':str(users['helper'])})
    proof_page = staff.get(second)
    deny(staff,'delete_assets',project_id=2,proofing_revision=1)
    check('aperture_delete_assets' not in proof_page.text,'Assigned staff have no proof removal controls')
    proof_nonce = nonce(proof_page,'upload_assets')
    final_page = staff.get(detail+'&tab=finals')
    final_nonce = nonce(final_page,'upload_assets')
    restore = nonce(owner.get(detail+'&tab=release'),'manage_release','restore')
    snapshot = start()
    for action in ('save_settings','create_project','update_assignment','publish_invite','revoke_invite','reopen_proofing','record_payment','clear_hold'):
        deny(staff,action,project_id=1)
    deny(staff,'manage_release',project_id=1,release_id=1,op='restore')
    deny(owner,'manage_release',project_id=1,release_id=1,op='unknown',_wpnonce=restore)
    for op, rid in [('extend',1),('restore',2)]:
        deny(owner,'manage_release','nonce_invalid',project_id=1,release_id=rid,op=op,_wpnonce=restore)
    for url in screens[2:]+[detail+'&tab=payments']:
        deny(staff,url,method='READ')
    deny(staff,projects+'&project_id=999999','assignment_denied',method='READ')
    deny(owner,projects+'&project_id=999999','project_scope_denied',method='READ')
    deny(staff,'upload_assets','nonce_invalid',project_id=1,asset_kind='proof',_wpnonce=proof_nonce)
    deny(staff,'upload_assets','nonce_invalid',project_id=1,asset_kind='final',parent_asset_id=2,_wpnonce=final_nonce)
    verify(snapshot,'AUTH-02/11 assignment, payment, restoration and object binding')
    for kind, response, pid in [('final',final_page,1),('proof',proof_page,2)]:
        count = int(site.sql(f"SELECT COUNT(*) FROM wp_aperture_assets WHERE project_id={pid} AND asset_kind='"+kind+"'"))
        with fixture.open('rb') as fh:
            submit(staff,response,'aperture_upload_assets',files={'assets[]':('staff.jpg',fh,'image/jpeg')})
        check(int(site.sql(f"SELECT COUNT(*) FROM wp_aperture_assets WHERE project_id={pid} AND asset_kind='"+kind+"'")) == count+1,
              'AUTH-02 assigned staff uploads '+kind)
    # Read the actual preview URLs from the photographer's project screens.
    snapshot = start()
    grid = soup(page).xpath('//article//a[@class="ap-preview"]')
    pair = soup(final_page).xpath('//table//a[@class="ap-preview"]')
    check(len(pair) == 2 and pair[0].get('href') in {a.get('href') for a in grid},
          'Preview grid and matched pair share the approved proof')
    urls = []
    for kind, link in zip(('proof','final'), pair):
        url = link.get('href')
        urls.append(url)
        params = httpx.URL(url).params
        asset_id = int(params['asset_id'])
        image = link.xpath('./img')[0]
        check(set(params)=={'action','project_id','asset_id'} and params['action']=='aperture_admin_preview'
              and params['project_id']=='1' and image.get('src')==url
              and image.get('loading')=='lazy' and image.get('decoding')=='async'
              and all(int(image.get(k))>0 for k in ('width','height')), 'Private dimensioned '+kind+' preview')
        key = site.sql(f"SELECT derivative_rel_path FROM wp_aperture_assets WHERE id={asset_id} AND project_id=1 AND asset_kind='{kind}'")
        expected = (site.tmp/'private'/key).read_bytes()
        for role, session in [('owner',owner),('assigned staff',staff)]:
            response = session.get(url)
            check(response.status_code==200 and response.headers['content-type']=='image/jpeg'
                  and response.content==expected, 'AUTH-01/02 '+role+' sees exact '+kind+' derivative')
            private_headers(response,role+' '+kind+' preview')
        head = staff.head(url)
        check(head.status_code==200 and not head.content and int(head.headers['content-length'])==len(expected)
              and head.headers['content-type']=='image/jpeg', 'HEAD checks '+kind+' without streaming')
        private_headers(head,kind+' preview HEAD')
        with device() as guest:
            for role, session, reason in [('guest',guest,'authentication'),('other administrator',other,'assignment_denied'),
                                          ('subscriber',sessions['reader'],'assignment_denied')]:
                denial(session.get(url,follow_redirects=False), role+' cannot preview '+kind, reason)
                reasons.append(reason)
        wrong = url.replace('project_id=1','project_id=2')
        denial(owner.get(wrong),'AUTH-04 mismatched project and '+kind,'asset_scope_denied',404)
        reasons.append('asset_scope_denied')
        for field, value, reason in [
            ('derivative_rel_path',site.sql(f'SELECT original_rel_path FROM wp_aperture_assets WHERE id={asset_id}'),'storage_containment_denied'),
            ('derivative_rel_path',site.sql("SELECT derivative_rel_path FROM wp_aperture_assets WHERE project_id=2 AND asset_kind='proof' LIMIT 1"),'storage_containment_denied'),
            ('asset_kind','final' if kind=='proof' else 'proof','storage_containment_denied'),
            ('proofing_revision','9999','asset_scope_denied')]:
            with stored_value('assets',asset_id,field,value):
                denial(owner.get(url),'AUTH-05/18 '+kind+' rejects '+field+' mismatch',reason,404)
                reasons.append(reason)
    invalid = owner.post(urls[0],follow_redirects=False)
    denial(invalid,'AUTH-15 preview refuses POST','invalid_method',405)
    reasons.append('invalid_method')
    check(invalid.headers.get('allow')=='GET, HEAD','Preview advertises read methods only')
    verify(snapshot,'Admin previews')
    submit(owner,owner.get(detail),'aperture_update_assignment',{'assigned_staff_id':'0'})
    submit(owner,owner.get(second),'aperture_update_assignment',{'assigned_staff_id':'0'})
    snapshot = start()
    for kind, url in zip(('proof','final'),urls):
        check(deny(staff,url,'assignment_denied',method='READ') == b'Request denied.',
              'AUTH-02 removing assignment denies cached '+kind+' URL')
    check(staff.head(urls[0]).status_code==403,'Unassignment blocks preview HEAD')
    reasons.append('assignment_denied')
    deny(staff,detail,'assignment_denied',method='READ')
    deny(staff,'upload_assets','assignment_denied',project_id=2,asset_kind='proof',_wpnonce=proof_nonce)
    verify(snapshot,'AUTH-02 unassignment invalidates access even with a valid nonce')
    if args.race_fpm:
        from studio_races import dual_issue
        restored = dual_issue(site, args.race_fpm, owner, owner.get(detail+'&tab=release'), True)
    else:
        restored = submit(owner,owner.get(detail+'&tab=release'),'aperture_manage_release',op='restore',follow=False)
    fresh = issued_link(owner,restored,detail+'&tab=release','restoration')
    check(fresh!=old[1] and owner.get(fresh).status_code==200,'AUTH-22 restored grant opens a new landing')
    check(site.sql("SELECT COUNT(*),SUM(revoked_at IS NULL) FROM wp_aperture_releases WHERE project_id=1") == '2\t1',
          'AUTH-01 owner restores access with a fresh release and preserves revocation')
    submit(owner,owner.get(admin+'aperture-settings'),'aperture_save_settings',{'watermark_text':'UPDATED'})
    check('UPDATED' in site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_core_settings'"),
          'AUTH-01 owner can update settings')
    replacement_matrix(old)
    expiry = "SELECT expires_at FROM wp_aperture_releases WHERE project_id=1 AND revoked_at IS NULL"
    prior_expiry = site.sql(expiry)
    submit(owner,owner.get(detail+'&tab=release'),'aperture_manage_release',{'extend_days':'2'},op='extend')
    check(site.sql(expiry) > prior_expiry, 'AUTH-01 owner extends the restored release')
    payment_url = detail+'&tab=payments'
    submit(owner,owner.get(payment_url),'aperture_record_payment',
           {'entry_type':'refund_partial','amount':'1.00','reason':'Test hold'})
    hold = 'SELECT partial_refund_hold FROM wp_aperture_projects WHERE id=1'
    check(site.sql(hold) == '1','AUTH-01 partial refund creates hold')
    if args.race_fpm:
        from studio_races import require
        held_expiry = site.sql(expiry)
        delivery = device()
        hub = submit(delivery, delivery.get(fresh), 'continue')
        download = submit(delivery, hub, 'download_zip')
        require(download.headers.get('content-type')=='application/zip',
                'existing ZIP remains downloadable during a partial hold')
        submit(owner,owner.get(detail+'&tab=release'),'aperture_manage_release',{'extend_days':'2'},op='extend')
        require(site.sql(expiry)==held_expiry, 'extension blocked during partial hold')
    submit(owner,owner.get(payment_url),'aperture_clear_hold')
    check(site.sql(hold) == '0','AUTH-01 owner clears the hold')
    if args.race_fpm:
        from studio_races import refund_delivery
        refund_delivery(site, args.race_fpm, owner, payment_url)
        require(submit(delivery, hub, 'download_zip', follow=False).status_code==403,
                'full refund immediately denies existing delivery session')
        delivery.close()
        # Re-establish live delivery for the unchanged reopen regression.
        submit(owner,owner.get(payment_url),'aperture_record_payment',{'amount':'50.00','reason':'Fixture resettled'})
        from studio_races import release_faults
        release_faults(site, args.race_fpm, owner, owner.get(detail+'&tab=release'))
        require(bool(site.sql(expiry)), 'reopen fixture has an active release')
        from studio_races import upload_faults
        upload_faults(site, args.race_fpm, owner, detail, fixture)
    else:
        submit(owner,owner.get(detail+'&tab=selections'),'aperture_reopen_proofing')
    check(site.sql('SELECT proofing_revision FROM wp_aperture_projects WHERE id=1') == '2'
          and site.sql(expiry) == '', 'AUTH-01 owner reopens proofing and retires the previous release')
    queue_matrix(owner, sessions, detail, second, post_url, nonce)
    for session in sessions.values():
        session.close()

with tempfile.TemporaryDirectory(prefix='ap-studio-') as temp:
    site=Site(Path(temp),source,args.mysql,False)
    cmd=['--no-defaults','--datadir='+temp+'/data']
    if args.db_basedir:
        cmd.append('--basedir='+str(args.db_basedir))
    if args.mysql:
        daemon='mysqld'
        cmd+=['--mysqlx=OFF','--secure-file-priv=NULL']
        if args.db_basedir:
            cmd.append('--lc-messages-dir='+str(args.db_basedir/'share/mysql'))
        execute(daemon,*cmd,'--initialize',stderr=sp.DEVNULL)
    else:
        daemon='mariadbd'
        execute('mariadb-install-db',*cmd,'--skip-test-db')
    with background([daemon,*cmd,'--socket='+temp+'/db.sock','--bind-address=127.0.0.1','--skip-name-resolve','--port='+str(site.db_port),'--init-file='+str(site.init),'--pid-file='+temp+'/db.pid'],site.tmp/'db.log') as db:
        wait_ready(db,lambda:execute(site.cli,*site.client,'-BN','-e','SELECT 1',stderr=sp.DEVNULL)=='1')
        site.install(args.wordpress)
        for path in (site.root/'wp-content/mu-plugins').glob('*.php'): path.unlink()
        plugin=site.root/'wp-content/plugins/aperture-core'
        if args.package:
            expected = {'aperture-core/'+p.relative_to(source).as_posix():p.read_bytes()
                        for p in source.rglob('*') if p.is_file() and p.name != 'README.md' and not p.name.startswith('.')}
            with ZipFile(args.package) as package:
                if (sorted(package.namelist()) != sorted(expected)
                        or any(package.read(n) != data for n,data in expected.items())):
                    raise ValueError('Package differs from the Studio source inventory')
                package.extractall(plugin.parent)
        else:
            shutil.copytree(source,plugin)
        pw=secrets.token_hex(18)
        def php(code,*options):return execute('php','-d',MAIL_SINK,*options,'-r',code,cwd=site.root)
        out=php("define('WP_INSTALLING',true);require 'wp-load.php';require_once ABSPATH.'wp-admin/includes/upgrade.php';wp_install('Test','tester','tester@example.org',false,'','"+pw+"');")
        activation="require 'wp-load.php';require_once ABSPATH.'wp-admin/includes/plugin.php';wp_set_current_user(1);$r=activate_plugin('aperture-core/aperture.php');echo is_wp_error($r)?$r->get_error_message():'ACTIVE';"
        if args.unsupported_php:
            def unsupported(code):
                return execute(str(args.unsupported_php.resolve()),'-r',code,cwd=site.root)
            check(unsupported('echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')=='8.3','Negative fixture uses PHP 8.3')
            check('8.4' in unsupported(activation),'WordPress refuses activation on PHP 8.3')
            runtime = r"require 'wp-load.php';require 'wp-content/plugins/aperture-core/aperture.php';echo implode(' ', \ApertureCore\environment_errors());"
            check('requires PHP 8.4.0' in unsupported(runtime),'Runtime rejects PHP 8.3 independently of the plugin header')
        for function in ('imagestring','imagecreatefromjpeg','imagepng'):
            check('requires GD' in php(activation,'-d','disable_functions='+function),'Unavailable renderer function blocks activation: '+function)
        check(php(activation,'-d','disable_functions=imagejpeg')!='ACTIVE','Missing GD JPEG encoder blocks activation')
        check(site.sql("SHOW TABLES LIKE 'wp_aperture_%'")=='','Codec failure writes no Studio tables')
        # Legacy schema fixture: populated shared tables, exclusive table and version/owner markers.
        site.sql("CREATE TABLE wp_aperture_clients (id BIGINT UNSIGNED PRIMARY KEY,name VARCHAR(191),email VARCHAR(254),version BIGINT UNSIGNED); INSERT INTO wp_aperture_clients VALUES (17,'Legacy client','fixture@example.org',1); CREATE TABLE wp_aperture_projects (id BIGINT UNSIGNED PRIMARY KEY,client_id BIGINT UNSIGNED,title VARCHAR(191),lifecycle VARCHAR(24),version BIGINT UNSIGNED); INSERT INTO wp_aperture_projects VALUES (23,17,'Legacy project','draft',1); CREATE TABLE wp_aperture_project_members (id BIGINT UNSIGNED PRIMARY KEY,project_id BIGINT UNSIGNED,user_id BIGINT UNSIGNED); INSERT INTO wp_aperture_project_members VALUES (31,23,1); INSERT INTO wp_options (option_name,option_value,autoload) VALUES ('aperture_schema_version','2','no'),('aperture_owner_id','1','no'),('aperture_core_confirm_uninstall_purge','yes','no')")
        def legacy_snapshot():
            return tuple(site.sql(q) for q in (
                "SHOW TABLES LIKE 'wp_aperture_%'",
                "SHOW CREATE TABLE wp_aperture_clients",
                "SHOW CREATE TABLE wp_aperture_projects",
                "SHOW CREATE TABLE wp_aperture_project_members",
                "SELECT * FROM wp_aperture_clients",
                "SELECT * FROM wp_aperture_projects",
                "SELECT * FROM wp_aperture_project_members",
                "SELECT option_name,option_value FROM wp_options WHERE option_name LIKE 'aperture%' ORDER BY option_name",
                "SELECT meta_key,meta_value FROM wp_usermeta WHERE meta_key='wp_capabilities' ORDER BY user_id",
                "SELECT option_value FROM wp_options WHERE option_name='wp_user_roles'",
            ))
        old_root=site.tmp/'legacy-private'
        (old_root/'originals').mkdir(parents=True)
        sentinel=old_root/'originals'/'legacy.txt'
        sentinel.write_bytes(b'synthetic legacy media')
        php("require 'wp-load.php';update_option('aperture_core_settings',array('storage_root'=>"+repr(str(old_root))+"));")
        before=legacy_snapshot()
        out=php(activation)
        check(out!='ACTIVE' and 'schema is unavailable or incompatible' in out,'Legacy activation refused')
        check(legacy_snapshot()==before,'Legacy tables, rows, plugin options, roles and capabilities unchanged by activation')
        php("require 'wp-load.php';update_option('active_plugins',array('aperture-core/aperture.php'));")
        hooks="require 'wp-load.php';echo (false===has_action('template_redirect',array(\\ApertureCore\\Portal::class,'dispatch')) && false===has_action('admin_post_aperture_create_project') && false===has_action('aperture_core_daily_maintenance'))?'PAUSED':'UNSAFE';"
        out=php(hooks)
        check(out=='PAUSED','Legacy active runtime registers no portal, mutation or cron handlers: '+repr(out))
        php("require 'wp-load.php';define('WP_UNINSTALL_PLUGIN','aperture-core/aperture.php');require 'wp-content/plugins/aperture-core/uninstall.php';")
        check(legacy_snapshot()==before and sentinel.read_bytes()==b'synthetic legacy media','Legacy forced purge preserves all sampled data, permissions and storage')
        # Remove only this disposable fixture and restore the activation test state.
        php("require 'wp-load.php';update_option('active_plugins',array());")
        site.sql("DROP TABLE wp_aperture_clients,wp_aperture_projects,wp_aperture_project_members; DELETE FROM wp_options WHERE option_name IN ('aperture_schema_version','aperture_owner_id','aperture_core_confirm_uninstall_purge','aperture_core_settings')")
        # Unknown shared table even without version or exclusive artifacts.
        site.sql("CREATE TABLE wp_aperture_clients (id BIGINT UNSIGNED PRIMARY KEY,name VARCHAR(191)); INSERT INTO wp_aperture_clients VALUES (17,'Legacy client')")
        check(php(activation)!='ACTIVE' and site.sql("SELECT name FROM wp_aperture_clients WHERE id=17")=='Legacy client','Unmarked shared table refused without mutation')
        site.sql("DROP TABLE wp_aperture_clients")
        # Force an actual partial DDL failure with the disposable DB user.
        site.sql("REVOKE CREATE ON studio.* FROM 'fixture'@'127.0.0.1'",False)
        check(php(activation)!='ACTIVE','Denied DDL cannot report successful activation')
        check(site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_core_schema_version'")=='','DDL failure leaves version unset')
        check(site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_core_install_pending'")=='1.0.0','DDL failure records pending marker')
        site.sql("GRANT CREATE ON studio.* TO 'fixture'@'127.0.0.1'",False)
        check(php(activation)!='ACTIVE','Interrupted install refuses automatic retry')
        site.sql("DELETE FROM wp_options WHERE option_name='aperture_core_install_pending'")
        out=php(activation)
        check(out=='ACTIVE','Native clean activation: '+out)
        check(len(site.sql("SHOW TABLES LIKE 'wp_aperture_%'").splitlines())==9,'Nine plugin tables created')
        check(site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_core_schema_version'")=='1.0.0','Schema marker written')
        check(php("require 'wp-load.php';echo \\ApertureCore\\Schema::inspect_compatibility();")=='current','All nine table definitions and indexes verified')
        check(site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_core_install_pending'")=='','Pending marker cleared after completion')
        # Simulate interruption after version persistence and before pending marker removal.
        site.sql("INSERT INTO wp_options (option_name,option_value,autoload) VALUES ('aperture_core_install_pending','1.0.0','no'),('aperture_core_confirm_uninstall_purge','yes','no')")
        check(php(hooks)=='PAUSED','Pending marker overrides a matching schema version')
        purge="require 'wp-load.php';define('WP_UNINSTALL_PLUGIN','aperture-core/aperture.php');require 'wp-content/plugins/aperture-core/uninstall.php';"
        php(purge)
        check(len(site.sql("SHOW TABLES LIKE 'wp_aperture_%'").splitlines())==9 and site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_core_install_pending'")=='1.0.0','Pending install blocks purge and preserves marker')
        site.sql("DELETE FROM wp_options WHERE option_name IN ('aperture_core_install_pending','aperture_core_confirm_uninstall_purge')")
        # Remove one required unique index and ensure boot and activation fail closed.
        site.sql("ALTER TABLE wp_aperture_approvals DROP INDEX uniq_proj_rev")
        check(php(hooks)=='PAUSED','Drifted index prevents active runtime registration')
        check(php("require 'wp-load.php';$r=\\ApertureCore\\Schema::install();echo is_wp_error($r)?$r->get_error_code():'UNSAFE';")=='schema_indexes','Drifted index prevents installation repair')
        site.sql("ALTER TABLE wp_aperture_approvals ADD UNIQUE KEY uniq_proj_rev (project_id,proofing_revision)")
        site.sql("ALTER TABLE wp_aperture_clients MODIFY client_name VARCHAR(191) NOT NULL")
        check(php(hooks)=='PAUSED','Drifted column prevents active runtime registration')
        site.sql("ALTER TABLE wp_aperture_clients MODIFY client_name VARCHAR(190) NOT NULL")
        site.sql("UPDATE wp_options SET option_value='unknown' WHERE option_name='aperture_core_schema_version'")
        check(php(hooks)=='PAUSED','Unknown version prevents active runtime registration')
        check(site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_core_schema_version'")=='unknown','Unknown version not overwritten')
        site.sql("UPDATE wp_options SET option_value='1.0.0' WHERE option_name='aperture_core_schema_version'")
        mail=site.root/'wp-content/mu-plugins/lab-mail.php'
        mail.write_text("<?php add_filter('pre_wp_mail', function($return,$atts){file_put_contents("+repr(str(site.tmp/'mail.jsonl'))+",json_encode($atts).PHP_EOL,FILE_APPEND);return true;},10,2);")
        # Observe writes even when a transient is deleted before the next request.
        cache = site.root/'wp-includes/cache.php'
        code = cache.read_text()
        probe = """
    if ( preg_match( '/ap_(inv|dl)_link_|[?&]token=[a-f0-9]{64}/', $key . ( is_string( $data ) ? $data : '' ) ) ) {
        touch( %s );
    }
""" % repr(str(site.tmp/'link-write'))
        code, hooks = re.subn(r'function wp_cache_(?:add|set|replace)\([^)]*\)\s*\{',lambda m:m[0]+probe,code)
        if hooks != 3:
            raise RuntimeError('WordPress cache probe unavailable')
        cache.write_text(code)
        # high-frequency synthetic image (not a real client photograph)
        fixture=site.tmp/'fixture.jpg'
        Image.fromarray(np.random.default_rng(420).integers(0,256,(2000,3000,3),dtype=np.uint8)).save(fixture,quality=94)
        check(fixture.stat().st_size>3*1024*1024,'Test JPEG >3 MiB: %.2f MiB'%(fixture.stat().st_size/1024**2))
        # The offline fixture blocks WordPress.org. Avoid unrelated update
        # warnings sending output before the first admin-post status header.
        php("require 'wp-load.php';foreach(array('update_core','update_plugins','update_themes') as $key){set_site_transient($key,(object)array('last_checked'=>time(),'version_checked'=>get_bloginfo('version')));}")
        if args.race_fpm:
            from studio_races import transaction_faults
            transaction_faults(site, php)
        with site.web():
            portal = site.base + '/?aperture=portal'
            post_url = site.base + '/wp-admin/admin-post.php'
            denied = "SELECT COUNT(*) FROM wp_aperture_audit WHERE outcome='deny'"
            before = int(site.sql(denied))
            with httpx.Client(trust_env=False, headers={'X-Forwarded-Proto':'https'}) as probe:
                for verb, url in [('GET', post_url+'?action=aperture_admin_preview&project_id=1&asset_id=1'),
                                  ('GET', portal), ('GET', portal+'&token=private-test'),
                                  ('GET', portal+'&aperture_action=proof'),
                                  ('POST', site.base+'/?aperture=download&aperture_action=download_zip')]:
                    response = probe.request(verb, url)
                    check(response.status_code == 403 and response.text == 'Request denied.'
                          and 'set-cookie' not in response.headers
                          and 'no-store' in response.headers['cache-control']
                          and response.headers['referrer-policy'] == 'no-referrer',
                          'HTTP blocked before private response or cookie '+verb+' '+url.split('?')[1].split('=')[-1])
                check(int(site.sql(denied)) == before+5, 'Each HTTP refusal persists a denial')
                check(site.sql("SELECT reason_code FROM wp_aperture_audit WHERE outcome='deny' ORDER BY id DESC LIMIT 5").splitlines()==['transport']*5,
                      'AUTH-16 portal, bearer, proof and ZIP HTTP transport denials')
                config = site.tmp/'transfer.php'
                config.write_text("<?php define('APERTURE_CORE_ALLOW_LOOPBACK_HTTP', true);")
                check(probe.get(portal, headers={'Host':'foreign.example'}).status_code == 403,
                      'AUTH-17 loopback opt-in rejects foreign Host')
                check(probe.post(post_url, data={'action':'aperture_create_project'}).status_code == 403 and
                      site.sql("SELECT COUNT(*) FROM wp_aperture_audit WHERE reason_code='authentication'") == '1',
                      'Anonymous admin action denied and audited')
                check(probe.head(portal).status_code == 405 and probe.get(portal+'&aperture_action=logout').status_code == 405,
                      'HEAD and mutation GET rejected')
                for headers in [{}, {'Origin':'null'}, {'Origin':'null','Sec-Fetch-Site':'same-site'},
                                {'Origin':'null','Sec-Fetch-Site':'cross-site'}, {'Origin':site.base+':123'}, {'Origin':'null','Referer':site.base+'/'},
                                {'Origin':site.base+'/'}, {'Referer':'https://foreign.example/'}]:
                    check(probe.post(portal, headers=headers).status_code == 403, 'Reject invalid request provenance '+str(headers))
                bootstrap = r"""require 'wp-load.php'; use ApertureCore\Security;
                    $_SERVER['HTTP_HOST']=substr(WP_HOME,7); $_SERVER['REMOTE_ADDR']='192.0.2.10';"""
                check(php(bootstrap+"echo (int)Security::transport_is_secure();") == '0', 'AUTH-17 reject remote peer on loopback Host')
                check(php(bootstrap+r"""
                    $_SERVER['REMOTE_ADDR']='127.0.0.1';
                    $_SERVER['HTTP_REFERER']=WP_HOME.'/gallery';
                    echo (int)Security::request_origin_is_valid();
                    $_SERVER['HTTP_ORIGIN']=WP_HOME;
                    echo (int)Security::request_origin_is_valid();
                    $_SERVER['HTTP_ORIGIN']='http://127.0.0.1';
                    echo (int)Security::request_origin_is_valid();
                    add_filter('home_url',static fn()=> 'http://127.0.0.1:80/');
                    $_SERVER['HTTP_HOST']='127.0.0.1';
                    echo (int)Security::request_origin_is_valid();
                    $_SERVER['HTTPS']='on';
                    add_filter('home_url',static fn()=> 'https://example.org:443/studio/');
                    foreach (array('https://example.org','https://example.org:443','https://example.org:8443','http://example.org') as $origin) {
                        $_SERVER['HTTP_ORIGIN']=$origin;
                        echo (int)Security::request_origin_is_valid();
                    }""") == '11011100', 'Compare scheme, host and effective port including HTTPS defaults')
                audit_log = site.tmp/'fallback.log'
                count = site.sql(denied)
                for fault in ["update_option('aperture_core_install_pending','1.0.0');",
                              r"""add_filter('query',static fn($q)=>str_starts_with($q,'INSERT INTO ' . chr(96) . 'wp_aperture_audit') ? '' : $q);"""]:
                    result = php(bootstrap+fault+"Security::deny('test_denial');",'-d','error_log='+str(audit_log))
                    check(result == 'Request denied.' and site.sql(denied) == count and
                          audit_log.read_text().count('Aperture: request denied, audit unavailable.') == 1,
                          'Paused or failed audit writes yield a generic denial and one redacted log entry')
                    audit_log.unlink()
                    site.sql("DELETE FROM wp_options WHERE option_name='aperture_core_install_pending'")
            owner=httpx.Client(trust_env=False,follow_redirects=True); owner.get(site.base+'/wp-login.php',timeout=20)
            r=owner.post(site.base+'/wp-login.php',data={'log':'tester','pwd':pw,'wp-submit':'Log In','redirect_to':site.base+'/wp-admin/','testcookie':'1'},timeout=30)
            check('/wp-admin/' in str(r.url),'Owner login')
            config.unlink()
            check(owner.post(post_url, data={'action':'aperture_onboarding_identity'}).status_code == 403,
                  'Authenticated admin HTTP mutation denied')
            check(site.sql("SELECT reason_code FROM wp_aperture_audit ORDER BY id DESC LIMIT 1")=='transport',
                  'AUTH-16 admin HTTP transport denial')
            config.write_text("<?php define('APERTURE_CORE_ALLOW_LOOPBACK_HTTP', true);")
            check(owner.get(post_url+'?action=aperture_claim_owner').status_code == 405,
                  'Admin actions require POST')
            snapshot = state()
            prior = site.sql(denied)
            site.sql("CREATE TRIGGER audit_unavailable BEFORE INSERT ON wp_aperture_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture_audit_unavailable'")
            try:
                refusal = owner.get(post_url+'?action=aperture_claim_owner',follow_redirects=False)
                foreign = owner.post(post_url,headers={'Origin':'https://foreign.example'},data={'action':'aperture_claim_owner'},follow_redirects=False)
                for response,code in [(refusal,405),(foreign,403)]:
                    check(response.status_code==code and response.content==b'Request denied.'
                          and 'no-store' in response.headers.get('cache-control','')
                          and 'set-cookie' not in response.headers,
                          'AUTH-24 database audit insert denied, generic HTTP '+str(code))
                check(site.sql(denied)==prior and state()==snapshot
                      and (site.tmp/'php.log').read_text().count('Aperture: request denied, audit unavailable.')==2,
                      'AUTH-23/24 two fallback entries and unchanged business data')
            finally:
                site.sql("DROP TRIGGER audit_unavailable")
            admin=site.base+'/wp-admin/admin.php?page='
            # Exercise the unclaimed path as well as normal activation provisioning.
            check(site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_core_owner_id'") == '1',
                  'AUTH-01 normal activation designates the installer')
            site.sql("DELETE FROM wp_options WHERE option_name='aperture_core_owner_id'")
            # The compatibility claim handler has no current UI. Generate its
            # nonce through WordPress for the logged-in fixture session only.
            fixture_hook = site.root/'wp-content/mu-plugins/claim-fixture.php'
            fixture_hook.write_text("""<?php
                add_action('admin_footer', static function () {
                    if (current_user_can('manage_options') && !get_option('aperture_core_owner_id')) {
                        wp_nonce_field('aperture_claim_owner', 'fixture_claim');
                    }
                });""")
            claim_page = owner.get(admin+'aperture-setup&step=1')
            if args.race_fpm:
                from studio_races import owner_race
                owner_race(site, args.race_fpm, php, pw, admin, post_url)
            fixture_hook.unlink()
            claim_nonce = soup(claim_page).xpath('//input[@name="fixture_claim"]/@value')[0]
            claimed = owner.post(post_url,headers={'Origin':site.base},follow_redirects=False,
                                 data={'action':'aperture_claim_owner','_wpnonce':claim_nonce})
            check(claimed.status_code == 302 and site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_core_owner_id'") == '1',
                  'AUTH-01 eligible admin can claim unowned Studio')
            site.sql("DELETE FROM wp_options WHERE option_name='aperture_core_owner_id'")
            wizard = owner.get(admin+'aperture-setup&step=1')
            def setup_nonce_checks(actions, wrong):
                before = site.sql("SELECT option_name,option_value FROM wp_options WHERE option_name LIKE 'aperture_%' ORDER BY option_name")
                audit = "SELECT COUNT(*) FROM wp_aperture_audit WHERE reason_code='nonce_invalid'"
                count = int(site.sql(audit))
                for action in actions:
                    for extra in ({},{'_wpnonce':'broken'},{'_wpnonce':wrong}):
                        response = owner.post(post_url,headers={'Origin':site.base},follow_redirects=False,
                                              data={'action':'aperture_'+action,**extra})
                        if response.status_code != 403 or response.content != b'Request denied.':
                            raise AssertionError('AUTH-11 setup nonce '+action)
                check(before == site.sql("SELECT option_name,option_value FROM wp_options WHERE option_name LIKE 'aperture_%' ORDER BY option_name")
                      and int(site.sql(audit)) == count+3*len(actions),'AUTH-11 setup nonce checks '+','.join(actions))
            wizard_nonce = soup(wizard).xpath('//form[.//input[@value="aperture_onboarding_owner"]]//input[@name="_wpnonce"]/@value')[0]
            setup_nonce_checks(['claim_owner','onboarding_owner'],soup(owner.get(site.base+'/wp-admin/profile.php')).xpath('//input[@name="_wpnonce"]/@value')[0])
            submit(owner,wizard,'aperture_onboarding_owner',{'owner_user_id':'1'})
            check(site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_core_owner_id'") == '1',
                  'AUTH-01 unclaimed setup permits initial designation')
            setup_nonce_checks(['onboarding_identity','onboarding_storage','onboarding_finish'],wizard_nonce)
            r=owner.get(admin+'aperture-setup&step=2')
            r=submit(owner,r,'aperture_onboarding_identity',{'studio_name':'Test studio','support_email':'studio@example.org','watermark_text':'TEST PROOF'})
            r=submit(owner,r,'aperture_onboarding_storage',{'storage_root':str(site.tmp/'private'),'max_upload_mb':'10'})
            check((site.tmp/'private').is_dir(),'Onboarding private root created')
            r=submit(owner,r,'aperture_onboarding_finish')
            check(site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_onboarding_complete'") in ('1','yes'),'Onboarding completes')
            r=owner.get(admin+'aperture-project-new')
            r=submit(owner,r,'aperture_create_project',{'title':'Fixture portrait','client_name':'Test Client','client_email':'client@example.org','base_price':'50.00','included_count':'1','payment_required':'1'})
            check(site.sql('SELECT COUNT(*) FROM wp_aperture_projects')=='1','Create project and client')
            pr=admin+'aperture-projects&project_id=1'
            r=owner.get(pr+'&tab=proofs')
            with fixture.open('rb') as fh:r=submit(owner,r,'aperture_upload_assets',files={'assets[]':('fixture.jpg',fh,'image/jpeg')})
            check(site.sql("SELECT COUNT(*) FROM wp_aperture_assets WHERE asset_kind='proof'")=='1','Upload and generate proof')
            path=site.sql("SELECT derivative_rel_path FROM wp_aperture_assets WHERE asset_kind='proof'")
            with Image.open(site.tmp/'private'/path) as im:check(max(im.size)==1800,'Proof derivative maximum dimension 1800px')
            gallery_preview(owner,pr,'Owner before publishing')
            submit(owner,owner.get(pr+'&tab=proofs'),'aperture_publish_invite')
            earlier = owner.get(pr)
            r=submit(owner,earlier,'aperture_publish_invite')
            stale = submit(owner,earlier,'aperture_revoke_invite',follow=False)
            check('invite_review' in stale.headers.get('location','') and
                  site.sql("SELECT COUNT(*) FROM wp_aperture_tokens WHERE purpose='invite' AND revoked_at IS NULL")=='1',
                  'Stale revoke form leaves a replacement invitation active')
            check(site.sql('SELECT status FROM wp_aperture_projects')=='proofing','Publish invitation')
            body=json.loads((site.tmp/'mail.jsonl').read_text().splitlines()[-1])['message']
            invite=re.search(r'http[^\s]+',body).group(0)
            check(issued_link(owner,r,pr+'&tab=proofs','invitation')==invite,'AUTH-22 mail matches the displayed invitation')
            client=httpx.Client(trust_env=False,follow_redirects=True)
            r=client.get(invite)
            check(not client.cookies.get('aperture_session'),'GET invitation creates no session')
            csrf_matrix(client,r,['continue'])
            client.cookies.set('aperture_csrf','obsolete',domain=httpx.URL(site.base).host,path='/')
            r=submit(client,r,'continue')
            check(not client.cookies.get('aperture_csrf') and 'aperture_csrf' not in str(r.url),
                  'AUTH-12 session issued without CSRF cookie or URL token')
            check(bool(client.cookies.get('aperture_session')),'Client exchanges invitation for session')
            proof=(soup(r).xpath('//img[contains(@src,"aperture_action=proof")]') or [None])[0]
            check(proof is not None,'Client sees proof')
            unavailable_media(site.tmp/'private'/path,lambda:client.get(proof.get('src')),'Proof')
            foreign_proof = site.tmp/'private'/'proofs/p2/foreign.jpg'
            foreign_proof.parent.mkdir(parents=True,exist_ok=True)
            foreign_proof.write_bytes(b'synthetic private proof')
            for key in ('proofs/p2/foreign.jpg',site.sql("SELECT original_rel_path FROM wp_aperture_assets WHERE id=1")):
                with stored_value('assets',1,'derivative_rel_path',key):
                    denial(client.get(proof.get('src')),'AUTH-05/18 proof rejects '+str(Path(key).parent),
                           'storage_containment_denied',404)
            foreign_proof.unlink()
            proof_response=client.get(proof.get('src'))
            private_headers(proof_response,'proof')
            check(proof_response.headers.get('Content-Type')=='image/jpeg','Authenticated proof stream')
            anon=httpx.Client(trust_env=False,follow_redirects=True)
            check(not anon.get(proof.get('src')).headers.get('Content-Type','').startswith('image/'),'Anonymous proof denied')
            r=submit(client,r,'select',{'selected':'1','comment':'Fixture approval'})
            check(site.sql('SELECT is_selected FROM wp_aperture_selections')=='1','Client selects photo')
            current = gallery_preview(owner,pr,'Owner during proofing')
            check('Fixture approval' in current.text and 'Selected' in current.text,
                  'Read-only preview includes current client comments and selections')
            csrf_matrix(client,r,['select','approve'])
            form=soup(r).xpath('//form[.//input[@value="select"]]')[0]
            payload={i.get('name'):i.get('value','') for i in form.xpath('.//input[@name]')}
            token=payload.pop('aperture_csrf')
            response=client.post(form.get('action'),headers={'Origin':site.base,'X-Aperture-CSRF':token},
                                 data={**payload,'selected':'1','comment':'Header submission'},follow_redirects=False)
            check(response.status_code==302 and site.sql('SELECT client_comment FROM wp_aperture_selections')=='Header submission',
                  'AUTH-12 valid header authorizes comment with same-origin POST')
            if args.race_fpm:
                from studio_races import approval_races
                approval_races(site, args.race_fpm, client, r)
            r=submit(client,r,'approve',{'confirm':'1'})
            check(site.sql('SELECT selected_count,total_price_cents FROM wp_aperture_approvals')=='1\t5000','Client approval snapshot and price')
            final_match_matrix(owner,pr+'&tab=finals',fixture)
            check(site.sql("SELECT COUNT(*) FROM wp_aperture_assets WHERE asset_kind='final'")=='1','Match approved proof to final')
            r=owner.get(pr+'&tab=release')
            check(not soup(r).xpath('//input[@value="aperture_release_project"]'),'Release blocked before payment')
            if args.race_fpm:
                from studio_races import financial_races
                financial_races(site, args.race_fpm, owner, pr+'&tab=payments')
            r=owner.get(pr+'&tab=payments')
            r=submit(owner,r,'aperture_record_payment',{'amount':'50.00','reason':'Fixture payment'})
            check(site.sql('SELECT amount_cents FROM wp_aperture_payments')=='5000','Record manual payment')
            r=owner.get(pr+'&tab=release')
            old = []
            matrix = admin_matrix(site, php, owner, admin, post_url, fixture, pw, old)
            next(matrix)
            root = site.tmp/'private'
            escape = site.tmp/'outside'
            escape.mkdir()
            final_path = root/site.sql("SELECT derivative_rel_path FROM wp_aperture_assets WHERE asset_kind='final' AND project_id=1")
            final_id = site.sql("SELECT id FROM wp_aperture_assets WHERE asset_kind='final' AND project_id=1")
            check(soup(r).xpath('//*[@class="ap-archive-name"]/text()')==['final.jpg'] and
                  re.fullmatch('[a-f0-9]{64}',soup(r).xpath('//input[@name="plan_hash"]/@value')[0])
                  and 'finals/p1/' not in r.text, 'Delivery preview exposes reviewed names without storage paths')
            denial(submit(owner,r,'aperture_release_project',{'plan_hash':'0'*64},follow=False),
                   'Release nonce binds the reviewed plan','nonce_invalid')
            with stored_value('assets',final_id,'display_label','changed.jpg'):
                stale = submit(owner,r,'aperture_release_project',follow=False)
                check('release_plan_stale' in stale.headers.get('location','') and not (root/'archives').exists()
                      and site.sql("SELECT COUNT(*) FROM wp_aperture_tokens WHERE purpose='download'")=='0',
                      'Stale filename requires fresh preview before staging or issuing a grant')
            prior_stat = final_path.stat()
            try:
                with final_path.open('ab') as out:
                    out.write(b'extra')
                stale = submit(owner,r,'aperture_release_project',follow=False)
                check('release_plan_stale' in stale.headers.get('location','') and not (root/'archives').exists(),
                      'Changed derivative size invalidates the reviewed release plan')
            finally:
                with final_path.open('r+b') as out:
                    out.truncate(prior_stat.st_size)
                os.utime(final_path, ns=(prior_stat.st_atime_ns, prior_stat.st_mtime_ns))
            foreign_final = root/'finals/p2/build.jpg'
            foreign_final.parent.mkdir(parents=True,exist_ok=True)
            foreign_final.write_bytes(final_path.read_bytes())
            for key in ('finals/p2/build.jpg',path):
                with stored_value('assets',final_id,'derivative_rel_path',key):
                    submit(owner,r,'aperture_release_project',follow=False)
                    check(site.sql('SELECT COUNT(*) FROM wp_aperture_releases')=='0' and not (root/'archives').exists(),
                          'AUTH-18 ZIP source rejects '+str(Path(key).parent)+' before archive creation')
            foreign_final.unlink()
            saved = final_path.with_suffix('.saved')
            final_path.rename(saved)
            try:
                final_path.symlink_to(fixture)
                submit(owner,r,'aperture_release_project',follow=False)
                check(site.sql('SELECT COUNT(*) FROM wp_aperture_releases')=='0',
                      'ZIP builder refuses a linked source before release')
            finally:
                final_path.unlink(missing_ok=True)
                saved.rename(final_path)
            archives = root/'archives'
            archives.symlink_to(escape,target_is_directory=True)
            try:
                submit(owner,r,'aperture_release_project',follow=False)
                check(not list(escape.iterdir()) and site.sql('SELECT COUNT(*) FROM wp_aperture_releases')=='0',
                      'Linked archive parent denied before directory creation')
            finally:
                archives.unlink()
            invalid = r"""require 'wp-load.php';
foreach (array('../p/file.jpg','/p/file.jpg','p//file.jpg','p/./file.jpg','p\\file.jpg',"p/\0.jpg") as $key) {
    if (!is_wp_error(\ApertureCore\Security::resolve_contained_path($key,false))) exit('accepted');
}
echo 'denied';"""
            check(php(invalid)=='denied','Invalid private write keys denied')
            bad_scope = r"""require 'wp-load.php';
foreach (array(array(0,'archives'),array(-1,'archives'),array(1,'unknown'),array(1,'originals')) as [$id,$category]) {
    $result = \ApertureCore\Security::resolve_project_path($id,$category,"$category/p$id/file.zip",false);
    if (!is_wp_error($result) || 'storage_containment_denied' !== $result->get_error_code()) exit('accepted');
}
echo 'denied';"""
            check(php(bad_scope)=='denied' and not archives.exists() and not (root/'unknown').exists(),
                  'AUTH-18 invalid project and category refused before directory creation')
            original = site.sql("SELECT original_rel_path FROM wp_aperture_assets WHERE project_id=1 AND asset_kind='proof' LIMIT 1")
            check((root/original).is_file() and php(r"require 'wp-load.php'; echo is_null(\ApertureCore\Media::open_private_file(1,'originals','"
                  +original+"')) ? 'denied' : 'accepted';")=='denied', 'AUTH-18 delivery opener rejects an existing private original')
            # Exercise the real builder with a low or unavailable host free-space reading.
            probe_zip = r"""require 'wp-load.php';
$asset = $GLOBALS['wpdb']->get_row("SELECT * FROM wp_aperture_assets WHERE project_id=1 AND asset_kind='final'");
$stage = \ApertureCore\Media::build_release_zip(1,1,[['derivative_rel_path'=>$asset->derivative_rel_path,
    'archive_entry_name'=>'fixture.jpg','byte_size'=>(int)$asset->byte_size,'mime_type'=>'image/jpeg']]);
if (is_wp_error($stage)) exit($stage->get_error_code());
echo wp_delete_file($stage['handle']->getPathname()) ? 'staged' : 'failed';"""
            check(php("namespace ApertureCore; function disk_free_space($dir){return 32*1048576;}"+probe_zip)=='zip_disk_space',
                  'ZIP input plus 32 MiB reserve required on a low-space mount')
            check(php(probe_zip,'-d','disable_functions=disk_free_space')=='staged' and not list(archives.rglob('*.tmp')),
                  'A disabled disk space probe still permits a clean file-backed archive')
            if args.race_fpm:
                from studio_races import dual_issue
                r=dual_issue(site,args.race_fpm,owner,r)
            else:
                r=submit(owner,r,'aperture_release_project',follow=False)
            check(site.sql('SELECT status FROM wp_aperture_projects')=='released','Gallery released')
            grant=issued_link(owner,r,pr+'&tab=release','delivery')
            check(bool(grant),'Download link produced')
            grant_id = grant_matrix(client,invite,grant,proof.get('src'),owner,pr)
            client.close()
            client = device()
            r=client.get(grant)
            r=submit(client,r,'continue')
            old.extend((grant_id,grant,client.cookies['aperture_session']))
            download=submit(client,r,'download_zip')
            private_headers(download,'ZIP download')
            check(download.headers.get('Content-Type')=='application/zip','Authenticated ZIP delivery')
            with ZipFile(io.BytesIO(download.content)) as z:check(z.namelist()==['final.jpg'] and z.testzip() is None,'ZIP contains exactly the approved final')
            check(site.sql("SELECT reason_code FROM wp_aperture_audit WHERE action_key='portal.download' AND outcome='commit' ORDER BY id").splitlines()
                  == ['file_transfer_started','zip_transfer_started']
                  and site.sql('SELECT download_count FROM wp_aperture_releases WHERE id=1')=='2',
                  'Only started file and ZIP transfers charge an allowance and record a start')
            if args.race_fpm:
                from studio_races import allowance_races
                allowance_races(site,args.race_fpm,owner,owner.get(pr+'&tab=release'),client,r)
            else:
                r=owner.get(pr+'&tab=release')
                r=submit(owner,r,'aperture_manage_release',op='revoke')
            check(bool(site.sql('SELECT revoked_at FROM wp_aperture_releases')),'Revoke release')
            r=client.get(site.base+'/?aperture=portal')
            check(r.status_code==403 and 'download_zip' not in r.text,'Revoked session cannot access ZIP form')
            check(not client.post(site.base+'/?aperture=download',headers={'Origin':site.base},data={'aperture_action':'download_zip'}).headers.get('Content-Type','').startswith('application/zip'),'Revoked download request denied')
            check(next(matrix, None) is None, 'Admin authorization matrix completed')
            portal_matrix(owner,admin,fixture,php)
            # The two independent delivery fixtures share the lab's loopback IP.
            # Begin their client exchanges in a fresh test rate-limit window.
            php("require 'wp-load.php'; delete_transient('ap_rl_'.substr(hash('sha256','portal_exchange|127.0.0.1'),0,32));")
            delivery_matrix(owner,admin,php)
            manual_matrix(owner,admin)
        # Re-activate after real project/asset rows have been committed.
        def studio_rows():
            return tuple(site.sql(f"SELECT * FROM wp_aperture_{table} ORDER BY id") for table in ('clients','projects','assets','approvals','payments','releases'))
        prior=studio_rows()
        php("require 'wp-load.php';require_once ABSPATH.'wp-admin/includes/plugin.php';deactivate_plugins('aperture-core/aperture.php');")
        check(php(activation)=='ACTIVE','Repeat activation succeeds')
        check(studio_rows()==prior,'Repeat activation preserves populated business records')
        print('PASS', verify_inventory(site.tmp/'private', site.sql), flush=True)
        # Exercise purge only on the disposable site, after the full lifecycle.
        site.sql("INSERT INTO wp_options (option_name,option_value,autoload) VALUES ('aperture_core_confirm_uninstall_purge','yes','no')")
        site.sql("REVOKE DROP ON studio.* FROM 'fixture'@'127.0.0.1'",False)
        php(purge)
        check(studio_rows()==prior and site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_core_schema_version'")=='1.0.0','Denied DROP preserves records and version')
        site.sql("GRANT DROP ON studio.* TO 'fixture'@'127.0.0.1'",False)
        originals=site.tmp/'private'/'originals'
        originals.rename(site.tmp/'originals-backup')
        originals.symlink_to(old_root/'originals',target_is_directory=True)
        php(purge)
        check(site.sql("SHOW TABLES LIKE 'wp_aperture_%'")=='','Confirmed purge removes verified Studio tables')
        check(sentinel.read_bytes()==b'synthetic legacy media','Purge never follows a linked media directory')
        print('Studio installation and E2E success',flush=True)
