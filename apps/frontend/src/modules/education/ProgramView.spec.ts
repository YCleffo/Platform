import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import CurriculumItemEditForm from './CurriculumItemEditForm.vue';
import ProgramView from './ProgramView.vue';

const api = vi.hoisted(() => ({
  program: vi.fn(),
  updateCurriculumModule: vi.fn(),
  updateCurriculumLesson: vi.fn(),
}));
vi.mock('./api', () => ({ educationApi: api }));
vi.mock('./workspace', () => ({
  useEducationWorkspace: () => ({ organizationId: 'school', revision: 1 }),
}));
vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ params: { id: 'program' } }),
}));

describe('curriculum item forms', () => {
  it('uses the same editor for module and lesson while submitting each owning payload', async () => {
    api.program.mockResolvedValue({
      id: 'program',
      name: 'Program',
      description: '',
      archivedAt: null,
      modules: [
        {
          id: 'module',
          name: 'Module',
          description: 'Module notes',
          position: 1,
          archivedAt: null,
          lessons: [
            {
              id: 'lesson',
              title: 'Lesson',
              description: 'Lesson notes',
              position: 2,
              archivedAt: null,
            },
          ],
        },
      ],
    });
    const wrapper = mount(ProgramView, { global: { plugins: [i18n], stubs: ['RouterLink'] } });
    try {
      await flushPromises();
      const forms = wrapper.findAllComponents(CurriculumItemEditForm);
      expect(forms).toHaveLength(2);
      await forms[0]!.get('#curriculum-module-module-name').setValue('Updated module');
      await forms[0]!.get('form').trigger('submit');
      await flushPromises();
      expect(api.updateCurriculumModule).toHaveBeenCalledExactlyOnceWith('school', 'module', {
        name: 'Updated module',
        description: 'Module notes',
        position: 1,
        archived: false,
      });

      await forms[1]!.get('#curriculum-lesson-lesson-name').setValue('Updated lesson');
      await forms[1]!.get('#curriculum-lesson-lesson-position').setValue('4');
      await forms[1]!.get('form').trigger('submit');
      await flushPromises();
      expect(api.updateCurriculumLesson).toHaveBeenCalledExactlyOnceWith('school', 'lesson', {
        title: 'Updated lesson',
        description: 'Lesson notes',
        position: 4,
        archived: false,
      });
    } finally {
      wrapper.unmount();
    }
  });
});
