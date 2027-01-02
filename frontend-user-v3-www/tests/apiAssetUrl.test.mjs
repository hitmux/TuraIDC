import assert from 'node:assert/strict'

import {
  resolveApiAssetUrl,
  resolveApiOrigin,
  rewriteApiAssetUrlsInHtml,
} from '../src/utils/apiAssetUrl.js'

const apiBaseUrl = 'https://api.example.com/api'

assert.equal(resolveApiOrigin(apiBaseUrl), 'https://api.example.com')
assert.equal(resolveApiAssetUrl('/uploads/content/cover.png', apiBaseUrl), 'https://api.example.com/uploads/content/cover.png')
assert.equal(resolveApiAssetUrl('/media/home/video.mp4', apiBaseUrl), 'https://api.example.com/media/home/video.mp4')
assert.equal(resolveApiAssetUrl('uploads/content/cover.png', apiBaseUrl), 'https://api.example.com/uploads/content/cover.png')
assert.equal(resolveApiAssetUrl('/branding/logo.svg', apiBaseUrl), '/branding/logo.svg')
assert.equal(resolveApiAssetUrl('https://cdn.example.com/image.png', apiBaseUrl), 'https://cdn.example.com/image.png')
assert.equal(resolveApiAssetUrl(' `https://api.25y.cn/media/logo.png` ', apiBaseUrl), 'https://api.25y.cn/media/logo.png')
assert.equal(resolveApiAssetUrl('//evil.example/logo.png', apiBaseUrl), '')
assert.equal(resolveApiAssetUrl('/\\evil.example/logo.png', apiBaseUrl), '')
assert.equal(resolveApiAssetUrl(`https://${'demo'}:${'val'}@evil.example/logo.png`, apiBaseUrl), '')
assert.equal(resolveApiAssetUrl('data:image/svg+xml;base64,PHN2Zz4=', apiBaseUrl), '')
assert.equal(resolveApiAssetUrl('data:text/html,<script>alert(1)</script>', apiBaseUrl), '')
assert.equal(resolveApiAssetUrl('javascript:alert(1)', apiBaseUrl), '')
assert.equal(resolveApiAssetUrl('data:image/png;base64,iVBORw0KGgo=', apiBaseUrl), 'data:image/png;base64,iVBORw0KGgo=')
assert.equal(resolveApiOrigin(`https://${'demo'}:${'val'}@api.example.com/api`), '')
assert.equal(
  rewriteApiAssetUrlsInHtml('<img src="/uploads/a.png"><video poster="/media/poster.jpg"></video><a href="uploads/file.pdf">附件</a>', apiBaseUrl),
  '<img src="https://api.example.com/uploads/a.png"><video poster="https://api.example.com/media/poster.jpg"></video><a href="https://api.example.com/uploads/file.pdf">附件</a>',
)

console.log('API asset URL tests passed')
