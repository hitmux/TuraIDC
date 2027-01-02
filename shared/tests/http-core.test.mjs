/**
 * Shared HTTP Core 单元测试
 * 运行: node --experimental-strip-types ./tests/http-core.test.mjs
 */
import assert from 'node:assert/strict'

import {
  assertSameApiOrigin,
  isSafeRequest,
  isWriteRequest,
  createRequestId,
  buildSafeRequestKey,
  serializeKeyPart,
  isRetryableNetworkError,
  resolveSafeRetryLimit,
  resolveSafeRetryDelay,
  attachSafeRequestDedupe,
} from '../runtime/http/core.ts'

// 1. isSafeRequest
assert.equal(isSafeRequest('get'), true, 'GET 是安全方法')
assert.equal(isSafeRequest('GET'), true, 'GET(大写) 是安全方法')
assert.equal(isSafeRequest('head'), true, 'HEAD 是安全方法')
assert.equal(isSafeRequest('options'), true, 'OPTIONS 是安全方法')
assert.equal(isSafeRequest('post'), false, 'POST 不是安全方法')
assert.equal(isSafeRequest('put'), false, 'PUT 不是安全方法')
assert.equal(isSafeRequest('delete'), false, 'DELETE 不是安全方法')
assert.equal(isSafeRequest(''), false, '空字符串不是安全方法')

// 2. isWriteRequest
assert.equal(isWriteRequest('post'), true, 'POST 是写方法')
assert.equal(isWriteRequest('put'), true, 'PUT 是写方法')
assert.equal(isWriteRequest('patch'), true, 'PATCH 是写方法')
assert.equal(isWriteRequest('delete'), true, 'DELETE 是写方法')
assert.equal(isWriteRequest('get'), false, 'GET 不是写方法')

// 3. createRequestId 生成 UUID 格式
{
  const id = createRequestId()
  assert.equal(typeof id, 'string', 'requestId 应为字符串')
  assert.ok(id.length > 0, 'requestId 不应为空')
  // 应包含 '-' 分隔符（UUID 格式）
  assert.ok(id.includes('-'), 'requestId 应为 UUID 格式')
}

// 4. serializeKeyPart
assert.equal(serializeKeyPart(null), '', 'null 应序列化为空字符串')
assert.equal(serializeKeyPart(undefined), '', 'undefined 应序列化为空字符串')
assert.equal(serializeKeyPart('hello'), 'hello', '字符串应不变')
assert.equal(serializeKeyPart(42), '42', '数字应序列化为字符串')
assert.equal(serializeKeyPart([1, 2, 3]), '[1,2,3]', '数组应序列化')
assert.equal(serializeKeyPart({ a: 1, b: 2 }), '{a:1,b:2}', '对象应按键排序序列化')
{
  const date = new Date('2026-01-01T00:00:00.000Z')
  assert.ok(serializeKeyPart(date).startsWith('2026'), 'Date 应序列化为 ISO 字符串')
}

// 5. buildSafeRequestKey 相同请求生成相同 key
{
  const key1 = buildSafeRequestKey({ method: 'get', baseURL: '/api', url: '/users', params: { page: 1 } })
  const key2 = buildSafeRequestKey({ method: 'get', baseURL: '/api', url: '/users', params: { page: 1 } })
  assert.equal(key1, key2, '相同请求应生成相同 key')
}
{
  const key1 = buildSafeRequestKey({ method: 'get', url: '/users', __safeRequestScope: 'session-a' })
  const key2 = buildSafeRequestKey({ method: 'get', url: '/users', __safeRequestScope: 'session-b' })
  assert.notEqual(key1, key2, '不同会话不应共享安全请求去重结果')
}
{
  const key1 = buildSafeRequestKey({ method: 'get', url: '/users', params: { page: 1 } })
  const key2 = buildSafeRequestKey({ method: 'get', url: '/users', params: { page: 2 } })
  assert.notEqual(key1, key2, '不同参数应生成不同 key')
}

// 6. resolveSafeRetryLimit
assert.equal(resolveSafeRetryLimit(3), 3, '显式指定次数应保留')
assert.equal(typeof resolveSafeRetryLimit(), 'number', '默认值应为数字')

// 7. resolveSafeRetryDelay 递增延迟
{
  const delay1 = resolveSafeRetryDelay({}, 1)
  const delay2 = resolveSafeRetryDelay({}, 2)
  // 第二次重试延迟应 >= 第一次
  assert.ok(delay2 >= delay1, '第二次重试延迟不应小于第一次')
}

// 8. isRetryableNetworkError — 取消的请求不重试
{
  assert.equal(isRetryableNetworkError({ code: 'ERR_CANCELED' }), false, '取消的请求不应重试')
  assert.equal(isRetryableNetworkError({ name: 'CanceledError' }), false, 'CanceledError 不应重试')
}

// 9. isRetryableNetworkError — 可重试状态码
{
  for (const code of [408, 425, 429, 500, 502, 503, 504]) {
    assert.equal(isRetryableNetworkError({ response: { status: code } }), true, `${code} 应可重试`)
  }
}

// 10. isRetryableNetworkError — 不可重试状态码
{
  assert.equal(isRetryableNetworkError({ response: { status: 400 } }), false, '400 不应重试')
  assert.equal(isRetryableNetworkError({ response: { status: 404 } }), false, '404 不应重试')
}

// 11. isRetryableNetworkError — 网络错误应可重试
{
  assert.equal(isRetryableNetworkError({ code: 'ECONNABORTED' }), true, 'ECONNABORTED 应可重试')
  assert.equal(isRetryableNetworkError({ code: 'ETIMEDOUT' }), true, 'ETIMEDOUT 应可重试')
  assert.equal(isRetryableNetworkError({ code: 'ERR_NETWORK' }), true, 'ERR_NETWORK 应可重试')
}

