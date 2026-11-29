import assert from 'node:assert/strict'

import { resolveSafeInternalPath, sanitizeHttpUrl } from '../runtime/url.ts'

// sanitizeHttpUrl: 放行合法 http/https
assert.equal(sanitizeHttpUrl('https://example.com/path?a=1#top'), 'https://example.com/path?a=1#top')
assert.equal(sanitizeHttpUrl('http://127.0.0.1:8080/panel'), 'http://127.0.0.1:8080/panel')
assert.equal(sanitizeHttpUrl('  https://example.com/login  '), 'https://example.com/login')

// sanitizeHttpUrl: 默认拒绝相对路径，开启 allowRelative 时仅放行单斜杠站内路径
assert.equal(sanitizeHttpUrl('/client/dashboard'), '')
assert.equal(sanitizeHttpUrl('/client/dashboard?tab=1', { allowRelative: true }), '/client/dashboard?tab=1')
assert.equal(sanitizeHttpUrl('//evil.example/path', { allowRelative: true }), '')
assert.equal(sanitizeHttpUrl('/\\evil.example/path', { allowRelative: true }), '')
assert.equal(sanitizeHttpUrl('\\\\evil.example/path', { allowRelative: true }), '')

// sanitizeHttpUrl: 拒绝危险协议与控制字符绕过
assert.equal(sanitizeHttpUrl('javascript:alert(1)'), '')
assert.equal(sanitizeHttpUrl('  JaVa\tScRiPt:alert(1)'), '')
assert.equal(sanitizeHttpUrl('data:text/html,<script>alert(1)</script>'), '')
assert.equal(sanitizeHttpUrl('vbscript:msgbox(1)'), '')
assert.equal(sanitizeHttpUrl('file:///etc/passwd'), '')
assert.equal(sanitizeHttpUrl('//evil.example'), '')
assert.equal(sanitizeHttpUrl(''), '')
assert.equal(sanitizeHttpUrl(null), '')

// resolveSafeInternalPath: 放行合法站内路径
assert.equal(resolveSafeInternalPath('/client/dashboard', '/'), '/client/dashboard')
assert.equal(resolveSafeInternalPath('/admin/users?page=2#top', '/admin'), '/admin/users?page=2#top')
assert.equal(resolveSafeInternalPath('%2Fadmin%2Forders%3Fid%3D9', '/admin'), '/admin/orders?id=9')

// resolveSafeInternalPath: 拒绝协议相对、反斜杠、外站、控制字符与非法编码
assert.equal(resolveSafeInternalPath('//evil.example/login', '/client/dashboard'), '/client/dashboard')
assert.equal(resolveSafeInternalPath('/\\evil.example/login', '/client/dashboard'), '/client/dashboard')
assert.equal(resolveSafeInternalPath('%2F%2Fevil.example', '/client/dashboard'), '/client/dashboard')
assert.equal(resolveSafeInternalPath('%2F%5Cevil.example', '/client/dashboard'), '/client/dashboard')
assert.equal(resolveSafeInternalPath('https://evil.example', '/client/dashboard'), '/client/dashboard')
assert.equal(resolveSafeInternalPath('javascript:alert(1)', '/client/dashboard'), '/client/dashboard')
assert.equal(resolveSafeInternalPath('/%E0%A4%A', '/client/dashboard'), '/client/dashboard')
assert.equal(resolveSafeInternalPath('/client/a\nb', '/client/dashboard'), '/client/dashboard')
assert.equal(resolveSafeInternalPath('', '/client/dashboard'), '/client/dashboard')
assert.equal(resolveSafeInternalPath(['/client/orders'], '/client/dashboard'), '/client/dashboard')

console.log('url helper tests passed')
