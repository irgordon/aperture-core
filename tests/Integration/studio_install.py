import argparse, sys, os, secrets, tempfile, subprocess as sp, shutil, re, io, json
from pathlib import Path
from zipfile import ZipFile
import httpx
from lxml import html
from PIL import Image
import numpy as np
here=Path(__file__).resolve().parent
sys.path.insert(0,str(here))
from lab import Site, execute, background, wait_ready
parser=argparse.ArgumentParser(description="Disposable Studio installation and HTTP lifecycle regression")
parser.add_argument('--wordpress',type=Path,required=True,help='Official WordPress 7.2 ZIP')
parser.add_argument('--db-basedir',type=Path,help='Optional MariaDB basedir')
parser.add_argument('--unsupported-php',type=Path,help='Optional PHP 8.3 executable for negative checks only')
args=parser.parse_args()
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
    return s.post(f.get('action'),data=data,files=files,follow_redirects=follow,timeout=30)
with tempfile.TemporaryDirectory(prefix='ap-studio-') as temp:
    site=Site(Path(temp),source,False,False)
    cmd=['--no-defaults','--datadir='+temp+'/data']
    if args.db_basedir:
        cmd.append('--basedir='+str(args.db_basedir))
    execute('mariadb-install-db',*cmd,'--skip-test-db')
    with background(['mariadbd',*cmd,'--socket=','--bind-address=127.0.0.1','--skip-name-resolve','--port='+str(site.db_port),'--init-file='+str(site.init),'--pid-file='+temp+'/db.pid'],site.tmp/'db.log') as db:
        wait_ready(db,lambda:execute(site.cli,*site.client,'-BN','-e','SELECT 1',stderr=sp.DEVNULL)=='1')
        site.install(args.wordpress)
        for path in (site.root/'wp-content/mu-plugins').glob('*.php'): path.unlink()
        plugin=site.root/'wp-content/plugins/aperture-core'
        shutil.copytree(source,plugin)
        pw=secrets.token_hex(18)
        def php(code,*options):return execute('php','-d','sendmail_path=/bin/true',*options,'-r',code,cwd=site.root)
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
        # high-frequency synthetic image (not a real client photograph)
        fixture=site.tmp/'fixture.jpg'
        Image.fromarray(np.random.default_rng(420).integers(0,256,(2000,3000,3),dtype=np.uint8)).save(fixture,quality=94)
        check(fixture.stat().st_size>3*1024*1024,'Test JPEG >3 MiB: %.2f MiB'%(fixture.stat().st_size/1024**2))
        with site.web():
            owner=httpx.Client(trust_env=False,follow_redirects=True); owner.get(site.base+'/wp-login.php',timeout=20)
            r=owner.post(site.base+'/wp-login.php',data={'log':'tester','pwd':pw,'wp-submit':'Log In','redirect_to':site.base+'/wp-admin/','testcookie':'1'},timeout=30)
            check('/wp-admin/' in str(r.url),'Owner login')
            admin=site.base+'/wp-admin/admin.php?page='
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
            r=submit(owner,owner.get(pr+'&tab=proofs'),'aperture_publish_invite')
            check(site.sql('SELECT status FROM wp_aperture_projects')=='proofing','Publish invitation')
            body=json.loads((site.tmp/'mail.jsonl').read_text().splitlines()[-1])['message']
            invite=re.search(r'http[^\s]+',body).group(0)
            client=httpx.Client(trust_env=False,follow_redirects=True)
            r=client.get(invite)
            check(not client.cookies.get('aperture_session'),'GET invitation creates no session')
            r=submit(client,r,'continue')
            check(bool(client.cookies.get('aperture_session')),'Client exchanges invitation for session')
            proof=(soup(r).xpath('//img[contains(@src,"aperture_action=proof")]') or [None])[0]
            check(proof is not None,'Client sees proof')
            check(client.get(proof.get('src')).headers.get('Content-Type')=='image/jpeg','Authenticated proof stream')
            anon=httpx.Client(trust_env=False,follow_redirects=True)
            check(not anon.get(proof.get('src')).headers.get('Content-Type','').startswith('image/'),'Anonymous proof denied')
            r=submit(client,r,'select',{'selected':'1','comment':'Fixture approval'})
            check(site.sql('SELECT is_selected FROM wp_aperture_selections')=='1','Client selects photo')
            r=submit(client,r,'approve',{'confirm':'1'})
            check(site.sql('SELECT selected_count,total_price_cents FROM wp_aperture_approvals')=='1\t5000','Client approval snapshot and price')
            r=owner.get(pr+'&tab=finals')
            with fixture.open('rb') as fh:r=submit(owner,r,'aperture_upload_assets',files={'assets[]':('final.jpg',fh,'image/jpeg')})
            check(site.sql("SELECT COUNT(*) FROM wp_aperture_assets WHERE asset_kind='final'")=='1','Match approved proof to final')
            r=owner.get(pr+'&tab=release')
            check(not soup(r).xpath('//input[@value="aperture_release_project"]'),'Release blocked before payment')
            r=owner.get(pr+'&tab=payments')
            r=submit(owner,r,'aperture_record_payment',{'amount':'50.00','reason':'Fixture payment'})
            check(site.sql('SELECT amount_cents FROM wp_aperture_payments')=='5000','Record manual payment')
            r=owner.get(pr+'&tab=release')
            r=submit(owner,r,'aperture_release_project',follow=False)
            check(site.sql('SELECT status FROM wp_aperture_projects')=='released','Gallery released')
            grant=php("require 'wp-load.php';echo get_transient('ap_dl_link_1_1');")
            check(bool(grant),'Download link produced')
            r=client.get(grant)
            r=submit(client,r,'continue')
            download=submit(client,r,'download_zip')
            check(download.headers.get('Content-Type')=='application/zip','Authenticated ZIP delivery')
            with ZipFile(io.BytesIO(download.content)) as z:check(z.namelist()==['final.jpg'] and z.testzip() is None,'ZIP contains exactly the approved final')
            r=owner.get(pr+'&tab=release')
            r=submit(owner,r,'aperture_manage_release',op='revoke')
            check(bool(site.sql('SELECT revoked_at FROM wp_aperture_releases')),'Revoke release')
            r=client.get(site.base+'/?aperture=portal')
            check(not soup(r).xpath('//input[@value="download_zip"]'),'Revoked session cannot access ZIP form')
            check(not client.post(site.base+'/?aperture=download',data={'aperture_action':'download_zip'}).headers.get('Content-Type','').startswith('application/zip'),'Revoked download request denied')
        # Re-activate after real project/asset rows have been committed.
        def studio_rows():
            return tuple(site.sql(f"SELECT * FROM wp_aperture_{table} ORDER BY id") for table in ('clients','projects','assets','approvals','payments','releases'))
        prior=studio_rows()
        php("require 'wp-load.php';require_once ABSPATH.'wp-admin/includes/plugin.php';deactivate_plugins('aperture-core/aperture.php');")
        check(php(activation)=='ACTIVE','Repeat activation succeeds')
        check(studio_rows()==prior,'Repeat activation preserves populated business records')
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
