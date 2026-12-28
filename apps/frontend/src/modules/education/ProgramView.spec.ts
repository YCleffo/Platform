import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppUnsavedChangesDialog from '@/shared/ui/overlays/AppUnsavedChangesDialog.vue';
import CurriculumItemEditForm from './CurriculumItemEditForm.vue';
import ProgramView from './ProgramView.vue';

const api = vi.hoisted(() => ({
  program: vi.fn(),
  updateCurriculumModule: vi.fn(),
  createCurriculumLesson: vi.fn(),
  updateCurriculumLesson: vi.fn(),
}));
vi.mock('./api', () => ({ educationApi: api }));
vi.mock('./workspace', () => ({
  useEducationWorkspace: () => ({ organizationId: 'school', revision: 1 }),
}));
vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  onBeforeRouteLeave: vi.fn(),
  onBeforeRouteUpdate: vi.fn(),
  useRoute: () => ({ params: { id: 'program' } }),
}));

describe('curriculum item forms', () => {
  it('uses the same editor for module and lesson while submitting each owning payload', async () => {
    const program = {
      id: 'program',
      name: 'Program',
      version: 1,
      description: '',
      archivedAt: null,
      modules: [
        {
          id: 'module',
          name: 'Module',
          version: 3,
          description: 'Module notes',
          position: 1,
          archivedAt: null,
          lessons: [
            {
              id: 'lesson',
              title: 'Lesson',
              version: 2,
              description: 'Lesson notes',
              position: 2,
              archivedAt: null,
            },
          ],
        },
      ],
    };
    api.program.mockResolvedValue(program);
    const wrapper = mount(ProgramView, { global: { plugins: [i18n], stubs: ['RouterLink'] } });
    try {
      await flushPromises();
      const forms = wrapper.findAllComponents(CurriculumItemEditForm);
      expect(forms).toHaveLength(2);
      const lessonTitle = forms[1]!.get<HTMLInputElement>('#curriculum-lesson-lesson-name');
      await lessonTitle.setValue('Updated lesson');
      await forms[0]!.get('#curriculum-module-module-name').setValue('Updated module');
      await forms[0]!.get('form').trigger('submit');
      await flushPromises();
      expect(api.updateCurriculumModule).toHaveBeenCalledExactlyOnceWith('school', 'module', {
        name: 'Updated module',
        version: 3,
        description: 'Module notes',
        position: 1,
        archived: false,
      });

      expect(lessonTitle.element.value).toBe('Updated lesson');
      await forms[1]!.get('#curriculum-lesson-lesson-position').setValue('4');
      await forms[1]!.get('form').trigger('submit');
      await flushPromises();
      expect(api.updateCurriculumLesson).toHaveBeenCalledExactlyOnceWith('school', 'lesson', {
        title: 'Updated lesson',
        version: 2,
        description: 'Lesson notes',
        position: 4,
        archived: false,
      });
    } finally {
      wrapper.unmount();
    }
  });
  it('keeps unsent forms, detects conflicts and archives only saved data after confirmation', async () => {
    const makeModule = (id: string, version: number) => ({
      id,
      version,
      name: id,
      description: 'saved',
      position: 1,
      lessons: [],
      archivedAt: null,
    });
    const first = makeModule('first', 1);
    const second = makeModule('second', 2);
    const program = {
      id: 'program',
      version: 1,
      name: 'Program',
      description: '',
      modules: [first, second],
    };
    api.program.mockResolvedValue(program);
    const wrapper = mount(ProgramView, { global: { plugins: [i18n], stubs: ['RouterLink'] } });
    try {
      await flushPromises();
      const forms = wrapper.findAllComponents(CurriculumItemEditForm);
      const notes = wrapper.get<HTMLInputElement>('#curriculum-module-second-description');
      await notes.setValue('pending text');
      await wrapper.get('#new-module-name').setValue('pending module');
      await wrapper.get('#new-lesson-first').setValue('pending lesson');
      api.program.mockResolvedValue({
        ...program,
        modules: [first, { ...second, version: 3, description: 'remote' }],
      });
      await forms[0]!.get('form').trigger('submit');
      await flushPromises();
      expect(notes.element.value).toBe('pending text');
      expect(wrapper.get<HTMLInputElement>('#new-module-name').element.value).toBe(
        'pending module',
      );
      expect(wrapper.get<HTMLInputElement>('#new-lesson-first').element.value).toBe(
        'pending lesson',
      );
      expect(wrapper.get('[role="alert"]').text()).toContain('second');
      const unload = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(unload);
      expect(unload.defaultPrevented).toBe(true);
      const archive = () =>
        wrapper.findAllComponents(AppConfirmDialog).find((c) => c.props('modelValue'))!;
      forms[1]!.vm.$emit('archive');
      await flushPromises();
      expect(archive().props('title')).toContain('second');
      archive().vm.$emit('update:modelValue', false);
      await flushPromises();
      expect(notes.element.value).toBe('pending text');
      expect(wrapper.getComponent(AppUnsavedChangesDialog).props('modelValue')).toBe(false);
      forms[1]!.vm.$emit('archive');
      await flushPromises();
      archive().vm.$emit('confirm');
      await flushPromises();
      expect(api.updateCurriculumModule).toHaveBeenLastCalledWith('school', 'second', {
        name: 'second',
        description: 'remote',
        position: 1,
        version: 3,
        archived: true,
      });
      expect(wrapper.get<HTMLInputElement>('#new-lesson-first').element.value).toBe(
        'pending lesson',
      );
    } finally {
      wrapper.unmount();
    }
  });
});
