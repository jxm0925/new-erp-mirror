function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, character => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[character]))
}

export function stripAgentDraft(content, proposalWriter = false) {
  // SSE 的正文先于结构化卡片到达，围栏尚未闭合时也不能显示或复制其中的字段。
  let text = String(content || '').replace(/```[ \t]*(?:agent_draft|sales_order_prefill|crm_followup_prefill|proposal_doc|proposal_svg)\b[\s\S]*?(?:```|$)/gi, '')
  // 旧版方案助手会附带整份打印源码。仅拦截方案助手的源码，保留普通问答中的示例代码。
  if (proposalWriter) {
    text = text.replace(/(```|~~~)[\s\S]*?(?:\1|$)/g, '')
      .replace(/<br\s*\/?>/gi, '\n')
      .replace(/(?:<[!?]|<\/?[a-z][\w:-]*\b|\{\s*(?:"|$))[\s\S]*$/i, '')
      .replace(/(?:^|\n)[ \t]*[`~<]{1,2}$/, '')
  }
  return text.trim()
}

export function hasOpenProposal(content) {
  const text = String(content || '')
  const start = /```[ \t]*proposal_(?:doc|svg)\b/ig
  while (start.exec(text)) {
    const end = text.indexOf('```', start.lastIndex)
    if (end < 0) return true
    start.lastIndex = end + 3
  }
  return false
}

function inline(text, depth = 0) {
  if (depth > 8) return text
  // 输入已经转义；生成的标签不再进入匹配，代码片段不会被二次解释为 Markdown。
  const pattern = /(`+)([^`]*?)\1|\*\*([^\n]+?)\*\*|__([^\n]+?)__|\*([^*\n]+?)\*|_([^_\n]+?)_/g
  let result = ''
  let offset = 0
  let match
  while ((match = pattern.exec(text))) {
    result += text.slice(offset, match.index)
    if (match[1]) result += `<code>${match[2]}</code>`
    else if (match[3] || match[4]) result += `<strong>${inline(match[3] || match[4], depth + 1)}</strong>`
    else result += `<em>${inline(match[5] || match[6], depth + 1)}</em>`
    offset = pattern.lastIndex
  }
  return result + text.slice(offset)
}

function cells(line) {
  const text = line.trim().replace(/^\|/, '').replace(/\|$/, '')
  // 支持单元格中的转义竖线和行内代码里的竖线。
  const values = []
  let value = ''
  let codeFence = 0
  for (let index = 0; index < text.length; index++) {
    const char = text[index]
    if (char === '\\' && text[index + 1] === '|') { value += '|'; index++; continue }
    if (char === '`') {
      let length = 1
      while (text[index + length] === '`') length++
      if (!codeFence) codeFence = length
      else if (codeFence === length) codeFence = 0
      value += '`'.repeat(length)
      index += length - 1
      continue
    }
    if (char === '|' && !codeFence) { values.push(value.trim()); value = '' } else value += char
  }
  values.push(value.trim())
  return values
}

function tableSeparator(line) {
  const values = cells(line)
  return values.length > 0 && values.every(value => /^:?-{3,}:?$/.test(value))
}

function paragraphHtml(lines, listItem) {
  let first = inline(lines[0])
  const pair = listItem && lines[0].match(/^([^：:\n]{2,14})(?:：\s*|:\s+)(.+)$/)
  // 只在已转义的原文上识别键值，不重写生成的标签，也不把 URL 协议当作字段名。
  if (pair && !/^[a-z][a-z\d+.-]*:\s*\/\//i.test(lines[0])) {
    first = `<span class="ai-kv-key">${inline(pair[1])}</span><span class="ai-kv-sep">：</span><span class="ai-kv-val">${inline(pair[2])}</span>`
  }
  const content = [first, ...lines.slice(1).map(line => inline(line))].join('<br>')
  const subhead = /^<strong>(?:(?!<\/?strong>).)+<\/strong>$/.test(content) && !content.includes('<br>')
  return `<p${subhead ? ' class="ai-subhead"' : ''}>${content}</p>`
}

