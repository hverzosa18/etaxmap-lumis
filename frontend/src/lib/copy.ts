/**
 * A deep, plain copy of JSON data, safe to edit as a form draft. Unlike structuredClone it
 * works on Vue reactive proxies (such as data from Vue Query), which the browser can't clone.
 */
export function plainCopy<T>(value: T): T {
  return JSON.parse(JSON.stringify(value)) as T
}
