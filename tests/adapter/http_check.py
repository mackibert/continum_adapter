#!/usr/bin/env python3
"""Exercise real HTTP against the isolated PHP router. Never uses real accounts."""
import json
import base64
import uuid
import urllib.parse
import sys
import urllib.request
import urllib.error

base=sys.argv[1]
assert urllib.parse.urlparse(base).hostname in ('127.0.0.1','localhost'), 'Only local fixture servers are allowed' 
def call(method,path,data=None,token=None,key=True):
    headers={'Content-Type':'application/json'}
    if key: headers['X-Adapter-Key']='fixture-service-key'
    if token: headers['Authorization']='Bearer '+token
    req=urllib.request.Request(base+path,data=json.dumps(data).encode() if data is not None else None,method=method,headers=headers)
    try: response=urllib.request.urlopen(req)
    except urllib.error.HTTPError as exc: response=exc
    raw=response.read()
    assert response.headers.get('Set-Cookie') is None, 'REST must not start DHSADMIN sessions'
    assert response.headers.get('Cache-Control')=='no-store'
    return response.status, json.loads(raw) if raw else None,response.headers

assert call('GET','/rest/health',key=False)[0]==200
assert call('POST','/rest/users/login',{'email':'user1@example.test','password':'OldPass1!'},key=False)[0]==401
status,body,_=call('POST','/rest/users/login',{'email':'user1@example.test','password':'OldPass1!'})
assert status==200 and body['token']
token=body['token']
status,body,_=call('GET','/rest/users/details',token=token)
assert status==200 and body['id']==1 and 'password' not in body
status,_,headers=call('DELETE','/rest/users/login')
assert status==405 and set(headers.get('Allow').split(', '))=={'GET','POST'}
assert call('GET','/rest/nonexistent')[0]==404
def upload(data, file_id, bearer=token):
    boundary='dhs-fixture-upload'
    body=(f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="fixture.png"\r\nContent-Type: image/png\r\n\r\n'.encode()+data+f'\r\n--{boundary}--\r\n'.encode())
    headers={'X-Adapter-Key':'fixture-service-key','Content-Type':'multipart/form-data; boundary='+boundary}
    if bearer: headers['Authorization']='Bearer '+bearer
    req=urllib.request.Request(base+'/rest/consultation/file?fileuuid='+file_id,data=body,headers=headers,method='POST')
    try: response=urllib.request.urlopen(req)
    except urllib.error.HTTPError as exc: response=exc
    raw=response.read()
    assert response.headers.get('Set-Cookie') is None
    return response.status,json.loads(raw) if raw else None
png=base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j4GQAAAAASUVORK5CYII=')
file_id=str(uuid.uuid4())
assert upload(png,file_id,bearer='')[0]==401
assert upload(png,file_id)==(200,len(png))
assert upload(png,file_id)[0]==409
assert upload(b'not an image',str(uuid.uuid4()))[0]==415
assert call('POST','/rest/users/logout',token=token)[0]==200
assert call('GET','/rest/users/details',token=token)[0]==401
assert call('POST','/rest/users/requestPasswordReset',{'email':'user1@example.test','passwordResetLink':'https://example.test/reset?ott='})[:2]==(200,None)
print('13 HTTP checks passed: routing, auth, real multipart upload, duplicate/type checks, logout, reset, no cookies.')
