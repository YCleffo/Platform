import { computed } from 'vue';
import { useAppearance } from '@/app/appearance';
import { useContentWidth } from '@/shared/composables/useContentWidth';

// Allow space for controls at normal density and for labels when text is enlarged.
const controlsWidth = 672;
const textWidth = 544;
const additionalColumnWidth = 80;

export function useTableLayout(columns = () => 0) {
  const { measure, width } = useContentWidth();
  const { appearance } = useAppearance();
  const compact = computed(() => {
    const extra = Math.max(0, columns() - 6) * additionalColumnWidth;
    const minimum = Math.max(controlsWidth, textWidth * appearance.fontScale) + extra;
    return width.value > 0 && width.value <= minimum;
  });
  // A standalone toolbar has only a search field, filters and actions to fit.
  const compactControls = computed(
    () => width.value > 0 && width.value <= Math.max(440, 336 * appearance.fontScale),
  );
  return { measure, width, compact, compactControls };
}
