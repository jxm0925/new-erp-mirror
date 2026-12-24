import { subscribePublic } from './erpRealtime'

export function connectAssemblyDisplay (onEvent, onState) {
  return subscribePublic('assembly-display', '.assembly-display.changed', onEvent, onState)
}
