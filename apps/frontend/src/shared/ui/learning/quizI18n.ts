import { useI18n } from 'vue-i18n';

export type QuizTranslate = (key: string, params?: Record<string, unknown>) => string;

export function useQuizTranslate(): QuizTranslate {
  try {
    return useI18n().t;
  } catch {
    return (key: string, params?: Record<string, unknown>) => {
      if (params) {
        return Object.entries(params).reduce(
          (str, [k, v]) => str.replace(`{${k}}`, String(v)),
          key,
        );
      }
      return key;
    };
  }
}
