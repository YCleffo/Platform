import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { chatApi, type ChatContact } from './chatApi';
import { useChatPages } from './useChatPages';
import type { ChatContext } from './chatTypes';

const CONTACT_PAGE_SIZE = 100;

export function contactKey(contact: ChatContact): string {
  return contact.contextType === 'student' && contact.contextId
    ? `${contact.personId}-student-${contact.contextId}`
    : contact.personId;
}

/** One paged directory for room creation and invitations. */
export function useChatContacts(options: {
  enabled: () => boolean;
  organization: () => string;
  context: () => ChatContext | undefined;
}) {
  const contactQuery = ref('');
  const scheduled = ref(false);
  let timer: ReturnType<typeof setTimeout> | undefined;
  const ready = computed(() => options.enabled() && !!options.organization());
  const directory = useChatPages<ChatContact>(
    () =>
      ready.value
        ? JSON.stringify([options.organization(), options.context(), contactQuery.value.trim()])
        : null,
    (offset, signal) =>
      chatApi.listContacts(
        options.organization(),
        contactQuery.value.trim() || undefined,
        options.context(),
        { offset, limit: CONTACT_PAGE_SIZE, signal },
      ),
    { errorLabel: 'contactsUnavailable', itemKey: contactKey },
  );
  const contactsLoading = computed(
    () => scheduled.value || directory.loading.value || directory.loadingMore.value,
  );
  function reset() {
    clearTimeout(timer);
    scheduled.value = false;
    directory.reset();
  }
  function loadContacts() {
    if (contactsLoading.value) return;
    return directory.load(directory.hasMore.value);
  }
  watch(
    contactQuery,
    () => {
      reset();
      if (!ready.value) return;
      scheduled.value = true;
      timer = setTimeout(() => {
        scheduled.value = false;
        void loadContacts();
      }, 250);
    },
    { flush: 'sync' },
  );
  watch(
    [options.enabled, options.organization, options.context],
    () => {
      contactQuery.value = '';
      reset();
      void loadContacts();
    },
    { immediate: true },
  );
  onBeforeUnmount(reset);

  return {
    contacts: directory.items,
    contactQuery,
    contactsLoading,
    contactsError: directory.error,
    hasMoreContacts: directory.hasMore,
    loadContacts,
  };
}
