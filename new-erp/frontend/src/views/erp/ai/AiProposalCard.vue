<template>
  <section class="proposal-card" :class="{ enlarged }" :aria-label="previewTitle">
    <div v-if="card.valid !== true" class="proposal-warning" role="alert">
      <i class="el-icon-warning-outline" aria-hidden="true"></i>
      {{ card.message || '方案书结构不完整，请点击重新生成或继续生成。' }}
    </div>
    <template v-else>
      <header v-if="!enlarged" class="proposal-toolbar">
        <div class="proposal-heading">
          <strong><i class="el-icon-document" aria-hidden="true"></i> {{ card.is_draft ? '方案书' : previewTitle }} · {{ card.template_code }}</strong>
          <span v-if="card.is_draft" class="proposal-draft">草稿预览 · 发送前请核对型号与报价</span>
        </div>
        <div class="proposal-actions">
          <button type="button" class="proposal-button" @click="preview = true">
            <i class="el-icon-zoom-in" aria-hidden="true"></i> 放大预览
          </button>
          <button type="button" class="proposal-button primary" @click="print">
            <i class="el-icon-printer" aria-hidden="true"></i> 打印 / 导出 PDF
          </button>
        </div>
      </header>

      <article ref="paper" class="proposal-paper">
        <header class="masthead">
          <strong>{{ card.brand_name }}</strong>
          <span>{{ card.company_name }}</span>
        </header>
        <div class="headline">
          <div>
            <h2>{{ card.title }}</h2>
            <div v-if="card.target_goal">{{ goal }}</div>
          </div>
          <div class="quote">
            <strong>{{ card.quote_label }} <span>{{ card.total_amount_display }}</span></strong>
            <div>{{ card.tax_shipping_note }}</div>
          </div>
        </div>

        <section v-if="customSvgNodes || flow">
          <h3>{{ card.diagram.title }}</h3>
          <div v-if="card.diagram_audit_warnings && card.diagram_audit_warnings.length" class="diagram-audit" role="note">
            <i class="el-icon-warning-outline" aria-hidden="true"></i>
            <div>
              <strong>发送前请核对原理图</strong>
              <div v-for="(warning, index) in card.diagram_audit_warnings" :key="index">{{ warning }}</div>
            </div>
          </div>
          <div v-if="customSvgNodes" ref="customSvgHost" class="custom-svg-host"></div>
          <svg v-else xmlns="http://www.w3.org/2000/svg" :viewBox="'0 0 ' + flow.width + ' ' + (flow.drains.length ? 211 : 168)"
            width="100%" role="img" :aria-label="card.diagram.title" text-anchor="middle" fill="#1b3b4b">
            <g v-for="band in flow.bands" :key="'band' + band.start" :transform="'translate(' + band.start + ' 0)'">
              <rect x="2" y="1" :width="band.width - 4" height="44" rx="4" :fill="band.center ? '#e6f5f1' : '#f1f5f9'" />
              <text :x="band.width / 2" :y="band.control ? 19 : 28" font-size="15" font-weight="bold"
                :fill="band.center ? '#008b6a' : '#475569'" lengthAdjust="spacingAndGlyphs"
                :textLength="fitLabel(band.label, 15, band.width - 14)">{{ band.label }}</text>
              <text v-if="band.control" :x="band.width / 2" y="37" font-size="13" fill="#008b6a" lengthAdjust="spacingAndGlyphs"
                :textLength="fitLabel(band.control, 13, band.width - 14)">{{ band.control }}</text>
            </g>

            <g v-for="(node, index) in flow.nodes" :key="index" :transform="'translate(' + node.x + ' 54)'">
              <g v-if="index + 1 < flow.nodes.length" fill="#008b6a">
                <path :d="'M32 34 H' + (flow.step - 39)" stroke="#008b6a" stroke-width="2.5" />
                <path :d="'M' + (flow.step - 31) + ' 34 l-10 -5 v10 Z'" />
              </g>
              <g stroke="#1b3b4b" stroke-width="1.6" stroke-linejoin="round" stroke-linecap="round" fill="#f1f5f9">
                <g v-if="node.icon === 'well_pump'">
                  <path d="M-19 60 h38 v4 h-38 Z M-12 60 l5 -12 h14 l5 12 Z M-6 17 V8 H21 v7 H5 v4 Z M21 6 v11" />
                  <circle cy="34" r="19" fill="#e6f5f1" />
                  <circle cy="34" r="5" fill="#fff" />
                  <path d="M-5 34 q0 -13 13 -10 M0 39 q13 0 10 -13 M5 34 q0 13 -13 10 M0 29 q-13 0 -10 13" fill="none" />
                </g>
                <g v-else-if="node.icon === 'aerator'">
                  <path d="M-24 29 H24 V39 H-24 Z M-24 25 V43 M24 25 V43 M-6 29 V20 H6 V29 M-10 20 H10 V14 H-10 Z" />
                  <circle cy="34" r="10" fill="#e6f5f1" />
                  <path d="M-5 29 l10 10 V29 L-5 39 Z" fill="#fff" />
                  <g stroke="#008b6a" fill="#e6f5f1">
                    <circle cx="-5" cy="6" r="3" /><circle cx="4" cy="9" r="1.7" /><circle cx="10" cy="3" r="2" />
                  </g>
                </g>
                <g v-else-if="node.icon === 'sand_tank' || node.icon === 'carbon_tank'">
                  <path d="M-9 60 V65 M9 60 V65 M-13 6 H13 M-6 2 H6 V11 H-6 Z" />
                  <rect x="-16" y="11" width="32" height="50" rx="12" :fill="node.icon === 'sand_tank' ? '#e6f5f1' : '#f1f5f9'" />
                  <path d="M-15 24 H15 M-15 46 H15 M-9 51 H9 M-6 55 H6" fill="none" />
                </g>
                <g v-else-if="node.icon === 'precision_filter'">
                  <path d="M-21 15 H21 M-14 20 H14 L12 55 Q12 61 6 61 H-6 Q-12 61 -12 55 Z" fill="#e6f5f1" />
                  <path d="M-16 10 H16 V20 H-16 Z M-8 25 V54 M-4 25 V54 M0 25 V54 M4 25 V54 M8 25 V54" />
                </g>
                <g v-else-if="node.icon === 'uf_membrane'">
                  <path d="M-20 13 H20 M-20 57 H20 M0 5 V11 M0 59 V65" />
                  <rect x="-13" y="10" width="26" height="50" rx="4" fill="#e6f5f1" />
                  <path d="M-13 18 H13 M-13 52 H13 M-8 22 V48 M8 22 V48" />
                </g>
                <g v-else-if="node.icon === 'ro_system'">
                  <path d="M-23 63 V8 H23 V63 M-23 58 H23 M-27 63 H-19 M19 63 H27" fill="none" />
                  <rect x="-19" y="13" width="38" height="9" rx="4" fill="#e6f5f1" />
                  <rect x="-19" y="26" width="38" height="9" rx="4" fill="#e6f5f1" />
                  <path d="M-17 41 H-10 V53 H-17 Z M-5 41 H2 V53 H-5 Z" />
                  <circle cx="12" cy="47" r="6" fill="#e6f5f1" />
                </g>
                <g v-else-if="node.icon === 'uv_lamp'">
                  <path d="M-17 26 V16 H-24 M17 42 V52 H24 M-24 13 V19 M24 49 V55" fill="none" />
                  <rect x="-23" y="25" width="46" height="18" rx="5" />
                  <path d="M-19 25 V43 M19 25 V43 M-14 34 H14" />
                  <path d="M-6 12 L-9 6 M0 11 V3 M6 12 L9 6 M-6 56 L-9 62 M0 57 V65 M6 56 L9 62" stroke="#008b6a" />
                </g>
                <g v-else-if="node.icon === 'control_cabinet'">
                  <rect x="-19" y="6" width="38" height="56" rx="3" />
                  <path d="M-12 13 H12 V26 H-12 Z M-11 49 H11 M-11 54 H11" fill="#e6f5f1" />
                  <circle cx="-9" cy="35" r="2.5" fill="#008b6a" /><circle cy="35" r="2.5" /><circle cx="9" cy="35" r="2.5" />
                </g>
                <g v-else-if="node.icon === 'water_tank'">
                  <path d="M-23 14 Q0 1 23 14 V56 Q0 67 -23 56 Z M-23 14 Q0 25 23 14 M-23 49 Q0 60 23 49 M-16 60 V65 M16 60 V65" />
                  <path d="M-6 8 V4 H6 V8 M23 50 H28 V55 H23" fill="#e6f5f1" />
                </g>
                <g v-else-if="node.icon === 'tap'">
                  <path d="M-24 25 H-8 V20 H6 V25 H9 Q22 25 22 38 V42 H10 V38 Q10 35 7 35 H-24 Z M-24 21 V39 M-1 20 V10 M-11 10 H9" />
                  <path d="M16 48 Q5 62 16 63 Q27 62 16 48 Z" fill="#e6f5f1" stroke="#008b6a" />
                </g>
                <g v-else>
                  <path d="M-26 34 H26 M-15 53 V62 M15 53 V62" />
                  <rect x="-19" y="15" width="38" height="38" rx="5" fill="#e6f5f1" />
                  <circle v-if="!node.badge" cy="34" r="8" fill="#fff" />
                </g>
              </g>
              <g v-if="node.badge">
                <rect v-if="!node.centerBadge" x="-15" y="26" width="30" height="17" rx="3" fill="#fff" />
                <text y="39" font-size="13" font-weight="bold" lengthAdjust="spacingAndGlyphs"
                  :textLength="fitLabel(node.badge, 13, node.icon === 'uf_membrane' ? 14 : 26)">{{ node.badge }}</text>
              </g>
              <text y="89" font-size="14.5" font-weight="bold" lengthAdjust="spacingAndGlyphs"
                :textLength="fitLabel(node.name, 14.5, flow.step * .83)">{{ node.name }}</text>
              <text y="108" font-size="13" fill="#64748b" lengthAdjust="spacingAndGlyphs"
                :textLength="fitLabel(node.sub, 13, flow.step * .83)">{{ node.sub }}</text>
            </g>

            <g v-if="flow.drains.length" fill="#9a5b2c">
              <g stroke="#9a5b2c" fill="none" stroke-dasharray="5 3" stroke-width="1.6">
                <path v-for="node in flow.drains" :key="node.x" :d="'M' + node.x + ' ' + node.bottom + ' V127 H' + node.join + ' V179'" />
                <path :d="'M' + flow.drains[0].join + ' 179 H' + (flow.width - 14)" />
                <path d="M4 201 H37" />
              </g>
              <path :d="'M' + (flow.width - 4) + ' 179 l-11 -5 v10 Z'" />
              <text x="44" y="205" text-anchor="start" font-size="13" lengthAdjust="spacingAndGlyphs"
                :textLength="fitLabel(card.diagram.drain_legend, 13, flow.width * .42 - 48)">{{ card.diagram.drain_legend }}</text>
              <text :x="flow.width - 4" y="205" text-anchor="end" font-size="13" lengthAdjust="spacingAndGlyphs"
                :textLength="fitLabel(card.diagram.drain_note, 13, flow.width * .56)">{{ card.diagram.drain_note }}</text>
            </g>
          </svg>
        </section>

        <section>
          <h3>{{ card.table_title }}</h3>
          <div class="table-scroll">
            <table :class="{ itemized }">
              <colgroup>
                <col :width="itemized ? '17%' : '21%'">
                <col :width="itemized ? '15%' : '18%'">
                <col :width="itemized ? '9%' : '10%'">
                <col>
                <col v-if="itemized" width="13%">
                <col v-if="itemized" width="13%">
              </colgroup>
              <thead>
                <tr>
                  <th scope="col">设备名称</th>
                  <th scope="col">规格或位置</th>
                  <th scope="col" class="qty">数量</th>
                  <th scope="col">主要作用</th>
                  <th v-if="itemized" scope="col" class="money">单价</th>
                  <th v-if="itemized" scope="col" class="money">小计</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(row, index) in card.equipment_rows" :key="index">
                  <td>{{ row.name }}</td>
                  <td>{{ row.spec }}</td>
                  <td class="qty">{{ row.qty }}</td>
                  <td>{{ row.purpose }}</td>
                  <td v-if="itemized" class="money">{{ row.unit_price }}</td>
                  <td v-if="itemized" class="money">{{ row.subtotal }}</td>
                </tr>
              </tbody>
              <tfoot>
                <tr>
                  <td :colspan="itemized ? 6 : 4">
                    <div class="total">
                      <span>{{ card.total_row_label }}</span>
                      <span>{{ card.total_amount_cn }}</span>
                      <span class="money">{{ card.total_amount_decimal }}</span>
                    </div>
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        </section>

        <section v-if="card.notes && card.notes.length">
          <h3>{{ card.notes_title }}</h3>
          <div v-for="(note, index) in card.notes" :key="index" class="clause">
            <strong>{{ note.label }}</strong>
            <span>{{ note.text }}</span>
          </div>
        </section>
        <footer>
          <span>{{ card.company_name }}</span>
          <span>{{ card.footer_doc_name }} &nbsp; <span>1 / 1</span></span>
        </footer>
      </article>

      <el-dialog v-if="!enlarged" class="proposal-dialog" top="0" append-to-body :close-on-click-modal="false"
        :visible.sync="preview" :title="previewTitle" width="1000px">
        <ai-proposal-card v-if="preview" :card="card" enlarged />
        <div slot="footer" class="proposal-actions">
          <button type="button" class="proposal-button" @click="preview = false">关闭</button>
          <button type="button" class="proposal-button primary" @click="print">
            <i class="el-icon-printer" aria-hidden="true"></i> 打印 / 导出 PDF
          </button>
        </div>
      </el-dialog>
    </template>
  </section>
