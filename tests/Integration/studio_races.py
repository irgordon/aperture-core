"""Optional transaction checks on the disposable studio_install site only."""
from concurrent.futures import ThreadPoolExecutor
from contextlib import contextmanager
import hashlib
import json
import socket
import struct
import subprocess as sp
import time
from urllib.parse import urlencode, urlsplit

import httpx
from lxml import html
from lab import background, wait_ready


def require(ok, label):
    if not ok:
        raise AssertionError(label)
    print('RACE PASS', label, flush=True)


@contextmanager
def pool(site, fpm):
    """Two children, no public listener, no real mail. Trace only fixture IDs."""
    sock = site.tmp / 'race.sock'
    conf = site.tmp / 'race.conf'
    conf.write_text(f"""[global]
error_log = {site.tmp}/race.log
[studio]
listen = {sock}
pm = static
pm.max_children = 2
php_admin_flag[display_errors] = off
php_admin_flag[opcache.enable] = off
php_admin_value[sendmail_path] = /usr/bin/true
""")
    probe = site.root/'wp-content/mu-plugins/race.php'
    probe.write_text(r"""<?php
if (isset($_SERVER['HTTP_X_RACE'])) {
    $marker = dirname(ABSPATH).'/commit-mode';
    if (is_file($marker)) {
        $mode = file_get_contents($marker);
        add_filter('query', static function ($sql) use ($mode) {
            global $wpdb;
            static $seen = false, $dropped = false;
            if (!$dropped && (($mode==='before' && $sql==='COMMIT') ||
                ($mode==='after' && $seen && str_starts_with($sql,'SELECT CONNECTION_ID() =')))) {
                $dropped = true;
                $wpdb->close();
            }
            if ($sql==='COMMIT') $seen = true;
            return $sql;
        });
    }
    add_action('wp_loaded', static function () {
        global $wpdb;
        $id = $wpdb->get_var('SELECT CONNECTION_ID()');
        header('X-Race: '.getmypid().'/'.$id);
        if (is_admin()) {
            $user = wp_get_current_user();
            get_option('aperture_core_owner_id');
            register_shutdown_function(static function () use ($user) {
                $owner = (int) get_option('aperture_core_owner_id');
                $fresh = new WP_User($user->ID);
                $caps = array_intersect_key($fresh->caps, array_flip(array(
                    'aperture_manage_projects','aperture_manage_delivery',
                    'aperture_manage_settings','aperture_manage_payments')));
                file_put_contents(dirname(ABSPATH).'/cache-'.$user->ID, $owner.'/'.count($caps));
            });
        }
    });
    add_filter('pre_wp_mail', static function ($return) {
        global $wpdb;
        file_put_contents(dirname(ABSPATH).'/mail-phase',
            $wpdb->get_var('SELECT @ap_tx_token IS NULL').PHP_EOL, FILE_APPEND);
        return $return;
    });
}
""")
    try:
        with background([str(fpm), '-F', '-y', str(conf)], site.tmp/'pool.log') as process:
            wait_ready(process, sock.exists)
            yield
    finally:
        probe.unlink()


def post(site, session, url, data, files=None):
    """Send the same form, cookies and origin directly to a disposable FastCGI socket."""
    target = urlsplit(url)
    script = target.path if target.path != '/' else '/index.php'
    content_type = 'application/x-www-form-urlencoded'
    if files:
        request = httpx.Request('POST', url, data=data, files=files)
        body = request.read()
        content_type = request.headers['content-type']
    else:
        body = urlencode(data).encode()
    cookie = session.build_request('POST', url).headers['cookie']
    params = dict(GATEWAY_INTERFACE='CGI/1.1', SERVER_PROTOCOL='HTTP/1.1',
                  SERVER_NAME='127.0.0.1', HTTP_HOST=target.netloc, SERVER_PORT=str(site.port),
                  REMOTE_ADDR='127.0.0.1', SERVER_ADDR='127.0.0.1', REQUEST_SCHEME='http',
                  SCRIPT_FILENAME=str(site.root/script.lstrip('/')), SCRIPT_NAME=script,
                  DOCUMENT_ROOT=str(site.root), REQUEST_URI=target.path+'?'+target.query,
                  QUERY_STRING=target.query, REQUEST_METHOD='POST', CONTENT_LENGTH=str(len(body)),
                  CONTENT_TYPE=content_type, HTTP_COOKIE=cookie,
                  HTTP_ORIGIN=site.base if 'action' in data else 'null',
                  HTTP_SEC_FETCH_SITE='same-origin', HTTP_X_RACE='1')

    def length(n):
        return bytes([n]) if n < 128 else struct.pack('!I', n | 0x80000000)

    def frame(kind, value):
        return struct.pack('!BBHHBB', 1, kind, 1, len(value), 0, 0)+value

    env = b''.join(length(len(k))+length(len(v))+k.encode()+v.encode() for k, v in params.items())
    with socket.socket(socket.AF_UNIX) as conn:
        conn.settimeout(15)
        conn.connect(str(site.tmp/'race.sock'))
        conn.sendall(frame(1, struct.pack('!HB5x', 1, 0))+frame(4, env)+frame(4, b'')+
                     frame(5, body)+frame(5, b''))
        response = b''
        with conn.makefile('rb') as stream:
            while True:
                _, kind, _, size, padding, _ = struct.unpack('!BBHHBB', stream.read(8))
                content = stream.read(size)
                stream.read(padding)
                if kind == 6:
                    response += content
                if kind == 3:
                    break
    head, _, body = response.partition(b'\r\n\r\n')
    headers = httpx.Headers([v.split(b': ', 1) for v in head.splitlines() if b': ' in v])
    return headers, body


