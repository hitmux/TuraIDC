/**
 * Visibility-aware Poller 单元测试
 */
import assert from 'node:assert/strict'
import { createVisibilityAwarePoller } from '../runtime/polling.ts'

function createMockDocument(initialState = 'visible') {
  let state = initialState
  const listeners = new Set()
  return {
    get visibilityState() {
      return state
    },
    setState(nextState) {
      state = nextState
      for (const listener of Array.from(listeners)) {
        listener()
      }
    },
    addEventListener(type, listener) {
      if (type === 'visibilitychange') listeners.add(listener)
    },
    removeEventListener(type, listener) {
      if (type === 'visibilitychange') listeners.delete(listener)
    },
    listenerCount() {
      return listeners.size
    },
  }
}

async function runTests() {
  const doc = createMockDocument('visible')
  let count = 0

  const poller = createVisibilityAwarePoller({
    intervalMs: 120,
    immediate: true,
    documentRef: doc,
    task: () => {
      count += 1
    },
  })

  // 1. immediate=true 启动时立即执行一次，并绑定 visibilitychange
  poller.start()
  assert.equal(poller.isRunning(), true, '启动后应处于运行状态')
  assert.equal(count, 1, 'immediate=true 启动时应立即执行一次')
  assert.equal(doc.listenerCount(), 1, '应绑定 1 个 visibilitychange 监听')

  // 2. 切到 hidden 暂停定时器
  doc.setState('hidden')
  const countWhenHidden = count
  await new Promise((r) => setTimeout(r, 260))
  assert.equal(count, countWhenHidden, 'hidden 期间不应触发定时轮询')

  // 3. 恢复 visible 时立即执行一次并重启定时
  doc.setState('visible')
  assert.equal(count, countWhenHidden + 1, '恢复 visible 时应立即执行一次')
  await new Promise((r) => setTimeout(r, 180))
  assert.ok(count >= countWhenHidden + 2, '恢复 visible 后应重启定时轮询')

  // 4. stop 后停止定时并移除监听
  poller.stop()
  assert.equal(poller.isRunning(), false, 'stop 后应处于停止状态')
  assert.equal(doc.listenerCount(), 0, 'stop 后应移除 visibilitychange 监听')
  const countAfterStop = count
  doc.setState('hidden')
  doc.setState('visible')
  await new Promise((r) => setTimeout(r, 180))
  assert.equal(count, countAfterStop, 'stop 后不再执行任何轮询')

  // 5. 异步 task 防重入（inFlight 期间后续定时 tick 与 visible 切换不得重叠触发）
  {
    const doc2 = createMockDocument('visible')
    let activeCalls = 0
    let maxConcurrent = 0
    let totalCalls = 0
    let resolveCurrent = null

    const asyncPoller = createVisibilityAwarePoller({
      intervalMs: 100,
      immediate: true,
      documentRef: doc2,
      task: () => {
        totalCalls += 1
        activeCalls += 1
        maxConcurrent = Math.max(maxConcurrent, activeCalls)
        return new Promise((resolve) => {
          resolveCurrent = () => {
            activeCalls -= 1
            resolve()
          }
        })
      },
    })

    asyncPoller.start()
    assert.equal(totalCalls, 1, '首次异步 task 应已启动')
    // 等待超过两个 interval，期间 task 尚未 resolve，不应重入
    await new Promise((r) => setTimeout(r, 260))
    doc2.setState('hidden')
    doc2.setState('visible')
    assert.equal(totalCalls, 1, 'inFlight 期间定时与 visible 恢复均不应重入')
    assert.equal(maxConcurrent, 1, '异步 task 最大并发数应始终为 1')

    // 释放当前异步任务后，后续 tick 应能正常再次执行
    resolveCurrent()
    await new Promise((r) => setTimeout(r, 150))
    assert.ok(totalCalls >= 2, '前一次异步 task 完成后应恢复后续轮询')
    asyncPoller.stop()
    if (resolveCurrent) resolveCurrent()
  }

  // 6. 异步异常应被安全吞没且不抛 unhandledRejection，并释放 inFlight
  {
    const doc3 = createMockDocument('visible')
    let unhandledCount = 0
    const onUnhandled = () => {
      unhandledCount += 1
    }
    process.on('unhandledRejection', onUnhandled)

    let rejectCalls = 0
    const errorPoller = createVisibilityAwarePoller({
      intervalMs: 100,
      immediate: true,
      documentRef: doc3,
      task: async () => {
        rejectCalls += 1
        throw new Error('async polling failure')
      },
    })

    try {
      errorPoller.start()
      await new Promise((r) => setTimeout(r, 250))
      errorPoller.stop()
      assert.ok(rejectCalls >= 2, '异步异常后 inFlight 应释放并允许后续轮询继续执行')
      assert.equal(unhandledCount, 0, '异步异常不应触发 unhandledRejection')
    } finally {
      process.off('unhandledRejection', onUnhandled)
    }
  }

  // 7. start(overrideIntervalMs) 后再次无参 start() 应恢复默认 intervalMs
  {
    const doc4 = createMockDocument('visible')
    let tickCount = 0
    const intervalPoller = createVisibilityAwarePoller({
      intervalMs: 100,
      immediate: false,
      documentRef: doc4,
      task: () => {
        tickCount += 1
      },
    })

    // 先以较长间隔覆盖启动
    intervalPoller.start(1000)
    await new Promise((r) => setTimeout(r, 240))
    assert.equal(tickCount, 0, '覆盖为 1000ms 后 240ms 内不应触发')

    // 无参重启应恢复默认 100ms
    intervalPoller.start()
    await new Promise((r) => setTimeout(r, 260))
    intervalPoller.stop()
    assert.ok(tickCount >= 2, '无参 start() 应恢复构造时的默认 100ms 间隔')
  }

  // 8. stop/start 后旧的未完成 Promise 不应阻塞新一代轮询
  {
    const doc5 = createMockDocument('visible')
    let calls = 0
    let resolveOld
    const restartPoller = createVisibilityAwarePoller({
      intervalMs: 100,
      immediate: true,
      documentRef: doc5,
      task: () => {
        calls += 1
        if (calls === 1) return new Promise((resolve) => { resolveOld = resolve })
      },
    })
    restartPoller.start()
    assert.equal(calls, 1)
    restartPoller.stop()
    restartPoller.start()
    assert.equal(calls, 2, '重启后新一代 task 应立即执行')
    resolveOld()
    restartPoller.stop()
  }

  console.log('polling tests passed')
}

await runTests()
