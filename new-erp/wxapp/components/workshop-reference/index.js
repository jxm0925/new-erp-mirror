const { prepareFiles, download, openReferenceFile } = require('./files');

Component({
  options: { styleIsolation: 'apply-shared' },
  properties: { reference: { type: Object, value: null, observer: 'prepare' } },
  data: { notes: [], files: [], busy: false },
  lifetimes: { detached() { this.prepareSerial = (this.prepareSerial || 0) + 1; } },
  methods: {
    prepare(reference) {
      const serial = this.prepareSerial = (this.prepareSerial || 0) + 1;
      const files = prepareFiles(reference);
      this.setData({ notes: ((reference && reference.notes) || []).map((note, index) => Object.assign({}, note, { key: 'note-' + index })), files, busy: false });
      files.filter(file => file.isImage && file.authenticated).forEach(file => {
        download(file).then(path => {
          if (serial !== this.prepareSerial) return;
          const index = this.data.files.findIndex(row => row.key === file.key && row.url === file.url);
          if (index >= 0) this.setData({ ['files[' + index + '].previewUrl']: path });
        }).catch(() => {}); // 缩略图失败保留文件入口，点击时可重试并显示错误。
      });
    },
    async open(event) {
      const { files, busy } = this.data;
      const index = files.findIndex(row => row.key === event.currentTarget.dataset.key);
      if (index < 0 || busy) return;
      const serial = this.prepareSerial;
      this.setData({ busy: true });
      try {
        await openReferenceFile(files[index], {
          files,
          current: () => serial === this.prepareSerial,
          activity: active => this.triggerEvent('activity', { active }),
          cacheImage: path => this.setData({ ['files[' + index + '].previewUrl']: path }),
        });
      } finally {
        if (serial === this.prepareSerial) this.setData({ busy: false });
      }
    },
    copy(event) {
      const file = this.data.files.find(row => row.key === event.currentTarget.dataset.key);
      if (file) wx.setClipboardData({ data: file.url });
    },
  },
});