def overlap(site, requests, owner=False, delivery=False, while_blocked=None, project_id=1):
    """Hold a third connection until MariaDB reports both actual waiters."""
    key = 'ap_owner_'+hashlib.sha256(b'studio:wp_').hexdigest()[:40]
    lock = f"SELECT GET_LOCK('{key}', 1)" if owner else (
        f'START TRANSACTION; SELECT id FROM wp_aperture_projects WHERE id={project_id} FOR UPDATE')
    if delivery:
        lock = 'START TRANSACTION; SELECT id FROM wp_aperture_releases WHERE id=1 FOR UPDATE'
    waits = (f"SELECT ID FROM information_schema.PROCESSLIST WHERE STATE='User lock' AND INFO LIKE '%{key}%'"
             if owner else "SELECT trx_mysql_thread_id FROM information_schema.INNODB_TRX "
             "WHERE trx_state='LOCK WAIT'")
    with ThreadPoolExecutor(max_workers=2) as executor, sp.Popen(
            [site.cli, *site.client, '-BN', '--unbuffered', site.db],
            stdin=sp.PIPE, stdout=sp.PIPE, text=True) as blocker:
        blocker.stdin.write(lock+';\n')
        blocker.stdin.flush()
        if blocker.stdout.readline().strip() != str(1 if owner or delivery else project_id):
            raise AssertionError('barrier lock')
        jobs = []
        try:
            for n, request in enumerate(requests, 1):
                jobs.append(executor.submit(post, site, *request))
                deadline = time.monotonic()+3
                while True:
                    ids = set(site.sql(waits).splitlines())
                    if len(ids) == n:
                        break
                    if jobs[-1].done():
                        raise AssertionError(('no wait', jobs[-1].result()[0].get('status')))
                    if time.monotonic() > deadline:
                        raise AssertionError(('lock wait missing', n, ids))
                    time.sleep(.18)
            if while_blocked:
                while_blocked()
        finally:
            blocker.stdin.close()
            blocker.wait(timeout=5)
        results = [job.result() for job in jobs]
    workers = [headers['x-race'].split('/') for headers, _ in results]
    require(len({p for p, _ in workers}) == 2 and {i for _, i in workers} == ids,
            'observed blocked FPM PID/DB pairs '+str(workers))
    return results


