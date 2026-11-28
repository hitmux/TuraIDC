import assert from 'node:assert/strict'

import { AiApiError, createAiClient } from '../runtime/ai/client.ts'
import { useAiChat } from '../runtime/ai/composer.ts'

// 1. client.sendMessageStream: readSseStream 过程中收到 AbortError 时返回 null，不抛异常
{
  const abortError = new DOMException('Aborted', 'AbortError')
  const controller = new AbortController()
  const stream = new ReadableStream({
    pull() {
      controller.abort()
      throw abortError
    },
  })

  const client = createAiClient({
    baseURL: 'https://api.example.test/api',
    sessionHeaders: async () => ({ 'X-Browser-Session': 'v1' }),
    fetchImpl: async () =>
      new Response(stream, {
        status: 200,
        headers: { 'Content-Type': 'text/event-stream; charset=utf-8' },
      }),
  })

  const result = await client.sendMessageStream(
    { conversation_id: null, channel: 'console', message: 'hello', permission_mode: 'confirm', subject: null },
    {},
    controller.signal,
  )
  assert.equal(result, null, 'SSE 流读取被中止时应干净返回 null')
}

const sessionMap = new Map()
const previousSessionStorage = globalThis.sessionStorage
globalThis.sessionStorage = {
  getItem: (key) => sessionMap.get(key) ?? null,
  setItem: (key, value) => {
    sessionMap.set(key, String(value))
  },
  removeItem: (key) => {
    sessionMap.delete(key)
  },
}

const baseBootstrap = {
  enabled: true,
  channel: 'console',
  permission_mode: 'confirm',
  allowed_permission_modes: ['read_only', 'confirm'],
  tools: [],
  quota: { daily_limit: 100, used_today: 0, remaining: 100 },
}

function createStubClient(overrides) {
  return {
    bootstrap: async () => baseBootstrap,
    listConversations: async () => ({ list: [], total: 0, page: 1, page_size: 20 }),
    createConversation: async () => ({ id: 1, title: '', channel: 'console', permission_mode: 'confirm', message_count: 0, last_message_at: null, created_at: null }),
    getConversation: async () => ({ conversation: { id: 1, title: '', channel: 'console', permission_mode: 'confirm', message_count: 0, last_message_at: null, created_at: null }, messages: [], pending_actions: [] }),
    updateConversation: async () => ({ id: 1, title: '', channel: 'console', permission_mode: 'confirm', message_count: 0, last_message_at: null, created_at: null }),
    deleteConversation: async () => null,
    sendMessage: async () => {
      throw new Error('sendMessage should not be called')
    },
    sendMessageStream: async () => null,
    confirmAction: async () => ({ status: 'done', summary: '' }),
    rejectAction: async () => ({ status: 'rejected', summary: '' }),
    ...overrides,
  }
}

// 2. composer.send: 用户中止触发 AbortError 或 signal.aborted 时绝不回退调用 sendMessage
{
  sessionMap.clear()
  let fallbackCalls = 0
  let chatRef = null
  const client = createStubClient({
    sendMessage: async () => {
      fallbackCalls += 1
      return {
        conversation_id: 1,
        message_id: 1,
        content: 'fallback',
        tool_runs: [],
        pending_actions: [],
        permission_mode: 'confirm',
        usage: { prompt_tokens: 0, completion_tokens: 0, total_tokens: 0 },
        quota: baseBootstrap.quota,
      }
    },
    sendMessageStream: async (_payload, handlers, signal) => {
      handlers.onDelta?.('部分内容')
      chatRef.stop()
      assert.equal(signal?.aborted, true)
      throw new DOMException('Aborted', 'AbortError')
    },
  })

  chatRef = useAiChat(client, { channel: 'console', autoLoad: false })
  await chatRef.loadBootstrap()
  await chatRef.send('测试中止')

  assert.equal(fallbackCalls, 0, '中止流式输出时不得回退重发 sendMessage')
  assert.equal(chatRef.error.value, '', '主动中止不应写入错误提示')
  assert.equal(chatRef.messages.value[1].content, '部分内容', '主动中止应保留已生成内容')
  assert.equal(chatRef.messages.value[1].streaming, false)
}

// 3. composer.send: 4xx AiApiError（含 429 与 42200）不得回退调用 sendMessage
for (const code of [429, 42200]) {
  sessionMap.clear()
  let fallbackCalls = 0
  const client = createStubClient({
    sendMessage: async () => {
      fallbackCalls += 1
      return {
        conversation_id: 1,
        message_id: 1,
        content: 'unexpected',
        tool_runs: [],
        pending_actions: [],
        permission_mode: 'confirm',
        usage: { prompt_tokens: 0, completion_tokens: 0, total_tokens: 0 },
        quota: baseBootstrap.quota,
      }
    },
    sendMessageStream: async () => {
      throw new AiApiError(code, `拒绝请求 ${code}`)
    },
  })

  const chat = useAiChat(client, { channel: 'console', autoLoad: false })
  await chat.loadBootstrap()
  await chat.send('测试 4xx 不回退')

  assert.equal(fallbackCalls, 0, `4xx AiApiError (${code}) 不应回退非流式端点`)
  assert.equal(chat.error.value, `拒绝请求 ${code}`)
  assert.equal(chat.messages.value[1].error, true)
}

// 4. composer.send: 真实传输错误回退时复用 onMeta 存入的 conversation_id，避免首轮重复建会话
{
  sessionMap.clear()
  const fallbackPayloads = []
  const client = createStubClient({
    sendMessage: async (payload) => {
      fallbackPayloads.push(payload)
      return {
        conversation_id: payload.conversation_id ?? 999,
        message_id: 12,
        content: '回退成功',
        tool_runs: [],
        pending_actions: [],
        permission_mode: 'confirm',
        usage: { prompt_tokens: 1, completion_tokens: 1, total_tokens: 2 },
        quota: baseBootstrap.quota,
      }
    },
    sendMessageStream: async (_payload, handlers) => {
      handlers.onMeta?.({ conversation_id: 77, message_id: null })
      throw new AiApiError(502, '网关不支持流式')
    },
  })

  const chat = useAiChat(client, { channel: 'console', autoLoad: false })
  await chat.loadBootstrap()
  await chat.send('首轮回退测试')

  assert.equal(fallbackPayloads.length, 1, '5xx/传输错误应回退非流式端点')
  assert.equal(fallbackPayloads[0].conversation_id, 77, '首轮回退必须复用已落库的 conversation_id')
  assert.equal(chat.conversation.value?.id, 77)
  assert.equal(chat.messages.value[1].content, '回退成功')
}

if (previousSessionStorage === undefined) {
  delete globalThis.sessionStorage
} else {
  globalThis.sessionStorage = previousSessionStorage
}

console.log('ai runtime tests passed')
