<template>
  <div class="storage-page">
    <header class="panel page-head">
      <div class="heading">
        <i class="el-icon-folder-opened heading-icon" aria-hidden="true" />
        <div>
          <h1>业务文件与图纸管理</h1>
          <p>自动汇聚全站 11 类业务文件与图纸，标明使用情况。使用中文件与 24 小时内的新草稿受系统保护。</p>
        </div>
      </div>
      <div class="actions">
        <button
          v-if="oss"
          type="button"
          class="badge oss-link"
          :class="{ positive: oss.available }"
          :disabled="!canViewOss"
          :title="ossHint"
          @click="$router.push('/system/third-party-services?service=aliyun_oss')"
        >
          <i class="el-icon-cloudy" />
          {{ oss.available ? '阿里云 OSS' : 'OSS 未配置，回退本地' }}
          <i v-if="canViewOss" class="el-icon-arrow-right" />
        </button>
        <el-button type="success" size="small" icon="el-icon-search" :loading="scanning" @click="scan">扫描孤儿文件</el-button>
        <el-button size="small" icon="el-icon-refresh" :loading="loading" :disabled="scanning" @click="refresh">刷新</el-button>
      </div>
    </header>

    <section v-if="summary" class="metrics" aria-label="业务登记文件统计">
      <article class="panel metric">
        <h2><i class="el-icon-files" />业务文件总数<span v-if="filteredSummary">（筛选结果）</span></h2>
        <div class="value"><strong>{{ count(summary.total_count) }}</strong> 份 <b>{{ bytes(summary.total_bytes) }}</b></div>
        <p v-if="summary.unknown_size_count">含 {{ count(summary.unknown_size_count) }} 份历史图大小未统计</p>
      </article>
      <article class="panel metric">
        <h2><i class="el-icon-coin" />存储分布</h2>
        <div class="distribution"><span>阿里云 OSS</span><b>{{ count(summary.oss_count) }} 份 · {{ bytes(summary.oss_bytes) }}</b></div>
        <div class="distribution"><span>服务器本地</span><b>{{ count(summary.local_count) }} 份 · {{ bytes(summary.local_bytes) }}</b></div>
      </article>
      <article class="panel metric">
        <h2><i class="el-icon-lock" />使用中</h2>
        <div class="value"><strong>{{ count(summary.in_use_count) }}</strong> 份 <b>{{ bytes(summary.in_use_bytes) }}</b></div>
        <p>受系统保护，禁止清理</p>
      </article>
      <article class="panel metric cleanable">
        <h2><i class="el-icon-delete" />可清理文件</h2>
        <div class="value"><strong>{{ count(summary.cleanable_count) }}</strong> 份 <b>可释放 {{ bytes(summary.cleanable_bytes) }}</b></div>
        <p v-if="summary.protected_recent_count">另有 {{ count(summary.protected_recent_count) }} 份在 24h 保护期内</p>
        <p v-else>未使用、已替换或已移除</p>
      </article>
    </section>
    <div v-if="listError" role="alert" class="warning">{{ listError }} <el-button type="text" @click="loadRecords">重新加载</el-button></div>

    <section class="panel file-panel">
      <div class="toolbar">
        <div class="modes" role="group" aria-label="文件来源">
          <button type="button" :aria-pressed="!isOrphan" @click="switchTab(false)"><i class="el-icon-folder" /> 业务登记文件</button>
          <button type="button" :aria-pressed="isOrphan" @click="switchTab(true)"><i class="el-icon-search" /> 目录孤儿文件</button>
        </div>
        <div v-if="!isOrphan" class="pills" role="group" aria-label="使用状态">
          <button
            v-for="(label, code) in statuses"
            :key="code"
            type="button"
            :aria-pressed="filters.status === code"
            @click="chooseStatus(code)"
          >{{ label }}</button>
        </div>
      </div>

      <div v-if="isOrphan && !scanSummary" v-loading="scanning" class="empty" element-loading-text="正在比对业务引用…">
        <i class="el-icon-folder-opened" />
        <h3>{{ scanError || '查找没有业务引用的文件' }}</h3>
        <p>仅扫描白名单内的非 AI 业务目录，找出存在于服务器或 OSS、全库中却没有任何引用的文件。</p>
        <el-button size="small" type="success" icon="el-icon-search" :disabled="scanning" @click="scan">立即扫描</el-button>
      </div>
      <template v-else>
        <div v-if="isOrphan" class="scan-summary" aria-live="polite">
          <div>
            <b>扫描 {{ count(scanSummary.scanned_count) }} 个对象 · {{ scanSummary.elapsed_ms }} ms</b>
            <span v-for="(label, code) in scanDisks" :key="code" :class="{ caution: !scanSummary[code + '_scanned'] }">
              <i :class="scanSummary[code + '_scanned'] ? 'el-icon-circle-check' : 'el-icon-warning-outline'" />
              {{ label }}{{ scanSummary[code + '_scanned'] ? '已扫描' : '未扫描或失败' }}
            </span>
          </div>
          <div>
            <span>孤儿文件 <b>{{ count(scanSummary.orphan_count) }}</b> 份</span>
            <span>可清理 <b>{{ count(scanSummary.cleanable_count) }}</b> 份</span>
            <span>可释放 <b>{{ bytes(scanSummary.cleanable_bytes) }}</b></span>
            <span>24h 保护期内 {{ count(scanSummary.protected_recent_count) }} 份</span>
          </div>
          <p v-if="scanSummary.truncated" class="caution">扫描达到上限，结果已截断，仅显示本次扫描到的文件。</p>
        </div>

        <div class="filters" :class="{ 'orphan-filters': isOrphan }">
          <el-input
            v-if="!isOrphan"
            v-model="filters.keyword"
            clearable
            size="small"
            maxlength="200"
            placeholder="文件名 / 单号 / 路径 / 上传人"
            prefix-icon="el-icon-search"
            @keyup.enter.native="applyFilters"
            @clear="applyFilters"
          />
          <el-select v-model="activeFilters.module" size="small" clearable placeholder="所属模块" @change="applyFilters">
            <el-option v-for="item in moduleOptions" :key="item.value" :label="item.label + '（' + count(item.count) + '）'" :value="item.value" />
          </el-select>
          <el-select v-model="activeFilters.disk" size="small" clearable placeholder="存储位置" @change="applyFilters">
            <el-option v-for="(label, code) in disks" :key="code" :label="label" :value="code" />
          </el-select>
          <el-select v-if="!isOrphan" key="file-type" v-model="filters.file_type" size="small" clearable placeholder="文件类型" @change="applyFilters">
            <el-option v-for="(item, code) in types" :key="code" :label="item.label" :value="code" />
          </el-select>
          <el-select v-else key="cleanable" v-model="orphanFilters.cleanable" size="small" clearable placeholder="清理条件" @change="applyFilters">
            <el-option label="可清理" value="yes" />
            <el-option label="受保护" value="no" />
          </el-select>
          <div class="actions">
            <el-button v-if="!isOrphan" size="small" type="success" icon="el-icon-search" @click="applyFilters">搜索</el-button>
            <el-button size="small" icon="el-icon-refresh-left" @click="reset">重置</el-button>
          </div>
        </div>

        <div v-if="canManage && selected.length" class="batch">
          <span>已选 <b>{{ selected.length }}</b> 份，预计释放 <b>{{ estimate(selected) }}</b></span>
          <div class="actions">
            <el-button size="small" type="success" icon="el-icon-delete" @click="confirmCleanup(selected)">
              {{ isOrphan ? '批量清理所选孤儿' : '批量清理所选' }}
            </el-button>
            <el-button size="small" @click="selected = []">取消选择</el-button>
          </div>
        </div>

        <div v-loading="!isOrphan && loading" class="table-area">
          <table class="file-table" :class="{ readonly: !canManage }">
            <thead>
              <tr>
                <th v-if="canManage" class="check">
                  <el-checkbox
                    :value="!!selectable.length && selected.length === selectable.length"
                    :indeterminate="selected.length > 0 && selected.length < selectable.length"
                    :disabled="!selectable.length"
                    aria-label="全选本页可清理文件"
                    @change="selected = $event ? selectable.slice() : []"
                  />
                  <span class="compact-only">全选本页可清理文件</span>
                </th>
                <th class="filename">文件</th>
                <th class="usage">使用状态</th>
                <th>所属模块与来源单据</th>
                <th>存储与上传</th>
                <th class="operations">操作</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(row, index) in visibleRows" :key="row.file_key" :class="{ selected: selected.includes(row) }">
                <td v-if="canManage" class="check">
                  <el-tooltip :disabled="canClean(row)" :content="row.protected_reason || '文件受保护，无法清理'" placement="top">
                    <span class="check-target">
                      <el-checkbox :value="selected.includes(row)" :disabled="!canClean(row)" :aria-label="'选择 ' + row.file_name" @change="toggleRow(row, $event)" />
                    </span>
                  </el-tooltip>
                </td>
                <td class="filename">
                  <div class="file-info">
                    <button
                      ref="thumbs"
                      type="button"
                      :data-index="index"
                      class="file-icon"
                      :class="row.file_type"
                      :aria-label="(row.can_preview ? '预览 ' : '详情 ') + row.file_name"
                      @click="row.can_preview ? preview(row) : showDetail(row)"
                    >
                      <img v-if="thumbnails[row.file_key]" :src="thumbnails[row.file_key]" alt="" @error="discardThumb(row.file_key)" />
                      <i v-else :class="(types[row.file_type] || types.other).icon" />
                    </button>
                    <div>
                      <button type="button" class="file-title" @click="showDetail(row)">{{ row.file_name }}</button>
                      <p>
                        {{ sizeOf(row) }} · {{ (row.extension || '其他').toUpperCase() }}
                        <el-button
                          v-if="row.can_preview && canClean(row)"
                          class="file-download"
                          type="text"
                          icon="el-icon-download"
                          :loading="downloading === row.file_key"
                          @click="download(row)"
                        >下载</el-button>
                      </p>
                    </div>
                  </div>
                </td>
                <td class="usage">
                  <span class="badge usage-badge" :class="row.usage_status">
                    {{ row.usage_label }}<span v-if="row.usage_status === 'in_use'">· 受保护</span>
                  </span>
                  <p>{{ row.usage_detail }}</p>
                  <p v-if="row.protected_reason && row.usage_status !== 'in_use'" class="caution"><i class="el-icon-lock" /> {{ row.protected_reason }}</p>
                </td>
                <td class="source">
                  <div>{{ row.module_label }}</div>
                  <button v-if="row.ref_route" type="button" class="source-link" @click="openSource(row)">
                    {{ row.ref_no || row.ref_label }} <i class="el-icon-top-right" />
                  </button>
                  <p v-else-if="row.ref_no || (row.ref_label && row.ref_label !== row.module_label)">{{ row.ref_no || row.ref_label }}</p>
                  <p v-else-if="isOrphan">无业务引用</p>
                </td>
                <td class="location">
                  <span class="badge" :class="{ positive: row.disk === 'oss' }">{{ row.disk_label }}</span>
                  <p v-if="row.uploaded_by">{{ row.uploaded_by }}</p>
                  <p>{{ row.uploaded_at || row.last_modified_at || '时间未知' }}</p>
                </td>
                <td class="operations">
                  <div class="row-actions">
                    <el-button v-if="row.can_preview" type="text" @click="preview(row)">预览</el-button>
                    <el-button v-if="!row.can_preview || !canClean(row)" type="text" :loading="downloading === row.file_key" @click="download(row)">下载</el-button>
                    <el-button type="text" icon="el-icon-view" @click="showDetail(row)">详情</el-button>
                    <el-button v-if="canClean(row)" class="danger-link" type="text" @click="confirmCleanup([row])">清理</el-button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
          <div v-if="!visibleRows.length && !(loading && !isOrphan)" class="empty">
            <i class="el-icon-folder-opened" />
            <p>{{ emptyMessage }}</p>
          </div>
        </div>
        <el-pagination
          v-if="total"
          :key="isOrphan ? 'orphans' : 'records'"
          background
          :current-page="pager.page"
          :page-size="pager.per_page"
          :page-sizes="[10, 20, 50]"
          :pager-count="5"
          layout="total, sizes, prev, pager, next, jumper"
          :total="total"
          @current-change="changePage"
          @size-change="changeSize"
        />
      </template>
    </section>

    <el-dialog title="文件详情" class="storage-dialog" width="640px" append-to-body :visible.sync="detailVisible" @close="detailSeq++">
      <div v-loading="detailLoading" class="detail-body">
        <div v-if="detail">
          <h3>{{ detail.file_name }}</h3>
          <dl class="metadata">
            <dt>物理文件</dt>
            <dd><span class="badge" :class="detail.exists_on_storage ? 'positive' : 'missing'">{{ detail.exists_on_storage ? '已核验存在' : '文件不存在或无法安全访问' }}</span></dd>
            <dt>实际大小</dt><dd>{{ sizeOf(detail) }}</dd>
            <dt>存储盘</dt><dd>{{ detail.disk_label }}</dd>
            <dt>相对路径</dt><dd class="path">{{ detail.storage_path }}</dd>
            <dt>所属模块</dt><dd>{{ detail.module_label }}</dd>
            <dt>上传信息</dt><dd>{{ detail.uploaded_by || '—' }} · {{ detail.uploaded_at || '时间未知' }}</dd>
            <dt>最后修改</dt><dd>{{ detail.last_modified_at || '—' }}</dd>
            <dt>使用状态</dt>
            <dd>
              <span class="badge usage-badge" :class="detail.usage_status">{{ detail.usage_label }}</span>
              {{ detail.usage_detail }}
              <p v-if="detail.protected_reason" class="caution"><i class="el-icon-lock" /> {{ detail.protected_reason }}</p>
            </dd>
          </dl>
          <h3>引用来源（{{ detail.references.length }}）</h3>
          <div v-for="(ref, i) in detail.references" :key="i" class="reference">
            <span>{{ moduleName(ref.module) }} · {{ statuses[ref.usage_status] }}</span>
            <button v-if="ref.ref_route" type="button" class="source-link" @click="openSource(ref)">
              {{ ref.ref_label }} {{ ref.ref_no }} <i class="el-icon-top-right" />
            </button>
            <span v-else>{{ ref.ref_label }} {{ ref.ref_no }}</span>
          </div>
          <p v-if="!detail.references.length">未查到业务引用</p>
        </div>
        <div v-else-if="detailError" class="warning" role="alert">{{ detailError }}</div>
      </div>
      <div slot="footer" class="actions">
        <el-button size="small" @click="detailVisible = false">关闭</el-button>
        <template v-if="detail && detail.exists_on_storage">
          <el-button v-if="canClean(detail)" size="small" type="danger" plain @click="confirmCleanup([detail])">清理</el-button>
          <el-button v-if="detail.can_preview" size="small" @click="preview(detail)">预览</el-button>
          <el-button size="small" type="success" icon="el-icon-download" :loading="downloading === detail.file_key" @click="download(detail)">下载原件</el-button>
        </template>
      </div>
    </el-dialog>

    <el-dialog title="安全预览" class="storage-dialog" width="760px" append-to-body :visible.sync="previewVisible" @close="releasePreview">
      <template v-if="previewRow">
        <div class="preview-head">
          <div>
            <h3>{{ previewRow.file_name }}</h3>
            <p>{{ sizeOf(previewRow) }} · {{ previewRow.disk_label }}</p>
          </div>
          <el-button size="small" type="success" icon="el-icon-download" :loading="downloading === previewRow.file_key" @click="download(previewRow)">下载原件</el-button>
        </div>
        <div v-loading="!previewUrl && !previewError" class="preview-area">
          <span v-if="previewError" class="caution" role="alert">{{ previewError }}</span>
          <template v-else-if="previewUrl">
            <img v-if="previewRow.is_image" :src="previewUrl" :alt="previewRow.file_name" @error="previewFailed" />
            <iframe v-else-if="previewRow.file_type === 'pdf'" :src="previewUrl" :title="previewRow.file_name" />
            <video v-else-if="previewRow.file_type === 'video'" controls playsinline :src="previewUrl" @error="previewFailed" />
          </template>
        </div>
      </template>
    </el-dialog>

    <el-dialog
      :title="receipt ? '清理结果' : '确认清理文件'"
      class="storage-dialog"
      width="600px"
      append-to-body
      :visible.sync="cleanupVisible"
      :show-close="!cleaning"
      :close-on-click-modal="false"
      :close-on-press-escape="!cleaning"
    >
      <div v-if="receipt" aria-live="polite">
        <h3>成功清理 {{ receipt.cleaned_count }} 份，释放 {{ bytes(receipt.freed_bytes) }}</h3>
        <p v-if="receipt.skipped_count" class="caution">跳过 {{ receipt.skipped_count }} 份</p>
        <div v-for="item in receipt.skipped" :key="item.file_key" class="cleanup-item">
          <b>{{ cleanupName(item.file_key) }}</b>
          <p class="caution">{{ item.reason }}</p>
        </div>
      </div>
      <div v-else-if="cleanupError" role="alert" class="warning">{{ cleanupError }}</div>
      <template v-else>
        <div class="warning"><i class="el-icon-warning-outline" /> 物理删除后不可恢复，系统将在服务端再次复核使用状态与共享引用。</div>
        <h3>待清理 {{ candidates.length }} 份，预计释放 {{ estimate(candidates) }}</h3>
        <div v-for="row in candidates" :key="row.file_key" class="cleanup-item">
          <b>{{ row.file_name }}</b>
          <p>{{ row.module_label }} · {{ row.disk_label }} · {{ sizeOf(row) }}</p>
        </div>
      </template>
      <div slot="footer" class="actions">
        <el-button v-if="receipt || cleanupError" type="success" size="small" @click="cleanupVisible = false">完成</el-button>
        <template v-else>
          <el-button size="small" :disabled="cleaning" @click="cleanupVisible = false">取消</el-button>
          <el-button type="danger" size="small" :loading="cleaning" :disabled="!canManage" @click="submitCleanup">确认永久清理</el-button>
        </template>
      </div>
    </el-dialog>
  </div>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { listStorageFiles, getStorageFileDetail, fetchStorageFileBlob, scanOrphanStorageFiles, cleanupStorageFiles } from '../../../api/erp/storageFiles'