def owner_race(site, fpm, php, pw, admin, post_url):
    users = json.loads(php("""require 'wp-load.php'; $ids=[];
        foreach (['first','second'] as $name) {
            $ids[]=wp_insert_user(['user_login'=>$name,'user_pass'=>'%s','role'=>'administrator']);
        } echo json_encode($ids);""" % pw))
    requests = []
    for uid, name, action in zip(users, ('first', 'second'), ('claim_owner', 'onboarding_owner')):
        session = httpx.Client(trust_env=False, timeout=25)
        session.post(site.base+'/wp-login.php', data={'log':name,'pwd':pw,'wp-submit':'Log In'})
        page = html.fromstring(session.get(admin+'aperture-setup&step=1').content)
        nonce = page.xpath('//input[@name="fixture_claim"]/@value' if name == 'first' else
                           '//form[.//input[@value="aperture_onboarding_owner"]]//input[@name="_wpnonce"]/@value')[0]
        requests.append((session, post_url, {'action':'aperture_'+action,'_wpnonce':nonce,'owner_user_id':uid}))
    last = site.sql('SELECT COALESCE(MAX(id),0) FROM wp_aperture_audit')
    with pool(site, fpm):
        site.sql("CREATE TRIGGER reject_caps BEFORE UPDATE ON wp_usermeta FOR EACH ROW "
                 "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'")
        try:
            headers, _ = post(site, *requests[0])
            require(headers['status'].startswith('403') and
                    site.sql("SELECT COUNT(*) FROM wp_options WHERE option_name='aperture_core_owner_id'")=='0'
                    and site.sql("SELECT outcome FROM wp_aperture_audit WHERE id>"+last)=='deny'
                    and (site.tmp/f'cache-{users[0]}').read_text()=='0/0',
                    'capability failure rolls back owner and leaves a denial')
        finally:
            site.sql('DROP TRIGGER reject_caps')
        last = site.sql('SELECT MAX(id) FROM wp_aperture_audit')
        responses = overlap(site, requests, True)
    for session, _, _ in requests:
        session.close()
    owner = site.sql("SELECT option_value FROM wp_options WHERE option_name='aperture_core_owner_id'")
    require(int(owner) in users and sorted(h['status'][:3] for h,_ in responses)==['302','403']
            and site.sql('SELECT outcome FROM wp_aperture_audit WHERE id>'+last+' ORDER BY outcome')=='commit\ndeny',
            'one owner claim, one audited 403')
    for uid in users:
        expected = '4' if str(uid)==owner else '0'
        require((site.tmp/f'cache-{uid}').read_text()==owner+'/'+expected and
                site.sql(f"SELECT meta_value FROM wp_usermeta WHERE user_id={uid} AND meta_key='wp_capabilities'").count('aperture_manage_')==int(expected),
                f'owner cache and DB agree, user {uid} has {expected} Studio capabilities')
    repair = php(r"""require 'wp-load.php';
        use ApertureCore\Security;
        $uid = Security::owner_id();
        wp_set_current_user($uid);
        $user = wp_get_current_user();
        $user->remove_cap(Security::CAP_DELIVERY);
        $ok = Security::provision_roles_and_owner($uid, 'activation');
        echo json_encode([$ok,current_user_can(Security::CAP_DELIVERY),
            Security::provision_roles_and_owner($uid, 'activation'),
            $wpdb->get_var('SELECT @ap_lock_token IS NULL')]);""")
    require(json.loads(repair)==[True,True,True,'1'] and
            site.sql("SELECT COUNT(*) FROM wp_aperture_audit WHERE reason_code='owner_repaired'")=='1',
            'same-owner repair is idempotent and refreshes current user')
    site.sql("DELETE FROM wp_options WHERE option_name='aperture_core_owner_id'")


