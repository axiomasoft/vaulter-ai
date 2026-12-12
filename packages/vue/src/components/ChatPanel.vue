<script setup lang="ts">
import { shallowRef, watch } from 'vue'
import ChatPanelSession from './ChatPanelSession.vue'
import type { ChatPanelEvents, ChatPanelProps } from './chatPanelTypes'

const props = withDefaults(defineProps<ChatPanelProps>(), { autoConnect: true })
const emit = defineEmits<ChatPanelEvents>()
const slots = defineSlots<InstanceType<typeof ChatPanelSession>['$slots']>()

// The stream, action handlers, draft and cached proposals belong to one client.
// A host can replace the client while keeping the same resource selected.
const generation = shallowRef(0)
const previous = new WeakSet<object>()
watch(() => ({ ...props }), (next, old) => {
  if (next.client !== old.client) {
    if (old.initialSession) previous.add(old.initialSession)
    if (old.resourceCapabilities) previous.add(old.resourceCapabilities)
    if (old.selection) previous.add(old.selection)
    generation.value++
  }
})
</script>

<template>
  <ChatPanelSession
    :key="generation"
    v-bind="props"
    :initial-session="initialSession && previous.has(initialSession) ? null : initialSession"
    :resource-capabilities="resourceCapabilities && previous.has(resourceCapabilities) ? null : resourceCapabilities"
    :selection="selection && previous.has(selection) ? null : selection"
    @sent="emit('sent', $event)"
    @decided="emit('decided', $event)"
    @error="emit('error', $event)"
    @navigate-ref="emit('navigate-ref', $event)"
  >
    <template v-for="(_, name) in slots" #[name]="scope">
      <slot :name="name" v-bind="scope" />
    </template>
  </ChatPanelSession>
</template>
