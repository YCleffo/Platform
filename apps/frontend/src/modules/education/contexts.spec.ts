import { describe, expect, it } from 'vitest';
import { createMemoryHistory, createRouter } from 'vue-router';
import { safeEducationRedirect } from './contexts';
import { educationRoutes } from './routes';

describe('Education login redirects', () => {
  const router = createRouter({ history: createMemoryHistory(), routes: educationRoutes });

  it.each([
    ['/assessments', 'education-assessments'],
    ['/assessments/new/', 'education-assessment-create'],
    ['/assessments/test-1/edit?tab=settings', 'education-assessment-edit'],
    ['/assessments/test-1/results#attempts', 'education-assessment-results'],
    ['/assessments/test-1/results/attempt-2', 'education-assessment-attempt-result'],
  ])('preserves the production route %s after signing in', (path, name) => {
    expect(router.resolve(path).name).toBe(name);
    expect(safeEducationRedirect(path)).toBe(path);
  });

  it.each([
    '/assessments-another-module',
    '/assessments/unknown',
    '/assessments/test-1/edit/extra',
    '/assessments/../operator',
    '/assessments/%2e%2e/results',
    '//other.example/assessments',
    'https://other.example/assessments',
    '/operator',
  ])('rejects the target %s', (path) => {
    expect(safeEducationRedirect(path)).toBeNull();
  });
});
