export function tableSearchTerms(query: string, locale: string): string[] {
  return query.toLocaleLowerCase(locale).trim().split(/\s+/).filter(Boolean);
}

export function matchesTableSearch(
  terms: readonly string[],
  fields: readonly string[],
  locale: string,
): boolean {
  const text = fields.join(' ').toLocaleLowerCase(locale);
  return terms.every((term) => text.includes(term));
}
