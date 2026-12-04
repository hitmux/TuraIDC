export interface VisibilityDocumentLike {
  readonly visibilityState: string;
  addEventListener: (_type: 'visibilitychange', _listener: () => void) => void;
  removeEventListener: (_type: 'visibilitychange', _listener: () => void) => void;
}

export interface VisibilityAwarePollerOptions {
  intervalMs: number;
  task: () => void | Promise<void>;
  /** 启动时是否立即执行一次 task（页面处于 hidden 时推迟到恢复 visible 执行） */
  immediate?: boolean;
  /** 从 hidden 恢复 visible 时是否立即执行一次 task，默认 true */
  runOnVisible?: boolean;
  /** 可选注入 document，便于单元测试与 SSR 隔离 */
  documentRef?: VisibilityDocumentLike | null;
}

export interface VisibilityAwarePoller {
  start: (_overrideIntervalMs?: number) => void;
  stop: () => void;
  isRunning: () => boolean;
}

/**
 * 可见性感知轮询器：
 * - 页面切到后台（visibilityState === 'hidden'）时自动暂停定时器，避免后台无意义请求；
 * - 恢复可见（visibilityState === 'visible'）时立即执行一次并重启定时；
 * - 调用 stop() 时彻底清理定时器与 visibilitychange 事件监听。
 */
export function createVisibilityAwarePoller(options: VisibilityAwarePollerOptions): VisibilityAwarePoller {
  const defaultIntervalMs = Math.max(100, Number(options.intervalMs || 1000));
  let currentIntervalMs = defaultIntervalMs;
  let active = false;
  let inFlight = false;
  let generation = 0;
  let timerId: ReturnType<typeof setInterval> | null = null;
  let listenerBound = false;

  const getDocument = (): VisibilityDocumentLike | null => {
    if (options.documentRef !== undefined) {
      return options.documentRef;
    }
    return typeof document !== 'undefined' ? document : null;
  };

  const clearTimer = () => {
    if (timerId !== null) {
      clearInterval(timerId);
      timerId = null;
    }
  };

  const runTask = () => {
    if (inFlight) {
      return;
    }
    inFlight = true;
    const taskGeneration = generation;
    const settle = () => {
      // stop/start 可能已经开启了新一代任务；旧 Promise 完成时不能清掉新状态。
      if (generation === taskGeneration) {
        inFlight = false;
      }
    };
    try {
      const result = options.task();
      if (result && typeof (result as PromiseLike<void>).then === 'function') {
        void Promise.resolve(result)
          .catch((): void => undefined)
          .finally(settle);
      } else {
        settle();
      }
    } catch {
      settle();
      // 调用方在 task 内部自行处理异常，防止未捕获同步异常中断轮询状态机
    }
  };

  const startTimer = () => {
    if (!active || timerId !== null) {
      return;
    }
    timerId = setInterval(() => {
      if (!active) {
        clearTimer();
        return;
      }
      runTask();
    }, currentIntervalMs);
  };

  const handleVisibilityChange = () => {
    if (!active) {
      return;
    }

    const doc = getDocument();
    if (!doc) {
      return;
    }

    if (doc.visibilityState === 'hidden') {
      clearTimer();
      return;
    }

    if (doc.visibilityState === 'visible' && timerId === null) {
      if (options.runOnVisible !== false) {
        runTask();
      }
      // task 内部可能同步调用了 stop()，确认仍处于 active 才重启定时器
      if (active) {
        startTimer();
      }
    }
  };

  const bindVisibilityListener = () => {
    const doc = getDocument();
    if (!doc || listenerBound) {
      return;
    }
    doc.addEventListener('visibilitychange', handleVisibilityChange);
    listenerBound = true;
  };

  const unbindVisibilityListener = () => {
    const doc = getDocument();
    if (!doc || !listenerBound) {
      return;
    }
    doc.removeEventListener('visibilitychange', handleVisibilityChange);
    listenerBound = false;
  };

  const stop = () => {
    active = false;
    generation += 1;
    // 允许新一代 start() 立即运行；旧一代 Promise 的完成回调由 generation 防护。
    inFlight = false;
    clearTimer();
    unbindVisibilityListener();
  };

  const start = (overrideIntervalMs?: number) => {
    stop();
    if (overrideIntervalMs !== undefined && Number.isFinite(Number(overrideIntervalMs))) {
      currentIntervalMs = Math.max(100, Number(overrideIntervalMs));
    } else {
      currentIntervalMs = defaultIntervalMs;
    }
    active = true;
    bindVisibilityListener();

    const doc = getDocument();
    if (doc && doc.visibilityState === 'hidden') {
      return;
    }

    if (options.immediate) {
      runTask();
    }
    if (active) {
      startTimer();
    }
  };

  return {
    start,
    stop,
    isRunning: () => active,
  };
}
