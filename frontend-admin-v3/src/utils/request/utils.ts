import { isObject, isString } from 'lodash-es';

const DATE_TIME_FORMAT = 'YYYY-MM-DD HH:mm:ss';

// 与后端 Laravel TrimStrings::$except 及原始代码/密钥字段对齐：严禁对密码、密钥与原始代码执行自动 trim
const UNTRIMMED_REQUEST_KEYS = new Set([
  'password',
  'current_password',
  'old_password',
  'new_password',
  'password_confirmation',
  'oldPassword',
  'newPassword',
  'confirmPassword',
  'client_secret',
  'analytics_head_code',
]);

export function joinTimestamp<T extends boolean>(_join: boolean, _restful: T): T extends true ? string : object;

export function joinTimestamp(join: boolean, restful = false): string | object {
  if (!join) {
    return restful ? '' : {};
  }
  const now = Date.now();
  if (restful) {
    return `?_t=${now}`;
  }
  return { _t: now };
}

// 格式化提交参数时间
export function formatRequestDate(params: Recordable) {
  if (Object.prototype.toString.call(params) !== '[object Object]') {
    return;
  }

  for (const key in params) {
    if (params[key] && params[key]._isAMomentObject) {
      params[key] = params[key].format(DATE_TIME_FORMAT);
    }
    if (isString(key) && !UNTRIMMED_REQUEST_KEYS.has(key)) {
      const value = params[key];
      if (value) {
        try {
          params[key] = isString(value) ? value.trim() : value;
        } catch (error: any) {
          throw new Error(error);
        }
      }
    }
    if (isObject(params[key])) {
      formatRequestDate(params[key]);
    }
  }
}

// 将对象转为Url参数
export function setObjToUrlParams(baseUrl: string, obj: { [index: string]: any }): string {
  let parameters = '';
  for (const key in obj) {
    parameters += `${key}=${encodeURIComponent(obj[key])}&`;
  }
  parameters = parameters.replace(/&$/, '');
  return /\?$/.test(baseUrl) ? baseUrl + parameters : baseUrl.replace(/\/?$/, '?') + parameters;
}