import { canAccessRoute, sessionAccess } from '../../../utils/routeAccess'

const newPager = () => ({ page: 1, per_page: 10 })
const newFilters = () => ({ status: 'all', keyword: '', module: '', disk: '', file_type: '' })
const newOrphanFilters = () => ({ module: '', disk: '', cleanable: '' })

function bytes(value) {
  let size = Number(value) || 0
  const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB']
  let unit = 0
  while (size >= 1024 && unit < units.length - 1) {
    size /= 1024
    unit++
  }
  return size.toLocaleString('zh-CN', { maximumFractionDigits: 2 }) + ' ' + units[unit]
}

export default {
  mixins: [createTabRefreshMixin(function () {
    // 孤儿文件是用户主动扫描生成的快照，切回只更新登记列表和存储概况。
    if (!this.loading && !this.scanning && !this.cleaning && !this.cleanupVisible) this.loadRecords()
  })],
  name: 'SystemStorageFiles',
  data() {
    return {
      statuses: { all: '全部', cleanable: '可清理', unused: '未使用', historical: '历史文件', in_use: '使用中' },
      disks: { oss: '阿里云 OSS', public: '服务器公开盘', local: '服务器私有盘' },
      scanDisks: { oss: 'OSS', public: '公开盘', local: '私有盘' },
      types: {
        image: { label: '图片', icon: 'el-icon-picture-outline' },
        pdf: { label: 'PDF', icon: 'el-icon-document' },
        cad: { label: 'CAD 图纸', icon: 'el-icon-set-up' },
        video: { label: '视频', icon: 'el-icon-video-camera' },
        document: { label: '表格文档', icon: 'el-icon-document-copy' },
        archive: { label: '压缩包', icon: 'el-icon-folder' },
        other: { label: '其他', icon: 'el-icon-tickets' }
      },
      isOrphan: false,
      canManage: false,
      summary: null,
      filteredSummary: false,
      oss: null,
      modules: [],
      filters: newFilters(),
      recordPager: newPager(),
      records: [],
      recordTotal: 0,
      loading: false,
      listSeq: 0,
      listError: '',
      orphanFilters: newOrphanFilters(),
      orphanPager: newPager(),
      orphans: [],
      scanning: false,
      scanError: '',
      scanSummary: null,
      selected: [],
      thumbnails: {},
      thumbSeq: 0,
      downloading: '',
      detailVisible: false,
      detailLoading: false,
      detail: null,
      detailError: '',
      detailSeq: 0,
      previewVisible: false,
      previewRow: null,
      previewUrl: '',
      previewError: '',
      cleanupVisible: false,
      candidates: [],
      cleaning: false,
      receipt: null,
      cleanupError: ''
    }
  },
  computed: {
    canViewOss() {
      return this.$can('system.third_party_service.view')
    },
    ossHint() {
      if (!this.oss?.available) return '未配置可用的 OSS，当前上传使用本地存储'
      return this.oss.effective_source === 'database' ? '后台配置生效' : '服务器环境配置生效'
    },
    activeFilters() {
      return this.isOrphan ? this.orphanFilters : this.filters
    },
    pager() {
      return this.isOrphan ? this.orphanPager : this.recordPager
    },
    moduleOptions() {
      if (!this.isOrphan) return this.modules
      const options = new Map()
      for (const row of this.orphans) {
        if (!options.has(row.module)) options.set(row.module, { value: row.module, label: row.module_label, count: 0 })
        options.get(row.module).count++
      }
      return Array.from(options.values())
    },
    filteredOrphans() {
      const { disk, module, cleanable } = this.orphanFilters
      return this.orphans.filter(row => (!disk || disk === row.disk) && (!module || module === row.module)
        && (!cleanable || row.can_clean === (cleanable === 'yes')))
    },
    total() {
      return this.isOrphan ? this.filteredOrphans.length : this.recordTotal
    },
    visibleRows() {
      if (!this.isOrphan) return this.records
      const { page, per_page } = this.orphanPager
      return this.filteredOrphans.slice((page - 1) * per_page, page * per_page)
    },
    selectable() {
      return this.visibleRows.filter(this.canClean)
    },
    emptyMessage() {
      if (!this.isOrphan) return this.listError ? '业务登记文件加载失败' : '暂无符合条件的业务文件'
      return this.orphans.length ? '没有符合筛选条件的孤儿文件' : '本次扫描结果中没有孤儿文件'
    }
  },
  watch: {
    visibleRows(rows) {
      this.selected = []
      this.loadThumbnails(rows)
    }
  },
  created() {
    this._downloads = new Map()
    this.loadRecords()
  },
  beforeDestroy() {
    this.listSeq++
    this.detailSeq++
    this.releaseThumbnails()
    this.releasePreview()
    this._downloadRequest?.abort()
    this._downloads.forEach((timer, url) => {
      clearTimeout(timer)
      URL.revokeObjectURL(url)
    })
  },
  methods: {
    bytes,
    count(value) {
      return Number(value).toLocaleString('zh-CN')
    },
    sizeOf(row) {
      return row.size_known === false ? '待核验' : bytes(row.file_size)
    },
    estimate(rows) {
      // 同一物理文件可能对应多条登记。只估算一次，实际释放量由服务端复核共享引用后给出。
      const sizes = new Map()
      for (const row of rows) {
        if (row.size_known !== false) sizes.set(row.disk + ':' + row.storage_path, Number(row.file_size))
      }
      const total = bytes(Array.from(sizes.values()).reduce((sum, size) => sum + size, 0))
      if (rows.some(row => row.size_known === false)) return sizes.size ? total + '（另有大小待核验）' : '待核验'
      return total
    },
    canClean(row) {
      return this.canManage && row.can_clean === true && row.usage_status !== 'in_use' && !!row.file_key
    },
    toggleRow(row, checked) {
      if (checked && this.canClean(row)) this.selected.push(row)
      else this.selected = this.selected.filter(item => item !== row)
    },
    switchTab(orphan) {
      if (this.isOrphan === orphan) return
      this.selected = []
      this.isOrphan = orphan
    },
    chooseStatus(status) {
      this.filters.status = status
      this.applyFilters()
    },
    changePage(page) {
      if (page === this.pager.page) return
      this.pager.page = page
      if (!this.isOrphan) this.loadRecords()
    },
    changeSize(size) {
      this.pager.per_page = size || 10
      this.applyFilters()
    },
    applyFilters() {
      this.pager.page = 1
      this.selected = []
      if (!this.isOrphan) this.loadRecords()
    },
    reset() {
      if (this.isOrphan) this.orphanFilters = newOrphanFilters()
      else this.filters = newFilters()
      this.pager.per_page = 10
      this.applyFilters()
    },
    refresh() {
      this.loadRecords()
      if (this.isOrphan && this.scanSummary) this.scan()
    },
    async loadRecords() {
      const seq = ++this.listSeq
      this.loading = true
      this.listError = ''
      if (!this.isOrphan) {
        this.selected = []
        this.releaseThumbnails()
      }
      const { status, ...filters } = this.filters
      const params = { ...this.recordPager, ...filters, keyword: filters.keyword.trim() }
      if (status === 'cleanable') params.can_clean = 1
      else if (status !== 'all') params.usage_status = status
      try {
        const { data } = await listStorageFiles(params)
        if (seq !== this.listSeq) return
        const { current_page, per_page, total, last_page } = data.meta
        this.recordPager = { page: current_page || 1, per_page: per_page || 10 }
        this.recordTotal = total
        this.summary = data.summary
        this.filteredSummary = status !== 'all' || !!(params.keyword || params.module || params.disk || params.file_type)
        this.modules = data.modules
        this.oss = data.oss_status
        this.canManage = data.permissions.can_manage === true
        if (!this.canManage) this.selected = []
        // 清空末页或其他人刚刚清理过时，服务端不会自动修正越界的页码。
        if (last_page > 0 && current_page > last_page) {
          this.recordPager.page = last_page
          return this.loadRecords()
        }
        this.records = data.data
      } catch (error) {
        if (seq !== this.listSeq) return
        this.records = []
        this.recordTotal = 0
        this.summary = null
        this.oss = null
        this.canManage = false
        this.selected = []
        this.listError = error.userMessage || '未能读取业务文件。'
      } finally {
        if (seq === this.listSeq) this.loading = false
      }
    },
    async scan() {
      if (this.scanning || this.cleaning) return
      this.switchTab(true)
      this.scanning = true
      this.orphans = []
      this.scanSummary = null
      this.scanError = ''
      this.orphanFilters = newOrphanFilters()
      this.orphanPager = newPager()
      try {
        const { data } = await scanOrphanStorageFiles()
        this.scanSummary = data.summary
        this.orphans = data.data
      } catch (error) {
        this.scanError = error.userMessage || '扫描失败，请稍后重试'
      } finally {
        this.scanning = false
      }
    },
    moduleName(code) {
      return this.modules.find(item => item.value === code)?.label || code
    },
    openSource(row) {
      // 销售订单引用返回资源路径，PC 的只读详情路由另有 /detail 后缀。
      const path = row.ref_route.replace(/^\/sales\/orders\/\d+$/, '$&/detail')
      const { route } = this.$router.resolve(path)
      if (!route.matched.length || route.path === '/console') return this.$message.warning('未找到对应的业务页面')
      if (!canAccessRoute(route, sessionAccess())) return this.$message.warning('无权查看该来源单据')
      this.$router.push(path)
    },
    async showDetail(row) {
      const seq = ++this.detailSeq
      this.detail = null
      this.detailError = ''
      this.detailVisible = true
      this.detailLoading = true
      try {
        const { data } = await getStorageFileDetail(row.file_key)
        if (seq === this.detailSeq) this.detail = data.data
      } catch (error) {
        if (seq === this.detailSeq) this.detailError = error.userMessage || '无法核验文件，请刷新后重试。'
      } finally {
        if (seq === this.detailSeq) this.detailLoading = false
      }
    },
    discardThumb(key) {
      if (this.thumbnails[key]) {
        URL.revokeObjectURL(this.thumbnails[key])
        this.$delete(this.thumbnails, key)
      }
    },
    releaseThumbnails() {
      this.thumbSeq++
      this._thumbObserver?.disconnect()
      this._thumbRequest?.abort()
      Object.keys(this.thumbnails).forEach(this.discardThumb)
    },
    loadThumbnails(rows) {
      this.releaseThumbnails()
      const seq = this.thumbSeq
      const images = rows.filter(row => row.is_image && row.file_key).slice(0, 10)
      if (!images.length || !window.IntersectionObserver) return
      this.$nextTick(() => {
        if (seq !== this.thumbSeq) return
        const request = new AbortController()
        this._thumbRequest = request
        // 请求的是原图流。只取本页进入视口的前十张图片，迟到的响应不得污染新页。
        const observer = new IntersectionObserver(entries => {
          for (const entry of entries) {
            if (!entry.isIntersecting || seq !== this.thumbSeq) continue
            observer.unobserve(entry.target)
            const row = rows[entry.target.dataset.index]
            fetchStorageFileBlob(row.file_key, 'preview', request.signal).then(blob => {
              if (seq === this.thumbSeq && blob.type.startsWith('image/')) {
                this.$set(this.thumbnails, row.file_key, URL.createObjectURL(blob))
              }
            }).catch(() => { /* 缩略图缺失时保留文件类型图标，不打断操作 */ })
          }
        })
        this._thumbObserver = observer
        for (const el of this.$refs.thumbs || []) {
          if (images.includes(rows[el.dataset.index])) observer.observe(el)
        }
      })
    },
    releasePreview() {
      this._previewRequest?.abort()
      if (this.previewUrl) URL.revokeObjectURL(this.previewUrl)
      this.previewUrl = ''
      this.previewRow = null
    },
    previewFailed() {
      this.previewError = '浏览器无法显示此文件，请下载原件查看。'
    },
    async preview(row) {
      this.releasePreview()
      const request = new AbortController()
      this._previewRequest = request
      this.previewRow = row
      this.previewError = ''
      this.previewVisible = true
      try {
        const blob = await fetchStorageFileBlob(row.file_key, 'preview', request.signal)
        if (request.signal.aborted) return
        // iframe 只接收已核验为 PDF 的内容，避免将错误页或其它响应作为同源文档打开。
        const valid = (row.is_image && blob.type.startsWith('image/'))
          || (row.file_type === 'video' && blob.type.startsWith('video/'))
          || (row.file_type === 'pdf' && blob.type === 'application/pdf')
        if (!valid) return this.previewFailed()
        this.previewUrl = URL.createObjectURL(blob)
      } catch (error) {
        if (!request.signal.aborted) this.previewError = error.userMessage || '预览失败，请下载原件查看。'
      }
    },
    async download(row) {
      if (this.downloading) return this.$message.info('正在下载文件，请稍候')
      this.downloading = row.file_key
      const request = new AbortController()
      this._downloadRequest = request
      try {
        const blob = await fetchStorageFileBlob(row.file_key, 'download', request.signal)
        if (request.signal.aborted) return
        const link = document.createElement('a')
        const url = URL.createObjectURL(blob)
        link.href = url
        link.download = row.file_name
        document.body.appendChild(link)
        try {
          link.click()
        } finally {
          link.remove()
          // 等浏览器接管下载再回收，组件提前离开时由 beforeDestroy 兜底。
          this._downloads.set(url, setTimeout(() => {
            URL.revokeObjectURL(url)
            this._downloads.delete(url)
          }, 1000))
        }
      } catch (error) {
        if (!request.signal.aborted) this.$message.error(error.userMessage || '文件下载失败')
      } finally {
        this.downloading = ''
      }
    },
    confirmCleanup(rows) {
      if (!rows.length || rows.length > 100 || !rows.every(this.canClean)) return
      this.detailVisible = false
      this.candidates = rows.slice()
      this.receipt = null
      this.cleanupError = ''
      this.cleanupVisible = true
    },
    cleanupName(key) {
      return this.candidates.find(row => row.file_key === key)?.file_name || '文件'
    },
    reconcileOrphans({ cleaned, skipped }) {
      const keys = new Set(cleaned.map(item => item.file_key))
      const reasons = new Map(skipped.map(item => [item.file_key, item.reason]))
      // 跳过可能是文件已被引用或替换。保留原因，在重新扫描前不再按旧快照勾选。
      this.orphans = this.orphans.filter(row => !keys.has(row.file_key)).map(row => reasons.has(row.file_key)
        ? { ...row, can_clean: false, protected_reason: reasons.get(row.file_key) + '，请重新扫描核对' }
        : row)
      const cleanable = this.orphans.filter(row => row.can_clean)
      this.scanSummary.orphan_count = this.orphans.length
      this.scanSummary.cleanable_count = cleanable.length
      this.scanSummary.cleanable_bytes = cleanable.reduce((sum, row) => sum + Number(row.file_size), 0)
      if (!this.moduleOptions.some(option => option.value === this.orphanFilters.module)) this.orphanFilters.module = ''
      const lastPage = Math.max(1, Math.ceil(this.filteredOrphans.length / this.orphanPager.per_page))
      this.orphanPager.page = Math.min(this.orphanPager.page, lastPage)
    },
    async submitCleanup() {
      if (this.cleaning || this.receipt || this.cleanupError || !this.canManage) return
      this.cleaning = true
      try {
        const { data } = await cleanupStorageFiles(this.candidates)
        this.receipt = data
        if (this.isOrphan) this.reconcileOrphans(data)
      } catch (error) {
        // 超时可能发生在部分文件已清理之后，不自动重试或凭请求清单推断成功。
        const check = this.isOrphan ? '重新扫描' : '刷新'
        this.cleanupError = (error.userMessage || '清理请求失败') + ' 未收到完整回执，请' + check + '核对后再操作。'
        if (this.isOrphan) {
          this.orphans = []
          this.scanSummary = null
        }
      } finally {
        this.cleaning = false
        this.selected = []
        if (!this._isDestroyed) this.loadRecords()
      }
    }
  }
}
</script>

