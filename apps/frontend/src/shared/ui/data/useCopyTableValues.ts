import { useI18n } from 'vue-i18n';
import { writeClipboardText } from '@/shared/browser/clipboard';
import { useToast } from '@/shared/composables/useToast';

export function useCopyTableValues() {
  const { t } = useI18n();
  const toast = useToast();

  return async (values: readonly unknown[]): Promise<void> => {
    if (await writeClipboardText(values.map(String).join('\n'))) {
      toast.success(t('dataTable.bulkCopied'));
    } else {
      toast.error(t('dataTable.bulkCopyFailed'));
    }
  };
}
