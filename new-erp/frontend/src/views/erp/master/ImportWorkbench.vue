<template>
  <section class="master-page import-page">
    <div v-if="canUpload" class="import-steps"><div v-for="(step,i) in steps" :key="step" :class="{active:stage===i,done:stage>i}"><b>{{stage>i?'✓':i+1}}</b><span>{{step}}<small>{{stage===i?'当前步骤':stage>i?'已完成':'待处理'}}</small></span></div></div>
    <div v-if="!batch" class="upload-surface">
      <h1>{{ importType === 'Item' && importManagementScope ? `导入${scopeLabel(importManagementScope)}` : '导入工作台' }}</h1>
      <p v-if="!canUpload && canExecute">当前账号有执行权限。工作台只能确认本次上传并预检的批次，还需要上传预检权限才能完成导入。</p>
      <p v-else-if="!canUpload">当前账号仅可下载标准模板。完成导入需同时具备上传预检和确认执行权限。</p>
      <p v-else-if="!canExecute">当前账号可下载模板、上传文件并查看预检结果。完成导入还需要确认执行权限。</p>
      <p v-else>下载标准模板填写后上传，核对预检结果后确认导入。</p>
      <el-form v-if="canDownloadTemplate" label-position="top" class="upload-form">
        <el-form-item label="导入类型">
          <div class="import-type">
            <el-select v-model="importType" :disabled="busy"><el-option v-for="type in types" :key="type" :label="typeLabel(type)" :value="type" /></el-select>
            <el-button size="small" icon="el-icon-download" :loading="downloadingTemplate" @click="downloadTemplate">下载标准模板</el-button>
          </div>
        </el-form-item>
        <el-form-item v-if="importType === 'Item'" label="管理范围"><el-select v-model="importManagementScope" :disabled="busy" style="width:100%"><el-option label="按表内范围或明确物料类型" value="" /><el-option label="工厂物料" value="factory" /><el-option label="办公用品" value="office" /></el-select></el-form-item>
        <el-form-item v-if="canUpload" label="选择文件"><el-upload drag action="#" :disabled="busy" :auto-upload="false" :limit="1" :on-change="fileChanged" :on-remove="()=>file=null" accept=".xlsx,.xls,.csv"><i class="el-icon-upload" /><div class="el-upload__text">将文件拖到此处，或<em>点击选择</em></div><div slot="tip" class="el-upload__tip">支持 xlsx、xls、csv，单个文件不超过 10MB</div></el-upload></el-form-item>
        <el-button v-if="canUpload" type="success" :loading="busy" :disabled="!file" @click="upload">上传并开始预检</el-button>
      </el-form>
    </div>
    <template v-else>
      <div class="batch-strip">
        <div><span>文件名称</span><strong>{{batch.file_name}}</strong></div>
        <div><span>导入类型</span><strong>{{typeLabel(batch.import_type)}}</strong></div>
        <div v-if="batch.import_type === 'Item' && batch.management_scope"><span>管理范围</span><strong>{{scopeLabel(batch.management_scope)}}</strong></div>
        <div><span>批次号</span><strong>{{batch.batch_no}}</strong></div>
        <el-button v-if="canDiscard" size="small" :disabled="busy" @click="discardAndReupload">删除本批次及源文件并重新上传</el-button>
        <el-button v-else-if="canUpload" size="small" :disabled="busy" @click="reset">重新上传</el-button>
        <el-button v-if="batch.error_rows && canUpload" size="small" icon="el-icon-download" @click="exportErrors">下载错误明细</el-button>
      </div>
      <div v-if="batch.status !== 'uploaded'" class="import-summary"><span>总行数 <b>{{batch.total_rows}}</b></span><span>{{ batch.status === 'confirmed' ? '已导入' : '可导入' }} <b class="ok">{{batch.valid_rows+batch.warning_rows}}</b></span><span>警告 <b class="warn">{{batch.warning_rows}}</b></span><span>错误 <b class="error">{{batch.error_rows}}</b></span></div>
      <div v-if="batch.status !== 'uploaded'" class="table-panel import-table">
        <div class="table-tabs"><button v-for="tab in tabs" :key="tab.value" :class="{active:filter===tab.value}" @click="filter=tab.value;loadRows()">{{tab.label}}</button></div>
        <el-table v-paged-scroll="loadMoreRows" v-loading="busy" :data="rows" height="calc(100vh - 340px)" :row-class-name="rowClass">
          <el-table-column prop="row_no" label="行号" width="70" /><el-table-column label="导入数据" min-width="360"><template slot-scope="{row}"><div class="raw-values"><span v-for="(value,key) in row.raw_data" :key="key"><small>{{key}}</small>{{value}}</span></div></template></el-table-column>
          <el-table-column label="校验状态" width="100"><template slot-scope="{row}"><el-tag size="mini" :type="row.validation_status==='error'?'danger':row.validation_status==='warning'?'warning':'success'">{{row.validation_status==='error'?'错误':row.validation_status==='warning'?'警告':'可导入'}}</el-tag></template></el-table-column>
          <el-table-column prop="error_field" label="字段" width="120" /><el-table-column prop="error_reason" label="校验信息" min-width="180" /><el-table-column prop="suggestion" label="建议处理" min-width="180" />
        </el-table>
      </div>
      <div class="import-actions">
        <span v-if="batch.status === 'uploaded'">{{ busy ? '正在预检…' : '预检未完成，无法确认导入。' }}</span>
        <span v-else-if="batch.status === 'confirmed'"><i class="el-icon-success" /> 已完成导入</span>
        <span v-else><b>{{batch.valid_rows+batch.warning_rows}}</b> 条正确数据可导入。<small v-if="!canExecute">当前账号没有确认执行权限。</small></span>
        <el-button @click="back">返回</el-button>
        <el-button v-if="canExecute && batch.status === 'previewed'" type="success" :loading="busy" :disabled="!(batch.valid_rows+batch.warning_rows)" @click="confirm">确认导入 {{batch.valid_rows+batch.warning_rows}} 条</el-button>
      </div>
    </template>
  </section>