<style scoped>
.storage-page,
.storage-dialog {
  color: #334155;
  font-variant-numeric: tabular-nums;
  overflow-wrap: anywhere;
}

.storage-page {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: 12px;
  padding: 16px 20px 28px;
}

.storage-page *,
.storage-dialog * {
  min-width: 0;
  box-sizing: border-box;
}

.panel {
  background: #fff;
  padding: 16px 20px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, .04);
}

h1, h2, h3, p {
  margin: 0;
}

h1, h3 {
  color: #1e293b;
  font-size: 20px;
}

h3 {
  font-size: 15px;
}

p {
  margin-top: 3px;
  color: #64748b;
  font-size: 12px;
  line-height: 1.5;
}

button:not(.el-button) {
  border: 0;
  background: transparent;
  padding: 0;
  cursor: pointer;
  color: inherit;
}

button:not(.el-button):focus-visible {
  outline: 2px solid #008b4b;
  outline-offset: 2px;
}

.page-head, .toolbar, .batch, .preview-head, .reference, .distribution {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
}

.heading, .file-info, .row-actions, .modes, .pills, .actions {
  display: flex;
  align-items: center;
  gap: 10px;
}

.heading {
  flex: 1 1 455px;
}

.heading-icon {
  flex: none;
  width: 40px;
  line-height: 40px;
  text-align: center;
  font-size: 22px;
  color: #008b4b;
  background: #eaf7ef;
  border-radius: 10px;
}

