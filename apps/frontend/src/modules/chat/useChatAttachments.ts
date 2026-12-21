import { computed, ref, shallowRef, type Ref } from 'vue';
import { mediaApi } from '@/shared/api/mediaApi';
import { SupersededOperationError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import {
  useOperationsCenter,
  type UploadTrackerHandle,
} from '@/modules/workspace/useOperationsCenter';
import type { ChatMessage } from './chatApi';
import { chatT } from './chatI18n';
import type { OutboundQueueItem, PendingAttachment } from './chatTypes';

export function useChatAttachments(options: {
  organizationId: Ref<string>;
  activeRoomId: Ref<string>;
  replyingTo: Ref<ChatMessage | null>;
  canWrite: () => boolean;
  transmit: (item: OutboundQueueItem) => Promise<boolean>;
  onSent: () => void;
  onError: (message: string) => void;
}) {
  const operations = useOperationsCenter();
  const uploadMediaBusy = ref(false);
  const attachmentError = ref('');
  const failedAttachment = ref<PendingAttachment | null>(null);
  const uploadFiles = shallowRef<File[]>([]);
  const pendingAttachments: PendingAttachment[] = [];

  let drainingAttachments = false;
  let revision = 0;
  let mediaUploadController: AbortController | null = null;
  const mediaUpload = shallowRef<UploadTrackerHandle | null>(null);
  const uploadMediaProgress = computed(() => mediaUpload.value?.percent ?? null);

  function cancelMediaUpload(): void {
    revision++;
    drainingAttachments = false;
    pendingAttachments.length = 0;
    uploadFiles.value = [];
    failedAttachment.value = null;
    attachmentError.value = '';
    mediaUpload.value?.cancel();
    mediaUploadController?.abort();
    mediaUploadController = null;
    mediaUpload.value = null;
    uploadMediaBusy.value = false;
  }

  async function uploadAndSendMedia(attachment: PendingAttachment): Promise<boolean> {
    const roomId = options.activeRoomId.value;
    const organizationId = options.organizationId.value;
    const replyToId = options.replyingTo.value?.id;
    if (!roomId || !organizationId || !options.canWrite() || uploadMediaBusy.value) return false;
    uploadMediaBusy.value = true;
    const controller = new AbortController();
    mediaUploadController = controller;
    const current = () =>
      !controller.signal.aborted &&
      mediaUploadController === controller &&
      organizationId === options.organizationId.value &&
      roomId === options.activeRoomId.value;
    const tracker = operations.registerUpload({
      organizationId,
      label: attachment.filename,
      total: attachment.blob.size,
      abortController: controller,
    });
    mediaUpload.value = tracker;

    try {
      const { id: mediaAssetId } = await mediaApi.uploadAsset(
        organizationId,
        attachment.blob,
        {
          kind: attachment.kind,
          name: attachment.filename,
          durationSeconds: attachment.durationSec,
        },
        {
          signal: controller.signal,
          onProgress: (info) => tracker.updateProgress(info),
        },
      );
      tracker.markCompleted();
      if (!current() || !options.canWrite()) return false;
      const kind = attachment.kind === 'document' ? 'file' : attachment.kind;
      const sent = await options.transmit({
        roomId,
        kind,
        mediaAssetId,
        replyToId,
        clientKey: crypto.randomUUID(),
      });
      if (!sent || !current()) return false;
      if (options.replyingTo.value?.id === replyToId) options.replyingTo.value = null;
      failedAttachment.value = null;
      attachmentError.value = '';
      options.onSent();
      return true;
    } catch (error) {
      if (
        !current() ||
        error instanceof SupersededOperationError ||
        (error instanceof DOMException && error.name === 'AbortError')
      ) {
        tracker.markCancelled();
      } else {
        const message = resolveErrorMessage(error, chatT('uploadFailed'));
        tracker.markFailed(message);
        failedAttachment.value = attachment;
        attachmentError.value = message;
        options.onError(message);
      }
      return false;
    } finally {
      if (mediaUploadController === controller) {
        mediaUploadController = null;
        mediaUpload.value = null;
        uploadMediaBusy.value = false;
      }
    }
  }

  function inferChatMediaKind(file: File): 'image' | 'video' | 'audio' | 'document' {
    const mime = (file.type || '').toLowerCase();
    if (mime.startsWith('image/')) return 'image';
    if (mime.startsWith('video/')) return 'video';
    if (mime.startsWith('audio/')) return 'audio';
    return 'document';
  }

  function previewFile(attachment: PendingAttachment): File {
    return attachment.blob instanceof File
      ? attachment.blob
      : new File([attachment.blob], attachment.filename, { type: attachment.blob.type });
  }

  function finishPreviews(): void {
    const failed = failedAttachment.value;
    uploadFiles.value = failed ? [previewFile(failed)] : [];
  }

  async function queueAttachments(attachments: PendingAttachment[]): Promise<void> {
    if (!options.canWrite()) return;
    pendingAttachments.push(...attachments);
    const files = attachments.map(previewFile);
    uploadFiles.value = drainingAttachments ? [...uploadFiles.value, ...files] : files;
    if (drainingAttachments) return;
    const started = revision;
    drainingAttachments = true;
    try {
      let attachment: PendingAttachment | undefined;
      while (started === revision && (attachment = pendingAttachments.shift()) !== undefined) {
        await uploadAndSendMedia(attachment);
      }
    } finally {
      if (started === revision) {
        drainingAttachments = false;
        finishPreviews();
      }
    }
  }

  function onFilesSelected(files: File[]): void {
    failedAttachment.value = null;
    attachmentError.value = '';
    void queueAttachments(
      files.map((file) => ({
        kind: inferChatMediaKind(file),
        blob: file,
        filename: file.name,
      })),
    );
  }

  function retryFailedAttachment(): void {
    const attachment = failedAttachment.value;
    if (!attachment || uploadMediaBusy.value) return;
    failedAttachment.value = null;
    attachmentError.value = '';
    void queueAttachments([attachment]);
  }

  function onVoiceRecorded(payload: { blob: Blob; durationSeconds: number }): void {
    void queueAttachments([
      {
        kind: 'voice',
        blob: payload.blob,
        filename: 'voice.webm',
        durationSec: payload.durationSeconds,
      },
    ]);
  }

  function onVideoNoteRecorded(payload: { blob: Blob; durationSeconds: number }): void {
    void queueAttachments([
      {
        kind: 'video_note',
        blob: payload.blob,
        filename: 'video-note.webm',
        durationSec: payload.durationSeconds,
      },
    ]);
  }

  return {
    uploadMediaBusy,
    uploadMediaProgress,
    attachmentError,
    failedAttachment,
    uploadFiles,
    cancelMediaUpload,
    onFilesSelected,
    retryFailedAttachment,
    onVoiceRecorded,
    onVideoNoteRecorded,
  };
}