</template>

<script>
const SVG_NS = 'http://www.w3.org/2000/svg'
const SVG_SHAPES = ['path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon']
const SVG_TAGS = new Set([...SVG_SHAPES, 'svg', 'g', 'defs', 'marker', 'text', 'tspan', 'title', 'desc', 'linearGradient', 'stop'])
const SVG_REFS = new Set(['marker-end', 'marker-start', 'marker-mid', 'fill', 'stroke'])
const SVG_ATTRS = new Set([
  ...SVG_REFS, 'viewBox', 'preserveAspectRatio', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r',
  'rx', 'ry', 'width', 'height', 'd', 'points', 'transform', 'fill-opacity', 'stroke-width', 'stroke-dasharray',
  'stroke-linecap', 'stroke-linejoin', 'stroke-opacity', 'opacity', 'font-size', 'font-weight', 'font-family',
  'text-anchor', 'dominant-baseline', 'dy', 'dx', 'textLength', 'lengthAdjust', 'id', 'markerWidth',
  'markerHeight', 'refX', 'refY', 'orient', 'markerUnits', 'offset', 'stop-color', 'stop-opacity', 'role', 'aria-label'
])
let diagramSequence = 0

function buildCustomSvg(svgString) {
  if (typeof svgString !== 'string' || !svgString || /<!DOCTYPE|<!ENTITY/i.test(svgString)) return null
  const xml = new DOMParser().parseFromString(svgString, 'image/svg+xml')
  const root = xml.documentElement
  if (root?.tagName !== 'svg' || xml.querySelector('parsererror')) return null

  // 聊天历史、当前卡片和放大弹窗共享 document。只允许引用本次复制的定义，避免同名箭头串图。
  const prefix = 'proposal-' + (++diagramSequence) + '-'
  const ids = new Map()
  const refs = []
  let hasShape = false
  function copy(source, visible) {
    const tag = source.tagName
    if (!SVG_TAGS.has(tag)) return null
    const node = document.createElementNS(SVG_NS, tag)
    if (visible && SVG_SHAPES.includes(tag)) hasShape = true
    for (const attr of source.attributes) {
      const name = attr.name
      if (!SVG_ATTRS.has(name)) continue
      const value = attr.value.trim()
      if (/\\|\/\*|(?:https?|data|javascript)\s*:|\/\//i.test(value)) continue
      if (/url\s*\(/i.test(value)) {
        const match = /^url\(#([-a-zA-Z0-9_:]+)\)$/.exec(value)
        if (match && SVG_REFS.has(name)) refs.push({ node, name, id: match[1] })
      } else if (name === 'id') {
        if (!/^[-a-zA-Z0-9_:]+$/.test(value) || ids.has(value)) continue
        node.id = prefix + value
        ids.set(value, node)
      } else {
        node.setAttribute(name, value)
      }
    }
    for (const child of source.childNodes) {
      if (child.nodeType === Node.ELEMENT_NODE) {
        const safe = copy(child, visible && (tag === 'svg' || tag === 'g'))
        if (safe) node.appendChild(safe)
      } else if ((child.nodeType === Node.TEXT_NODE || child.nodeType === Node.CDATA_SECTION_NODE)
        && ['text', 'tspan', 'title', 'desc'].includes(tag)) {
        node.appendChild(document.createTextNode(child.data))
      }
    }
    return node
  }
  const svg = copy(root, true)
  if (!hasShape) return null
  for (const { node, name, id } of refs) {
    const target = ids.get(id)
    const type = name.startsWith('marker-') ? 'marker' : 'linearGradient'
    if (target?.tagName === type) node.setAttribute(name, 'url(#' + target.id + ')')
  }
  svg.setAttribute('xmlns', SVG_NS)
  svg.setAttribute('preserveAspectRatio', 'xMidYMid meet')
  svg.setAttribute('width', '100%')
  svg.removeAttribute('height')
  svg.setAttribute('style', 'display:block;max-width:100%;height:auto;')
  return svg
}

// 图标底部在各自 68 单位绘图区中的坐标。排水先向下，再绕到本格标签外侧，避免虚线穿过文字。
const ICON_BOTTOM = {
  well_pump: 64, aerator: 44, sand_tank: 61, carbon_tank: 61, precision_filter: 61, uf_membrane: 65,
  ro_system: 58, uv_lamp: 43, control_cabinet: 62, water_tank: 61, tap: 35, generic: 53
}

function diagramLayout(diagram) {
  if (!diagram || !diagram.nodes?.length) return null
  const zones = diagram.zones || {}
  const width = Math.max(680, diagram.nodes.length * 104)
  const step = width / diagram.nodes.length
  const bands = []
  const nodes = diagram.nodes.map((node, i) => {
    // 按连续节点分组，不能为了合并权责条而改变已确认的水流顺序。
    const last = bands[bands.length - 1]
    if (last && last.zone === node.zone) {
      last.width += step
    } else {
      const center = node.zone === 'center'
      bands.push({
        zone: node.zone, center, start: i * step, width: step,
        label: center ? zones.center_title : node.zone === 'left' ? zones.left_label : zones.right_label,
        control: center && zones.center_control_label
      })
    }
    return {
      ...node, x: (i + .5) * step, join: (i + .045) * step, bottom: 54 + (ICON_BOTTOM[node.icon] || 53),
      centerBadge: ['sand_tank', 'carbon_tank', 'water_tank', 'uf_membrane', 'generic'].includes(node.icon)
    }
  })
  return { nodes, bands, step, width, drains: nodes.filter(node => node.drain) }
}

// 打印窗口按物理纸张排版，不继承聊天气泡的字体、表格滚动条、主题样式和媒体断点。
// 预留不足 1mm 的取整余量，避免浏览器将正好 273mm 的内容再分页。
const PRINT_CSS = `
@page { size: A4 portrait; margin: 12mm; }
* {
  box-sizing: border-box;
  min-width: 0;
  -webkit-print-color-adjust: exact;
  print-color-adjust: exact;
}
html, body {
  margin: 0;
  padding: 0;
}
body {
  position: relative;
  margin: 0 auto;
  width: 185.8mm;
  height: 272.4mm;
  overflow: hidden;
}
article {
  /* 单页报价按纸面定位。绝对定位的长图即使已缩放，打印引擎仍可能按缩放前的高度分页。 */
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  margin: 0 auto;
  width: 185.8mm;
  min-height: 272.4mm;
  display: flex;
  flex-direction: column;
  font: 13px/1.55 "Microsoft YaHei", "PingFang SC", sans-serif;
  color: #1f2937;
  background: white;
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
  transform-origin: center top;
}
header, footer, .headline, .total, .clause {
  display: flex;
  justify-content: space-between;
  gap: 1em;
}
header, footer {
  align-items: baseline;
  font-size: .88em;
  color: #64748b;
}
header {
  padding-bottom: .65em;
  border-bottom: 1.5px solid #008b6a;
}
header strong {
  font-size: 1.65em;
  color: #008b6a;
}
.headline {
  margin-top: 1.35em;
  align-items: center;
}
h2, h3, .quote strong {
  margin: 0 0 .34em;
  font-size: 1.85em;
  line-height: 1.3;
}
.quote, .money, header span, footer > span:last-child {
  text-align: right;
}
.quote {
  flex-shrink: 0;
  max-width: 45%;
}
.quote strong {
  display: block;
  font-size: 1.65em;
}
.quote, tfoot, .clause strong {
  color: #008b6a;
}
h3 {
  margin: 1.25em 0 .65em;
  font-size: 1.25em;
}
svg {
  display: block;
}
.custom-svg-host, .custom-svg-host > svg {
  width: 100%;
  max-width: 100%;
  height: auto;
  display: block;
}
table {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;
  text-align: left;
  font-size: .98em;
}
th, td {
  padding: .55em .72em;
}
th {
  background: #1b3b4b;
  color: #fff;
}
.qty {
  text-align: center;
}
tbody tr:nth-child(even) {
  background: #f8fafc;
}
tfoot {
  background: #e6f5f1;
  font-weight: bold;
}
.clause {
  margin-bottom: .55em;
}
.clause strong {
  flex: 0 0 5em;
}
.clause span {
  flex: 1;
}
section:last-of-type {
  padding-bottom: 1.1em;
}
footer {
  margin-top: auto;
  padding-top: .85em;
  border-top: 1px solid #e2e8f0;
}
footer span span {
  white-space: nowrap;
}
article.compact {
  line-height: 1.4;
  font-size: 12px;
}
.compact th, .compact td {
  padding: .32em .5em;
}
.compact h3 {
  margin: .85em 0 .48em;
}`

async function layoutPrintPage(doc, paper) {
  const style = doc.createElement('style')
  style.textContent = PRINT_CSS
  doc.head.appendChild(style)
  // 仅深拷贝纸张内已校验的矢量节点和文本，保留当前图的定义与引用，不拼接模型返回的标记。
  const page = doc.importNode(paper, true)
  // 业务员复核提醒不进入客户稿，也不参与单页缩放计算。
  page.querySelector('.diagram-audit')?.remove()
  doc.body.appendChild(page)
  if (doc.fonts) await doc.fonts.ready
  if (!doc.defaultView || doc.defaultView.closed) return

  // 图高由 viewBox 和打印纸宽共同决定。紧凑排版后重新测量完整图文，连同页脚一起等比缩放。
  const bounds = doc.body.getBoundingClientRect()
  if (page.getBoundingClientRect().height > bounds.height) page.classList.add('compact')
  const height = page.getBoundingClientRect().height
  if (height > bounds.height) page.style.transform = 'scale(' + ((bounds.height - 1) / height) + ')'
}

async function printProposal(paper, title) {
  const popup = window.open('', '_blank', 'width=860,height=950')
  if (!popup) throw new Error('打印窗口已被拦截，请允许弹出窗口后重试。')
  popup.opener = null
  try {
    const doc = popup.document
    doc.open()
    doc.write('<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"></head><body></body></html>')
    doc.close()
    doc.title = title
    await layoutPrintPage(doc, paper)
    if (popup.closed) return
    popup.addEventListener('afterprint', () => popup.close(), { once: true })
    popup.focus()
    popup.print()
  } catch (error) {
    if (!popup.closed) popup.close()
    throw new Error('无法打开打印预览，请重试。')
  }
}

export default {
  name: 'AiProposalCard',
  props: {
    card: { type: Object, required: true },
    enlarged: Boolean
  },
  data: () => ({ preview: false }),
  computed: {
    previewTitle() {
      return this.card.is_draft ? '方案书草稿预览' : '方案书成品预览'
    },
    itemized() {
      return this.card.quote_mode === 'itemized'
    },
    customSvgNodes() {
      return this.card.valid === true ? buildCustomSvg(this.card.diagram?.custom_svg) : null
    },
    flow() {
      return diagramLayout(this.card.diagram)
    },
    goal() {
      return '处理目标：' + this.card.target_goal.replace(/^处理目标\s*[:：]\s*/, '')
    }
  },
  mounted() {
    this.mountCustomSvg()
  },
  watch: {
    customSvgNodes() {
      // 续写或切换历史时容器可能刚由节点图切换过来，等 Vue 更新 ref 后再挂载。
      this.$nextTick(this.mountCustomSvg)
    }
  },
  methods: {
    mountCustomSvg() {
      const host = this.$refs.customSvgHost
      if (host && this.customSvgNodes) host.replaceChildren(this.customSvgNodes)
    },
    // 正常短标签保持字体原始字距。长标签只在当前格内横向收紧，保留全部规格与符号。
    fitLabel(value, fontSize, available) {
      const chars = Array.from(value || '')
      if (chars.length * fontSize * 1.05 <= available) return null
      const em = chars.reduce((width, ch) => width + (/^[a-z0-9. /-]$/.test(ch) ? .6 : 1), 0)
      return Math.min(available, em * fontSize)
    },
    async print() {
      try {
        await printProposal(this.$refs.paper, this.card.title)
      } catch (error) {
        this.$message.error(error.message)
      }
    }
  }
}
</script>

<style scoped>
.proposal-card,
.proposal-card *,
.proposal-actions,
.proposal-button {
  min-width: 0;
  box-sizing: border-box;
}
.proposal-card {
  width: 100%;
  margin-top: 14px;
  border: 1px solid #dbe6df;
  border-radius: 12px;
  background: #fff;
  color: #1e293b;
  overflow-wrap: anywhere;
  container-type: inline-size;
}
.proposal-card.enlarged {
  margin: 0;
  border-radius: 4px;
}
.proposal-warning {
  background: #fffbeb;
  color: #92400e;
  padding: 12px 16px;
  border-radius: inherit;
}
.proposal-toolbar,
.proposal-heading,
.proposal-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}
.proposal-toolbar {
  padding: 10px 14px;
  border-bottom: 1px solid #dbe6df;
  border-radius: 12px 12px 0 0;
  background: #f0fdf4;
  color: #006334;
  font-size: 13px;
  justify-content: space-between;
}
.proposal-draft {
  padding: 3px 9px;
  border-radius: 999px;
  background: #fffbeb;
  color: #b45309;
  border: 1px solid #fde68a;
  font-size: 12px;
  line-height: 1.5;
}
.proposal-actions {
  margin-left: auto;
  justify-content: flex-end;
}
.proposal-button {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  padding: 6px 11px;
  font-size: 13px;
  line-height: 1.45;
  border: 1px solid #bbdfc9;
  border-radius: 7px;
  color: #00763f;
  background: #fff;
  cursor: pointer;
}
.proposal-button:hover,
.proposal-button:focus-visible {
  border-color: #008b4b;
  color: #006334;
  outline-color: #008b4b;
}
.proposal-button.primary {
  border-color: #008b4b;
  background: #008b4b;
  color: #fff;
}
.proposal-button.primary:hover,
.proposal-button.primary:focus-visible {
  border-color: #00763f;
  background: #00763f;
}
.proposal-dialog ::v-deep .el-dialog:not(.is-fullscreen) {
  max-height: min(85vh, calc(100vh - 48px));
  border-radius: 12px;
}
.proposal-dialog ::v-deep .el-dialog__headerbtn:is(:hover, :focus) .el-dialog__close {
  color: #008b4b;
}
.proposal-dialog ::v-deep .el-dialog__body {
  padding: 16px;
  background: #f8fafc;
}
.proposal-dialog ::v-deep .el-dialog__footer {
  padding: 12px 20px;
}

.proposal-paper {
  display: flex;
  flex-direction: column;
  width: 100%;
  padding: 4.5% 5.5%;
  font: 14px/1.58 "Microsoft YaHei", "PingFang SC", sans-serif;
  font-size: clamp(12px, 1.65cqi, 17px);
  font-variant-numeric: tabular-nums;
  color: #1f2937;
  text-align: left;
  white-space: normal;
}
.masthead,
.proposal-paper footer,
.headline,
.total,
.clause {
  display: flex;
  gap: 1em;
  justify-content: space-between;
}
.masthead,
.proposal-paper footer {
  color: #64748b;
  align-items: baseline;
  font-size: .88em;
}
.masthead {
  padding-bottom: .65em;
  border-bottom: 1.5px solid #008b6a;
}
.masthead strong {
  color: #008b6a;
  font-size: 1.65em;
}
.masthead span,
.proposal-paper footer > span:last-child,
.money,
.quote {
  text-align: right;
}
.headline {
  margin-top: 1.35em;
  align-items: center;
}
.proposal-paper h2,
.proposal-paper h3,
.quote strong {
  font-size: 1.85em;
  line-height: 1.3;
  margin: 0 0 .34em;
}
.quote {
  flex-shrink: 0;
  max-width: 45%;
}
.quote strong {
  display: block;
  font-size: 1.65em;
}
.quote,
.total,
.clause strong {
  color: #008b6a;
}
.proposal-paper h3 {
  margin: 1.25em 0 .65em;
  font-size: 1.25em;
}
.diagram-audit {
  display: flex;
  align-items: baseline;
  gap: 6px;
  margin-bottom: .75em;
  padding: 8px 12px;
  border-radius: 6px;
  background: #fffbeb;
  color: #92400e;
  font-size: max(12px, .88em);
  overflow-wrap: anywhere;
}
.diagram-audit > i {
  flex: none;
}
@media print {
  .diagram-audit {
    display: none;
  }
}
.proposal-paper svg {
  display: block;
  height: auto;
}
.custom-svg-host,
.custom-svg-host ::v-deep > svg {
  width: 100%;
  max-width: 100%;
  height: auto;
  display: block;
}
.table-scroll {
  width: 100%;
  overflow-x: auto;
  overscroll-behavior-inline: contain;
}
.proposal-paper table {
  table-layout: fixed;
  border-collapse: collapse;
  font-size: .98em;
  width: 100%;
  min-width: 34em;
}
.proposal-paper table.itemized {
  min-width: 45em;
}
.proposal-paper th,
.proposal-paper td {
  padding: .55em .72em;
  text-align: left;
}
.proposal-paper th {
  color: #fff;
  background: #1b3b4b;
}
.proposal-paper .qty {
  text-align: center;
}
.proposal-paper .money {
  text-align: right;
}
.proposal-paper tbody tr:nth-child(even) {
  background: #f8fafc;
}
.proposal-paper tfoot {
  background: #e6f5f1;
  font-weight: bold;
}
.clause {
  margin-bottom: .55em;
}
.clause strong {
  flex: 0 0 5em;
}
.clause span {
  flex: 1;
}
.proposal-paper footer {
  border-top: 1px solid #e2e8f0;
  margin-top: 2em;
  padding-top: .85em;
}
.proposal-paper footer span span {
  white-space: nowrap;
}

/* 实际宽度还受历史侧栏影响，按纸张容器收紧空隙，分项明细只允许在表格内横向滚动。 */
@container (max-width: 630px) {
  .proposal-paper {
    padding: 4% 3.5%;
  }
  .proposal-paper h2 {
    font-size: 1.55em;
  }
  .quote strong {
    font-size: 1.42em;
  }
  .proposal-paper th,
  .proposal-paper td {
    padding: .5em;
  }
}
@container (max-width: 470px) {
  .proposal-toolbar {
    padding: 10px;
  }
  .proposal-actions {
    width: 100%;
    justify-content: flex-start;
  }
  .headline,
  .masthead,
  .proposal-paper footer {
    flex-direction: column;
    gap: .3em;
    align-items: flex-start;
  }
  .quote,
  .masthead span,
  .proposal-paper footer > span:last-child {
    text-align: left;
    max-width: 100%;
  }
  .clause {
    gap: .65em;
  }
  .clause strong {
    flex-basis: 4em;
  }
}
</style>