.actions {
  flex-wrap: wrap;
  gap: 8px;
}

.actions .el-button, .row-actions .el-button {
  margin: 0;
  flex: none;
}

.el-button--success {
  background: #008b4b;
  border-color: #008b4b;
}

.el-button--success:not(.is-disabled):hover,
.el-button--success:not(.is-disabled):focus {
  background: #00703c;
  border-color: #00703c;
}

.el-button--text:not(.danger-link):hover,
.el-button--default:not(.is-disabled):hover {
  color: #00703c;
}

.badge, button.oss-link {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  width: fit-content;
  max-width: 100%;
  padding: 3px 9px;
  background: #f1f5f9;
  border-radius: 6px;
  color: #475569;
  font-size: 12px;
  font-weight: 500;
}

button.oss-link {
  padding: 6px 10px;
  border-radius: 16px;
  background: #fffbeb;
  color: #92400e;
}

button.oss-link:disabled {
  cursor: default;
}

.badge.positive, button.oss-link.positive, .in_use {
  color: #00703c;
  background: #eaf8f0;
}

button.oss-link:enabled:hover {
  background: #dcfce7;
  color: #00703c;
}

.metrics {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
}

.metric {
  padding: 14px 16px;
}

.metric h2 {
  display: flex;
  align-items: center;
  gap: 7px;
  color: #475569;
  font-size: 13px;
  margin-bottom: 6px;
}

