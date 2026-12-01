#!/usr/bin/env python3
"""Actual installed Pro gallery Firefox acceptance using local W3C WebDriver."""
import http.client
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import tempfile
import time
import urllib.request

def verify_firefox(origin, gallery, asset, cookies):
    if (os.environ.get('AC_TEST_DB_CONFIRM')!='YES_THIS_IS_A_DISPOSABLE_DATABASE'
            or not re.fullmatch(r'http://127\.0\.0\.1:[1-9][0-9]{0,4}',origin)
            or not re.fullmatch(r'/members/library/[1-9][0-9]{0,17}',gallery)
            or not isinstance(asset,int) or asset<1
            or not isinstance(cookies,list) or len(cookies)>20):
        raise AssertionError('Disposable loopback gallery required')
    with tempfile.TemporaryDirectory(prefix='ac-gate8-firefox-') as tmp:
        with socket.socket() as sock:
            sock.bind(('127.0.0.1',0))
            port=sock.getsockname()[1]
        profile=Path(tmp)/'profile'
        profile.mkdir(mode=0o700)
        driver=subprocess.Popen([os.environ.get('GECKODRIVER_BIN','geckodriver'),
                                 '--host','127.0.0.1','--port',str(port),
                                 '--log','error'],stdout=subprocess.DEVNULL,
                                 stderr=subprocess.DEVNULL,start_new_session=True)
        session=None
        def call(method,path,data=None):
            # Session creation includes starting a fresh Firefox process.
            # Hosted CI occasionally takes longer than a normal WebDriver call.
            # Do not extend navigation, script or playback assertion deadlines.
            timeout=90 if method=='POST' and path=='/session' else 30
            conn=http.client.HTTPConnection('127.0.0.1',port,timeout=timeout)
            try:
                conn.request(method,path,body=None if data is None else json.dumps(data),
                             headers={'Content-Type':'application/json'})
                res=conn.getresponse()
                payload=json.loads(res.read(2*1024*1024))
                if res.status!=200:
                    raise AssertionError('Firefox WebDriver failed: '+method+' '+path.split('/')[1])
                return payload['value']
            finally:
                conn.close()
        def wait(fn,label,seconds=15):
            deadline=time.monotonic()+seconds
            while time.monotonic()<deadline:
                if fn():
                    return
                time.sleep(0.1)
            raise AssertionError(label)
        try:
            def ready():
                if driver.poll() is not None:
                    raise AssertionError('Geckodriver exited')
                try:
                    return call('GET','/status').get('ready',False)
                except OSError:
                    return False
            wait(ready,'Geckodriver startup timed out')
            caps=call('POST','/session',{'capabilities':{'alwaysMatch':{
                'browserName':'firefox',
                'moz:firefoxOptions':{'binary':os.environ.get('FIREFOX_BIN','/usr/bin/firefox'),
                    'args':['-headless','-profile',str(profile)],
                    'prefs':{'media.autoplay.default':0,'browser.shell.checkDefaultBrowser':False,
                             'browser.startup.page':0,'datareporting.healthreport.uploadEnabled':False}}
            }}})
            session=caps['sessionId']
            if not re.fullmatch(r'[a-fA-F0-9-]{36}',session):
                raise AssertionError('Invalid local WebDriver session')
            base='/session/'+session
            def execute(script,*args):
                return call('POST',base+'/execute/sync',{'script':script,'args':list(args)})
            call('POST',base+'/window/rect',{'width':390,'height':844})
            call('POST',base+'/url',{'url':origin+'/members/login'})
            for cookie in cookies:
                if not re.fullmatch(r'[A-Za-z0-9_-]+',cookie['name']) or not isinstance(cookie['value'],str):
                    raise AssertionError('Invalid fixture cookie')
                call('POST',base+'/cookie',{'cookie':{'name':cookie['name'],'value':cookie['value'],
                    'path':cookie['path'],'httpOnly':True,'secure':False,'sameSite':'Strict'}})
            call('POST',base+'/url',{'url':origin+gallery})
            assert call('GET',base+'/url')==origin+gallery
            assert execute("""
                const f=document.querySelector('[data-private-hls]'),v=f?.querySelector('video'),b=f?.querySelector('button');
                return f?.dataset.privateHls===arguments[0] && !!b&&!b.disabled&&!v.hasAttribute('src')
                    && !v.querySelector('source') && document.documentElement.scrollWidth<=innerWidth+1;
            """,'/video/'+str(asset)+'/master.m3u8'),'Firefox gallery initial controls'
            execute("""
                const f=document.querySelector('[data-private-hls]'),v=f.querySelector('video'),b=f.querySelector('button');
                v.muted=true;b.focus();b.click();
            """)
            wait(lambda:execute("return document.querySelector('[data-private-hls] [role=status]').textContent.startsWith('Video ready')"),
                 'Firefox authenticated runtime did not prepare')
            assert execute("return document.activeElement===document.querySelector('[data-private-hls] video')")
            execute("document.querySelector('[data-private-hls] video').play().catch(()=>{});")
            wait(lambda:execute("const v=document.querySelector('[data-private-hls] video');return v.currentTime>0.5&&v.videoWidth===320;"),
                 'Firefox installed Pro did not decode synthetic frames',25)
            # Seek beyond the initial buffer, then observe actual playback
            # advancing from the target instead of accepting currentTime alone.
            execute("""
                const v=document.querySelector('[data-private-hls] video');
                v.pause();v.currentTime=5.0;
            """)
            wait(lambda:execute("""
                const v=document.querySelector('[data-private-hls] video');
                return !v.seeking&&v.readyState>=2&&Math.abs(v.currentTime-5.0)<0.25;
            """),'Firefox could not decode the authorized seek position',25)
            execute("document.querySelector('[data-private-hls] video').play().catch(()=>{});")
            wait(lambda:execute("""
                const v=document.querySelector('[data-private-hls] video');
                return !v.seeking&&!v.paused&&v.currentTime>5.35&&v.videoWidth===320;
            """),'Firefox playback did not advance after seeking',15)
            execute("document.querySelector('[data-private-hls] video').pause();")
            print('PASS installed Pro authenticated Firefox HLS decoded frames, focus and seek/resume')
        finally:
            if session and re.fullmatch(r'[a-fA-F0-9-]{36}',session):
                try:
                    call('DELETE','/session/'+session)
                except (OSError,AssertionError):
                    pass
            import signal
            try:
                os.killpg(driver.pid,signal.SIGTERM)
            except ProcessLookupError:
                pass
            try:
                driver.wait(timeout=5)
            except subprocess.TimeoutExpired:
                os.killpg(driver.pid,signal.SIGKILL)
                driver.wait(timeout=5)
