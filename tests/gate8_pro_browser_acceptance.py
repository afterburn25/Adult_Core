#!/usr/bin/env python3
"""Disposable Pro install and real authenticated editor browser acceptance."""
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