def approval_races(site, fpm, client, page):
    def request(action):
        form = html.fromstring(page.content).xpath(f'//form[.//input[@value="{action}"]]')[0]
        fields = {i.get('name'):i.get('value','') for i in form.xpath('.//input[@name]')}
        fields.update({'confirm':'1'} if action=='approve' else {'selected':'0','comment':'late'})
        return client, form.get('action'), fields

    with pool(site, fpm):
        for opponent in ('approve','select'):
            last = site.sql('SELECT MAX(id) FROM wp_aperture_audit')
            mail = site.tmp/'mail.jsonl'
            before = len(mail.read_text().splitlines())
            replies = overlap(site, [request('approve'),request(opponent)])
            require(all(h['status'].startswith('302') for h,_ in replies) and
                    'approved' in replies[0][0]['location'] and 'err_locked' in replies[1][0]['location'],
                    'approval versus '+opponent+' redirects winner and loser')
            require(site.sql('SELECT selected_asset_ids_json FROM wp_aperture_approvals')=='[1]' and
                    site.sql('SELECT is_selected FROM wp_aperture_selections')=='1' and
                    site.sql('SELECT status FROM wp_aperture_projects')=='approved' and
                    site.sql('SELECT action_key,outcome FROM wp_aperture_audit WHERE id>'+last+' ORDER BY id')==
                    'portal.approve\tcommit\nportal.'+opponent+'\tdeny',
                    'one frozen approval and one durable denial')
            phase = site.tmp/'mail-phase'
            require(len(mail.read_text().splitlines())==before+1 and phase.read_text()=='1\n',
                    'one owner notification outside transaction')
            phase.unlink()
            if opponent == 'approve':
                site.sql("UPDATE wp_aperture_projects SET status='proofing'")
                last = site.sql('SELECT MAX(id) FROM wp_aperture_audit')
                headers, _ = post(site, *request('approve'))
                require('err_locked' in headers['location'] and
                        site.sql('SELECT outcome FROM wp_aperture_audit WHERE id>'+last)=='deny' and
                        site.sql('SELECT COUNT(*) FROM wp_aperture_approvals')=='1' and not phase.exists(),
                        'uniq_proj_rev rejects duplicate snapshot without mail')
            # Reset only the single disposable proofing fixture for the next case.
            site.sql("DELETE FROM wp_aperture_approvals; UPDATE wp_aperture_projects SET status='proofing'")

        last = site.sql('SELECT MAX(id) FROM wp_aperture_audit')
        replies = overlap(site, [request('select'), request('approve')])
        require('saved' in replies[0][0]['location'] and 'err_no_selection' in replies[1][0]['location']
                and site.sql('SELECT is_selected FROM wp_aperture_selections')=='0'
                and site.sql('SELECT COUNT(*) FROM wp_aperture_approvals')=='0'
                and site.sql('SELECT action_key,outcome FROM wp_aperture_audit WHERE id>'+last+' ORDER BY id')==
                'portal.select\tcommit\nportal.approve\tdeny' and not phase.exists(),
                'autosave first prevents stale approval and mail')
        site.sql("UPDATE wp_aperture_selections SET is_selected=1,client_comment='Header submission'")
        site.sql("""DELIMITER //
CREATE TRIGGER reject_receipt BEFORE INSERT ON wp_aperture_audit FOR EACH ROW
            BEGIN IF NEW.outcome='commit' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture';
            END IF; END//
""")
        try:
            last = site.sql('SELECT MAX(id) FROM wp_aperture_audit')
            headers, _ = post(site, *request('approve'))
            require('err_locked' in headers['location'] and
                    site.sql('SELECT outcome FROM wp_aperture_audit WHERE id>'+last)=='deny' and
                    site.sql('SELECT COUNT(*) FROM wp_aperture_approvals')=='0' and
                    site.sql('SELECT status FROM wp_aperture_projects')=='proofing' and not phase.exists(),
                    'receipt refusal rolls back approval and status before denial')
        finally:
            site.sql('DROP TRIGGER reject_receipt')


def transaction_faults(site, php):
    """Exercise wpdb's real retry path on the disposable connection only."""
    result = json.loads(php(r"""require 'wp-load.php';
        use ApertureCore\Security;
        $out = [];
        $wpdb->query('START TRANSACTION');
        $wpdb->query("INSERT INTO wp_options (option_name,option_value) VALUES ('fixture_outer','1')");
        $out[] = Security::transaction(static fn($token) => true);
        $out[] = $wpdb->get_var("SELECT option_value FROM wp_options WHERE option_name='fixture_outer'");
        $wpdb->query('ROLLBACK');
        $out[] = Security::transaction(static function ($token) {
            Security::audit('system:lab','fixture.nested','studio:1','commit','nested',$token);
            Security::transaction(static fn($other) => true);
            return true;
        });
        foreach (['insert','commit','after'] as $mode) {
            $old = $wpdb->get_var('SELECT CONNECTION_ID()');
            $seen = false;
            $filter = static function ($sql) use ($mode,&$seen) {
                global $wpdb;
                if (($mode === 'insert' && str_starts_with($sql,'INSERT INTO `wp_aperture_audit`')) ||
                    ($mode === 'commit' && $sql === 'COMMIT') ||
                    ($mode === 'after' && $seen && str_starts_with($sql,'SELECT CONNECTION_ID() ='))) {
                    // Remove the handle after query()'s ready check. WordPress reconnects and retries.
                    $wpdb->close();
                }
                if ($sql === 'COMMIT') $seen = true;
                return $sql;
            };
            add_filter('query',$filter);
            $out[] = Security::transaction(static fn($token) =>
                Security::audit('system:lab','fixture.'.$mode,'studio:1','commit','probe',$token));
            remove_filter('query',$filter);
            $out[] = $old !== $wpdb->get_var('SELECT CONNECTION_ID()');
            $out[] = $wpdb->get_var('SELECT @ap_tx_token IS NULL');
        }
        echo json_encode($out);"""))
    require(result[:3]==['rolled_back','1','rolled_back'] and
            site.sql("SELECT COUNT(*) FROM wp_options WHERE option_name='fixture_outer'")=='0',
            'foreign transaction untouched and nested work rolled back')
    require(result[3:]==['rolled_back',True,'1','uncertain',True,'1','uncertain',True,'1'] and
            site.sql("SELECT action_key FROM wp_aperture_audit WHERE action_key LIKE 'fixture.%'")=='fixture.after',
            'replayed insert blocked, connection lost before and after commit classified uncertain')


