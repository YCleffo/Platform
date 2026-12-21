import { watch } from 'vue';

interface FocusableField {
  focus: () => void;
}

// A form can be mounted while the preceding sign-in step is still submitting.
// Wait until the control is enabled, then leave subsequent focus changes to the user.
export function useFieldAutofocus(availableField: () => FocusableField | null): void {
  const previous = typeof document === 'undefined' ? null : document.activeElement;
  watch(
    availableField,
    (field) => {
      if (!field) return;
      const active = document.activeElement;
      if (
        active &&
        active !== previous &&
        active !== document.body &&
        !active.matches('main[data-route-focus]')
      )
        return;
      field.focus();
    },
    { flush: 'post', once: true },
  );
}