function blocks(lines, depth = 0, listItem = false) {
  if (depth > 8) return `<p>${lines.map(line => inline(line)).join('<br>')}</p>`
  const html = []
  const listPattern = /^\s{0,3}(?:([-+*])|(\d+)[.)])\s+(.*)$/
  const startsBlock = index => {
    const line = lines[index] || ''
    return !line.trim() || /^\s{0,3}(`{3,}|~{3,}|#{1,4}\s|&gt;)/.test(line)
      || /^\s{0,3}(?:-{3,}|\*{3,}|_{3,})\s*$/.test(line) || listPattern.test(line)
      || (line.includes('|') && tableSeparator(lines[index + 1] || ''))
  }
  for (let index = 0; index < lines.length;) {
    const line = lines[index]
    if (!line.trim()) { index++; continue }
    const fence = line.match(/^\s{0,3}(`{3,}|~{3,})(.*)$/)
    if (fence) {
      const code = []
      const close = new RegExp(`^\\s{0,3}${fence[1][0]}{${fence[1].length},}\\s*$`)
      index++
      while (index < lines.length && !close.test(lines[index])) code.push(lines[index++])
      if (index < lines.length) index++
      html.push(`<section class="ai-code-block"><div class="ai-code-head"><span>${fence[2].trim() || '代码'}</span><button type="button" data-copy-code aria-label="复制代码">复制代码</button></div><pre><code>${code.join('\n')}</code></pre></section>`)
      continue
    }
    const heading = line.match(/^\s{0,3}(#{1,4})\s+(.+?)\s*#*$/)
    if (heading) { html.push(`<h${heading[1].length}>${inline(heading[2])}</h${heading[1].length}>`); index++; continue }
    if (/^\s{0,3}(?:-{3,}|\*{3,}|_{3,})\s*$/.test(line)) { html.push('<hr>'); index++; continue }
    if (/^\s{0,3}&gt;/.test(line)) {
      const quote = []
      while (index < lines.length && /^\s{0,3}&gt;/.test(lines[index])) quote.push(lines[index++].replace(/^\s{0,3}&gt; ?/, ''))
      const first = (quote[0] || '').trim().replace(/^(?:\*\*|__)/, '')
      const tone = /^(?:⚠️?|注意|风险)/u.test(first) ? 'warn' : /^(?:💡|✅|结论|建议)/u.test(first) ? 'success' : ''
      html.push(`<blockquote${tone ? ` class="ai-callout ${tone}"` : ''}>${blocks(quote, depth + 1)}</blockquote>`)
      continue
    }
    if (line.includes('|') && tableSeparator(lines[index + 1] || '')) {
      const headers = cells(line)
      const alignments = cells(lines[index + 1]).map(value => value.endsWith(':') ? (value.startsWith(':') ? 'center' : 'right') : 'left')
      const row = (values, tag) => `<tr>${headers.map((_, column) => {
        const value = values[column] || ''
        const numeric = tag === 'td' && /^[¥￥$€]?[+-]?\d[\d,]*(?:\.\d+)?(?:%|元|万元|台|件|小时|ms)?$/.test(value)
        const alignment = numeric && alignments[column] === 'left' ? 'right' : alignments[column] || 'left'
        return `<${tag} class="ai-align-${alignment}${numeric ? ' ai-numeric' : ''}">${inline(value)}</${tag}>`
      }).join('')}</tr>`
      const rows = []
      index += 2
      while (index < lines.length && lines[index].trim() && lines[index].includes('|')) rows.push(row(cells(lines[index++]), 'td'))
      html.push(`<div class="ai-table-card"><div class="ai-table-head"><span>数据表格</span><button type="button" data-copy-table aria-label="复制表格">复制表格</button></div><div class="ai-table-scroll"><table><thead>${row(headers, 'th')}</thead><tbody>${rows.join('')}</tbody></table></div></div>`)
      continue
    }
    const list = line.match(listPattern)
    if (list) {
      const tag = list[2] ? 'ol' : 'ul'
      const items = []
      while (index < lines.length) {
        const entry = lines[index].match(listPattern)
        if (!entry || Boolean(entry[2]) !== Boolean(list[2])) break
        const body = [entry[3]]
        const indent = lines[index].indexOf(entry[3])
        index++
        while (index < lines.length && /^\s{2,}\S/.test(lines[index])) body.push(lines[index++].slice(indent))
        items.push(`<li>${blocks(body, depth + 1, true)}</li>`)
      }
      html.push(`<${tag}${tag === 'ol' ? ` start="${Number(list[2])}"` : ''}>${items.join('')}</${tag}>`)
      continue
    }
    const paragraph = [line]
    index++
    while (index < lines.length && !startsBlock(index)) paragraph.push(lines[index++])
    html.push(paragraphHtml(paragraph, listItem && html.length === 0))
  }
  return html.join('')
}

export function renderAiMarkdown(content, { stripDraft = false } = {}) {
  const text = stripDraft ? stripAgentDraft(content) : String(content || '')
  return blocks(escapeHtml(text).replace(/\r\n?/g, '\n').split('\n'))
}