</template>
<script>
import { uploadImport, previewImport, importRows, confirmImport, deleteImportBatch, downloadImportErrors, downloadImportTemplate } from '../../../api/erp/master'
import { materialScopeLabel } from '../../../utils/materialManagementScope.mjs'
import pagedScroll from '../../../directives/pagedScroll'
import { createPageState, queryPage, invalidatePage } from '../../../utils/pagedQuery'
import cachedPageRoute from '../../../utils/cachedPageRoute'

const importTypes = ['Product', 'SKU', 'Item', 'Supplier', 'Warehouse', 'Location', 'SKU-Item Relation']
const typeNames = {
  Product: 'Product（商品档案）',
  SKU: 'SKU（销售规格）',
  Item: 'Item（物料与办公用品）',
  Supplier: 'Supplier（供应商档案）',
  Warehouse: 'Warehouse（实体仓库）',
  Location: 'Location（仓库库位）',
  'SKU-Item Relation': 'SKU-Item Relation（SKU默认物料映射）'
}
export default {
  mixins: [cachedPageRoute],
  directives: { pagedScroll },
  data () {
    return {
      stage: 0,
      types: importTypes, importType: importTypes.includes(this.$route.query.type) ? this.$route.query.type : 'Product',
      importManagementScope: ['factory', 'office'].includes(this.$route.query.management_scope) ? this.$route.query.management_scope : '',
      file: null, batch: null, rows: [], busy: false, downloadingTemplate: false, filter: '', uploadSequence: 0,
      rowPage: createPageState(10),
      tabs: [{ label: '全部', value: '' }, { label: '仅错误', value: 'error' }, { label: '仅警告', value: 'warning' }, { label: '可导入', value: 'valid' }]
    }
  },
  computed: {
    steps () {
      return this.canExecute ? ['上传文件', '数据预检', '确认导入', '完成'] : ['上传文件', '数据预检']
    },
    canDownloadTemplate () {
      return this.canUpload || this.$can('master.import')
    },
    canUpload () {
      return this.$can('master.import.upload')
    },
    canDiscard () {
      return this.canUpload && this.$can('master.import.delete') && this.batch && this.batch.id &&
        !this.batch.confirmed_at && this.stage < 3 && ['uploaded', 'previewed'].includes(this.batch.status)
    },
    canExecute () {
      return this.$can('master.import.execute')
    }
  },
  watch: {
    'pageRoute.query.management_scope' (scope) {
      const value = ['factory', 'office'].includes(scope) ? scope : ''
      if (value === this.importManagementScope) return
      this.reset()
      this.importManagementScope = value
    },
    'pageRoute.query.type' (type) {
      if (!importTypes.includes(type) || type === this.importType) return
      this.reset()
      this.importType = type
    }
  },
  methods: {
    typeLabel (type) { return typeNames[type] || type },
    scopeLabel (scope) { return materialScopeLabel(scope) },
    fileChanged (file) { this.file = file.raw },
    async downloadTemplate () {
      if (!this.canDownloadTemplate || this.downloadingTemplate) return
      this.downloadingTemplate = true
      try {
        const params = { import_type: this.importType }
        if (this.importType === 'Item' && this.importManagementScope) params.management_scope = this.importManagementScope
        const safeName = `${this.importType.replace(/\s+/g, '-')}-标准导入模板.xlsx`
        await downloadImportTemplate(params, safeName)
      } catch (e) {
        this.$message.error(e.userMessage || '标准模板下载失败')
      } finally {
        this.downloadingTemplate = false
      }
    },
    async upload () {
      if (this.busy || !this.file || !this.canUpload) return
      const sequence = ++this.uploadSequence
      this.busy = true
      try {
        const form = new FormData()
        form.append('file', this.file)
        form.append('import_type', this.importType)
        if (this.importType === 'Item' && this.importManagementScope) form.append('management_scope', this.importManagementScope)
        const uploaded = await uploadImport(form)
        if (sequence !== this.uploadSequence) return
        this.batch = uploaded.data.data
        this.stage = 1
        const { data } = await previewImport(this.batch.id)
        if (sequence !== this.uploadSequence) return
        this.batch = data.data
        this.filter = ''
        // 预检首屏和后续分页使用相同页长，不能首屏50条后改用100条而跳过中间记录。
        const page = data.rows
        this.rowPage = { ...createPageState(Number(page.per_page || 10)), rows: page.data || [],
          page: Number(page.current_page || 1), total: Number(page.total || 0), lastPage: Number(page.last_page || 1), params: { status: '' } }
        this.rows = this.rowPage.rows
        this.$message.success('预检完成')
      } catch (e) {
        if (sequence === this.uploadSequence) this.$message.error(e.userMessage || '预检失败')
      } finally {
        if (sequence === this.uploadSequence) this.busy = false
      }
    },
    async loadRows (append = false) {
      if (!this.canUpload || !this.batch || this.batch.status === 'uploaded') return
      const batchId = this.batch.id
      try {
        const data = await queryPage(this.rowPage, params => importRows(batchId, params), { status: this.filter }, append)
        if (data) this.rows = this.rowPage.rows
      } catch (e) { this.$message.error(e.userMessage || '预检行加载失败') }
    },
    loadMoreRows () { return this.loadRows(true) },
    async confirm () {
      if (this.busy || !this.canExecute || !this.batch || this.batch.status !== 'previewed') return
      const batchId = this.batch.id
      const sequence = this.uploadSequence
      try {
        await this.$confirm(`将导入 ${this.batch.valid_rows + this.batch.warning_rows} 条正确数据，错误行会跳过。确认继续？`, '确认导入', { type: 'warning' })
        if (sequence !== this.uploadSequence || !this.batch || this.batch.id !== batchId) return
        this.busy = true
        const { data } = await confirmImport(batchId)
        if (sequence !== this.uploadSequence) return
        this.batch = data.data
        this.stage = 3
        this.$message.success(data.message)
      } catch (e) {
        if (e !== 'cancel' && e !== 'close') this.$message.error(e.userMessage || '导入失败')
      } finally { if (sequence === this.uploadSequence) this.busy = false }
    },
    async exportErrors () {
      try { await downloadImportErrors(this.batch.id, this.batch.batch_no + '-errors.csv') }
      catch (e) { this.$message.error(e.userMessage || '错误明细下载失败') }
    },
    back () {
      if (window.history.length > 1) this.$router.back()
      else this.$router.push('/console')
    },
    async discardAndReupload () {
      if (this.busy || !this.canDiscard) return
      const sequence = this.uploadSequence
      this.busy = true
      try {
        const { data } = await deleteImportBatch(this.batch.id)
        if (data.source_deleted === false) this.$message.warning(data.message)
        else this.$message.success(data.message)
        if (sequence === this.uploadSequence) this.reset()
      } catch (e) {
        this.$message.error(e.userMessage || '未能确认批次删除结果，请核对后重试')
      } finally {
        if (sequence === this.uploadSequence) this.busy = false
      }
    },
    reset () {
      this.uploadSequence += 1
      invalidatePage(this.rowPage)
      this.rowPage = createPageState(10)
      this.stage = 0; this.file = null; this.batch = null; this.rows = []; this.filter = ''; this.busy = false
    },
    rowClass ({ row }) { return row.validation_status === 'error' ? 'error-row' : row.validation_status === 'warning' ? 'warning-row' : '' }
  }
}
</script>

<style scoped>
.import-page,
.import-table,
.batch-strip > div,
.import-actions > span {
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
  overflow-wrap: anywhere;
}

.import-type,
.batch-strip,
.import-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

.import-actions > span {
  flex: 1 1 280px;
}

.import-type .el-select {
  min-width: 0;
  flex: 1 1 240px;
}

.upload-form ::v-deep .el-upload,
.upload-form ::v-deep .el-upload-dragger {
  max-width: 100%;
}

.upload-form ::v-deep .el-upload__text em {
  color: #008b4b;
}

.upload-form ::v-deep .el-upload-dragger:hover {
  border-color: #008b4b;
}

.import-table ::v-deep .el-table__body-wrapper {
  overflow-x: auto;
}
</style>