// 12. isRetryableNetworkError — timeout/network 关键字
{
  assert.equal(isRetryableNetworkError({ message: 'request timeout' }), true, 'timeout 消息应可重试')
  assert.equal(isRetryableNetworkError({ message: 'network error occurred' }), true, 'network error 消息应可重试')
  assert.equal(isRetryableNetworkError({ message: 'Failed to fetch' }), true, 'Failed to fetch 应可重试')
}

// 13. buildSafeRequestKey 考虑 responseType
{
  const key1 = buildSafeRequestKey({ method: 'get', url: '/data', responseType: 'json' })
  const key2 = buildSafeRequestKey({ method: 'get', url: '/data', responseType: 'blob' })
  assert.notEqual(key1, key2, '不同 responseType 应生成不同 key')
}

// 14. resolveSafeRetryDelay — 带 retry-after 头
{
  const delay = resolveSafeRetryDelay({ response: { headers: { 'retry-after': '5' } } }, 1)
  assert.ok(delay > 0 && delay <= 5000, 'retry-after 头应限制延迟上限')
}

// 15. buildSafeRequestKey 忽略非请求语义字段
{
  const key1 = buildSafeRequestKey({ method: 'get', url: '/users', params: { page: 1 }, timeout: 5000, silentError: false })
  const key2 = buildSafeRequestKey({ method: 'get', url: '/users', params: { page: 1 }, timeout: 30000, silentError: true })
  assert.equal(key1, key2, '不同 timeout 与 silentError 应生成相同 key')
}

// 16. 重复 attach 去重适配器时仍调用原始 adapter
{
  let rawAdapterCalls = 0
  const rawAdapter = async (cfg) => {
    rawAdapterCalls += 1
    return { status: 200, data: { ok: true }, headers: {}, config: cfg }
  }
  const config = { method: 'get', url: '/retry-dedupe-check', __safeRequestKey: 'dedupe-test', adapter: rawAdapter }
  attachSafeRequestDedupe(config, rawAdapter)
  const firstWrapped = config.adapter
  attachSafeRequestDedupe(config, rawAdapter)
  assert.equal(config.__rawAdapter, rawAdapter, '应缓存原始 adapter')
  assert.notEqual(config.adapter, rawAdapter, 'config.adapter 应为去重包装函数')
  assert.notEqual(config.__rawAdapter, firstWrapped, '不得把旧包装函数当成原始 adapter')
  const response = await config.adapter(config)
  assert.equal(response.status, 200)
  assert.equal(rawAdapterCalls, 1)
}

// 17. SEC-040: assertSameApiOrigin 兼容相对与绝对 VITE_API_BASE_URL，拦截跨源与协议相对地址
{
  // 相对路径基址（如 /api）
  assert.doesNotThrow(() =>
    assertSameApiOrigin(
      { baseURL: '/api', url: '/v2/client/me', allowAbsoluteUrls: false },
      '/api',
      'https://console.example.com',
    ),
  )

  for (const badConfig of [
    { baseURL: '/api', url: 'https://evil.example/steal', withCredentials: true, headers: { 'X-CSRF-TOKEN': 'secret' } },
    { baseURL: '/api', url: '//evil.example/steal', withCredentials: true, headers: { 'X-CSRF-TOKEN': 'secret' } },
    { baseURL: '/api', url: '/\\evil.example/steal', withCredentials: true, headers: { 'X-CSRF-TOKEN': 'secret' } },
    { baseURL: 'https://evil.example/api', url: '/v2/client/me', withCredentials: true, headers: { 'X-CSRF-TOKEN': 'secret' } },
  ]) {
    assert.throws(
      () => assertSameApiOrigin(badConfig, '/api', 'https://console.example.com'),
      /Blocked cross-origin API request/,
      `相对基址应拦截跨源请求: ${badConfig.url}`,
    )
    assert.equal(badConfig.withCredentials, false, '被拦截请求应关闭 withCredentials')
    assert.equal(badConfig.headers['X-CSRF-TOKEN'], undefined, '被拦截请求应清理 X-CSRF-TOKEN')
  }

  // 绝对路径基址（如 https://api.example.com/api/v2）
  assert.doesNotThrow(() =>
    assertSameApiOrigin(
      { baseURL: 'https://api.example.com/api/v2', url: '/client/me', allowAbsoluteUrls: false },
      'https://api.example.com/api/v2',
      'https://console.example.com',
    ),
  )
  assert.doesNotThrow(() =>
    assertSameApiOrigin(
      { url: 'https://api.example.com/api/v2/admin/auth/info', allowAbsoluteUrls: false },
      'https://api.example.com/api/v2',
      'https://admin.example.com',
    ),
  )

  for (const badUrl of [
    'https://evil.example/x',
    'http://api.example.com/api/v2/client/me',
    '//evil.example/x',
    '/\\evil.example/x',
    'https://api.example.com@evil.example/x',
    'javascript:alert(1)',
  ]) {
    const cfg = {
      baseURL: 'https://api.example.com/api/v2',
      url: badUrl,
      withCredentials: true,
      headers: { 'X-CSRF-TOKEN': 'secret', Authorization: 'Bearer tok' },
    }
    assert.throws(
      () => assertSameApiOrigin(cfg, 'https://api.example.com/api/v2', 'https://console.example.com'),
      /Blocked cross-origin API request/,
      `绝对基址应拦截跨源/伪造请求: ${badUrl}`,
    )
    assert.equal(cfg.withCredentials, false)
    assert.equal(cfg.headers['X-CSRF-TOKEN'], undefined)
    assert.equal(cfg.headers.Authorization, undefined)
  }
}

console.log('http core tests passed')