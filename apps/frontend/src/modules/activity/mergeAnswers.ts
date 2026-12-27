type Answers = Record<string, unknown>;

function isEmpty(value: unknown): boolean {
  return value === undefined || value === null || value === '' || same(value, []);
}

/** The server does not keep the order of object keys. */
function same(left: unknown, right: unknown): boolean {
  if (Object.is(left, right)) return true;
  if (typeof left !== 'object' || typeof right !== 'object' || !left || !right) return false;
  if (Array.isArray(left) !== Array.isArray(right)) return false;
  const keys = Object.keys(left);
  return (
    keys.length === Object.keys(right).length &&
    keys.every(
      (key) => Object.hasOwn(right, key) && same((left as Answers)[key], (right as Answers)[key]),
    )
  );
}

export function sameAnswers(left: Answers, right: Answers): boolean {
  return [...new Set([...Object.keys(left), ...Object.keys(right)])].every(
    (key) => same(left[key], right[key]) || (isEmpty(left[key]) && isEmpty(right[key])),
  );
}

/**
 * Applies the answers changed here since `base` over the current server answers.
 * An answer changed on both sides stays as the participant entered it here.
 */
export function mergeAnswers(base: Answers, local: Answers, server: Answers): Answers {
  const merged = { ...server };
  for (const key of new Set([...Object.keys(base), ...Object.keys(local)])) {
    if (sameAnswers({ [key]: base[key] }, { [key]: local[key] })) continue;
    if (Object.hasOwn(local, key)) merged[key] = local[key];
    else delete merged[key];
  }
  return merged;
}