def financial_request(owner, url, kind, amount=''):
    """Each rendered form represents a separate nonce-bound operation."""
    page = html.fromstring(owner.get(url).content)
    action = 'aperture_clear_hold' if kind == 'clear' else 'aperture_record_payment'
    form = page.xpath(f'//form[.//input[@value="{action}"]]')[0]
    fields = {i.get('name'):i.get('value','') for i in form.xpath('.//input[@name]')}
    if kind != 'clear':
        fields.update(entry_type=kind, amount=amount, reason='Disposable finance fixture')
    return owner, form.get('action'), fields


def financial_races(site, fpm, owner, url):
    def ledger():
        return site.sql("SELECT COUNT(*),COALESCE(SUM(IF(entry_type='payment',amount_cents,-amount_cents)),0) "
                        "FROM wp_aperture_payments WHERE project_id=1")

    def receipts():
        return site.sql("SELECT reason_code FROM wp_aperture_audit WHERE id>"+last+" ORDER BY id").splitlines()

    def checkpoint():
        return site.sql('SELECT MAX(id) FROM wp_aperture_audit')

    def request(kind, amount=''):
        return financial_request(owner, url, kind, amount)

    hold = 'SELECT partial_refund_hold FROM wp_aperture_projects WHERE id=1'
    with pool(site, fpm):
        first = request('payment','30.00')
        last = checkpoint()
        replies = overlap(site, [first, request('payment','20.00')])
        require(all('payment_recorded' in h['location'] for h,_ in replies) and
                ledger()=='2\t5000' and receipts()==['entry_payment']*2,
                'two independent installments settle 5000 cents with two receipts')
        last = checkpoint()
        replay, _ = post(site, *first)
        require('payment_conflict' in replay['location'] and ledger()=='2\t5000'
                and receipts()==['payment_replay'], 'repeat form cannot post a second payment')
        last = checkpoint()
        site.sql("""DELIMITER //
CREATE TRIGGER fail_payment_receipt BEFORE INSERT ON wp_aperture_audit FOR EACH ROW
BEGIN IF NEW.action_key='payment.record' AND NEW.outcome='commit' THEN
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'; END IF; END//
""")
        try:
            failed, _ = post(site, *request('refund_partial','1.00'))
            require('payment_conflict' in failed['location'] and ledger()=='2\t5000'
                    and site.sql(hold)=='0' and receipts()==['payment_write_failed'],
                    'failed success receipt rolls back both ledger and hold before denial')
        finally:
            site.sql('DROP TRIGGER fail_payment_receipt')
        last = checkpoint()
        replies = overlap(site, [request('refund_full','50.00'), request('refund_full','50.00')])
        require('payment_recorded' in replies[0][0]['location'] and 'payment_conflict' in replies[1][0]['location']
                and ledger()=='3\t0' and receipts()==['entry_refund_full','refund_exceeds_balance'],
                'only one competing full refund spends the settled balance')
        post(site, *request('payment','50.00'))
        post(site, *request('refund_partial','1.00'))
        stale = request('clear')
        last = checkpoint()
        replies = overlap(site, [request('refund_partial','2.00'), stale])
        require('payment_recorded' in replies[0][0]['location'] and 'payment_conflict' in replies[1][0]['location']
                and ledger()=='6\t4700' and site.sql(hold)=='1'
                and receipts()==['entry_refund_partial','stale_financial_state'],
                'new partial refund prevents stale hold clearance')
        current = request('clear')
        stale[2]['reviewed_payment_id'] = current[2]['reviewed_payment_id']
        forged, _ = post(site, *stale)
        require(forged['status'].startswith('403') and site.sql(hold)=='1',
                'editing the reviewed ledger ID invalidates the nonce')
        cleared, _ = post(site, *current)
        require('hold_cleared' in cleared['location'] and site.sql(hold)=='0',
                'fresh review clears the current hold')
        # The serial workflow starts this temporary project with no payments.
        site.sql('DELETE FROM wp_aperture_payments WHERE project_id=1')


