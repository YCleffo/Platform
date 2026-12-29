<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { matchesShortcut, shortcutAria } from '@/shared/navigation/shortcuts';
import { AppIcon, Microphone, Paperclip, VideoCamera } from '@/shared/ui/icons';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AudioRecorder from '@/shared/ui/media/AudioRecorder.vue';
import VideoNoteRecorder from '@/shared/ui/media/VideoNoteRecorder.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import type { ChatMessage } from './chatApi';
import { chatT } from './chatI18n';

const props = defineProps<{
  modelValue: string;
  replyTo: ChatMessage | null;
  editing: ChatMessage | null;
  canWrite: boolean;
  attachmentError: string;
  uploadBusy: boolean;
  uploadFiles: File[];
  uploadProgress: number | null;
  failedAttachmentName: string | null;
}>();

const emit = defineEmits<{
  'update:modelValue': [value: string];
  input: [value: string];
  send: [];
  cancel: [];
  'attach-files': [files: File[]];
  'retry-upload': [];
  'cancel-upload': [];
  'voice-recorded': [payload: { blob: Blob; durationSeconds: number }];
  'video-note-recorded': [payload: { blob: Blob; durationSeconds: number }];
}>();

const dropzone = ref<InstanceType<typeof AppFileDropzone>>();
const recording = ref<'voice' | 'video' | null>(null);
const canSend = computed(() => props.canWrite && Boolean(props.modelValue.trim()));
const attachments = computed<ContextMenuItem[]>(() => [
  { id: 'file', label: chatT('attachFile'), icon: Paperclip, disabled: props.uploadBusy },
  { id: 'voice', label: chatT('voiceMessage'), icon: Microphone },
  { id: 'video', label: chatT('videoNote'), icon: VideoCamera },
]);

watch(
  () => props.canWrite,
  (allowed) => {
    if (!allowed) recording.value = null;
  },
);

function selectAttachment({ id }: MenuItem): void {
  if (!props.canWrite) return;
  if (id === 'file') dropzone.value?.openPicker();
  if (id === 'voice' || id === 'video') recording.value = id;
}

function onModelValue(value: string | number): void {
  emit('update:modelValue', value === undefined || value === null ? '' : String(value));
}

function onNativeInput(event: Event): void {
  const target = event.target as HTMLInputElement | HTMLTextAreaElement | null;
  emit('input', target?.value ?? '');
}

function onFilesSelected(files: File[]): void {
  if (files.length === 0) return;
  emit('attach-files', files);
}

function onPaste(event: ClipboardEvent): void {
  const files = Array.from(event.clipboardData?.files ?? []);
  if (files.length === 0) return;
  event.preventDefault();
  onFilesSelected(files);
}

function onDrop(event: DragEvent): void {
  if (event.defaultPrevented) return;
  const files = Array.from(event.dataTransfer?.files ?? []);
  if (files.length === 0) return;
  event.preventDefault();
  onFilesSelected(files);
}

function onComposerKey(event: KeyboardEvent): void {
  if (event.isComposing || event.defaultPrevented) return;
  if (matchesShortcut(event, 'chatNewLine') && event.target instanceof HTMLTextAreaElement) {
    event.preventDefault();
    const input = event.target;
    const caret = input.selectionStart + 1;
    input.setRangeText('\n', input.selectionStart, input.selectionEnd, 'end');
    onModelValue(input.value);
    emit('input', input.value);
    void nextTick(() => input.setSelectionRange(caret, caret));
  }
}

function onEnter(event: KeyboardEvent): void {
  if (event.isComposing || event.defaultPrevented) return;
  event.preventDefault();
  if (canSend.value) emit('send');
}

function onVoiceRecorded(payload: { blob: Blob; durationSeconds: number }): void {
  recording.value = null;
  emit('voice-recorded', payload);
}

function onVideoNoteRecorded(payload: { blob: Blob; durationSeconds: number }): void {
  recording.value = null;
  emit('video-note-recorded', payload);
}
</script>

<template>
  <footer
    v-if="canWrite"
    class="uchat__composer"
    @dragover.prevent
    @drop="onDrop"
  >
    <div
      v-if="editing || replyTo"
      class="uchat__pin-bar"
    >
      <span class="uchat__composer-context">
        <strong>{{ editing ? chatT('editingTitle') : chatT('replyingTitle') }}</strong>
        :
        {{ (editing || replyTo)?.body || '...' }}
      </span>
      <AppIconButton
        :label="chatT(editing ? 'cancelEdit' : 'cancelReply')"
        @click="emit('cancel')"
        variant="secondary"
        size="s"
      >
        <AppIcon
          name="close"
          size="var(--icon-control)"
        />
      </AppIconButton>
    </div>

    <AppDialog
      :model-value="Boolean(recording)"
      :title="chatT(recording === 'voice' ? 'voiceMessage' : 'videoNote')"
      @update:model-value="recording = null"
    >
      <AudioRecorder
        v-if="recording === 'voice'"
        auto-start
        @record-complete="onVoiceRecorded"
        @cancel="recording = null"
      />
      <VideoNoteRecorder
        v-else-if="recording === 'video'"
        @record-complete="onVideoNoteRecorded"
        @cancel="recording = null"
      />
    </AppDialog>

    <AppFileDropzone
      ref="dropzone"
      v-show="uploadBusy || uploadFiles.length || failedAttachmentName"
      compact
      multiple
      :model-value="uploadFiles"
      :removable="false"
      :busy="uploadBusy"
      :progress="uploadProgress"
      :cancellable="uploadBusy"
      :status-text="uploadBusy ? chatT('attachFile') : ''"
      :error="attachmentError"
      :retryable="Boolean(failedAttachmentName)"
      :retry-label="chatT('retryUpload')"
      @select="onFilesSelected"
      @cancel="emit('cancel-upload')"
      @retry="emit('retry-upload')"
    />

    <div class="uchat__composer-row">
      <AppContextMenu
        v-slot="{ triggerAttrs }"
        :label="chatT('attachments')"
        :items="attachments"
        @select="selectAttachment"
      >
        <AppIconButton
          v-bind="triggerAttrs()"
          size="l"
          :label="chatT('attachments')"
        >
          <Paperclip size="var(--icon-control)" />
        </AppIconButton>
      </AppContextMenu>
      <AppInput
        id="uchat-composer"
        size="l"
        :model-value="modelValue"
        class="uchat__composer-input"
        :label="chatT('messagePlaceholder')"
        hide-label
        multiline
        auto-grow
        :max-rows="6"
        :rows="1"
        :placeholder="chatT('messagePlaceholder')"
        @update:model-value="onModelValue"
        @input="onNativeInput"
        @paste="onPaste"
        :aria-keyshortcuts="`Enter ${shortcutAria('chatNewLine')}`"
        @keydown="onComposerKey"
        @keydown.enter.exact="onEnter"
      />
      <AppButton
        :icon="editing ? 'check' : 'send'"
        size="l"
        :label="editing ? chatT('saveEdit') : chatT('send')"
        :disabled="!canSend"
        variant="primary"
        @click="emit('send')"
      />
    </div>
  </footer>
  <footer
    v-else
    class="uchat__composer uchat__composer--readonly"
  >
    <p class="uchat__readonly">{{ chatT('readOnlyNotice') }}</p>
  </footer>
</template>
