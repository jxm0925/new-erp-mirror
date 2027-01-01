<template>
  <section v-loading="loading" class="exchange-detail">
    <div class="crumb">采购管理 / 不合格品处理 / 采购换货单 / <b>{{ order.exchange_no }}</b></div>
    <header><div><h1>采购换货单详情</h1><el-button size="small" icon="el-icon-back" @click="$router.push('/purchase/exchanges')">返回列表</el-button><el-button size="small" icon="el-icon-printer" @click="printPage">打印换货单</el-button></div><el-button v-if="nextAction && !scopeIssue && $can('purchase.exchange.manage')" type="success" size="small" @click="executeNext">下一步：{{ nextAction.label }} ›</el-button></header>
    <el-alert v-if="scopeIssue" :title="scopeIssue" type="warning" :closable="false" show-icon />
    <div class="steps-scroll"><div class="steps"><div v-for="(step,index) in steps" :key="step.value" class="step-item" :class="{done:stepDone(index),active:order.current_step===step.value}"><i>{{ stepDone(index)?'✓':index+1 }}</i><span>{{ step.label }}<small v-if="stepTime(step.value)">{{ stepTime(step.value) }}</small></span></div></div></div>

    <div class="triple cards">
      <section><h3><i>1</i> 原采购与质量来源</h3><dl><dt>管理类型</dt><dd><el-tag size="mini" :type="order.management_scope==='office'?'info':'success'">{{ scopeLabel(order.management_scope) }}</el-tag></dd><dt>原采购订单</dt><dd>{{ val(order.purchase_order,'purchase_order_no') }}</dd><dt>原到货单</dt><dd>{{ val(order.source_receipt,'receipt_no') }}</dd><dt>{{ isInventoryExchange ? '库存质量事件' : '不合格处理单' }}</dt><dd>{{ isInventoryExchange ? val(order.inventory_quality_event,'event_no') : val(order.handling,'handling_no') }}</dd><dt>供应商</dt><dd>{{ val(order.supplier,'supplier_name') }}</dd><dt>物料</dt><dd>{{ val(order.item,'item_name') }}</dd><dt>数量</dt><dd>{{ qty(order.exchange_base_qty) }} {{ order.base_unit_name_snapshot }}</dd><dt>问题原因</dt><dd>{{ isInventoryExchange ? val(order.inventory_quality_event,'issue_description') : val(order.handling,'defect_reason') }}</dd></dl></section>
      <section><h3><i>2</i> 原货退回信息</h3><dl><template v-if="isInventoryExchange"><dt>退回仓库/库位</dt><dd>{{ order.return_warehouse_name || '--' }} / {{ order.return_location_name || '--' }}</dd><dt>退回序列号</dt><dd>{{ originalSerials }}</dd></template><template v-else><dt>原货所在区域</dt><dd>收货/待验区（未入库）</dd><dt>库存处理</dt><dd>未入库，不占用仓库、库位和库存序列号</dd></template><dt>退回数量</dt><dd>{{ qty(order.returned_base_qty) }} {{ order.base_unit_name_snapshot }}</dd><dt>物流公司</dt><dd>{{ order.return_logistics_company || '--' }}</dd><dt>运单号</dt><dd>{{ order.return_tracking_no || '--' }}</dd><dt>退回时间</dt><dd>{{ dateTime(order.returned_at) }}</dd><dt>供应商收货确认</dt><dd><span v-if="order.supplier_received_at" class="ok">已确认</span><span v-else>--</span> {{ order.supplier_receiver || '' }}</dd><dt>退回/补发凭证</dt><dd class="proof-links"><a v-for="file in order.attachments||[]" :key="file.id" @click="previewProof(file)"><i class="el-icon-view" />{{ file.original_name }}</a><span v-if="!(order.attachments||[]).length">--</span></dd></dl></section>
      <section><h3><i>3</i> 补发与替换品信息</h3><dl><dt>替换品数量</dt><dd>{{ qty(order.exchange_base_qty) }} {{ order.base_unit_name_snapshot }}</dd><dt>供应商补发日期</dt><dd>{{ date(order.replacement_shipped_date) }}</dd><dt>物流公司</dt><dd>{{ order.replacement_logistics_company || '--' }}</dd><dt>运单号</dt><dd>{{ order.replacement_tracking_no || '--' }}</dd><dt>预计到货时间</dt><dd>{{ date(order.replacement_expected_date) }}</dd><dt>替换品到货单</dt><dd><a v-if="order.replacement_receipt_id" @click="$router.push(`/purchase/receipts/${order.replacement_receipt_id}/edit`)">{{ val(order.replacement_receipt,'receipt_no') }}</a><span v-else>--</span></dd><dt>验收状态</dt><dd>{{ replacementStatus }}</dd><template v-if="isInventoryExchange"><dt>替换品序列号</dt><dd>{{ replacementSerials }}</dd></template></dl></section>
    </div>

    <section v-if="isInventoryExchange && order.source_receipt_item && order.source_receipt_item.item && (order.source_receipt_item.item.serial_tracking_mode === 'required' || order.source_receipt_item.item.is_serial_managed)" class="card serial-card"><h3><i>4</i> 原品与替换品编号对应关系</h3><el-table :data="order.serial_links || []" border size="mini"><el-table-column prop="original_serial_no" label="原品序列号" /><el-table-column label="退回状态"><template slot-scope="{row}">{{ row.original_return_status==='supplier_received'?'供应商已收货':row.original_return_status==='returned'?'已退回':'待退回' }}</template></el-table-column><el-table-column prop="replacement_serial_no" label="替换品序列号" /><el-table-column label="替换到货状态"><template slot-scope="{row}">{{ row.replacement_receipt_status==='accepted'?'已验收':'待到货' }}</template></el-table-column><el-table-column label="关联时间"><template slot-scope="{row}">{{ dateTime(row.linked_at) }}</template></el-table-column></el-table></section>

    <div class="double">
      <section class="card amount"><h3><i>{{ isInventoryExchange && order.source_receipt_item && order.source_receipt_item.item && (order.source_receipt_item.item.serial_tracking_mode === 'required' || order.source_receipt_item.item.is_serial_managed) ? 5 : 4 }}</i> 金额与库存影响</h3><div class="amount-grid"><dl><dt>原采购合同金额</dt><dd>{{ order.currency_snapshot || 'CNY' }} {{ money(order.original_contract_amount) }}</dd><dt>原采购应付金额</dt><dd>{{ order.currency_snapshot || 'CNY' }} {{ money(order.original_payable_amount) }}</dd><dt>换货新增应付金额</dt><dd class="green">{{ order.currency_snapshot || 'CNY' }} {{ money(order.exchange_additional_payable_amount) }}</dd></dl><dl><dt>{{ isInventoryExchange ? '原问题库存数量' : '原不合格入库数量' }}</dt><dd>{{ isInventoryExchange ? qty(order.exchange_base_qty) : 0 }} {{ order.base_unit_name_snapshot }}</dd><dt>替换品合格入库数量</dt><dd>{{ order.current_step==='completed'?qty(order.exchange_base_qty):0 }} {{ order.base_unit_name_snapshot }}</dd><template v-if="$can('inventory.amount.view') && order.replacement_inventory_cost != null"><dt>入库成本金额</dt><dd>{{ order.replacement_receipt?.base_currency || order.source_receipt?.base_currency || 'CNY' }} {{ money(order.replacement_inventory_cost) }}</dd></template></dl></div><el-alert title="本次为换货处理，替换品不增加新应付金额，原合同金额不变。" type="success" :closable="false" show-icon /></section>
      <section class="card operation"><h3><i>{{ isInventoryExchange && order.source_receipt_item && order.source_receipt_item.item && (order.source_receipt_item.item.serial_tracking_mode === 'required' || order.source_receipt_item.item.is_serial_managed) ? 6 : 5 }}</i> 当前节点操作（{{ stepText(order.current_step) }}）</h3>
        <el-alert v-if="order.original_return_block_reason" :title="order.original_return_block_reason" type="warning" :closable="false" show-icon />
        <el-form v-else-if="order.current_step==='pending_original_return'" size="small" label-width="115px"><el-alert v-if="!isInventoryExchange" class="pre-stock-tip" title="该不合格品尚未入库，原货从收货/待验区直接退回；无需填写仓库、库位和原序列号。" type="info" :closable="false" show-icon /><el-alert v-else-if="!(order.source_receipt_item && order.source_receipt_item.item && (order.source_receipt_item.item.serial_tracking_mode === 'required' || order.source_receipt_item.item.is_serial_managed))" class="pre-stock-tip" title="该物料无需序列号；系统按质量事件绑定的仓库、库位、批次和数量执行原品出库。" type="info" :closable="false" show-icon /><el-form-item label="退回数量"><el-input-number v-model="form.returned_base_qty" :min="0" /></el-form-item><el-form-item label="物流公司"><el-input v-model="form.return_logistics_company" /></el-form-item><el-form-item label="运单号"><el-input v-model="form.return_tracking_no" /></el-form-item><el-form-item v-if="isInventoryExchange && order.source_receipt_item && order.source_receipt_item.item && (order.source_receipt_item.item.serial_tracking_mode === 'required' || order.source_receipt_item.item.is_serial_managed)" label="原品序列号"><el-input v-model="form.original_serial_text" type="textarea" :rows="2" placeholder="引用已入库序列号，每行一个" /></el-form-item></el-form>
        <el-form v-else-if="order.current_step==='supplier_receipt_pending'" size="small" label-width="130px"><el-form-item label="供应商收货确认人"><el-input v-model="form.supplier_receiver" /></el-form-item></el-form>
        <el-form v-else-if="order.current_step==='pending_replacement_shipment'" size="small" label-width="115px"><div class="form-grid"><el-form-item label="供应商补发日期"><el-date-picker v-model="form.replacement_shipped_date" value-format="yyyy-MM-dd" /></el-form-item><el-form-item label="预计到货时间"><el-date-picker v-model="form.replacement_expected_date" value-format="yyyy-MM-dd" /></el-form-item><el-form-item label="物流公司"><el-input v-model="form.replacement_logistics_company" /></el-form-item><el-form-item label="运单号"><el-input v-model="form.replacement_tracking_no" /></el-form-item></div></el-form>
        <div v-else-if="order.current_step==='replacement_in_transit'" class="state-tip">替换品运输中。请进入替换品到货单完成到货数量、质量和序列号验收；确认到货后，本单自动进入“替换品待验收”。</div>
        <el-form v-else-if="order.current_step==='pending_replacement_acceptance'" size="small" label-width="100px"><el-form-item label="验收结论"><el-input v-model="form.result_description" type="textarea" :rows="3" /></el-form-item></el-form>
        <div v-else class="state-tip ok">{{ isInventoryExchange ? '换货已完成，金额、库存和原品/替换品编号关系已冻结。' : '换货已完成，原不合格品未入库；金额口径与替换品到货信息已冻结。' }}</div>
        <div v-if="nextAction && !scopeIssue && $can('purchase.exchange.manage')" class="op-buttons"><input ref="fileInput" type="file" class="hidden-file" @change="uploadProof"><el-button size="small" icon="el-icon-upload2" @click="$refs.fileInput.click()">上传物流/换货凭证</el-button><el-button type="success" size="small" @click="executeNext">{{ nextAction.label }}</el-button></div>
      </section>
    </div>
    <section class="card logs"><h3><i>{{ isInventoryExchange && order.source_receipt_item && order.source_receipt_item.item && (order.source_receipt_item.item.serial_tracking_mode === 'required' || order.source_receipt_item.item.is_serial_managed) ? 7 : 6 }}</i> 操作日志</h3><el-table :data="order.logs || []" border size="mini"><el-table-column label="时间"><template slot-scope="{row}">{{ dateTime(row.created_at) }}</template></el-table-column><el-table-column prop="operator_name" label="操作人" /><el-table-column prop="action" label="操作" /><el-table-column prop="content" label="操作结果" min-width="240" /><el-table-column label="相关单据"><template slot-scope="{row}">{{ row.action === 'create' && isInventoryExchange ? '质量事件：' + val(order.inventory_quality_event,'event_no') : relatedDoc(row) }}</template></el-table-column></el-table></section>

    <el-dialog class="proof-preview-dialog" :title="`凭证预览：${preview.name || ''}`" :visible.sync="preview.visible" width="82%" top="4vh" append-to-body :close-on-click-modal="false" @closed="clearPreview">
      <div v-loading="preview.loading" class="proof-preview-body">
        <img v-if="preview.mode==='image'" :src="preview.url" :alt="preview.name">
        <iframe v-else-if="preview.mode==='pdf' || preview.mode==='office'" :src="preview.url" :title="preview.name" />
        <article v-else-if="preview.mode==='html'" class="document-preview" v-html="preview.html" />
        <pre v-else-if="preview.mode==='text'" class="text-preview">{{ preview.text }}</pre>
        <el-alert v-else-if="preview.error" :title="preview.error" type="warning" :closable="false" show-icon />
        <div v-else class="preview-placeholder">正在读取凭证内容…</div>
      </div>
    </el-dialog>
  </section>
