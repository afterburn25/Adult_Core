#!/usr/bin/env python3
"""Disposable Pro install and real authenticated editor browser acceptance."""
import hashlib
import http.cookiejar
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[1]

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, msg, headers, newurl):
        return None

def main():
    if (os.environ.get('AC_TEST_DB_CONFIRM') != 'YES_THIS_IS_A_DISPOSABLE_DATABASE'
            or os.environ.get('AC_TEST_DB_HOST') != '127.0.0.1'
            or os.environ.get('AC_TEST_DB_NAME') != 'adultcore_ci'):
        raise SystemExit('Requires fresh disposable loopback CI SQL database.')
    with tempfile.TemporaryDirectory(prefix='ac-gate8-pro-') as tmp:
        root=Path(tmp)/'site'
        shutil.copytree(ROOT,root)
        # Match the packaged installer fixture: owner-only private storage.
        # Checkout permissions (0755) are not suitable for Pro media custody.
        (root/'storage').chmod(0o700)
        token=secrets.token_urlsafe(42)
        env=dict(os.environ,AFTERBURN_PRO_AGENT_TOKEN=token)
        agent=subprocess.Popen([sys.executable,str(root/'scripts/pro-agent-demo.py')],
                               env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        server=None
        installed=False
        fixture=['php','tests/mysql_http_fixture.php']
        try:
            for _ in range(50):
                if agent.poll() is not None:
                    raise AssertionError('Pro fixture agent exited')
                try:
                    req=urllib.request.Request('http://127.0.0.1:8787/v1/status',
                                               headers={'Authorization':'Bearer '+token})
                    with urllib.request.urlopen(req,timeout=0.3) as response:
                        if json.load(response)['status']=='ok':
                            break
                except OSError:
                    time.sleep(0.1)
            else:
                raise AssertionError('Authenticated Pro fixture agent unavailable')
            subprocess.run(fixture+['setup-pro'],cwd=root,env=env,check=True,timeout=90)
            installed=True
            with socket.socket() as sock:
                sock.bind(('127.0.0.1',0))
                port=sock.getsockname()[1]
            origin=f'http://127.0.0.1:{port}'
            server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t','public','public/router.php'],
                                    cwd=root,env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
            jar=http.cookiejar.CookieJar()
            opener=urllib.request.build_opener(NoRedirect,urllib.request.HTTPCookieProcessor(jar))
            def request(path,data=None):
                payload=urllib.parse.urlencode(data).encode() if data is not None else None
                try:
                    response=opener.open(origin+path,data=payload,timeout=12)
                except urllib.error.HTTPError as err:
                    response=err
                with response:
                    return response.status,response.read().decode('utf-8',errors='replace')
            def require(path,expected=200,data=None):
                status,body=request(path,data)
                if status!=expected:
                    raise AssertionError('Unexpected HTTP status at '+path)
                return body
            def field(body,name,pattern):
                match=re.search(r'name="'+re.escape(name)+r'" value="('+pattern+r')"',body)
                if not match:
                    raise AssertionError('Required form field absent: '+name)
                return match.group(1)
            for _ in range(50):
                try:
                    login=require('/admin/login')
                    break
                except OSError:
                    time.sleep(0.1)
            else:
                raise AssertionError('PHP fixture server unavailable')
            csrf=field(login,'csrf','[a-f0-9]{64}')
            require('/admin/login',303,{'csrf':csrf,'email':'owner@example.test',
                                       'password':'strong-example-admin-password'})
            dashboard=require('/admin')
            assert 'PRO' in dashboard and 'href="/admin/pro-media-storage"' in dashboard
            license_page=require('/admin/license')
            assert 'SOFTWARE-ADULT-CORE-PRO' in license_page
            setup=require('/admin/setup')
            require('/admin/setup',303,{'csrf':field(setup,'csrf','[a-f0-9]{64}')})
            storage=require('/admin/pro-media-storage')
            require('/admin/pro-media-storage',303,{
                'csrf':field(storage,'csrf','[a-f0-9]{64}'),'action':'verify',
                'manager_password':'strong-example-admin-password'})
            storage=require('/admin/pro-media-storage')
            require('/admin/pro-media-storage',303,{
                'csrf':field(storage,'csrf','[a-f0-9]{64}'),'action':'add',
                'profile_id':'fixture-store','host':'objects.example.com',
                'region':'us-east-1','bucket':'private-video',
                'access_key':'FIXTUREACCESS123','secret_key':'fixture-secret-key-only'})
            storage=require('/admin/pro-media-storage')
            assert ('Test authenticated read: fixture-store' in storage
                    and 'objects.example.com' in storage and 'private-video' in storage
                    and 'FIXTUREACCESS123' not in storage and 'fixture-secret-key-only' not in storage)
            rejected=require('/admin/pro-media-storage',422,{
                'csrf':field(storage,'csrf','[a-f0-9]{64}'),'action':'probe',
                'profile_id':'fixture-store','object_key':'../private-key'})
            assert ('Storage configuration could not be verified or saved' in rejected
                    and '../private-key' not in rejected and 'fixture-store' not in rejected)
            storage=require('/admin/pro-media-storage')
            require('/admin/pro-media-storage',303,{
                'csrf':field(storage,'csrf','[a-f0-9]{64}'),'action':'remove',
                'profile_id':'fixture-store','retire_confirmation':'fixture-store'})
            storage=require('/admin/pro-media-storage?result=profile-retired')
            assert ('unused remote profile and its stored credentials were retired' in storage
                    and 'objects.example.com' not in storage and 'private-video' not in storage
                    and 'FIXTUREACCESS123' not in storage and 'fixture-secret-key-only' not in storage)
            pages=require('/admin/pages')
            home=re.search(r'<tr><td>Welcome</td><td>home</td><td>draft</td><td><a href="/admin/page\?id=(\d+)"',pages)
            assert home is not None,'Default draft home missing'
            page='/admin/page?id='+home.group(1)
            editor=require(page)
            require(page,303,{'csrf':field(editor,'csrf','[a-f0-9]{64}'),'id':home.group(1),
                              'revision':field(editor,'revision','[0-9]+'),'slug':'home',
                              'title':'Gate 8 Pro fixture','body':'Synthetic public page','status':'published'})
            assert 'Gate 8 Pro fixture' in require('/')
            cookies=[{'name':c.name,'value':c.value,'path':c.path} for c in jar
                     if c.domain in ('127.0.0.1','127.0.0.1.local')]
            subprocess.run(['node',str(root/'tests/gate8_authenticated_browser.mjs')],
                           input=json.dumps({'origin':origin,'cookies':cookies,'mode':'editor'}),
                           text=True,cwd=root,env=env,timeout=120,check=True)
            assert 'Gate8 browser private draft' in require('/admin/design?frontend=1')
            assert 'Gate8 browser private draft' not in require('/')
            print('PASS Pro license-selected disposable HTTP browser editor persistence; no real VPS acceptance.')
            # Real installed controller custody and session authorization.
            # The runtime is the exact independently pinned upstream fixture,
            # not a bundled third-party script or real customer media.
            expected='482cccb3a224554f64d8c2cf0d335dba4a3819bdb726afbfddfe15de4c277d82'
            runtime_source=Path(os.environ['AC_HLS_JS'])
            runtime=runtime_source.read_bytes()
            assert len(runtime)==388933 and hashlib.sha256(runtime).hexdigest()==expected
            runtime_dir=root/'storage/hls-runtime'
            runtime_dir.mkdir(mode=0o700)
            dest=runtime_dir/'hls.light.min.js'
            dest.write_bytes(runtime)
            dest.chmod(0o600)
            endpoint='/members/hls-runtime.js'
            require(endpoint,404)  # administrator session is not a member session
            require(endpoint,405,{'unsafe':'1'})
            join=require('/join')
            credentials={'email':'member@test.example','password':'strong-example-member-password'}
            pending=require('/join',200,{'csrf':field(join,'csrf','[a-f0-9]{64}'),**credentials})
            assert 'pending review' in pending
            login=require('/members/login')
            require('/members/login',303,{'csrf':field(login,'csrf','[a-f0-9]{64}'),**credentials})
            account=require('/members')
            assert 'hls-runtime.js' not in account
            assert 'No content is currently available' in require('/members/library')
            with opener.open(origin+endpoint,timeout=12) as response:
                payload=response.read(388934)
                assert response.status==200 and len(payload)==388933 and payload==runtime
                assert response.headers.get('Content-Type','').startswith('application/javascript')
                assert response.headers.get('Cross-Origin-Resource-Policy')=='same-origin'
                assert 'no-store' in response.headers.get('Cache-Control','')
                assert int(response.headers['Content-Length'])==len(payload)
            dest.write_bytes(bytes([runtime[0]^1])+runtime[1:])
            require(endpoint,404)
            dest.write_bytes(runtime)
            dest.chmod(0o644)
            require(endpoint,404)
            dest.chmod(0o600)
            with opener.open(origin+endpoint,timeout=12) as response:
                assert response.read(388934)==runtime
            # Confirm the disposable member through the actual one-time HTTP flow.
            email_token=subprocess.check_output(fixture+['issue-email'],cwd=root,env=env,text=True).strip()
            assert re.fullmatch('[a-f0-9]{64}',email_token)
            confirmation=require('/members/email/confirm?token='+email_token)
            require('/members/email/confirm',200,{'csrf':field(confirmation,'csrf','[a-f0-9]{64}'),'token':email_token})
            bundle,download=secrets.token_hex(20),secrets.token_hex(20)
            work=root/'storage/pro-video-work'
            work.mkdir(mode=0o700,exist_ok=True)
            stage=work/(bundle+'.hls')
            stage.mkdir(mode=0o700)
            for variant in ('low','high'):
                (stage/variant).mkdir(mode=0o700)
            ffmpeg=['ffmpeg','-hide_banner','-loglevel','error','-f','lavfi',
                    '-i','testsrc2=size=320x180:rate=30','-t','8','-c:v','libx264',
                    '-pix_fmt','yuv420p','-threads','1','-g','60','-keyint_min','60','-sc_threshold','0','-an']
            subprocess.run(ffmpeg+['-f','hls','-hls_time','2','-hls_playlist_type','vod','-hls_flags','independent_segments',
                            '-hls_segment_filename',str(stage/'low/seg-%05d.ts'),str(stage/'low/index.m3u8')],
                           timeout=30,check=True)
            for file in (stage/'low').iterdir():
                shutil.copyfile(file,stage/'high'/file.name)
            assert len(list((stage/'low').glob('*.ts')))==4
            (stage/'master.m3u8').write_text('#EXTM3U\n#EXT-X-VERSION:6\n#EXT-X-STREAM-INF:BANDWIDTH=500000,RESOLUTION=320x180\nlow/index.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=600000,RESOLUTION=320x180\nhigh/index.m3u8\n')
            mp4=work/(download+'.mp4')
            subprocess.run(ffmpeg+['-movflags','+faststart',str(mp4)],timeout=30,check=True)
            for file in stage.rglob('*'):
                if file.is_file():
                    file.chmod(0o600)
            mp4.chmod(0o600)
            pattern=['php','tests/gate8_pro_pattern_fixture.php']
            ids=json.loads(subprocess.check_output(pattern+['stage',bundle,download],cwd=root,env=env,text=True,timeout=30))
            gallery='/members/library/'+str(ids['content'])
            master='/video/'+str(ids['asset'])+'/master.m3u8'
            # The production route is registered but remains indistinguishable
            # from absent until an owner-private, provider-scoped activation
            # record exists. Exercise real HTTP headers and binary bytes from
            # actual PHP delivery, signed binding, SQL and member cookie.
            download_path='/downloads/'+str(ids['asset'])+'/video.mp4'
            activation=root/'config/purchase-delivery.json'
            expected_bytes=mp4.read_bytes()
            expected_hash=hashlib.sha256(expected_bytes).hexdigest()
            def download_http(range_value='bytes=0-0',client=opener,extra=None,method='GET'):
                headers=dict(extra or {})
                if range_value is not None:
                    headers['Range']=range_value
                req=urllib.request.Request(origin+download_path,headers=headers,method=method)
                try:
                    response=client.open(req,timeout=12)
                except urllib.error.HTTPError as err:
                    response=err
                with response:
                    return response.status,response.headers,response.read(4194305)
            assert download_http()[0]==404,'Production download route must remain default-off'
            def restart_fixture_server():
                nonlocal server
                server.terminate()
                server.wait(timeout=10)
                server=subprocess.Popen(['php','-d','opcache.enable_cli=0','-S',f'127.0.0.1:{port}',
                                         '-t','public','public/router.php'],cwd=root,env=env,
                                        stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
                for _ in range(50):
                    if server.poll() is not None:
                        raise AssertionError('Disposable PHP server exited during restart')
                    try:
                        with socket.create_connection(('127.0.0.1',port),timeout=0.2):
                            return
                    except OSError:
                        time.sleep(0.1)
                raise AssertionError('Disposable PHP server restart timed out')
            def purchase_transition(action):
                subprocess.run(pattern+[action],cwd=root,env=env,timeout=30,check=True)
            def download_denied(client=opener,range_value='bytes=0-0',extra=None,method='GET',expected=404):
                status,headers,body=download_http(range_value,client,extra,method)
                assert status==expected and body==b'',('Unexpected private download denial',status,len(body),
                    headers.get('Content-Type'),headers.get('Cross-Origin-Resource-Policy'),
                    'generic route' if b'This route is not available.' in body else 'other response')
                assert not headers.get('Content-Range') and not headers.get('X-AC-Download-SHA256')
                assert not headers.get('Content-Disposition')
                assert 'no-store' in headers.get('Cache-Control','')
            def billing_overview():
                with opener.open(origin+'/admin/billing',timeout=12) as response:
                    body=response.read(262145).decode('utf-8')
                    assert response.status==200 and 'no-store' in response.headers.get('Cache-Control','')
                    assert 'Billing operations' in body and 'not revenue' in body
                    assert 'Records unavailable or not provisioned' not in body
                    for title in ('One-time purchase attempts','Subscription contracts',
                                  'Subscription payment periods','Unresolved cancellation requests'):
                        assert title in body
                    assert 'ci-payment-' not in body and 'ci-order-' not in body
                    return body
            def billing_count(label,count):
                body=billing_overview()
                assert f'<dt>{label}</dt><dd>{count}</dd>' in body,(label,count)
            def download_allowed(start,end):
                status,headers,body=download_http(f'bytes={start}-{end}')
                assert status==206 and body==expected_bytes[start:end+1]
                assert headers['Content-Type']=='video/mp4'
                assert headers['Content-Range']==f'bytes {start}-{end}/{len(expected_bytes)}'
                assert headers['X-AC-Download-SHA256']==expected_hash
                assert headers['Content-Disposition']=='attachment; filename="protected-video.mp4"'
                assert headers['Accept-Ranges']=='bytes'
                assert headers['Cross-Origin-Resource-Policy']=='same-origin'
                assert int(headers['Content-Length'])==len(body)
                assert 'no-store' in headers['Cache-Control']
            try:
                require('/admin/billing',404)
                activation.write_text(json.dumps({
                    'schema':'adult-core-purchase-delivery-v1',
                    'enabled':True,
                    'provider':'sandbox',
                    'approval_record_sha256':hashlib.sha256(b'disposable-ci-approval').hexdigest(),
                    'activated_at_utc':'2026-12-01T00:00:00Z'
                },separators=(',',':')))
                activation.chmod(0o600)
                restart_fixture_server()
                assert billing_overview().count('<dd>0</dd>')==17
                require('/admin/billing',405,{'unsafe':'1'})
                guest=urllib.request.build_opener(NoRedirect)
                member_only=http.cookiejar.CookieJar()
                for cookie in jar:
                    if cookie.name=='adultcore_member':
                        member_only.set_cookie(cookie)
                assert len(member_only)==1,'Expected a real member-only session cookie'
                member_client=urllib.request.build_opener(NoRedirect,urllib.request.HTTPCookieProcessor(member_only))
                with member_client.open(origin+'/members',timeout=12) as response:
                    assert response.status==200 and 'Signed in as' in response.read(262145).decode('utf-8')
                for client in (guest,member_client):
                    try:
                        response=client.open(origin+'/admin/billing',timeout=12)
                    except urllib.error.HTTPError as err:
                        response=err
                    with response:
                        assert response.status==302 and response.headers.get('Location')=='/admin/login'
                        assert 'Billing operations' not in response.read(262145).decode('utf-8')
                purchase_transition('purchase-init')
                billing_count('Pending',1)
                require(gallery,404)
                download_denied()
                purchase_transition('purchase-confirm')
                billing_count('Paid',1)
                with opener.open(origin+gallery,timeout=12) as response:
                    purchase_gallery=response.read(262145).decode('utf-8')
                    assert response.status==200 and 'connect-src \'self\'' in response.headers.get('Content-Security-Policy','')
                assert f'data-private-download="{download_path}"' in purchase_gallery
                assert '/assets/private-mp4-download.js' in purchase_gallery
                assert '/assets/private-mp4-controls.js' in purchase_gallery
                assert bundle not in purchase_gallery and download not in purchase_gallery
                download_allowed(0,0)
                download_allowed(1,len(expected_bytes)-1)
                download_denied(client=urllib.request.build_opener(NoRedirect))
                download_denied(range_value=None)
                download_denied(range_value='bytes=0-1,4-5')
                download_denied(range_value=f'bytes={len(expected_bytes)}-{len(expected_bytes)}')
                download_denied(extra={'If-Range':'"fixture"'})
                download_denied(method='HEAD',expected=405)
                purchase_transition('purchase-refund')
                billing_count('Refunded',1)
                billing_count('Paid',0)
                require(gallery,404)
                download_denied()
                purchase_transition('purchase-confirm')  # exact retry cannot revive refund
                download_denied()
                purchase_transition('purchase-retry')
                assert download_path in require(gallery)
                download_allowed(0,0)
                purchase_transition('purchase-chargeback')
                billing_count('Chargeback',1)
                billing_count('Refunded',1)
                billing_count('Paid',0)
                require(gallery,404)
                download_denied()
                purchase_transition('purchase-reset')
                download_denied()  # member-only access does not grant download
            finally:
                activation.unlink(missing_ok=True)
                restart_fixture_server()
            require('/admin/billing',404)
            print('PASS installed Pro read-only admin billing counts and anonymous denial; default-off route restored.')
            assert download_http()[0]==404,'Copied site must restore default-off route'
            print('PASS installed Pro disposable purchased MP4 HTTP exact bytes, headers, refund and chargeback.')
            # Exercise real authorization on the same session as membership
            # state changes. These SQL rows are deliberately synthetic;
            # no provider purchase, refund or settlement has been verified.
            segment='/video/'+str(ids['asset'])+'/low/seg-00000.ts'
            def tier_transition(action):
                subprocess.run(pattern+[action],cwd=root,env=env,timeout=30,check=True)
            def denied():
                assert 'CI geometric test pattern' not in require('/members/library')
                require(gallery,404)
                require(master,404)
                require(segment,404)
            def allowed():
                assert 'CI geometric test pattern' in require('/members/library')
                assert 'data-private-hls' in require(gallery)
                require(master)
                with opener.open(origin+segment,timeout=12) as response:
                    assert response.status==200 and response.headers.get('Content-Type')=='video/mp2t'
                    assert response.read(8388609)==(stage/'low/seg-00000.ts').read_bytes()
            tier_transition('tier-init')
            denied()
            tier_transition('tier-active')
            allowed()
            for action in ('tier-expired','tier-disabled','tier-canceled'):
                tier_transition(action)
                denied()
                tier_transition('tier-renewed')
                allowed()
            print('PASS installed Pro synthetic paid-tier access, expiry, disablement, cancellation and restoration.')
            html=require(gallery)
            assert 'data-private-hls' in html and master in html and 'hls-runtime.js' in html
            assert bundle not in html and download not in html
            assert require(master)=='#EXTM3U\n#EXT-X-VERSION:6\n#EXT-X-STREAM-INF:BANDWIDTH=500000,RESOLUTION=320x180\nlow/index.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=600000,RESOLUTION=320x180\nhigh/index.m3u8\n'
            cookies=[{'name':c.name,'value':c.value,'path':c.path} for c in jar
                     if c.domain in ('127.0.0.1','127.0.0.1.local')]
            # Firefox checks the same installed gallery before Chromium revokes consent.
            from gate8_pro_firefox import verify_firefox
            verify_firefox(origin,gallery,ids['asset'],cookies)
            subprocess.run(['node',str(root/'tests/gate8_authenticated_browser.mjs')],
                           input=json.dumps({'origin':origin,'cookies':cookies,'mode':'playback',
                                             'gallery':gallery,'asset':ids['asset']}),
                           text=True,cwd=root,env=env,timeout=120,check=True)
            # The browser fixture already committed consent withdrawal during playback.
            require(master,404)
            require('/video/'+str(ids['asset'])+'/low/seg-00000.ts',404)
            require(gallery,404)
            print('PASS actual installed Pro generated HLS live consent revocation and subsequent HTTP denial.')
            account=require('/members')
            require('/members/logout',303,{'csrf':field(account,'csrf','[a-f0-9]{64}')})
            require(endpoint,404)
            print('PASS installed Pro runtime exact bytes, tamper/mode refusal, logout and admin-only denial.')

        finally:
            for process in (server,agent):
                if process is not None:
                    process.terminate()
                    try:
                        process.wait(timeout=5)
                    except subprocess.TimeoutExpired:
                        process.kill()
                        process.wait(timeout=5)
            # Only clean a fixture known to have installed from fresh schema.
            # A failed setup remains an explicit failure, not permission to drop tables.
            if installed:
                subprocess.run(fixture+['cleanup'],cwd=root,env=env,check=True,timeout=90)

if __name__=='__main__':
    main()
