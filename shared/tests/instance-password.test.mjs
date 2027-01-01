import assert from 'node:assert/strict'
import { test } from 'node:test'

import { generateInstancePassword } from '../runtime/instancePassword.ts'

const ALLOWED =
  'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#*_-+='
const CATEGORY_PATTERNS = [/[a-z]/, /[A-Z]/, /[2-9]/, /[!@#*_\-+=]/]

test('instance password meets upstream panels category and character rules', () => {
  for (let sample = 0; sample < 300; sample += 1) {
    const password = generateInstancePassword()
    assert.equal(password.length, 16)
    assert.equal(new Set(password).size, 16)
    for (const char of password) {
      assert.ok(ALLOWED.includes(char), `unexpected char: ${char}`)
    }
    for (const pattern of CATEGORY_PATTERNS) {
      assert.match(password, pattern)
    }
    assert.doesNotMatch(password, /[lIO01/$%^&()]/)
  }
})

test('instance password output is shuffled across character categories', () => {
  const sampleList = Array.from({ length: 100 }, () =>
    generateInstancePassword(),
  )
  const samples = new Set(sampleList)
  assert.ok(samples.size > 1)
  assert.ok(
    sampleList.some((password) => !/^[a-z][A-Z][2-9][!@#*_\-+=]/.test(password)),
    'expected shuffled passwords not all starting with fixed category order',
  )
  const firstCategories = new Set(
    sampleList.map((password) =>
      CATEGORY_PATTERNS.findIndex((pattern) => pattern.test(password[0])),
    ),
  )
  firstCategories.delete(-1)
  assert.ok(
    firstCategories.size >= 3,
    `expected first character to span multiple categories, got ${firstCategories.size}`,
  )
})