def refund_delivery(site, fpm, owner, url):
    """Exercise an actual restored release after the baseline partial refund."""
    def access():
        return site.sql("SELECT status, (SELECT COUNT(*) FROM wp_aperture_releases WHERE project_id=1 "
                        "AND revoked_at IS NULL), (SELECT COUNT(*) FROM wp_aperture_tokens WHERE project_id=1 "
                        "AND purpose='download' AND revoked_at IS NULL AND consumed_at IS NULL) "
                        "FROM wp_aperture_projects WHERE id=1")
    require(access()=='released\t1\t1','partial refund preserved the active release and grant')
    with pool(site, fpm):
        entry = financial_request(owner, url, 'refund_full', '49.00')
        count = 'SELECT COUNT(*) FROM wp_aperture_payments WHERE project_id=1'
        before = site.sql(count)
        site.sql("CREATE TRIGGER fail_revocation BEFORE UPDATE ON wp_aperture_tokens FOR EACH ROW "
                 "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'")
        try:
            failure, _ = post(site, *entry)
            require('payment_conflict' in failure['location'] and site.sql(count)==before
                    and access()=='released\t1\t1','failed grant revocation restores release and ledger')
        finally:
            site.sql('DROP TRIGGER fail_revocation')
        success, _ = post(site, *entry)
        require('payment_recorded' in success['location'] and access()=='approved\t0\t0'
                and int(site.sql(count))==int(before)+1,'full refund retires delivery atomically')


def delivery_request(session, page, action, op=None):
    forms = html.fromstring(page.content).xpath(f'//form[.//input[@value="{action}"]]')
    form = next(f for f in forms if not op or f.xpath(f'.//input[@name="op" and @value="{op}"]'))
    data = {i.get('name'):i.get('value','') for i in form.xpath('.//input[@name]')
            if i.get('type') not in ('file','submit','button')
            and (i.get('type') not in ('checkbox','radio') or i.get('checked') is not None)}
    return session, form.get('action'), data


def archives(site):
    return {p.name for p in (site.tmp/'private/archives/p1').iterdir() if p.suffix in ('.zip','.tmp')}


def dual_issue(site, fpm, owner, page, restore=False):
    request = (delivery_request(owner, page, 'aperture_manage_release', 'restore') if restore
               else delivery_request(owner, page, 'aperture_release_project'))
    before = archives(site) if restore else set()
    last = site.sql('SELECT MAX(id) FROM wp_aperture_audit')
    with pool(site, fpm):
        replies = overlap(site, [request, request])
    winners = [(h,b) for h,b in replies if b'id="client-link"' in b]
    require(len(winners)==1 and sum('err_blocked' in h.get('location','') for h,_ in replies)==1
            and site.sql("SELECT COUNT(*) FROM wp_aperture_releases WHERE project_id=1 AND revoked_at IS NULL")=='1'
            and site.sql("SELECT COUNT(*) FROM wp_aperture_tokens WHERE project_id=1 AND purpose='download' AND revoked_at IS NULL")=='1'
            and site.sql('SELECT outcome FROM wp_aperture_audit WHERE id>'+last+' ORDER BY id')=='commit\ndeny',
            ('restore' if restore else 'create')+' race issued one link, release, receipt and live grant')
    key = site.sql("SELECT zip_rel_path FROM wp_aperture_releases WHERE project_id=1 AND revoked_at IS NULL")
    require(archives(site)==before|{key.split('/')[-1]},'losing attempt cleaned up its own staged ZIP')
    headers, body = winners[0]
    return httpx.Response(200, headers=headers, content=body)


def allowance_races(site, fpm, owner, release_page, client, hub):
    file = delivery_request(client, hub, 'download_file')
    archive = delivery_request(client, hub, 'download_zip')
    revoke = delivery_request(owner, release_page, 'aperture_manage_release', 'revoke')
    counter = 'SELECT download_count FROM wp_aperture_releases WHERE id=1'
    original = site.sql('SELECT max_downloads FROM wp_aperture_releases WHERE id=1')
    before = int(site.sql(counter))
    with pool(site, fpm):
        site.sql("""DELIMITER //
CREATE TRIGGER reject_start BEFORE INSERT ON wp_aperture_audit FOR EACH ROW
BEGIN IF NEW.action_key='portal.download' AND NEW.outcome='commit' THEN
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'; END IF; END//
""")
        try:
            h, b = post(site, *archive)
            require(h['status'].startswith('403') and b==b'Request denied.' and int(site.sql(counter))==before,
                    'missing start receipt rolls back the claim before streaming')
        finally:
            site.sql('DROP TRIGGER reject_start')
        site.sql('UPDATE wp_aperture_releases SET max_downloads=download_count+1 WHERE id=1')
        last = site.sql('SELECT MAX(id) FROM wp_aperture_audit')
        results = overlap(site, [file,archive], delivery=True)
        require(sum(b.startswith((b'\xff\xd8', b'PK')) for _,b in results)==1
                and sum(h.get('status','').startswith('403') and b==b'Request denied.' for h,b in results)==1
                and int(site.sql(counter))==before+1
                and site.sql('SELECT outcome FROM wp_aperture_audit WHERE id>'+last+' ORDER BY id')=='commit\ndeny',
                'file and ZIP compete for last slot, one stream and one audited 403')
        site.sql(f'UPDATE wp_aperture_releases SET max_downloads=GREATEST({int(original)},download_count+1) WHERE id=1')
        last = site.sql('SELECT MAX(id) FROM wp_aperture_audit')
        results = overlap(site, [revoke,archive], delivery=True)
        h, b = results[1]
        require('release_revoked' in results[0][0].get('location','') and h['status'].startswith('403')
                and b==b'Request denied.' and int(site.sql(counter))==before+1
                and site.sql('SELECT outcome FROM wp_aperture_audit WHERE id>'+last+' ORDER BY id')=='commit\ndeny',
                'revocation wins against waiting download without another charge')


