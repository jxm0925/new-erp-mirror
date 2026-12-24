module.exports = {
	publicPath: './',
	configureWebpack: {
		resolve: {
		  alias: {
			'vue$': 'vue/dist/vue.esm.js'
		  }
		}
	},
	devServer: {
		host: '0.0.0.0',
		port: 8081,
		proxy: {
			// 随工单上传的图纸由后端返回站点相对地址，本地开发时同样交给 ERP 文件服务。
			'/storage/erp/production/drawings': {
				target: 'http://127.0.0.1:8011',
				changeOrigin: true
			},
			'/api': {
				target: 'http://127.0.0.1:8011',
				changeOrigin: true,
				timeout: 0,
				proxyTimeout: 0
			}
		}
	}
}
