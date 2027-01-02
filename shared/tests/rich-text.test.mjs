/**
 * 展示层「转义 HTML」兜底解析回归测试
 * 运行: node --experimental-strip-types ./tests/rich-text.test.mjs
 */
import assert from 'node:assert/strict'
import { JSDOM } from 'jsdom'

// 注入 JSDOM 的 DOMParser / Node（与 sanitizer.test.mjs 同一套做法）
const dom = new JSDOM('<!DOCTYPE html>')
globalThis.DOMParser = dom.window.DOMParser
globalThis.Node = dom.window.Node

const { resolveRichTextContent, resolveTicketContent } = await import('../content/richText.ts')

// 1. 被转义的完整 HTML 文档：解码后按富文本渲染
{
  const raw = '&lt;!DOCTYPE html&gt;\n&lt;html&gt;\n&lt;head&gt;&lt;/head&gt;\n&lt;body&gt;&lt;p&gt;您好，是老站转移新站吗&lt;/p&gt;&lt;/body&gt;\n&lt;/html&gt;'
  const result = resolveRichTextContent(raw)
  assert.equal(result.isHtml, true, '转义的 HTML 文档应按富文本渲染')
  assert.equal(result.text, '', '富文本分支不再返回纯文本')
  assert.equal(result.html.includes('&lt;'), false, '渲染结果里不应残留 HTML 实体')
  assert.equal(result.html.includes('<p>您好，是老站转移新站吗</p>'), true, '应还原出正文段落')
}

// 2. 未转义的 HTML 片段同样按富文本渲染
{
  const result = resolveRichTextContent('<p>已为您重置密码</p>')
  assert.equal(result.isHtml, true)
  assert.equal(result.html, '<p>已为您重置密码</p>')
}

// 3. 纯文本原样保留
{
  const result = resolveRichTextContent('是的')
  assert.equal(result.isHtml, false)
  assert.equal(result.text, '是的')
}

// 4. markdown 文本不受影响（既有观感是原样展示）
{
  const result = resolveRichTextContent('**加粗** 与 `code`')
  assert.equal(result.isHtml, false)
  assert.equal(result.text, '**加粗** 与 `code`')
}

// 5. 转义 HTML 里的 script 必须被剥掉
{
  const result = resolveRichTextContent('&lt;div&gt;hi&lt;/div&gt;&lt;script&gt;alert(1)&lt;/script&gt;')
  assert.equal(result.isHtml, true)
  assert.equal(result.html.includes('script'), false, 'script 标签与内容都应移除')
  assert.equal(result.html.includes('alert'), false)
}

// 6. 正文里写的「&lt;tag&gt;」是说明文字，不能被当成标签吞掉
{
  const result = resolveRichTextContent('模板里填写 &lt;tag&gt; 即可')
  assert.equal(result.isHtml, false, '没有已知 HTML 标签时应按纯文本展示')
  assert.equal(result.text.includes('<tag>'), true, '转义应解码成可读文本')
}

// 7. 空输入
{
  assert.deepEqual(resolveRichTextContent(null), { isHtml: false, html: '', text: '' })
  assert.deepEqual(resolveRichTextContent('   '), { isHtml: false, html: '', text: '' })
}

// 8. 双重转义的历史数据也要还原
{
  const result = resolveRichTextContent('&amp;lt;p&amp;gt;二次转义&amp;lt;/p&amp;gt;')
  assert.equal(result.isHtml, true, '二次转义应逐层解码到可读富文本')
  assert.equal(result.html.includes('二次转义'), true)
}

// 9. 仅含 <img> 等媒体标签的合法富文本不得降级回原始 HTML 纯文本
{
  const result = resolveRichTextContent('<img src="https://example.com/a.png" alt="截图">')
  assert.equal(result.isHtml, true, '仅含图片的富文本应保留 HTML 渲染')
  assert.equal(result.html.includes('<img'), true)
  assert.equal(result.text, '')
}

{
  const escapedImg = resolveRichTextContent('&lt;img src="https://example.com/b.png" alt="截图" /&gt;')
  assert.equal(escapedImg.isHtml, true, '转义后的纯图片富文本也应还原为 HTML 渲染')
  assert.equal(escapedImg.html.includes('https://example.com/b.png'), true)
}

// 10. SEC-016: resolveTicketContent 默认按纯文本展示，不隐式解码多层或无分号实体，也不升级为 v-html
{
  const payloads = [
    '<ul><li>普通客户工单 HTML</li></ul><img src=x onerror=alert(1)>',
    '&amp;amp;amp;lt;img src=x onerror=alert(1)&amp;amp;amp;gt;',
    '&#60img src=x onerror=alert(1)&#62',
    '&lt;p&gt;未标记迁移的历史文本&lt;/p&gt;',
  ]
  for (const payload of payloads) {
    const plain = resolveTicketContent(payload)
    assert.equal(plain.isHtml, false, '未带显式迁移标记时不得升级为 HTML')
    assert.equal(plain.html, '', '纯文本模式 html 必须为空')
    assert.equal(plain.text, payload, '纯文本内容应原样保留供 {{ }} 转义渲染')

    // 伪造非布尔或非法 content_format 同样不得升级为 HTML
    assert.equal(resolveTicketContent(payload, { is_legacy_html: 1 }).isHtml, false)
    assert.equal(resolveTicketContent(payload, { is_legacy_html: 'true' }).isHtml, false)
    assert.equal(resolveTicketContent(payload, { content_format: 'html' }).isHtml, false)
  }

  // 显式只读历史迁移标记（is_legacy_html === true 或 content_format === 'legacy_html'）仍允许走净化富文本
  const legacyByFlag = resolveTicketContent('<ul><li>历史记录</li></ul><script>alert(1)</script>', {
    is_legacy_html: true,
  })
  assert.equal(legacyByFlag.isHtml, true)
  assert.equal(legacyByFlag.html.includes('<ul><li>历史记录</li></ul>'), true)
  assert.equal(legacyByFlag.html.includes('<script'), false)

  const legacyByFormat = resolveTicketContent('&lt;p&gt;老站迁移正文&lt;/p&gt;', {
    content_format: 'legacy_html',
  })
  assert.equal(legacyByFormat.isHtml, true)
  assert.equal(legacyByFormat.html, '<p>老站迁移正文</p>')
}

// 11. SEC-017: <form> DOM Clobbering 与 DOMParser 异常时均不崩溃并安全回退
{
  const clobberResult = resolveRichTextContent(
    '<form><input name="nodeType"><input name="remove"><input name="tagName"></form><p>安全段落</p>',
  )
  assert.equal(clobberResult.isHtml, true)
  assert.equal(clobberResult.html.includes('<form'), false)
  assert.equal(clobberResult.html.includes('安全段落'), true)

  const OriginalDOMParser = globalThis.DOMParser
  globalThis.DOMParser = class BrokenDOMParser {
    parseFromString() {
      throw new Error('simulated failure')
    }
  }
  try {
    const fallback = resolveRichTextContent('<p>fallback text</p>')
    assert.deepEqual(fallback, { isHtml: false, html: '', text: '<p>fallback text</p>' })
  } finally {
    globalThis.DOMParser = OriginalDOMParser
  }
}

console.log('rich-text 测试全部通过')