def release_faults(site, fpm, owner, page):
    request = delivery_request(owner, page, 'aperture_manage_release', 'restore')
    before = archives(site)
    count = 'SELECT COUNT(*) FROM wp_aperture_releases WHERE project_id=1'
    rows = site.sql(count)
    with pool(site, fpm):
        def change_final():
            require(len(archives(site)-before)==2 and all(k.endswith('.tmp') for k in archives(site)-before),
                    'two private attempts staged before the project lock')
            site.sql("UPDATE wp_aperture_assets SET display_label='changed.jpg' WHERE project_id=1 AND asset_kind='final'")

        try:
            refused = overlap(site, [request,request], while_blocked=change_final)
            require(all('release_plan_stale' in h.get('location','') for h,_ in refused)
                    and archives(site)==before and site.sql(count)==rows,
                    'changed final between ZIP creation and persistence retires both attempts')
        finally:
            site.sql("UPDATE wp_aperture_assets SET display_label='final.jpg' WHERE project_id=1 AND asset_kind='final'")
        request = delivery_request(owner, owner.get(str(page.url)), 'aperture_manage_release', 'restore')
        site.sql("CREATE TRIGGER reject_grant BEFORE INSERT ON wp_aperture_tokens FOR EACH ROW "
                 "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'")
        try:
            h, b = post(site, *request)
            require('err_blocked' in h.get('location','') and b'client-link' not in b and archives(site)==before
                    and site.sql(count)==rows and site.sql('SELECT status FROM wp_aperture_projects WHERE id=1')=='approved',
                    'grant failure rolls back release and removes only promoted attempt archive')
        finally:
            site.sql('DROP TRIGGER reject_grant')
        # Drop wpdb's handle during COMMIT, then after a real COMMIT.
        # The first attempt must be absent. The second must keep its unique ZIP.
        marker = site.tmp/'commit-mode'
        try:
            for mode in ('before','after'):
                marker.write_text(mode)
                h, b = post(site, *request)
                require('delivery_uncertain' in h.get('location','') and b'client-link' not in b,
                        mode+' commit disconnect withholds the URL')
                if mode=='before':
                    require(archives(site)==before and site.sql(count)==rows,
                            'confirmed absence after reconnect permits cleanup')
                else:
                    key = site.sql("SELECT zip_rel_path FROM wp_aperture_releases WHERE project_id=1 AND revoked_at IS NULL")
                    require(key.endswith('.zip') and archives(site)==before|{key.split('/')[-1]}
                            and int(site.sql(count))==int(rows)+1 and (site.tmp/'private'/key).is_file(),
                            'committed archive survives lost acknowledgement')
        finally:
            marker.unlink(missing_ok=True)


