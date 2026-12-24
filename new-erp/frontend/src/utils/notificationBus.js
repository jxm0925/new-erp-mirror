import Vue from 'vue'

const bus = new Vue()

export function emitSystemNotification (event, payload) {
  bus.$emit(event, payload)
}

export function onSystemNotification (event, handler) {
  bus.$on(event, handler)
  return () => bus.$off(event, handler)
}
