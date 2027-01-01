// 登录、注册、找回密码与路由守卫共用的回跳校验。
// 返回值始终是站内绝对路径；只解码到能判断路径安全为止，原始查询参数的编码保持不动，
// 避免把支付回跳里的嵌套查询（如 next=%2F...%26...）重复解码后拆坏。
const MAX_DECODE_DEPTH = 8;

function hasControlChar(value: string): boolean {
  for (let index = 0; index < value.length; index += 1) {
    const code = value.charCodeAt(index);
    if (code <= 0x1f || (code >= 0x7f && code <= 0x9f) || code === 0x2028 || code === 0x2029) {
      return true;
    }
  }
  return false;
}

function hexValue(code: number): number {
  if (code >= 0x30 && code <= 0x39) return code - 0x30;
  if (code >= 0x41 && code <= 0x46) return code - 0x41 + 10;
  if (code >= 0x61 && code <= 0x66) return code - 0x61 + 10;
  return -1;
}

function parseHexByte(value: string, index: number): number {
  if (value.charCodeAt(index) !== 0x25 || index + 2 >= value.length) {
    return -1;
  }
  const hi = hexValue(value.charCodeAt(index + 1));
  const lo = hexValue(value.charCodeAt(index + 2));
  if (hi === -1 || lo === -1) {
    return -1;
  }
  return (hi << 4) | lo;
}

function utf8SequenceLength(leadByte: number): number {
  if (leadByte >= 0xc2 && leadByte <= 0xdf) return 2;
  if (leadByte >= 0xe0 && leadByte <= 0xef) return 3;
  if (leadByte >= 0xf0 && leadByte <= 0xf4) return 4;
  return 0;
}

// 容错单层百分号解码：逐段解码合法的 ASCII / UTF-8 %XX 序列，
// 保留孤立 `%` 或非法字节序列原样不动，避免单个非法片段导致整串放弃解码。
function decodePercentLenient(value: string): string {
  if (!value.includes('%')) {
    return value;
  }

  let result = '';
  for (let index = 0; index < value.length;) {
    if (value.charCodeAt(index) !== 0x25) {
      result += value[index];
      index += 1;
      continue;
    }

    const leadByte = parseHexByte(value, index);
    if (leadByte === -1) {
      result += '%';
      index += 1;
      continue;
    }

    if (leadByte < 0x80) {
      result += String.fromCharCode(leadByte);
      index += 3;
      continue;
    }

    const seqLen = utf8SequenceLength(leadByte);
    const seqEnd = index + seqLen * 3;
    if (seqLen > 0 && seqEnd <= value.length) {
      let allPercentHex = true;
      for (let offset = 1; offset < seqLen; offset += 1) {
        if (parseHexByte(value, index + offset * 3) === -1) {
          allPercentHex = false;
          break;
        }
      }

      if (allPercentHex) {
        try {
          result += decodeURIComponent(value.slice(index, seqEnd));
          index = seqEnd;
          continue;
        } catch {
          // 非法 UTF-8 序列：保留首字节字面量并继续扫描后续片段
        }
      }
    }

    result += value.slice(index, index + 3);
    index += 3;
  }

  return result;
}

// 整串只用于检查编码后的控制字符（路径/查询/hash 都拒绝）；不拿解码结果去跳转，
// 因此查询里的 https%3A%2F%2F、%26 等合法参数不会被拆开或误判成路径。
function hasEncodedControlChars(value: string): boolean {
  let probe = value;
  for (let depth = 0; depth < MAX_DECODE_DEPTH; depth += 1) {
    if (hasControlChar(probe)) {
      return true;
    }
    if (!probe.includes('%')) {
      return false;
    }

    const decoded = decodePercentLenient(probe);
    if (decoded === probe) {
      return false;
    }
    probe = decoded;
  }

  return hasControlChar(probe);
}

function isUnsafePath(path: string): boolean {
  return (
    !path.startsWith('/') ||
    // 拒绝协议相对地址及其编码/反斜杠变体；浏览器会把 \ 当成 / 处理。
    path.includes('//') ||
    path.includes('\\') ||
    hasControlChar(path)
  );
}

function isValidRedirectPath(path: string): boolean {
  if (isUnsafePath(path)) {
    return false;
  }

  // 逐层解码只用于校验：防止 %2F%2F、%5C、%09 或多重编码绕过；
  // 首层严格校验以拒绝原本就含非法百分号编码的路径（如 /client/%ZZ、/client/100%）；
  // 后续层对 %25 解出的字面量 `%` 容错跳过，并继续解码其余 %XX 序列直至收敛。
  let probe = path;
  for (let depth = 0; depth < MAX_DECODE_DEPTH; depth += 1) {
    if (!probe.includes('%')) {
      return true;
    }

    let decoded: string;
    if (depth === 0) {
      try {
        decoded = decodeURIComponent(probe);
      } catch {
        return false;
      }
    } else {
      decoded = decodePercentLenient(probe);
    }

    if (decoded === probe) {
      return true;
    }
    if (isUnsafePath(decoded)) {
      return false;
    }
    probe = decoded;
  }

  return false;
}

/**
 * 把 route.query.redirect 之类的原始值收敛成可安全跳转的站内绝对路径。
 *
 * 兼容两种入口：路由守卫/直接拼 URL 传入的已解码路径，以及退出登录用
 * encodeURIComponent 预编码过的路径；后者只解一层。
 */
export function resolveRedirectPath(raw: unknown, fallback = '/client/dashboard'): string {
  if (typeof raw !== 'string' || raw === '' || hasEncodedControlChars(raw)) {
    return fallback;
  }

  let target = raw;
  if (!target.startsWith('/')) {
    try {
      target = decodeURIComponent(target);
    } catch {
      return fallback;
    }
    if (hasEncodedControlChars(target)) {
      return fallback;
    }
  }

  const boundary = target.search(/[?#]/);
  const path = boundary === -1 ? target : target.slice(0, boundary);
  if (!isValidRedirectPath(path)) {
    return fallback;
  }

  return target;
}

export function authRedirectQuery(raw: unknown): Record<string, string> {
  const redirect = resolveRedirectPath(raw, '');
  return redirect ? { redirect } : {};
}
