import type { Component } from 'vue';
import TypingArenaPlugin from './plugins/TypingArenaPlugin.vue';
import AssessmentRunnerPlugin from './plugins/AssessmentRunnerPlugin.vue';
import MathSprintPlugin from './plugins/MathSprintPlugin.vue';
import LogicLabPlugin from './plugins/LogicLabPlugin.vue';
import MemoryStudioPlugin from './plugins/MemoryStudioPlugin.vue';

export const activityRunnerPlugins: Record<string, Component> = {
  'platform-typing': TypingArenaPlugin,
  'platform-assessment': AssessmentRunnerPlugin,
  'platform-math-sprint': MathSprintPlugin,
  'platform-logic': LogicLabPlugin,
  'platform-memory': MemoryStudioPlugin,
};

export function activityRunnerPlugin(code: string): Component | null {
  return activityRunnerPlugins[code] ?? null;
}
