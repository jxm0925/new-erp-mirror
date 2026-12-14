const fs = require('fs')
const path = require('path')
const compiler = require('vue-template-compiler')

const root = path.resolve(__dirname, '..')
const files = process.argv.length > 2 ? process.argv.slice(2) : [
  'src/api/erp/production.js',
  'src/main.js',
  'src/App.vue',
  'src/views/erp/production/ProductionOperationList.vue',
  'src/views/erp/production/ProductionRoutingForm.vue',
  'src/views/erp/production/ProductionPerformanceTemplates.vue',
  'src/views/erp/production/WorkOrderList.vue',
  'src/views/erp/production/WorkOrderDetail.vue',
  'src/views/erp/production/WorkOrderCuttingPanel.vue',
  'src/views/erp/production/WorkOrderForm.vue',
  'src/views/erp/production/ProductionSerialTrace.vue',
  'src/views/erp/production/ProductionBoard.vue',
  'src/views/erp/production/ProductionTechList.vue',
  'src/views/erp/production/ProductionTechDetail.vue',
  'src/views/erp/production/ProductionRoutingList.vue',
  'src/views/erp/finance/FinanceFundingPolicyList.vue',
  'src/views/erp/sales/SalesOrderDetail.vue',
  'src/views/erp/sales/SalesProductionConfirmation.vue',
  'src/views/erp/sales/ShipmentPackingPanel.vue',
  'src/views/erp/sales/SalesShipmentBoard.vue',
  'src/api/erp/shipment-packing.js',
  'src/components/system/SystemRecordPicker.vue',
  'src/views/erp/master/WarehouseLocationBoard.vue',
  'src/views/erp/sales/PackingLaborPanel.vue',
  'src/views/erp/inventory/InventoryAlertDetail.vue',
  'src/views/erp/inventory/InventoryAlertWorkbench.vue',
  'src/views/erp/inventory/ProductionMaterialReturnList.vue',
  'src/views/erp/inventory/ProductionMaterialDeliveryList.vue',
  'src/views/erp/production/MaterialReturnDialog.vue',
  'src/views/erp/purchase/ProductionShortageList.vue',
  'src/views/erp/purchase/ShortagePurchaseDialog.vue',
]

function fail(file, message) {
  console.error(`${file}: ${message}`)
  process.exitCode = 1
}

function lintJavaScript(file, source) {
  const withoutImports = source.split('\n').filter((line) => !line.trim().startsWith('import ')).join('\n')
  const executable = withoutImports
    .replace(/export\s+default\b/, 'const __component = ')
    .replace(/export\s+(?=(const|function|class)\b)/g, '')
  try {
    new Function(executable)
  } catch (error) {
    fail(file, `JavaScript parse failed: ${error.message}`)
  }
}

for (const relative of files) {
  const file = path.join(root, relative)
  const source = fs.readFileSync(file, 'utf8')
  if (source.includes('\uFFFD')) fail(relative, 'contains U+FFFD')
  if (source.includes('\0')) fail(relative, 'contains NUL')
  if (file.endsWith('.vue')) {
    const descriptor = compiler.parseComponent(source)
    if (!descriptor.template) fail(relative, 'missing template')
    const compiled = compiler.compile(descriptor.template.content)
    for (const error of compiled.errors) fail(relative, `template: ${error}`)
    if (descriptor.script) lintJavaScript(relative, descriptor.script.content)
  } else if (file.endsWith('.css')) {
    try {
      require('postcss').parse(source, { from: file })
    } catch (error) {
      fail(file, `CSS parse failed: ${error.message}`)
    }
  } else {
    lintJavaScript(relative, source)
  }
}

if (!process.exitCode) console.info(`Production lint passed (${files.length} files).`)
