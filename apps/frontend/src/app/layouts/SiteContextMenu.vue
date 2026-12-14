<script setup lang="ts">
import { computed, defineAsyncComponent, h, ref, shallowRef } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import { useToast } from '@/shared/composables/useToast';
import { downloadBlob } from '@/shared/browser/download';
import { writeClipboardText } from '@/shared/browser/clipboard';
import { browserShortcutLabel } from '@/shared/navigation/shortcuts';
import { usePageHistory } from '@/shared/navigation/usePageHistory';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import {
  SEARCH_CONTEXT_TARGET,
  type ContextMenuItem,
  type MenuItem,
} from '@/shared/ui/menus/types';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import {
  ChevronLeft,
  ChevronRight,
  Copy,
  LayoutGrid,
  Link,
  Paste,
  RotateCw,
  Scissors,
  Share,
} from '@/shared/ui/icons';

const { t } = useI18n();
const router = useRouter();
const { canGoBack, canGoForward, goBack, goForward } = usePageHistory(router);
const toast = useToast();
const QrCode = defineAsyncComponent({
  loader: () => import('@/shared/ui/media/QrCode.vue'),
  loadingComponent: () => h(AppContentState, { loading: true, compact: true }),
  errorComponent: () => h(AppContentState, { error: t('errors.network'), compact: true }),
});
const shareQrCode = ref<InstanceType<typeof QrCode> | null>(null);

const selectedText = ref('');
const targetResourceUrl = ref('');
const targetResourceTitle = ref('');
const clipboardText = ref('');
let contextVersion = 0;
interface SearchSelection {
  field: HTMLInputElement;
  from: number;
  to: number;
  value: string;
}
const searchSelection = shallowRef<SearchSelection>();

const shareDialogOpen = ref(false);
const shareUrl = ref('');
const shareTitle = ref('');
const qrContainerRef = ref<HTMLElement | null>(null);

function prepareItems({ target }: { target: HTMLElement }): void {
  const version = ++contextVersion;
  searchSelection.value = undefined;
  clipboardText.value = '';
  if (target instanceof HTMLInputElement && target.matches(SEARCH_CONTEXT_TARGET)) {
    const { value, selectionStart, selectionEnd } = target;
    const from = selectionStart ?? value.length;
    const to = selectionEnd ?? from;
    searchSelection.value = { field: target, from, to, value };
    selectedText.value = value.slice(from, to);
    if (!target.readOnly && !target.disabled) {
      void navigator.clipboard
        ?.readText?.()
        .then((text) => {
          if (version === contextVersion && target.isConnected) clipboardText.value = text;
        })
        .catch(() => undefined);
    }
    return;
  }
  selectedText.value = window.getSelection()?.toString().trim() ?? '';

  const anchorEl = target.closest<HTMLAnchorElement>('a[href]');
  const imgEl = target.closest<HTMLImageElement>('img[src]');
  const shareDatasetEl = target.closest<HTMLElement>('[data-share-url]');

  if (shareDatasetEl?.dataset.shareUrl) {
    targetResourceUrl.value = shareDatasetEl.dataset.shareUrl;
    targetResourceTitle.value = shareDatasetEl.dataset.shareTitle || '';
  } else if (anchorEl?.href) {
    targetResourceUrl.value = anchorEl.href;
    targetResourceTitle.value = anchorEl.textContent?.trim() || anchorEl.href;
  } else if (imgEl?.src) {
    targetResourceUrl.value = imgEl.src;
    targetResourceTitle.value = imgEl.alt?.trim() || imgEl.src;
  } else {
    targetResourceUrl.value = typeof window !== 'undefined' ? window.location.href : '';
    targetResourceTitle.value = typeof document !== 'undefined' ? document.title : '';
  }
}

const navigationActions = computed<ContextMenuItem[]>(() =>
  searchSelection.value
    ? []
    : [
        {
          id: 'nav-back',
          label: t('menus.back'),
          icon: ChevronLeft,
          shortcut: browserShortcutLabel('back'),
          disabled: !canGoBack.value,
        },
        {
          id: 'nav-forward',
          label: t('menus.forward'),
          icon: ChevronRight,
          shortcut: browserShortcutLabel('forward'),
          disabled: !canGoForward.value,
        },
        {
          id: 'reload',
          label: t('menus.reload'),
          icon: RotateCw,
          shortcut: browserShortcutLabel('reload'),
        },
      ],
);

