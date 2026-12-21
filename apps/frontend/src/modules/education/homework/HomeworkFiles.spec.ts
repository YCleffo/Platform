import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, disposePinia } from 'pinia';
import { expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { homeworkApi } from './api';
import HomeworkFiles from './HomeworkFiles.vue';

it('marks an uncertain upload as failed and offers one state refresh without resubmitting the file', async () => {
  const pinia = createPinia();
  const operations = useOperationsCenter(pinia);
  operations.setOrganizationId('org');
  const upload = vi.spyOn(homeworkApi, 'upload').mockRejectedValue(new Error('lost response'));
  const wrapper = mount(HomeworkFiles, {
    props: {
      organizationId: 'org',
      assignmentId: 'assignment',
      files: [],
      editable: true,
      student: true,
      title: 'Files',
    },
    global: { plugins: [pinia, i18n] },
  });
  try {
    const input = wrapper.get<HTMLInputElement>('input[type="file"]');
    Object.defineProperty(input.element, 'files', {
      configurable: true,
      value: [new File(['example'], 'example.txt', { type: 'text/plain' })],
    });
    await input.trigger('change');
    await flushPromises();
    expect(upload).toHaveBeenCalledTimes(1);
    expect(operations.runningUploads).toHaveLength(0);
    expect(operations.failedUploads[0]?.label).toBe('example.txt');
    expect(input.element.disabled).toBe(true);
    const reload = wrapper.get('[role="alert"] button');
    expect(reload.attributes('type')).toBe('button');
    expect(reload.text()).toBe(i18n.global.t('education.homeworkReload'));
    await reload.trigger('click');
    expect(wrapper.emitted('changed')).toHaveLength(1);
    expect(upload).toHaveBeenCalledTimes(1);
    expect(input.element.disabled).toBe(false);
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
    operations.setOrganizationId(null);
    expect(operations.failedUploads).toEqual([]);
  } finally {
    wrapper.unmount();
    upload.mockRestore();
    disposePinia(pinia);
  }
});
