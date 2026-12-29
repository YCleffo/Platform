import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { ref } from 'vue';
import { i18n } from '@/shared/i18n';
import type { ChatMessage } from './chatApi';
import { useChatMessagePresentation } from './useChatMessagePresentation';
import { useChatMessages } from './useChatMessages';

function message(overrides: Partial<ChatMessage> & { id: string }): ChatMessage {
  const { id, ...rest } = overrides;
  return {
    id,
    roomId: 'room-1',
    senderPersonId: 'person-1',
    body: 'Hello',
    kind: 'text',
    mediaAssetId: null,
    replyToId: null,
    forwardedFromMessageId: null,
    forwardedFromRoomId: null,
    metadata: {},
    editedAt: null,
    deletedAt: null,
    deletedForAll: false,
    pinnedAt: null,
    createdAt: '2026-11-20T10:00:00Z',
    seq: 1,
    media: null,
    replyTo: null,
    isReadByPeer: false,
    reactions: [],
    ...rest,
  };
}

describe('useChatMessages', () => {
  it('groups messages by the account day, including after a timezone change', () => {
    const before = message({ id: 'before', createdAt: '2026-11-20T18:59:00Z' });
    const after = message({ id: 'after', createdAt: '2026-11-20T19:01:00Z' });
    const timezone = ref<string | undefined>('UTC');
    let presentation!: ReturnType<typeof useChatMessagePresentation>;
    const wrapper = mount(
      {
        setup() {
          presentation = useChatMessagePresentation({
            organizationId: ref('org'),
            currentPersonId: ref('me'),
            messages: ref([before, after]),
            timezone,
          });
          return () => null;
        },
      },
      { global: { plugins: [i18n] } },
    );
    try {
      expect(presentation.metaFor(after)).toMatchObject({ dayLabel: '', showSender: false });
      timezone.value = 'Asia/Yekaterinburg';
      expect(presentation.metaFor(after).dayLabel).not.toBe('');
      expect(presentation.metaFor(after).showSender).toBe(true);
      timezone.value = undefined;
      const browserTime = presentation.formatRoomTime(before.createdAt);
      expect(browserTime).not.toBe('');
      timezone.value = 'Invalid/Timezone';
      expect(presentation.formatRoomTime(before.createdAt)).toBe(browserTime);
      expect(presentation.formatRoomTime(before.createdAt)).not.toBe('');
      expect(presentation.formatRoomTime('bad-date')).toBe('');
    } finally {
      wrapper.unmount();
    }
  });

  it('inserts persisted messages in seq order', () => {
    const store = useChatMessages();
    store.placePersistedMessage(message({ id: 'm1', seq: 1 }));
    store.placePersistedMessage(message({ id: 'm3', seq: 3 }));
    store.placePersistedMessage(message({ id: 'm2', seq: 2 }));
    expect(store.messages.value.map((item) => item.id)).toEqual(['m1', 'm2', 'm3']);
  });

  it('replaces an optimistic message by clientKey without duplicating it', () => {
    const store = useChatMessages();
    store.messages.value.push(
      message({ id: 'temp-1', seq: undefined, optimisticPending: true, clientKey: 'key-1' }),
    );
    expect(store.upsertMessage(message({ id: 'server-1', seq: 5, clientKey: 'key-1' }))).toBe(
      'replaced',
    );
    expect(store.messages.value.map((item) => item.id)).toEqual(['server-1']);
  });

  it('defers new messages while a newer page is loaded', () => {
    const store = useChatMessages();
    store.hasNewerMessages.value = true;
    expect(store.upsertMessage(message({ id: 'm1', seq: 1 }))).toBe('pending');
    expect(store.messages.value).toEqual([]);
  });

  it('replaces an existing message by id', () => {
    const store = useChatMessages();
    store.messages.value.push(message({ id: 'm1', body: 'old' }));
    expect(store.upsertMessage(message({ id: 'm1', body: 'new' }))).toBe('replaced');
    expect(store.messages.value[0]?.body).toBe('new');
  });

  it('removes messages and resets the window', () => {
    const store = useChatMessages();
    store.messages.value.push(message({ id: 'm1' }), message({ id: 'm2' }));
    store.hasNewerMessages.value = true;
    store.removeMessage('m1');
    expect(store.messages.value.map((item) => item.id)).toEqual(['m2']);
    store.resetMessages();
    expect(store.messages.value).toEqual([]);
    expect(store.hasNewerMessages.value).toBe(false);
  });
});