const items = computed<ContextMenuItem[]>(() => {
  const hasSelection = selectedText.value.length > 0;
  const writable = canEditSearch(searchSelection.value);
  const isTargetUrl = Boolean(
    !searchSelection.value &&
    targetResourceUrl.value &&
    typeof window !== 'undefined' &&
    targetResourceUrl.value !== window.location.href,
  );
  const copyLinkAction: ContextMenuItem = {
    id: 'copy-link',
    label: isTargetUrl ? t('menus.copyLink') : t('menus.copyPageLink'),
    icon: Link,
  };
  const copyResourceFirst = isTargetUrl && !hasSelection;

  const edit: ContextMenuItem[] = [
    copyResourceFirst
      ? copyLinkAction
      : {
          id: 'copy',
          label: t('menus.copy'),
          icon: Copy,
          shortcut: browserShortcutLabel('copy'),
          disabled: !hasSelection,
        },
    {
      id: 'cut',
      label: t('menus.cut'),
      icon: Scissors,
      shortcut: browserShortcutLabel('cut'),
      disabled: !writable || !hasSelection,
    },
    {
      id: 'paste',
      label: t('menus.paste'),
      icon: Paste,
      shortcut: browserShortcutLabel('paste'),
      disabled: !writable || !clipboardText.value,
    },
    {
      id: 'select-all',
      label: t('menus.selectAll'),
      icon: 'text-selection',
      shortcut: browserShortcutLabel('selectAll'),
    },
  ];
  if (searchSelection.value) return edit;
  return [
    ...edit,
    { id: 'sep-edit', kind: 'separator', label: '' },
    {
      id: 'share',
      label: t('menus.share'),
      icon: Share,
      description: isTargetUrl ? t('menus.shareResource') : t('menus.sharePage'),
    },
    ...(copyResourceFirst ? [] : [copyLinkAction]),
    { id: 'sep-share', kind: 'separator', label: '' },
    { id: 'catalog', label: t('nav.catalog'), icon: LayoutGrid },
  ];
});

function canEditSearch(selection: SearchSelection | undefined): selection is SearchSelection {
  return Boolean(
    selection &&
    selection.field.isConnected &&
    !selection.field.disabled &&
    !selection.field.readOnly &&
    selection.field.value === selection.value,
  );
}

function replaceSearchSelection(selection: SearchSelection, text: string): boolean {
  const { field, from, to, value } = selection;
  if (!canEditSearch(selection)) return false;
  const available =
    field.maxLength < 0 ? text.length : Math.max(0, field.maxLength - value.length + to - from);
  field.focus({ preventScroll: true });
  field.setRangeText(text.slice(0, available), from, to, 'end');
  field.dispatchEvent(new Event('input', { bubbles: true }));
  return true;
}

async function writeClipboard(value: string): Promise<boolean> {
  const copied = await writeClipboardText(value);
  if (!copied) toast.show(t('menus.clipboardUnavailable'), 'error');
  return copied;
}

async function copyLink(url: string): Promise<void> {
  if (url && (await writeClipboard(url))) toast.show(t('menus.copiedLink'), 'success');
}

async function select(item: MenuItem): Promise<void> {
  const fieldSelection = searchSelection.value;
  const version = contextVersion;
  if (item.id === 'copy') {
    if (selectedText.value && (await writeClipboard(selectedText.value))) {
      toast.show(t('menus.copiedText'), 'success');
    }
  } else if (item.id === 'cut') {
    if (
      canEditSearch(fieldSelection) &&
      selectedText.value &&
      (await writeClipboard(selectedText.value)) &&
      version === contextVersion &&
      replaceSearchSelection(fieldSelection, '')
    ) {
      toast.show(t('menus.cutDone'), 'success');
    }
  } else if (item.id === 'paste') {
    if (
      fieldSelection &&
      clipboardText.value &&
      replaceSearchSelection(fieldSelection, clipboardText.value)
    ) {
      toast.show(t('menus.pasted'), 'success');
    }
  } else if (item.id === 'select-all') {
    if (fieldSelection?.field.isConnected) {
      fieldSelection.field.focus({ preventScroll: true });
      fieldSelection.field.select();
    } else if (!fieldSelection) document.execCommand('selectAll');
  } else if (item.id === 'share') {
    shareUrl.value =
      targetResourceUrl.value || (typeof window !== 'undefined' ? window.location.href : '');
    shareTitle.value =
      targetResourceTitle.value || (typeof document !== 'undefined' ? document.title : '');
    shareDialogOpen.value = true;
  } else if (item.id === 'copy-link') {
    await copyLink(targetResourceUrl.value || window.location.href);
  } else if (item.id === 'nav-back') {
    goBack();
  } else if (item.id === 'nav-forward') {
    goForward();
  } else if (item.id === 'reload') {
    if (typeof window !== 'undefined') window.location.reload();
  } else if (item.id === 'catalog') {
    void router.push({ name: item.id });
  }
}

