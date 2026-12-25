import enMessages from '../../../../messages/en.json';
import esMessages from '../../../../messages/es.json';
import itMessages from '../../../../messages/it.json';

type JsonRecord = Record<string, unknown>;

function flattenLeafEntries(obj: unknown, prefix = ''): Map<string, unknown> {
  const result = new Map<string, unknown>();
  if (typeof obj !== 'object' || obj === null || Array.isArray(obj)) {
    result.set(prefix, obj);
    return result;
  }
  for (const [key, value] of Object.entries(obj as JsonRecord)) {
    const path = prefix ? `${prefix}.${key}` : key;
    if (typeof value === 'object' && value !== null && !Array.isArray(value)) {
      for (const [childKey, childVal] of flattenLeafEntries(value, path)) {
        result.set(childKey, childVal);
      }
    } else {
      result.set(path, value);
    }
  }
  return result;
}

describe('B6-T08 EN/ES/IT locale parity', () => {
  const namespaces = ['finance', 'bookingFinance', 'bookingSupport'] as const;

  it('includes partner.nav.finance across en, es, and it', () => {
    for (const messages of [enMessages, esMessages, itMessages]) {
      const value = messages.partner.nav.finance;
      expect(typeof value).toBe('string');
      expect(value.trim().length).toBeGreaterThan(0);
    }
  });

  it.each(namespaces)(
    'has exact recursive key parity and non-empty strings for partner.%s',
    (namespace) => {
      const enEntries = flattenLeafEntries(enMessages.partner[namespace]);
      const esEntries = flattenLeafEntries(esMessages.partner[namespace]);
      const itEntries = flattenLeafEntries(itMessages.partner[namespace]);

      const enKeys = Array.from(enEntries.keys()).sort();
      expect(Array.from(esEntries.keys()).sort()).toEqual(enKeys);
      expect(Array.from(itEntries.keys()).sort()).toEqual(enKeys);

      for (const entries of [enEntries, esEntries, itEntries]) {
        for (const [, value] of entries) {
          expect(typeof value).toBe('string');
          expect((value as string).trim().length).toBeGreaterThan(0);
        }
      }
    },
  );
});
