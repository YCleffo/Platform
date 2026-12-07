import { ref, type Ref } from 'vue';
import { mediaApi } from '@/shared/api/mediaApi';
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
  const uploadMediaProgress = ref<number | null>(null);
  const attachmentError = ref('');
  const failedAttachment = ref<PendingAttachment | null>(null);
  const pendingAttachments: PendingAttachment[] = [];

  let drainingAttachments = false;
  let mediaUploadController: AbortController | null = null;
  let mediaUploadHandle: UploadTrackerHandle | null = null;

  function cancelMediaUpload(): void {
    pendingAttachments.length = 0;
    failedAttachment.value = null;
    attachmentError.value = '';
    if (mediaUploadHandle) {
      void operations.cancelUpload(mediaUploadHandle.id);
    } else {
      mediaUploadController?.abort();
    }
  }

  async function uploadAndSendMedia(attachment: PendingAttachment): Promise<boolean> {
    const roomId = options.activeRoomId.value;
    const organizationId = options.organizationId.value;
    const replyToId = options.replyingTo.value?.id;
    if (!roomId || !organizationId || uploadMediaBusy.value) return false;
    uploadMediaBusy.value = true;
    uploadMediaProgress.value = 0;
    const controller = new AbortController();
    mediaUploadController = controller;
    const tracker = operations.registerUpload({
      organizationId,
      label: attachment.filename,
      total: attachment.blob.size,
      abortController: controller,
    });
    mediaUploadHandle = tracker;

    try {
      const mediaAssetId = await mediaApi.uploadAsset(
        organizationId,
        attachment.blob,
        {
          kind: attachment.kind,
          name: attachment.filename,
          durationSeconds: attachment.durationSec,
        },
        {
          signal: controller.signal,
          onReserved: (reserved) => tracker.setMediaId(reserved.id),
          onProgress: (info) => {
            uploadMediaProgress.value = info.percent;
            tracker.updateProgress(info);
          },
        },
      );
      tracker.markCompleted();
      if (
        organizationId !== options.organizationId.value ||
        roomId !== options.activeRoomId.value ||
        controller.signal.aborted
      ) {
        return false;
      }
      const kind = attachment.kind === 'document' ? 'file' : attachment.kind;
      const sent = await options.transmit({
        roomId,
        kind,
        mediaAssetId,
        replyToId,
        clientKey: crypto.randomUUID(),
      });
      if (!sent) return false;
      options.replyingTo.value = null;
      failedAttachment.value = null;
      attachmentError.value = '';
      options.onSent();
      return true;
    } catch (error) {
      if (
        controller.signal.aborted ||
        (error instanceof DOMException && error.name === 'AbortError')
      ) {
        tracker.markCancelled();
      } else {
        const message = error instanceof Error ? error.message : chatT('uploadFailed');
        tracker.markFailed(message);
        failedAttachment.value = attachment;
        attachmentError.value = message;
        options.onError(message);
      }
      return false;
    } finally {
      if (mediaUploadController === controller) {
        mediaUploadController = null;
        mediaUploadHandle = null;
      }
      uploadMediaBusy.value = false;
      uploadMediaProgress.value = null;
    }
  }

  function inferChatMediaKind(file: File): 'image' | 'video' | 'audio' | 'document' {
    const mime = (file.type || '').toLowerCase();
    if (mime.startsWith('image/')) return 'image';
    if (mime.startsWith('video/')) return 'video';
    if (mime.startsWith('audio/')) return 'audio';
    return 'document';
  }

  async function queueAttachments(attachments: PendingAttachment[]): Promise<void> {
    if (!options.canWrite()) return;
    pendingAttachments.push(...attachments);
    if (drainingAttachments) return;
    drainingAttachments = true;
    try {
      let attachment: PendingAttachment | undefined;
      while ((attachment = pendingAttachments.shift()) !== undefined) {
        await uploadAndSendMedia(attachment);
      }
    } finally {
      drainingAttachments = false;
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
    void uploadAndSendMedia(attachment);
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
    cancelMediaUpload,
    onFilesSelected,
    retryFailedAttachment,
    onVoiceRecorded,
    onVideoNoteRecorded,
  };
}
