import type { Component } from 'vue';
import TypingArenaPlugin from './plugins/TypingArenaPlugin.vue';
import CpsPlugin from './plugins/CpsPlugin.vue';
import AssessmentRunnerPlugin from './plugins/AssessmentRunnerPlugin.vue';
import QuizRunnerPlugin from './plugins/QuizRunnerPlugin.vue';
import MathSprintPlugin from './plugins/MathSprintPlugin.vue';
import LogicLabPlugin from './plugins/LogicLabPlugin.vue';
import MemoryStudioPlugin from './plugins/MemoryStudioPlugin.vue';

export const activityRunnerPlugins: Record<string, Component> = {
  'platform-typing': TypingArenaPlugin,
  'platform-cps': CpsPlugin,
  'platform-assessment': AssessmentRunnerPlugin,
  'platform-quiz': QuizRunnerPlugin,
  'platform-math-sprint': MathSprintPlugin,
  'platform-logic': LogicLabPlugin,
  'platform-memory': MemoryStudioPlugin,
};

export function activityRunnerPlugin(code: string): Component | null {
  return activityRunnerPlugins[code] ?? null;
}

export function hasPracticeHistory(code: string): boolean {
  return code === 'platform-typing' || code === 'platform-cps';
}
