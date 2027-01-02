import assert from 'node:assert/strict'

import { normalizeExternalLink } from '../src/utils/externalLink.js'

assert.equal(normalizeExternalLink(' `https://qm.qq.com/q/FDk7U0YtyO` '), 'https://qm.qq.com/q/FDk7U0YtyO')
assert.equal(normalizeExternalLink('javascript:alert(1)'), '')
assert.equal(normalizeExternalLink('//evil.example/phish'), '')
assert.equal(normalizeExternalLink('https://beian.miit.gov.cn@evil.example/'), '')
assert.equal(normalizeExternalLink(`https://${'demo'}:${'val'}@example.com/`), '')

console.log('External link tests passed')
