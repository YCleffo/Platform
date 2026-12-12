<script setup lang="ts">
import { nextTick, ref } from 'vue';
import { matchesShortcut, shortcutAria } from '@/shared/navigation/shortcuts';
import { AppIcon } from '@/shared/ui/icons';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AudioRecorder from '@/shared/ui/media/AudioRecorder.vue';
import VideoNoteRecorder from '@/shared/ui/media/VideoNoteRecorder.vue';
import type { ChatMessage } from './chatApi';
import { chatT } from './chatI18n';

defineProps<{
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

const showAttachmentPanel = ref(false);
const recordingVoice = ref(false);
const recordingVideo = ref(false);

function onModelValue(value: string | number): void {
  emit('update:modelValue', value === undefined || value === null ? '' : String(value));
}

function onNativeInput(event: Event): void {
  const target = event.target as HTMLInputElement | HTMLTextAreaElement | null;
  emit('input', target?.value ?? '');
}

function onFilesSelected(files: File[]): void {
  if (files.length === 0) return;
  showAttachmentPanel.value = false;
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
  emit('send');
}

function onVoiceRecorded(payload: { blob: Blob; durationSeconds: number }): void {
  recordingVoice.value = false;
  emit('voice-recorded', payload);
}

function onVideoNoteRecorded(payload: { blob: Blob; durationSeconds: number }): void {
  recordingVideo.value = false;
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
      <span>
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
          :size="18"
        />
      </AppIconButton>
    </div>

    <AudioRecorder
      v-if="recordingVoice"
      auto-start
      @record-complete="onVoiceRecorded"
      @cancel="recordingVoice = false"
    />
    <VideoNoteRecorder
      v-else-if="recordingVideo"
      @record-complete="onVideoNoteRecorded"
      @cancel="recordingVideo = false"
    />

    <AppFileDropzone
      v-if="showAttachmentPanel || uploadBusy || uploadFiles.length || failedAttachmentName"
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
      <div class="uchat__composer-actions">
        <AppButton
          size="s"
          variant="secondary"
          icon="microphone"
          :label="chatT('voiceMessage')"
          :aria-pressed="recordingVoice"
          @click="recordingVoice = !recordingVoice"
        />
        <AppButton
          size="s"
          variant="secondary"
          icon="video-camera"
          :label="chatT('videoNote')"
          :aria-pressed="recordingVideo"
          @click="recordingVideo = !recordingVideo"
        />
        <AppButton
          size="s"
          variant="secondary"
          icon="paperclip"
          :label="chatT('attachFile')"
          :aria-pressed="showAttachmentPanel || uploadBusy"
          @click="showAttachmentPanel = !showAttachmentPanel"
        />
      </div>
      <AppInput
        id="uchat-composer"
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
        :label="editing ? chatT('saveEdit') : chatT('send')"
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