.metric i {
  color: #008b4b;
  font-size: 16px;
}

.value {
  display: flex;
  align-items: baseline;
  gap: 5px;
  flex-wrap: wrap;
  font-size: 12px;
  color: #64748b;
}

.value strong {
  font-size: 24px;
  line-height: 1.35;
  color: #1e293b;
}

.value b {
  margin-left: 5px;
  font-weight: 500;
}

.distribution {
  gap: 4px;
  font-size: 12px;
  line-height: 2;
}

.cleanable {
  border-color: #cde9da;
  background: linear-gradient(120deg, #fff, #f0fdf4);
}

.cleanable strong, .cleanable b, .batch b, .scan-summary b {
  color: #008b4b;
}

.modes, .pills {
  gap: 4px;
  flex-wrap: wrap;
}

.modes {
  background: #f1f5f9;
  padding: 4px;
  border-radius: 8px;
}

.modes button, .pills button {
  padding: 6px 13px;
  border-radius: 6px;
  color: #475569;
  white-space: nowrap;
}

.modes button[aria-pressed="true"] {
  background: #fff;
  color: #008b4b;
  font-weight: 600;
  box-shadow: 0 1px 4px rgba(15, 23, 42, .1);
}

.pills button {
  border-radius: 18px;
}

.pills button[aria-pressed="true"] {
  color: #fff;
  background: #008b4b;
}

.modes button:hover, .pills button:hover {
  color: #00703c;
  background: #eaf7ef;
}

.filters {
  display: grid;
  grid-template-columns: minmax(0, 1.55fr) minmax(0, 1.45fr) minmax(0, 1fr) minmax(0, .92fr) auto;
  gap: 10px;
  margin: 14px 0 16px;
}

.orphan-filters {
  grid-template-columns: minmax(0, 1.4fr) repeat(2, minmax(0, 1fr)) auto;
}

.filters .el-select {
  width: 100%;
}

.scan-summary, .batch, .warning {
  padding: 10px 14px;
  border-radius: 6px;
  background: #f0fdf4;
  color: #334155;
  margin-bottom: 12px;
}

.scan-summary {
  margin-top: 14px;
  background: #f8fafc;
}

.scan-summary > div {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 18px;
  line-height: 1.9;
}

.warning, .badge.missing {
  color: #b91c1c;
  background: #fef2f2;
}

.table-area {
  min-height: 115px;
}

.file-table {
  table-layout: fixed;
  border-collapse: collapse;
  width: 100%;
  text-align: left;
}

th, td {
  padding: 12px 9px;
  border-bottom: 1px solid #f1f5f9;
}

th {
  background: #f8fafc;
  color: #475569;
  font-weight: 600;
  padding-block: 10px;
}

tbody tr:hover {
  background: #fafcfb;
}

tbody tr.selected {
  background: #f0fdf4;
}

.check {
  width: 36px;
  text-align: center;
}

.check-target {
  display: inline-flex;
}

.compact-only {
  display: none;
}

.filename {
  width: 26%;
}

.usage {
  width: 22%;
}

.operations {
  width: 176px;
  text-align: right;
}

.row-actions {
  flex-wrap: nowrap;
  gap: 12px;
  justify-content: flex-end;
  white-space: nowrap;
}

.danger-link {
  color: #dc4545;
}

.danger-link:hover, .danger-link:focus {
  color: #b91c1c;
}

button.file-icon {
  display: grid;
  place-items: center;
  flex: 0 0 38px;
  height: 40px;
  overflow: hidden;
  background: #f1f5f9;
  color: #64748b;
  border-radius: 6px;
  font-size: 21px;
}

.file-icon img {
  width: 38px;
  height: 40px;
  object-fit: cover;
}

button.image, button.document {
  background: #eaf7ef;
  color: #008b4b;
}

button.pdf {
  color: #c04848;
  background: #fff1f2;
}

button.video, button.cad {
  background: #f4f1fb;
  color: #7356ae;
}

button.archive, .historical {
  background: #fffbeb;
  color: #b45309;
}

.caution {
  color: #a16207;
}

button.file-title, button.source-link {
  max-width: 100%;
  text-align: left;
  overflow-wrap: anywhere;
  font-weight: 600;
  color: #1e293b;
}

button.source-link {
  color: #008b4b;
  font-weight: 500;
}

button.file-title:hover, button.source-link:hover {
  color: #00703c;
  text-decoration: underline;
}

.usage-badge {
  border-radius: 16px;
}

.usage-badge::before {
  content: "";
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}

.file-download {
  margin-left: 6px;
  font-size: 12px;
  padding: 0;
}

.empty {
  text-align: center;
  padding: 40px 14px;
}

.empty > i {
  color: #90b8a5;
  font-size: 36px;
  margin-bottom: 10px;
}

.empty .el-button {
  margin-top: 16px;
}

.file-panel ::v-deep .el-pagination {
  display: flex;
  justify-content: flex-end;
  flex-wrap: wrap;
  row-gap: 8px;
  padding: 16px 0 0;
}

.file-panel ::v-deep .el-pagination__jump {
  margin-left: 8px;
}

.storage-dialog ::v-deep .el-dialog:not(.is-fullscreen) {
  border-radius: 10px;
  max-height: min(85vh, calc(100vh - 48px));
}

.storage-dialog ::v-deep .el-dialog__body {
  padding: 18px 22px;
  border-top: 1px solid #f1f5f9;
  line-height: 1.6;
  color: #334155;
}

.storage-dialog .actions {
  justify-content: flex-end;
}

.detail-body {
  min-height: 130px;
}

.metadata {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 10px 16px;
  padding: 16px;
  border-radius: 6px;
  background: #f8fafc;
}

.metadata dt {
  color: #64748b;
}

.metadata dd {
  margin: 0;
}

.path {
  user-select: all;
}

.reference, .cleanup-item {
  padding: 10px 0;
  border-bottom: 1px solid #f1f5f9;
  font-size: 13px;
}

.preview-head {
  margin-bottom: 14px;
}

.preview-head > div {
  flex: 1 1 220px;
}

.preview-area {
  display: grid;
  place-items: center;
  background: #f8fafc;
  min-height: 180px;
  border-radius: 6px;
}

.preview-area img, .preview-area video {
  display: block;
  max-width: 100%;
  max-height: 58vh;
  object-fit: contain;
}

.preview-area iframe {
  border: none;
  width: 100%;
  height: 58vh;
}

@media (max-width: 1180px) {
  .storage-page {
    padding: 12px;
  }

  .metrics {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .filters {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }

  .filters:not(.orphan-filters) > .el-input {
    grid-column: span 2;
  }

  .file-table, thead, tbody {
    display: block;
  }

  thead th {
    display: none;
  }

  thead .check {
    display: flex;
    width: 100%;
    gap: 10px;
  }

  .compact-only {
    display: inline;
  }

  tbody tr {
    display: grid;
    grid-template-columns: 28px minmax(0, 1.1fr) minmax(0, 1fr) minmax(162px, .9fr);
    grid-template-areas: "check file file ops" ". usage source location";
    gap: 10px;
    padding: 14px 0;
    border-bottom: 1px solid #e2e8f0;
  }

  .readonly tbody tr {
    grid-template-columns: minmax(0, 1.1fr) minmax(0, 1fr) minmax(162px, .9fr);
    grid-template-areas: "file file ops" "usage source location";
  }

  tbody td {
    border: none;
    padding: 0;
  }

  td.check, td.filename, td.operations {
    width: auto;
    align-self: center;
  }

  td.check {
    grid-area: check;
  }

  td.filename {
    grid-area: file;
  }

  td.usage {
    grid-area: usage;
    width: auto;
  }

  td.source {
    grid-area: source;
  }

  td.location {
    grid-area: location;
  }

  td.operations {
    grid-area: ops;
  }
}

@media (max-width: 780px) {
  .metrics, .filters {
    grid-template-columns: minmax(0, 1fr);
  }

  .filters:not(.orphan-filters) > .el-input {
    grid-column: auto;
  }

  .panel {
    padding: 12px;
  }

  tbody tr, .readonly tbody tr {
    grid-template-columns: 22px minmax(0, 1fr);
    grid-template-areas: "check file" "usage usage" "source source" "location location" "ops ops";
  }

  .file-panel ::v-deep .el-pagination {
    justify-content: center;
  }
}
</style>