const canWebShare = computed(
  () => typeof navigator !== 'undefined' && typeof navigator.share === 'function',
);

function downloadQr(): void {
  const svgEl = qrContainerRef.value?.querySelector('svg');
  if (!svgEl) return;
  const serializer = new XMLSerializer();
  const source = serializer.serializeToString(svgEl);
  const blob = new Blob([source], { type: 'image/svg+xml;charset=utf-8' });
  const safeName = (shareTitle.value || 'resource')
    .toLowerCase()
    .replace(/[^a-z0-9а-яё]+/gi, '-')
    .slice(0, 30);
  downloadBlob(blob, `qr-${safeName || 'code'}.svg`);
  toast.show(t('menus.qrDownloaded'), 'success');
}

async function shareViaNavigator(): Promise<void> {
  if (typeof navigator !== 'undefined' && navigator.share) {
    try {
      await navigator.share({
        title: shareTitle.value || (typeof document !== 'undefined' ? document.title : ''),
        url: shareUrl.value,
      });
      toast.show(t('menus.shared'), 'success');
    } catch {
      // User cancelled
    }
  }
}
</script>

<template>
  <AppContextMenu
    document-wide
    :items="items"
    :quick-actions="navigationActions"
    :label="$t('menus.siteContext')"
    :before-open="prepareItems"
    @select="select"
  >
    <slot />
  </AppContextMenu>

  <AppDialog
    v-model="shareDialogOpen"
    :title="$t('menus.shareTitle')"
    size="s"
  >
    <div class="share-dialog">
      <div
        ref="qrContainerRef"
        class="share-dialog__qr-container"
      >
        <QrCode
          ref="shareQrCode"
          :value="shareUrl"
          :size="200"
          :margin="2"
          :label="$t('menus.qrLabel')"
        />
      </div>

      <div class="share-dialog__url-box">
        <span class="visually-hidden">{{ $t('menus.shareUrlLabel') }}</span>
        <code class="share-dialog__url-text">{{ shareUrl }}</code>
      </div>
    </div>

    <template #footer>
      <div class="share-dialog__actions">
        <AppButton
          icon="copy"
          :label="$t('menus.copyUrl')"
          variant="secondary"
          size="s"
          @click="copyLink(shareUrl)"
        />

        <AppButton
          icon="download"
          :label="$t('menus.downloadQr')"
          :disabled="!shareQrCode"
          variant="secondary"
          size="s"
          @click="downloadQr"
        />

        <AppButton
          v-if="canWebShare"
          variant="primary"
          size="s"
          leading-icon="share"
          @click="shareViaNavigator"
        >
          {{ $t('menus.shareVia') }}
        </AppButton>
      </div>
    </template>
  </AppDialog>
</template>

<style scoped>
.share-dialog {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-16);
  padding: var(--space-8) 0;
}

.share-dialog__qr-container {
  display: inline-flex;
  padding: var(--space-12);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-card-s);
  background: var(--overlay-surface);
  box-shadow: var(--shadow-soft);
  transition: var(--theme-transition);
}

.share-dialog__url-box {
  width: 100%;
  display: grid;
  gap: var(--space-4);
  padding: var(--space-12);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
  transition: var(--theme-transition);
}

.share-dialog__url-text {
  font-family: var(--font-mono);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-1);
  overflow-wrap: anywhere;
  word-break: break-all;
  user-select: all;
  transition: var(--theme-transition);
}

.share-dialog__actions {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  justify-content: flex-end;
  width: 100%;
}
</style>