</template>

<script>
import { formatMoney as displayMoney } from '../../../utils/money.js'
import { erpDateTime } from '../../../utils/dateTime'
import { purchaseScopeLabel, validPurchaseScope } from '@/utils/purchaseManagementScope.mjs'
import { actionPurchaseExchangeOrder, getPurchaseExchangeOrder, previewPurchaseAttachment, uploadPurchaseAttachment } from '@/api/erp/purchase'
export default { name:'PurchaseExchangeDetail', data(){return{loading:false,order:{},form:{},preview:{visible:false,loading:false,name:'',mode:'',url:'',html:'',text:'',error:''},steps:[{value:'pending_original_return',label:'待原货退回'},{value:'supplier_receipt_pending',label:'供应商已收货'},{value:'pending_replacement_shipment',label:'待补发'},{value:'replacement_in_transit',label:'替换品运输中'},{value:'pending_replacement_acceptance',label:'替换品待验收'},{value:'completed',label:'已完成'}]}}, computed:{scopeIssue(){return validPurchaseScope(this.order.management_scope)?'':'历史换货单管理类型未明确，请拆分或纠正后再继续。'},isInventoryExchange(){return this.order.source_scope==='inventory_quality'},nextAction(){
  if (this.order.original_return_block_reason) return null
  return {pending_original_return:{value:'register_original_return',label:'登记原货退回'},supplier_receipt_pending:{value:'confirm_supplier_receipt',label:'确认供应商收货'},pending_replacement_shipment:{value:'confirm_replacement_shipment',label:'确认供应商已发货'},pending_replacement_acceptance:{value:'confirm_replacement_acceptance',label:'确认替换品验收完成'}}[this.order.current_step]},originalSerials(){return (this.order.serial_links||[]).map(x=>x.original_serial_no).filter(Boolean).join('、')||'--'},replacementSerials(){return (this.order.serial_links||[]).map(x=>x.replacement_serial_no).filter(Boolean).join('、')||'--'},replacementStatus(){const r=this.order.replacement_receipt;return !r?'--':r.confirm_status==='confirmed'?'已验收':'待收货'}},created(){this.load()},beforeDestroy(){this.clearPreview()},methods:{scopeLabel(scope){return purchaseScopeLabel(scope)},async load(){this.loading=true;try{const r=await getPurchaseExchangeOrder(this.$route.params.id);this.order=r.data.data||{};this.form={returned_base_qty:Number(this.order.exchange_base_qty||0),return_logistics_company:'',return_tracking_no:'',original_serial_text:'',supplier_receiver:'',replacement_shipped_date:'',replacement_logistics_company:'',replacement_tracking_no:'',replacement_expected_date:'',result_description:''}}finally{this.loading=false}},async executeNext(){if(this.scopeIssue)return this.$message.warning(this.scopeIssue);if(!this.nextAction)return;const payload={...this.form,action:this.nextAction.value,original_serial_numbers:this.isInventoryExchange?String(this.form.original_serial_text||'').split(/[\n,，;；]+/).map(x=>x.trim()).filter(Boolean):[]};try{await this.$confirm(`确认执行“${this.nextAction.label}”？系统会记录操作人、时间和状态变化。`,'业务确认',{type:'warning'});await actionPurchaseExchangeOrder(this.order.id,payload);this.$message.success('换货单状态已更新');await this.load()}catch(e){if(e!=='cancel'&&e!=='close')this.$message.error(e.userMessage||'操作失败')}},async uploadProof(event){const file=event.target.files&&event.target.files[0];if(!file)return;const form=new FormData();form.append('file',file);form.append('document_type','exchange');form.append('document_id',this.order.id);form.append('attachment_type','delivery_note');try{await uploadPurchaseAttachment(form);this.$message.success('凭证已上传到OSS');await this.load()}catch(e){this.$message.error(e.userMessage||'上传失败')}finally{event.target.value=''}},async previewProof(file){this.clearPreview();this.preview={visible:true,loading:true,name:file.original_name||'未命名凭证',mode:'',url:'',html:'',text:'',error:''};const ext=String(file.original_name||'').split('.').pop().toLowerCase();try{if(ext==='doc'){if(file.url){this.preview.mode='office';this.preview.url=`https://view.officeapps.live.com/op/embed.aspx?src=${encodeURIComponent(file.url)}`;return}this.preview.error='该 Word 旧格式文件没有可用于在线预览的公开地址。';return}if(['zip','rar','7z'].includes(ext)){this.preview.error='压缩包不支持在线预览，请上传图片、PDF、Word、Excel 或文本凭证。';return}const response=await previewPurchaseAttachment(file.id);const blob=response.data;if(/^image\//i.test(blob.type)||['jpg','jpeg','png','webp'].includes(ext)){this.preview.mode='image';this.preview.url=URL.createObjectURL(blob);return}if(blob.type==='application/pdf'||ext==='pdf'){this.preview.mode='pdf';this.preview.url=URL.createObjectURL(blob);return}if(['docx'].includes(ext)){const module=await import('mammoth');const mammoth=module.default||module;const result=await mammoth.convertToHtml({arrayBuffer:await blob.arrayBuffer()});this.preview.mode='html';this.preview.html=this.sanitizePreviewHtml(result.value);return}if(['xls','xlsx'].includes(ext)){const XLSX=await import('xlsx');const book=XLSX.read(await blob.arrayBuffer(),{type:'array'});const sheet=book.Sheets[book.SheetNames[0]];this.preview.mode='html';this.preview.html=this.sanitizePreviewHtml(XLSX.utils.sheet_to_html(sheet));return}if(['txt','csv'].includes(ext)||/^text\//i.test(blob.type)){this.preview.mode='text';this.preview.text=await blob.text();return}this.preview.error='该文件类型无法在浏览器中安全预览。'}catch(e){this.preview.error=e.userMessage||'凭证读取失败，请检查文件是否完整。'}finally{this.preview.loading=false}},sanitizePreviewHtml(html){const doc=new DOMParser().parseFromString(html,'text/html');doc.querySelectorAll('script,style,iframe,object,embed,link,meta').forEach(node=>node.remove());doc.querySelectorAll('*').forEach(node=>Array.from(node.attributes).forEach(attr=>{if(/^on/i.test(attr.name))node.removeAttribute(attr.name)}));return doc.body.innerHTML},clearPreview(){if(this.preview&&this.preview.url&&this.preview.url.startsWith('blob:'))URL.revokeObjectURL(this.preview.url);this.preview={visible:false,loading:false,name:'',mode:'',url:'',html:'',text:'',error:''}},val(o,k){return o&&o[k]||'--'},qty(v){return Number(v||0).toLocaleString('zh-CN',{maximumFractionDigits:8})},money(v){return displayMoney(v||0)},dateTime(v){return v?erpDateTime(v, 19):'--'},date(v){return v?String(v).slice(0,10):'--'},stepText(v){return Object.fromEntries(this.steps.map(x=>[x.value,x.label]))[v]||'--'},stepDone(i){const at=this.steps.findIndex(x=>x.value===this.order.current_step);return at>=i},stepTime(v){const m={pending_original_return:'created_at',supplier_receipt_pending:'returned_at',pending_replacement_shipment:'supplier_received_at',replacement_in_transit:'replacement_shipped_at',pending_replacement_acceptance:'replacement_accepted_at',completed:'completed_at'};return this.order[m[v]]?this.dateTime(this.order[m[v]]).slice(0,16):''},relatedDoc(row){if(row.action==='create')return `不合格处理：${this.val(this.order.handling,'handling_no')}`;if(row.action==='confirm_replacement_shipment')return `替换到货：${this.val(this.order.replacement_receipt,'receipt_no')}`;return `换货单：${this.order.exchange_no}`},printPage(){window.print()}}
}
</script>

<style scoped>
.exchange-detail{box-sizing:border-box;width:100%;min-width:0;min-height:calc(100vh - 52px);padding:12px 20px;background:#f7f8fa;color:#27323b}.crumb{height:30px;font-size:12px;color:#687580}header{min-height:58px;display:flex;justify-content:space-between;align-items:center;gap:12px}header>div{display:flex;align-items:center;gap:12px;flex-wrap:wrap}h1{font-size:18px;margin:0 18px 0 0}.steps-scroll{width:100%;min-width:0;overflow:hidden;background:#fff;border:1px solid #dce3e7}.steps{box-sizing:border-box;width:100%;min-height:86px;padding:10px 20px 8px;display:grid;grid-template-columns:repeat(6,minmax(0,1fr));align-items:start}.step-item{position:relative;z-index:0;min-width:0;display:flex;flex-direction:column;align-items:center;color:#6e7880;text-align:center}.step-item:not(:last-child)::after{content:"";position:absolute;z-index:-1;left:calc(50% + 14px);right:calc(-50% + 14px);top:14px;border-top:2px dashed #ccd3d8}.step-item.done:not(:last-child)::after{border-color:#34aa62;border-style:solid}.step-item i{position:relative;z-index:2;width:28px;height:28px;flex:0 0 28px;display:grid;place-items:center;border:1px solid #cbd3d8;border-radius:50%;background:#fff;font-style:normal}.step-item span{position:relative;z-index:1;display:block;min-width:0;max-width:100%;margin-top:6px;line-height:1.2;white-space:normal}.step-item.done i,.step-item.active i{border-color:#20a35d;color:#159b53}.step-item.active{color:#179c54;font-weight:600}.step-item small{display:block;margin-top:4px;font-weight:400;color:#65717a;white-space:nowrap}.cards{margin-top:10px}.triple{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}.card,.triple>section{min-width:0;background:#fff;border:1px solid #dce3e7;border-radius:3px}.triple>section{min-height:205px;padding:12px}.card{padding:12px;margin-top:10px}h3{margin:0 0 10px;font-size:13px}h3 i{display:inline-grid;width:18px;height:18px;place-items:center;margin-right:7px;border-radius:3px;background:#13a05b;color:#fff;font-style:normal;font-size:11px}dl{display:grid;grid-template-columns:115px minmax(0,1fr);gap:8px 10px;margin:0;font-size:11px}dt{font-weight:600}dd{min-width:0;margin:0;overflow-wrap:anywhere}.proof-links{display:flex;flex-wrap:wrap;gap:4px 12px}.proof-links a{display:inline-flex;align-items:center;gap:4px;max-width:100%;overflow-wrap:anywhere}.double{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.amount-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px;margin-bottom:12px}.amount-grid dl{grid-template-columns:150px minmax(0,1fr)}.green{color:#0aa357;font-weight:600}.ok{color:#0aa357}.operation{min-height:170px}.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:0 12px}.operation ::v-deep .el-date-editor,.operation ::v-deep .el-input-number{width:100%}.pre-stock-tip{margin-bottom:12px}.state-tip{padding:22px;background:#f4f7f9;color:#64717b;line-height:1.8}.op-buttons{text-align:center;margin-top:8px}.hidden-file{display:none}.logs{margin-bottom:30px}.serial-card,.logs{overflow:hidden}.serial-card ::v-deep .el-table,.logs ::v-deep .el-table{font-size:11px}a{color:#2674d9;cursor:pointer}.proof-preview-body{height:76vh;min-height:420px;overflow:auto;background:#f5f7fa;border:1px solid #dce3e7}.proof-preview-body>img{display:block;max-width:100%;height:auto;margin:0 auto}.proof-preview-body>iframe{display:block;width:100%;height:100%;border:0;background:#fff}.document-preview,.text-preview{box-sizing:border-box;min-height:100%;margin:0 auto;padding:28px 34px;background:#fff;color:#27323b}.document-preview{max-width:1080px;overflow:auto}.document-preview ::v-deep table{border-collapse:collapse;min-width:100%}.document-preview ::v-deep td,.document-preview ::v-deep th{padding:7px;border:1px solid #dce3e7}.text-preview{white-space:pre-wrap;overflow-wrap:anywhere;font:13px/1.7 Consolas,"Microsoft YaHei",sans-serif}.preview-placeholder{padding:50px;text-align:center;color:#87929b}.proof-preview-dialog ::v-deep .el-dialog__body{padding:12px 18px 18px}
@media (max-width: 1500px) {
  .steps {
    padding: 10px 12px 8px;
  }
  .step-item span {
    font-size: 11px;
  }
  .step-item small {
    font-size: 10px;
    white-space: normal;
  }
  .triple > section {
    padding: 10px;
  }
  dl {
    grid-template-columns: 105px minmax(0, 1fr);
  }
  .amount-grid dl {
    grid-template-columns: 115px minmax(0, 1fr);
  }
  .form-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
@media (max-width: 1100px) {
  .exchange-detail {
    padding: 12px;
  }
  .proof-preview-dialog ::v-deep .el-dialog {
    width: 92% !important;
  }
  .proof-preview-body {
    height: 72vh;
  }
}
@media (max-width: 820px) {
  .steps {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    row-gap: 12px;
  }
  .step-item:nth-child(3)::after {
    display: none;
  }
}
@media (max-width: 640px) {
  .exchange-detail {
    padding: 8px;
  }
  header {
    align-items: flex-start;
    flex-direction: column;
  }
  .proof-preview-dialog ::v-deep .el-dialog {
    width: 96% !important;
    margin-top: 2vh !important;
  }
  .proof-preview-body {
    height: 78vh;
    min-height: 320px;
  }
  .document-preview, .text-preview {
    padding: 16px;
  }
}
@media print{.crumb,header .el-button,.operation,.proof-preview-dialog{display:none}.exchange-detail{min-width:0;padding:0}.steps-scroll{overflow:visible}.triple{grid-template-columns:repeat(3,1fr)}}
header, .op-buttons {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  min-width: 0;
}
.op-buttons {
  justify-content: center;
}
.exchange-detail .steps-scroll, .exchange-detail .card {
  box-sizing: border-box;
  max-width: 100%;
}
.exchange-detail a {
  color: #008b4b;
}
.logs ::v-deep .el-table__body-wrapper {
  overflow-x: auto;
}
@media (max-width: 1180px) {
  .double, .cards.triple, .amount-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
