import { effectScope, ref } from 'vue';
import { expect, it } from 'vitest';
import { useActionAcknowledgement } from './useActionAcknowledgement';

it('requires a new confirmation after changing target, privileges or nested evidence, even when reverted', () => {
  const scope = effectScope();
  try {
    scope.run(() => {
      const subject = ref('first');
      const fields = ref({ role: 'reader', evidence: [{ reference: 'original' }] });
      const confirmed = useActionAcknowledgement(subject, fields);
      for (const edit of [
        () => {
          subject.value = 'second';
        },
        () => {
          fields.value.role = 'owner';
        },
        () => {
          fields.value.evidence[0]!.reference = 'other';
        },
        () => {
          subject.value = '';
          subject.value = 'second';
        },
      ]) {
        confirmed.value = true;
        edit();
        expect(confirmed.value).toBe(false);
      }
    });
  } finally {
    scope.stop();
  }
});