def upload_faults(site, fpm, owner, detail, fixture):
    """Exercise real multipart uploads and count all attempts, including empty files."""
    from io import BytesIO
    from PIL import Image

    image = BytesIO()
    with Image.open(fixture) as source:
        source.thumbnail((80, 80))
        source.save(image, 'JPEG')
    jpeg = image.getvalue()
    root = site.tmp/'private'

    def uploaded(form, *items):
        session, url, data = form
        data.pop('assets[]', None)
        return session, url, data, [('assets[]', (name, body, 'image/jpeg')) for name, body in items]

    def snapshot():
        keys = {str(p.relative_to(root)): hashlib.sha256(p.read_bytes()).hexdigest()
                for category in ('originals', 'proofs', 'finals')
                for p in (root/category).rglob('*') if p.is_file()}
        rows = site.sql('SELECT id,original_rel_path,derivative_rel_path FROM wp_aperture_assets ORDER BY id')
        receipts = site.sql("SELECT COUNT(*) FROM wp_aperture_audit WHERE action_key='asset.upload' AND outcome='commit'")
        return keys, rows.splitlines(), int(receipts)

    def added(before, count):
        prior, old, receipts = before
        keys, rows, total = snapshot()
        new = rows[len(old):]
        paths = {key for row in new for key in row.split('\t')[1:]}
        return (rows[:len(old)] == old and len(new) == count and total == receipts+count
                and prior.items() <= keys.items() and len(paths) == 2*count and keys.keys()-prior.keys() == paths
                and all(keys[key] == hashlib.sha256(jpeg).hexdigest() for key in paths if key.startswith('originals/')))

    with pool(site, fpm):
        reopen = delivery_request(owner, owner.get(detail+'&tab=selections'), 'aperture_reopen_proofing')
        final = delivery_request(owner, owner.get(detail+'&tab=finals'), 'aperture_upload_assets')
        before = snapshot()
        selection = 'wp_aperture_approvals WHERE project_id=1 AND proofing_revision=1'
        saved = site.sql('SELECT HEX(selected_asset_ids_json) FROM '+selection)
        try:
            site.sql("UPDATE wp_aperture_approvals SET selected_asset_ids_json='[999999]' WHERE project_id=1 AND proofing_revision=1")
            h, _ = post(site, *uploaded(final, ('unselected.jpg', jpeg)))
            require('err_upload_failed' in h.get('location','') and snapshot()==before,
                    'current proof outside the approval cannot receive a final')
        finally:
            site.sql(f"UPDATE wp_aperture_approvals SET selected_asset_ids_json=UNHEX('{saved}') WHERE project_id=1 AND proofing_revision=1")

        def staged():
            keys = snapshot()[0].keys()-before[0].keys()
            require(len(keys)==2 and {key.split('/')[0] for key in keys}=={'originals','finals'},
                    'final and original staged before project lock')
        results = overlap(site, [reopen, uploaded(final, ('stale.jpg', jpeg))], while_blocked=staged)
        require('err_upload_failed' in results[1][0].get('location','') and snapshot()==before
                and site.sql('SELECT proofing_revision FROM wp_aperture_projects WHERE id=1')=='2',
                'reopen wins and stale final leaves no files, row or success receipt')
        proof = delivery_request(owner, owner.get(detail), 'aperture_upload_assets')
        # A valid SOF header passes dimensions but cannot decode without a scan.
        corrupt = jpeg[:jpeg.index(b'\xff\xda')]
        h, _ = post(site, *uploaded(proof, ('a.jpg',jpeg), ('b.jpg',corrupt), ('c.jpg',jpeg)))
        require('upload_partial&ok=2&fail=1' in h.get('location','') and added(before, 2)
                and site.sql("SELECT GROUP_CONCAT(display_label ORDER BY id) FROM wp_aperture_assets WHERE project_id=1 AND proofing_revision=2")=='a.jpg,c.jpg',
                'corrupt middle image leaves exactly two committed pairs and reports partial success')
        require(site.sql("SELECT COUNT(*) FROM wp_aperture_audit WHERE action_key='asset.upload' AND reason_code='gd_decode_failed'")=='1',
                'GD failure after original write cleans up both staged files')
        before = snapshot()
        request = uploaded(proof, ('attempt.jpg',jpeg))
        for table, predicate in [('assets','TRUE'), ('audit',"NEW.action_key='asset.upload' AND NEW.outcome='commit'")]:
            site.sql(f"""DELIMITER //
CREATE TRIGGER reject_upload BEFORE INSERT ON wp_aperture_{table} FOR EACH ROW
BEGIN IF {predicate} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'; END IF; END//
""")
            try:
                h, _ = post(site, *request)
                require('err_upload_failed' in h.get('location','') and snapshot()==before,
                        table+' rejection rolls back photograph and preserves prior files')
            finally:
                site.sql('DROP TRIGGER reject_upload')
        marker = site.tmp/'commit-mode'
        try:
            for mode in ('before','after'):
                marker.write_text(mode)
                h, _ = post(site, *request)
                require('upload_uncertain' in h.get('location','') and added(before, int(mode=='after')),
                        mode+' COMMIT disconnect reconciles both upload keys and receipt')
        finally:
            marker.unlink(missing_ok=True)
