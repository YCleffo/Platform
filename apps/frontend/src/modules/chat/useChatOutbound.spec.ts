import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, disposePinia, setActivePinia } from 'pinia';
import { ref } from 'vue';
import { flushPromises } from '@vue/test-utils';
import { mediaApi } from '@/shared/api/mediaApi';
import { chatApi, type ChatMessage } from './chatApi';
import { useChatOutbound } from './useChatOutbound';
import { useChatAttachments } from './useChatAttachments';

function setup() {
  const options = {
    organizationId: ref('org'),
    activeRoomId: ref('room'),
    currentPersonId: ref('person'),
    messages: ref<ChatMessage[]>([]),
    canWrite: () => true,
    composerText: ref('Hello'),
    editingMessage: ref<ChatMessage | null>(null),
    replyingTo: ref<ChatMessage | null>(null),
    stopTypingPulse: vi.fn(),
    cancelDraftTimer: vi.fn(),
    upsertMessage: vi.fn(() => 'added' as const),
    replaceMessage: vi.fn(),
    scrollToBottom: vi.fn(),
    scheduleRoomListRefresh: vi.fn(),
    onError: vi.fn(),
    onSent: vi.fn(),
  };
  return { ...options, outbound: useChatOutbound(options) };
}

describe('chat outbound scope', () => {
  let pinia: ReturnType<typeof createPinia>;
  beforeEach(() => {
    pinia = createPinia();
    setActivePinia(pinia);
  });
  afterEach(() => {
    disposePinia(pinia);
    vi.restoreAllMocks();
  });

  it('does not send a pending optimistic message under another context', async () => {
    const send = vi.spyOn(chatApi, 'sendMessage').mockRejectedValue(new Error('offline'));
    const { outbound } = setup();
    const pending = outbound.sendTextMessage();
    outbound.resetQueue();
    await pending;
    expect(send).not.toHaveBeenCalled();
    expect(outbound.offlineQueue.value).toEqual([]);
  });

  it.each(['context', 'membership'])(
    'does not requeue an old failure after losing the %s',
    async (boundary) => {
      const { outbound, onError } = setup();
      let fail!: (error: Error) => void;
      vi.spyOn(chatApi, 'sendMessage').mockImplementationOnce(
        () =>
          new Promise((_, reject) => {
            fail = reject;
          }),
      );
      const pending = outbound.transmit({ roomId: 'room', body: 'private', clientKey: 'key' });
      if (boundary === 'context') outbound.resetQueue();
      else outbound.dropQueuedForRoom('room');
      fail(new Error('offline'));
      expect(await pending).toBe(false);
      expect(onError).not.toHaveBeenCalled();
      expect(outbound.offlineQueue.value).toEqual([]);
    },
  );

  it('keeps new room input and upload progress while an earlier attachment finishes sending', async () => {
    const options = setup();
    const upload = vi
      .spyOn(mediaApi, 'uploadAsset')
      .mockResolvedValue({ id: 'asset', asset: null });
    let complete!: (result: boolean) => void;
    const transmit = vi
      .fn<() => Promise<boolean>>()
      .mockReturnValueOnce(
        new Promise((resolve) => {
          complete = resolve;
        }),
      )
      .mockResolvedValue(true);
    const attachments = useChatAttachments({ ...options, transmit });
    attachments.onFilesSelected([new File(['a'], 'first.bin')]);
    await flushPromises();
    expect(transmit).toHaveBeenCalledOnce();
    attachments.cancelMediaUpload();
    expect(upload.mock.calls[0]![3]?.signal?.aborted).toBe(true);
    options.activeRoomId.value = 'other';
    vi.spyOn(chatApi, 'sendMessage').mockRejectedValue(new Error('offline'));
    await options.outbound.sendTextMessage();
    options.replyingTo.value = options.messages.value[0]!;
    expect(options.replyingTo.value.id).toBeTruthy();
    complete(true);
    await flushPromises();
    expect(options.replyingTo.value?.id).toBe(options.messages.value[0]?.id);
    expect(options.onSent).not.toHaveBeenCalled();
    expect(attachments.uploadMediaBusy.value).toBe(false);
  });
});
